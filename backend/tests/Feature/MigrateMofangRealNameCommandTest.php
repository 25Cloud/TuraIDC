<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Models\VerificationHistory;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PDO;
use Tests\TestCase;

/**
 * 魔方实名资料迁移命令：隔离 SQLite 源库只读、dry-run/JSON、幂等、冲突保护、身份证加密与不输出 PII。
 */
class MigrateMofangRealNameCommandTest extends TestCase
{
    use DatabaseTransactions;

    private string $sourceFile;

    private PDO $sourcePdo;

    protected function setUp(): void
    {
        parent::setUp();

        $this->sourceFile = sys_get_temp_dir().DIRECTORY_SEPARATOR.'mofang-realname-source-'.bin2hex(random_bytes(5)).'.sqlite';
        $this->sourcePdo = new PDO('sqlite:'.$this->sourceFile);
        $this->sourcePdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->sourcePdo->exec('CREATE TABLE shd_certifi_person (
            id INTEGER PRIMARY KEY,
            auth_user_id INTEGER NOT NULL,
            auth_real_name TEXT,
            auth_card_number TEXT,
            status INTEGER NOT NULL DEFAULT 0,
            auth_fail TEXT,
            certify_id TEXT,
            create_time INTEGER,
            update_time INTEGER
        )');
        $this->sourcePdo->exec('CREATE TABLE shd_certifi_company (
            id INTEGER PRIMARY KEY,
            auth_user_id INTEGER NOT NULL,
            company_name TEXT,
            company_organ_code TEXT,
            status INTEGER NOT NULL DEFAULT 0,
            auth_fail TEXT,
            certify_id TEXT,
            create_time INTEGER,
            update_time INTEGER
        )');
        config(['database.connections.mofang_test_source' => [
            'driver' => 'sqlite',
            'database' => $this->sourceFile,
            'prefix' => '',
        ]]);
        DB::purge('mofang_test_source');
    }

    protected function tearDown(): void
    {
        DB::purge('mofang_migration');
        DB::purge('mofang_test_source');
        unset($this->sourcePdo);
        if (is_file($this->sourceFile)) {
            @unlink($this->sourceFile);
        }

        parent::tearDown();
    }

