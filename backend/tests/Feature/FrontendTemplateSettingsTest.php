<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Exceptions\BusinessException;
use App\Models\AdminUser;
use App\Models\Role;
use App\Models\Setting;
use App\Services\System\FrontendTemplateRuntimeService;
use App\Services\System\SettingService;
use App\Support\AdminPermissions;
use App\Support\FrontendTemplateRegistry;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\File;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * 后台全局配置驱动前端模板切换与回滚。
 */
class FrontendTemplateSettingsTest extends TestCase
{
    use DatabaseTransactions;

    private string $runtimeDir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->runtimeDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'turaidc-frontend-runtime-'.bin2hex(random_bytes(5));
        foreach (['www/element', 'console/tdesign', 'console/arco'] as $relative) {
            $directory = $this->runtimeDir.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $relative);
            File::ensureDirectoryExists($directory);
            File::put($directory.DIRECTORY_SEPARATOR.'index.html', '<html><body>'.$relative.'</body></html>');
        }
        config(['idc.frontend_runtime.root' => $this->runtimeDir]);
        FrontendTemplateRegistry::clearCache();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->runtimeDir);
        config(['idc.frontend_runtime.root' => '']);

        parent::tearDown();
    }

    public function test_registry_only_exposes_switchable_surfaces_to_admin(): void
    {
        $payload = FrontendTemplateRegistry::adminPayload();

        $this->assertArrayHasKey('www', $payload);
        $this->assertArrayHasKey('console', $payload);
        $this->assertArrayNotHasKey('admin', $payload, '管理端不参与模板切换，不应出现在后台可选项中');

        $this->assertSame('frontend_template_console', $payload['console']['key']);
        $this->assertSame('tdesign', $payload['console']['default']);
        $this->assertSame(['tdesign', 'arco'], array_column($payload['console']['templates'], 'id'));
        $this->assertSame('frontend_template_www', $payload['www']['key']);
        $this->assertSame(['element'], array_column($payload['www']['templates'], 'id'));
    }

    public function test_setting_service_switches_runtime_symlink_and_rolls_back(): void
    {
        $service = app(SettingService::class);
        $runtime = app(FrontendTemplateRuntimeService::class);

        $service->saveGroupSettings('basic', ['frontend_template_console' => 'arco']);
        $this->assertSame('arco', Setting::getValue('basic', 'frontend_template_console'));
        $this->assertSame('arco', $runtime->currentTemplate('console'));
        $this->assertStringContainsString('console/arco', (string) file_get_contents($runtime->currentPath('console').DIRECTORY_SEPARATOR.'index.html'));

        // 切回默认模板（回滚），无需重新构建
        $service->saveGroupSettings('basic', ['frontend_template_console' => 'tdesign']);
        $this->assertSame('tdesign', $runtime->currentTemplate('console'));
        $this->assertStringContainsString('console/tdesign', (string) file_get_contents($runtime->currentPath('console').DIRECTORY_SEPARATOR.'index.html'));
    }

    public function test_saving_site_basics_without_template_fields_keeps_current_template(): void
    {
        $service = app(SettingService::class);
        $service->saveGroupSettings('basic', ['frontend_template_console' => 'arco']);

        $service->saveGroupSettings('basic', ['site_name' => '仅修改站点名']);

        $this->assertSame('arco', app(FrontendTemplateRuntimeService::class)->currentTemplate('console'));
    }

    public function test_invalid_template_and_admin_switch_are_rejected(): void
    {
        $service = app(SettingService::class);

        try {
            $service->saveGroupSettings('basic', ['frontend_template_console' => 'unknown']);
            $this->fail('未登记模板应被拒绝');
        } catch (BusinessException $exception) {
            $this->assertStringContainsString('不支持模板', $exception->getMessage());
        }

        $this->assertNull(Setting::getValue('basic', 'frontend_template_console'));

        // 管理端固定 TDesign：不暴露设置键，直接提交也要拒绝/忽略
        try {
            $service->saveGroupSettings('basic', ['frontend_template_admin' => 'arco']);
        } catch (BusinessException) {
            // 允许以拒绝方式处理
        }
        $this->assertNull(Setting::getValue('basic', 'frontend_template_admin'));
    }

    public function test_admin_api_saves_template_and_returns_runtime_switch(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $role = Role::query()->create([
            'name' => 'frontend-template-'.$suffix,
            'label' => 'Frontend Template',
            'permissions' => [AdminPermissions::SETTINGS_VIEW, AdminPermissions::SETTINGS_MANAGE],
        ]);
        $admin = AdminUser::query()->create([
            'username' => 'frontend-template-'.$suffix,
            'password' => 'Temp@123456',
            'role_id' => (int) $role->id,
            'nickname' => 'Frontend Template',
            'email' => 'frontend-template-'.$suffix.'@example.com',
            'status' => 1,
        ]);
        try {
            Sanctum::actingAs($admin);

            $this->getJson('/api/v2/admin/frontend-templates')
                ->assertOk()
                ->assertJsonPath('data.surfaces.console.active', 'tdesign')
                ->assertJsonPath('data.surfaces.console.key', 'frontend_template_console');

            $this->postJson('/api/v2/admin/settings', [
                'group' => 'basic',
                'settings' => ['frontend_template_console' => 'arco'],
            ])->assertOk();

            $this->assertSame('arco', app(FrontendTemplateRuntimeService::class)->currentTemplate('console'));

            $this->getJson('/api/v2/admin/frontend-templates')
                ->assertOk()
                ->assertJsonPath('data.surfaces.console.active', 'arco');

            // 非法值直接走接口必须被拒，不得落库
            $this->postJson('/api/v2/admin/settings', [
                'group' => 'basic',
                'settings' => ['frontend_template_console' => 'not-registered'],
            ])->assertStatus(422);
            $this->assertSame('arco', Setting::getValue('basic', 'frontend_template_console'));
        } finally {
            \Illuminate\Support\Facades\DB::table('admin_users')->where('id', $admin->id)->delete();
            \Illuminate\Support\Facades\DB::table('roles')->where('id', $role->id)->delete();
        }
    }
}
