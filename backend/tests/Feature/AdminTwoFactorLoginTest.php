<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\Role;
use App\Models\UserTwoFactor;
use App\Services\Auth\TwoFactor\TotpService;
use App\Services\Auth\TwoFactor\TwoFactorService;
use App\Support\AdminPermissions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * 管理端两步验证登录链路 + 超管重置通道。
 *
 * 管理端是权限最高的入口，所以额外覆盖：
 * - 挑战阶段不得写 last_login、不得写 admin.login 审计；
 * - 超管重置必须吊销目标管理员已签发的 token，并留下审计；
 * - 关闭 2FA 后该账号的既有 token 全部失效。
 */
class AdminTwoFactorLoginTest extends TestCase
{
    private const PASSWORD = 'Temp@123456';

    private TotpService $totp;

    protected function setUp(): void
    {
        parent::setUp();

        if (! Schema::hasTable('user_two_factors') || ! Schema::hasTable('user_two_factor_recovery_codes')) {
            $this->markTestSkipped('两步验证相关表不存在，请先在测试库执行 migrate');
        }

        $this->totp = app(TotpService::class);
        Cache::store('redis_volatile')->flush();
        RateLimiter::clear('admin-2fa:127.0.0.1');
    }

    public function test_admin_login_without_two_factor_returns_token_directly(): void
    {
        $admin = $this->createAdmin([AdminPermissions::ALL]);

        $this->postJson('/api/v2/admin/login', [
            'username' => $admin->username,
            'password' => self::PASSWORD,
        ])
            ->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.token', fn (mixed $token): bool => is_string($token) && $token !== '')
            ->assertJsonMissingPath('data.requires_2fa');
    }

    public function test_admin_login_with_two_factor_returns_challenge_and_defers_audit(): void
    {
        $admin = $this->createAdmin([AdminPermissions::ALL]);
        $this->enableTwoFactor($admin);
        $admin->update(['last_login_at' => null]);

        $this->postJson('/api/v2/admin/login', [
            'username' => $admin->username,
            'password' => self::PASSWORD,
        ])
            ->assertOk()
            ->assertJsonPath('data.requires_2fa', true)
            ->assertJsonPath('data.token', '')
            ->assertJsonPath('data.methods', ['totp', 'recovery']);

        // 挑战阶段还不能算登录成功
        $this->assertSame(0, DB::table('personal_access_tokens')
            ->where('tokenable_type', AdminUser::class)
            ->where('tokenable_id', $admin->id)
            ->count());
        $this->assertNull($admin->fresh()->last_login_at);
        $this->assertSame(0, DB::table('operation_logs')
            ->where('action', 'admin.login')
            ->where('user_id', $admin->id)
            ->count());
    }

    public function test_admin_second_step_issues_token_and_writes_login_audit(): void
    {
        $admin = $this->createAdmin([AdminPermissions::ALL]);
        $secret = $this->enableTwoFactor($admin);

        $challenge = (string) $this->postJson('/api/v2/admin/login', [
            'username' => $admin->username,
            'password' => self::PASSWORD,
        ])->json('data.challenge_token');

        $response = $this->postJson('/api/v2/admin/login/2fa', [
            'challenge_token' => $challenge,
            'code' => $this->totp->codeForTimestamp($secret, time()),
        ])
            ->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.admin.id', (int) $admin->id)
            ->assertJsonPath('data.token', fn (mixed $token): bool => is_string($token) && $token !== '');

        $this->assertSame(
            1,
            DB::table('operation_logs')->where('action', 'admin.login')->where('user_id', $admin->id)->count()
        );
        $this->assertNotNull($admin->fresh()->last_login_at);

        // 换出的 token 必须真的能用
        $token = (string) $response->json('data.token');
        $this->withHeaders(['Authorization' => 'Bearer '.$token])
            ->getJson('/api/v2/admin/auth/info')
            ->assertOk()
            ->assertJsonPath('data.admin.id', (int) $admin->id);
    }

    public function test_admin_wrong_code_is_rejected_without_token(): void
    {
        $admin = $this->createAdmin([AdminPermissions::ALL]);
        $secret = $this->enableTwoFactor($admin);
        $valid = $this->totp->codeForTimestamp($secret, time());
        $wrong = $valid === '000000' ? '111111' : '000000';

        $challenge = (string) $this->postJson('/api/v2/admin/login', [
            'username' => $admin->username,
            'password' => self::PASSWORD,
        ])->json('data.challenge_token');

        $this->postJson('/api/v2/admin/login/2fa', [
            'challenge_token' => $challenge,
            'code' => $wrong,
        ])
            ->assertStatus(422)
            ->assertJsonPath('code', 42200);

        $this->assertSame(1, (int) UserTwoFactor::query()
            ->forIdentity(UserTwoFactor::TYPE_ADMIN, (int) $admin->id)
            ->value('failed_attempts'));
        $this->assertSame(0, DB::table('personal_access_tokens')
            ->where('tokenable_id', $admin->id)
            ->where('tokenable_type', AdminUser::class)
            ->count());
    }