    private function user(string $suffix, array $overrides = []): User
    {
        return User::query()->create(array_replace([
            'email' => 'realname-migrate-'.$suffix.'@example.com',
            'password' => '###md5-placeholder',
            'phone' => '13'.str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT),
            'nickname' => '实名迁移用户 '.$suffix,
            'status' => 1,
            'real_name' => '',
            'id_card' => '',
            'verification_status' => 0,
            'verification_message' => '',
            'verification_certify_id' => null,
            'is_verified' => 0,
            'verified_at' => null,
        ], $overrides));
    }

    private function insertPerson(int $id, int $userId, string $name, string $idCard, int $status, array $extra = []): void
    {
        $stmt = $this->sourcePdo->prepare('INSERT INTO shd_certifi_person
            (id, auth_user_id, auth_real_name, auth_card_number, status, auth_fail, certify_id, create_time, update_time)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $stmt->execute([
            $id,
            $userId,
            $name,
            $idCard,
            $status,
            $extra['message'] ?? '',
            $extra['certify_id'] ?? '',
            $extra['create_time'] ?? 1767225600,
            $extra['update_time'] ?? 1767312000,
        ]);
    }

    private function insertCompany(int $id, int $userId, string $name, string $organCode, int $status, array $extra = []): void
    {
        $stmt = $this->sourcePdo->prepare('INSERT INTO shd_certifi_company
            (id, auth_user_id, company_name, company_organ_code, status, auth_fail, certify_id, create_time, update_time)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $stmt->execute([
            $id,
            $userId,
            $name,
            $organCode,
            $status,
            $extra['message'] ?? '',
            $extra['certify_id'] ?? '',
            $extra['create_time'] ?? 1767225600,
            $extra['update_time'] ?? 1767312000,
        ]);
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function runCommand(array $extra = []): array
    {
        $params = array_replace([
            '--source-connection' => 'mofang_test_source',
            '--source-db' => $this->sourceFile,
            '--json' => true,
        ], $extra);
        $code = Artisan::call('app:migrate-real-name', $params);
        $output = trim(Artisan::output());
        $decoded = json_decode($output, true);

        return [$code, $output, is_array($decoded) ? $decoded : []];
    }

    public function test_dry_run_counts_without_writing_and_output_contains_no_pii(): void
    {
        $user1 = $this->user('dry1');
        $user2 = $this->user('dry2');
        $this->insertPerson(1, (int) $user1->id, '张三敏感姓名', '11010519491231002X', 1, [
            'message' => '自动认证通过',
            'certify_id' => 'CERT-DRY-1',
        ]);
        $this->insertCompany(2, (int) $user2->id, '敏感测试有限公司', '91110000MA00000001', 2, [
            'message' => '等待审核',
        ]);
        $this->insertPerson(3, 999999999, '不存在用户姓名', '110105194912310099', 1);
        $baselineHistories = VerificationHistory::query()->count();

        [$code, $output, $result] = $this->runCommand(['--dry-run' => true]);

        $this->assertSame(0, $code);
        $this->assertSame(3, $result['records'] ?? null);
        $this->assertSame(2, $result['users'] ?? null);
        $this->assertSame(1, $result['missing_users'] ?? null);
        $this->assertSame(2, $result['histories_new'] ?? null);
        $this->assertSame(2, $result['users_updated'] ?? null);
        $this->assertTrue($result['dry_run'] ?? false);
        $this->assertStringNotContainsString('张三敏感姓名', $output);
        $this->assertStringNotContainsString('11010519491231002X', $output);
        $this->assertStringNotContainsString('敏感测试有限公司', $output);
        $this->assertStringNotContainsString('91110000MA00000001', $output);

        $this->assertSame($baselineHistories, VerificationHistory::query()->count());
        $this->assertSame('', (string) $user1->fresh()->real_name);
        $this->assertSame(0, (int) $user1->fresh()->verification_status);
        $this->assertSame('', (string) $user2->fresh()->real_name);
    }

    public function test_core_migration_maps_status_encrypts_id_card_and_is_idempotent(): void
    {
        $approved = $this->user('approved');
        $pending = $this->user('pending');
        $this->insertPerson(10, (int) $approved->id, '批准用户实名', '11010519491231002X', 1, [
            'message' => '审核通过',
            'certify_id' => 'CERT-10',
        ]);
        $this->insertCompany(11, (int) $pending->id, '待审企业名称', '91110000MA00000011', 2, [
            'message' => '待企业审核',
            'certify_id' => 'CERT-11',
        ]);
        $this->insertPerson(12, 888888888, '无目标用户', '110105194912310088', 1);

        [$code, $output, $result] = $this->runCommand();

        $this->assertSame(0, $code);
        $this->assertSame(3, $result['records'] ?? null);
        $this->assertSame(2, $result['users'] ?? null);
        $this->assertSame(1, $result['missing_users'] ?? null);
        $this->assertSame(2, $result['histories_new'] ?? null);
        $this->assertSame(2, $result['users_updated'] ?? null);
        $this->assertSame(0, $result['users_failed'] ?? null);
        $this->assertStringNotContainsString('11010519491231002X', $output);
        $this->assertStringNotContainsString('91110000MA00000011', $output);

        $approvedFresh = $approved->fresh();
        $this->assertSame('批准用户实名', (string) $approvedFresh->real_name);
        $this->assertSame('11010519491231002X', (string) $approvedFresh->id_card);
        $this->assertSame(2, (int) $approvedFresh->verification_status);
        $this->assertSame(1, (int) $approvedFresh->is_verified);
        $this->assertSame('审核通过', (string) $approvedFresh->verification_message);
        $this->assertSame('CERT-10', (string) $approvedFresh->verification_certify_id);
        $this->assertNotNull($approvedFresh->verified_at);
        $rawIdCard = (string) DB::table('users')->where('id', $approvedFresh->id)->value('id_card');
        $this->assertNotSame('11010519491231002X', $rawIdCard);
        $this->assertStringNotContainsString('11010519491231002X', $rawIdCard);

        $pendingFresh = $pending->fresh();
        $this->assertSame('待审企业名称', (string) $pendingFresh->real_name);
        $this->assertSame('91110000MA00000011', (string) $pendingFresh->id_card);
        $this->assertSame(1, (int) $pendingFresh->verification_status);
        $this->assertSame(0, (int) $pendingFresh->is_verified);
        $this->assertNull($pendingFresh->verified_at);

        $approvedHistory = VerificationHistory::query()->where('verification_biz_code', 'mofang_person_10')->firstOrFail();
        $this->assertSame((int) $approved->id, (int) $approvedHistory->user_id);
        $this->assertSame('personal', (string) $approvedHistory->verification_type);
        $this->assertSame(2, (int) $approvedHistory->verification_status);
        $this->assertSame('批准用户实名', (string) $approvedHistory->real_name);
        $this->assertSame('11010519491231002X', (string) $approvedHistory->id_card);
        $this->assertNotNull($approvedHistory->submitted_at);
        $this->assertNotNull($approvedHistory->completed_at);
        $this->assertStringNotContainsString('11010519491231002X', (string) DB::table('verification_histories')->where('id', $approvedHistory->id)->value('id_card'));

        $companyHistory = VerificationHistory::query()->where('verification_biz_code', 'mofang_company_11')->firstOrFail();
        $this->assertSame('company', (string) $companyHistory->verification_type);
        $this->assertSame(1, (int) $companyHistory->verification_status);
        $this->assertNull($companyHistory->completed_at);

        $this->assertDatabaseMissing('verification_histories', ['user_id' => 888888888]);
        $this->assertSame(3, (int) $this->sourcePdo->query('SELECT COUNT(*) FROM shd_certifi_person')->fetchColumn() + (int) $this->sourcePdo->query('SELECT COUNT(*) FROM shd_certifi_company')->fetchColumn());

        // 幂等重放：不新增历史、不重写用户、不误报冲突。
        $historyCount = VerificationHistory::query()->count();
        [$code2, , $result2] = $this->runCommand();
        $this->assertSame(0, $code2);
        $this->assertSame(0, $result2['histories_new'] ?? null);
        $this->assertSame(2, $result2['histories_existing'] ?? null);
        $this->assertSame(0, $result2['users_updated'] ?? null);
        $this->assertSame(2, $result2['users_unchanged'] ?? null);
        $this->assertSame(0, $result2['users_conflicts'] ?? null);
        $this->assertSame($historyCount, VerificationHistory::query()->count());
    }

    public function test_existing_target_data_conflict_is_skipped_unless_explicit_overwrite(): void
    {
        $user = $this->user('conflict', [
            'real_name' => '人工保留实名',
            'id_card' => 'MANUAL-ID-0001',
            'verification_status' => 2,
            'is_verified' => 1,
            'verification_message' => '人工认证通过',
            'verification_certify_id' => 'MANUAL-CERT',
            'verified_at' => now()->subDay(),
        ]);
        VerificationHistory::query()->create([
            'user_id' => (int) $user->id,
            'real_name' => '人工历史实名',
            'id_card' => 'MANUAL-HISTORY-ID',
            'verification_status' => 2,
            'verification_message' => '人工历史通过',
            'verification_certify_id' => 'MANUAL-HISTORY-CERT',
            'verification_biz_code' => 'mofang_person_20',
            'verification_type' => 'personal',
            'submitted_at' => now()->subDays(2),
            'completed_at' => now()->subDay(),
        ]);
        $this->insertPerson(20, (int) $user->id, '源库覆盖实名', '110105194912310020', 1, [
            'message' => '源库通过',
            'certify_id' => 'SOURCE-CERT',
        ]);

        [$code, $output, $result] = $this->runCommand();

        $this->assertSame(0, $code);
        $this->assertSame(1, $result['users_conflicts'] ?? null);
        $this->assertSame(1, $result['users_skipped_conflicts'] ?? null);
        $this->assertSame(0, $result['users_updated'] ?? null);
        $this->assertSame(1, $result['history_conflicts'] ?? null);
        $this->assertSame(0, $result['histories_new'] ?? null);
        $this->assertStringNotContainsString('源库覆盖实名', $output);
        $this->assertStringNotContainsString('110105194912310020', $output);
        $this->assertSame('人工保留实名', (string) $user->fresh()->real_name);
        $this->assertSame('MANUAL-ID-0001', (string) $user->fresh()->id_card);

        [$code2, , $result2] = $this->runCommand(['--overwrite-existing' => true]);
        $this->assertSame(0, $code2);
        $this->assertSame(1, $result2['users_updated'] ?? null);
        $this->assertSame(1, $result2['users_overwritten'] ?? null);
        $this->assertSame(1, $result2['history_conflicts'] ?? null);
        $this->assertSame(0, $result2['histories_new'] ?? null);
        $this->assertSame('源库覆盖实名', (string) $user->fresh()->real_name);
        $this->assertSame('110105194912310020', (string) $user->fresh()->id_card);
        $this->assertSame('SOURCE-CERT', (string) $user->fresh()->verification_certify_id);
        $this->assertSame(
            '人工历史实名',
            (string) VerificationHistory::query()->where('verification_biz_code', 'mofang_person_20')->value('real_name')
        );
        $this->assertSame(1, VerificationHistory::query()->where('verification_biz_code', 'mofang_person_20')->count());
    }

    public function test_refuses_target_database_and_invalid_source_connections(): void
    {
        $targetDatabase = (string) DB::connection()->getDatabaseName();
        $code = Artisan::call('app:migrate-real-name', [
            '--source-connection' => 'mysql',
            '--source-db' => $targetDatabase,
        ]);
        $this->assertSame(2, $code);
        $this->assertStringContainsString('源库不能与目标库相同', Artisan::output());

        $emptyFile = sys_get_temp_dir().DIRECTORY_SEPARATOR.'mofang-realname-empty-'.bin2hex(random_bytes(4)).'.sqlite';
        touch($emptyFile);
        try {
            $code = Artisan::call('app:migrate-real-name', [
                '--source-connection' => 'mofang_test_source',
                '--source-db' => $emptyFile,
            ]);
            $this->assertSame(1, $code);
            $this->assertStringContainsString('源库缺少 shd_certifi_person', Artisan::output());

            $code = Artisan::call('app:migrate-real-name', [
                '--source-connection' => 'connection_does_not_exist',
                '--source-db' => $emptyFile,
            ]);
            $this->assertSame(1, $code);
            $this->assertStringContainsString('只读源库连接配置不可用', Artisan::output());
        } finally {
            DB::purge('mofang_migration');
            if (is_file($emptyFile)) {
                @unlink($emptyFile);
            }
        }
    }
}
