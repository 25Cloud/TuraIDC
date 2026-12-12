<?php

declare(strict_types=1);

namespace Tests;

use App\Contracts\Integrations\Payments\PaymentGatewayInterface;
use App\Models\Setting;
use App\Services\Integrations\Payments\PaymentGatewayManager;
use App\Services\Integrations\Payments\PaymentGatewayRegistry;
use App\Services\Integrations\Plugins\PluginInstaller;
use App\Support\DatabaseSchema;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;
use Tests\Fakes\TestPaymentGateway;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        $this->ensureMysqlClientOnPath();

        parent::setUp();

        // 把测试请求的语言协商钉在简体上，与生产前端行为对齐——三端请求拦截器
        // 总是主动携带 X-Locale。不钉的话，Symfony 测试客户端会给每个请求注入
        // 默认的 Accept-Language: en-us,en;q=0.5（Request::create 的内建默认），
        // SetLocale 中间件按浏览器语言把业务消息协商成英文，凡是断言中文消息的
        // 用例全部翻车。个别用例自己传 X-Locale / Accept-Language 时会覆盖此默认。
        $this->withHeaders(['X-Locale' => 'zh_CN']);

        // DatabaseSchema 把「表/列是否存在」按连接+库名记忆化（生产上是纯收益：
        // 同一进程内表结构不变）。但测试会在同一进程里 mock Schema::hasTable 或
        // 切换连接，残留的探测结果会跨用例泄漏，表现为「单跑绿、全量红」。
        // 每个用例起点清空，语义回到「真实探测」。
        DatabaseSchema::resetCache();

        // 设置整组也走 Cache::remember（TTL 600s）：同一进程里几百个用例共享缓存，
        // 任一用例改过设置且没清缓存，后面的用例就会读到旧值（典型「单跑绿、整批红」）。
        // 每个用例起点清一次，语义回到「真实读库」。
        try {
            Setting::forgetAllCachedGroups();
        } catch (\Throwable) {
            // 建库前（无 settings 表）忽略：此时也没有缓存可清
        }

        // 应用已存在的后续测试也再次校验，防止测试中修改连接配置后继续执行。
        $this->guardAgainstProductionDatabaseForTests();
    }

    /**
     * Laravel 在父级 setUp 中创建应用后立刻执行 RefreshDatabase 等 trait。
     * 必须在该阶段拦截错误连接，不能等父级 setUp 返回后才检查。
     */
    protected function refreshApplication()
    {
        parent::refreshApplication();

        $this->guardAgainstProductionDatabaseForTests();
    }

    /**
     * MySqlSchemaState 加载 schema dump 时通过 Symfony Process 调用 mysql CLI，
     * 该进程继承当前 PHP 进程的 PATH。开发机（宝塔环境）mysql.exe 位于
     * D:\BtSoft\mysql\MySQL8.0\bin 且未加入系统 PATH，此处按需补入，避免测试报
     * 'mysql' is not recognized。仅当目标路径真实存在时才追加，幂等。
     */
    private function ensureMysqlClientOnPath(): void
    {
        $candidates = [
            'D:\\BtSoft\\mysql\\MySQL8.0\\bin',
            'D:\\phpstudy_pro\\Extensions\\MySQL5.7.26\\bin',
            '/usr/bin',
            '/usr/local/mysql/bin',
        ];

        $currentPath = (string) getenv('PATH');

        foreach ($candidates as $candidate) {
            $mysqlBinary = $candidate.DIRECTORY_SEPARATOR.'mysql'.(DIRECTORY_SEPARATOR === '\\' ? '.exe' : '');
            if (is_file($mysqlBinary) && ! str_contains($currentPath, $candidate)) {
                putenv('PATH='.$candidate.PATH_SEPARATOR.$currentPath);
                $_ENV['PATH'] = $candidate.PATH_SEPARATOR.$currentPath;

                return;
            }
        }
    }

    private function guardAgainstProductionDatabaseForTests(): void
    {
        if (! app()->environment('testing')) {
            return;
        }

        $connection = DB::connection();
        $driver = (string) $connection->getDriverName();
        $database = (string) $connection->getDatabaseName();

        if ($driver === 'sqlite' || $database === ':memory:') {
            return;
        }

        if ($database !== '' && str_contains(strtolower($database), 'test')) {
            return;
        }

        throw new \RuntimeException(
            "拒绝在非测试数据库 [{$database}] 上运行测试，请使用独立测试库或 SQLite。"
        );
    }

    protected function mirrorServiceCompatToIdc(array $payload): void
    {
        $connection = DB::connection();
        $schema = $connection->getSchemaBuilder();
        $table = $schema->hasTable('services') ? 'services' : 'service_instances';
        $columns = $schema->getColumnListing($table);
        $normalizedPayload = $payload;

        if (! array_key_exists('invoice_id', $normalizedPayload) && array_key_exists('source_invoice_id', $normalizedPayload)) {
            $normalizedPayload['invoice_id'] = $normalizedPayload['source_invoice_id'];
        }

        if (! array_key_exists('amount', $normalizedPayload) && array_key_exists('renewal_price', $normalizedPayload)) {
            $normalizedPayload['amount'] = $normalizedPayload['renewal_price'];
        }

        if (! array_key_exists('locked_pricing', $normalizedPayload) && array_key_exists('pricing_snapshot_json', $normalizedPayload)) {
            $normalizedPayload['locked_pricing'] = $normalizedPayload['pricing_snapshot_json'];
        }

        if (! array_key_exists('provision_data', $normalizedPayload) && array_key_exists('provision_snapshot_json', $normalizedPayload)) {
            $normalizedPayload['provision_data'] = $normalizedPayload['provision_snapshot_json'];
        }

        if (! array_key_exists('domain', $normalizedPayload) && array_key_exists('instance_identifier', $normalizedPayload)) {
            $normalizedPayload['domain'] = $normalizedPayload['instance_identifier'];
        }

        $filteredPayload = array_intersect_key(
            $normalizedPayload,
            array_fill_keys($columns, true)
        );

        $filteredPayload = array_merge([
            'amount' => isset($normalizedPayload['amount']) && is_numeric($normalizedPayload['amount'])
                ? number_format((float) $normalizedPayload['amount'], 2, '.', '')
                : '0.00',
            'locked_pricing' => [],
            'provision_data' => [],
            'auto_renew' => 0,
        ], $filteredPayload);

        $connection->table($table)->updateOrInsert(
            ['id' => (int) ($payload['id'] ?? 0)],
            $filteredPayload
        );
    }

    protected function makePaymentGatewayManagerForTest(?PaymentGatewayInterface $gateway = null): PaymentGatewayManager
    {
        return new PaymentGatewayManager(new PaymentGatewayRegistry([
            $gateway ?? $this->makeFakePaymentGateway(),
        ]));
    }

    protected function activateIntegrationPluginForTest(string $domain, string $slug): void
    {
        $installer = app(PluginInstaller::class);
        $plugin = $installer->install($domain, $slug);
        $installer->enable($plugin);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    protected function makeFakePaymentGateway(array $overrides = []): TestPaymentGateway
    {
        return new TestPaymentGateway($overrides);
    }
}