    public function test_super_admin_can_reset_staff_two_factor_and_audit_it(): void
    {
        $operator = $this->createAdmin([AdminPermissions::ALL]);
        $target = $this->createAdmin([AdminPermissions::STAFF_LIST]);
        $this->enableTwoFactor($target);
        $target->createToken('admin-token');

        Sanctum::actingAs($operator);

        $this->deleteJson('/api/v2/admin/staff/'.$target->id.'/2fa')
            ->assertOk()
            ->assertJsonPath('code', 0);

        $this->assertFalse(
            UserTwoFactor::query()->forIdentity(UserTwoFactor::TYPE_ADMIN, (int) $target->id)->exists()
        );
        // 记录被重置后，管理员已签发的会话必须同时失效
        $this->assertSame(0, DB::table('personal_access_tokens')->where('tokenable_id', $target->id)->count());

        $this->assertDatabaseHas('operation_logs', [
            'action' => 'admin.staff.two_factor.reset',
            'user_id' => (int) $operator->id,
            // 表里的列是 subject_id（context 存 detail 数组），不是 target_id
            'subject_id' => (int) $target->id,
        ]);
    }

    public function test_admin_without_staff_manage_cannot_reset_others_two_factor(): void
    {
        $operator = $this->createAdmin([AdminPermissions::STAFF_LIST]);
        $target = $this->createAdmin([AdminPermissions::STAFF_LIST]);
        $this->enableTwoFactor($target);

        Sanctum::actingAs($operator);

        $this->deleteJson('/api/v2/admin/staff/'.$target->id.'/2fa')->assertForbidden();

        $this->assertTrue(
            UserTwoFactor::query()->forIdentity(UserTwoFactor::TYPE_ADMIN, (int) $target->id)->exists()
        );
    }

    public function test_admin_disable_revokes_existing_sessions(): void
    {
        $admin = $this->createAdmin([AdminPermissions::ALL]);
        $secret = $this->enableTwoFactor($admin);
        $admin->createToken('admin-token');

        Sanctum::actingAs($admin);

        $this->postJson('/api/v2/admin/auth/2fa/disable', [
            'password' => self::PASSWORD,
            'code' => $this->totp->codeForTimestamp($secret, time()),
        ])
            ->assertOk()
            ->assertJsonPath('code', 0);

        $this->assertCouldNotLoginAfterDisable($admin);
    }

    private function assertCouldNotLoginAfterDisable(AdminUser $admin): void
    {
        $this->assertSame(
            0,
            DB::table('personal_access_tokens')->where('tokenable_id', $admin->id)->count(),
            '关闭两步验证后必须吊销该管理员全部 token'
        );

        $this->postJson('/api/v2/admin/login', [
            'username' => $admin->username,
            'password' => self::PASSWORD,
        ])
            ->assertOk()
            ->assertJsonPath('data.token', fn (mixed $token): bool => is_string($token) && $token !== '');
    }

    private function enableTwoFactor(AdminUser $admin): string
    {
        $service = app(TwoFactorService::class);

        $setup = $service->setup(
            UserTwoFactor::TYPE_ADMIN,
            (int) $admin->id,
            (string) $admin->username,
            'TuraIDC Test',
            '127.0.0.1',
        );

        $service->enable(
            UserTwoFactor::TYPE_ADMIN,
            (int) $admin->id,
            $setup['setup_token'],
            $this->totp->codeForTimestamp($setup['secret'], time()),
            '127.0.0.1',
        );

        return $setup['secret'];
    }

    /**
     * @param  string[]  $permissions
     */
    private function createAdmin(array $permissions): AdminUser
    {
        $role = Role::query()->create([
            'name' => 'two-factor-role-'.bin2hex(random_bytes(4)),
            'label' => 'Two Factor Role',
            'permissions' => $permissions,
        ]);

        return AdminUser::query()->create([
            'username' => 'two-factor-admin-'.bin2hex(random_bytes(4)),
            'password' => self::PASSWORD,
            'nickname' => 'Two Factor Admin',
            'email' => 'two-factor-'.bin2hex(random_bytes(4)).'@example.com',
            'role_id' => (int) $role->id,
            'status' => 1,
        ]);
    }
}
