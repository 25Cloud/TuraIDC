<?php

declare(strict_types=1);

namespace Tests\Feature\OpenApi;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class OpenApiOutcomesMigrationTest extends TestCase
{
    use DatabaseTransactions;

    public function test_outcome_columns_and_index_exist_and_migration_is_idempotent(): void
    {
        $migration = require database_path('migrations/2026_12_27_150002_add_open_api_outcomes.php');

        // 重复执行不得因列或索引已存在而报错。
        $migration->up();
        $migration->up();

        foreach (['quote_items', 'quote_failed', 'quote_reason', 'alert_event'] as $column) {
            $this->assertTrue(Schema::hasColumn('api_key_usage_logs', $column), "缺少列 {$column}");
        }

        $columns = collect(DB::select('SHOW COLUMNS FROM api_key_usage_logs'))->keyBy('Field');
        foreach (['quote_items', 'quote_failed', 'quote_reason', 'alert_event'] as $column) {
            $this->assertSame('YES', (string) ($columns[$column]->Null ?? ''), "{$column} 必须可空");
        }
        $this->assertStringContainsString('smallint', strtolower((string) $columns['quote_items']->Type));
        $this->assertStringContainsString('smallint', strtolower((string) $columns['quote_failed']->Type));
        $this->assertStringContainsString('varchar(32)', strtolower((string) $columns['quote_reason']->Type));
        $this->assertStringContainsString('varchar(32)', strtolower((string) $columns['alert_event']->Type));

        $this->assertTrue(Schema::hasIndex('api_key_usage_logs', 'api_key_usage_logs_key_channel_idx'));
        $indexColumns = DB::select(
            'SELECT COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() '
            ."AND TABLE_NAME = 'api_key_usage_logs' AND INDEX_NAME = 'api_key_usage_logs_key_channel_idx' "
            .'ORDER BY SEQ_IN_INDEX'
        );
        $this->assertSame(
            ['api_key_id', 'channel', 'created_at'],
            array_map(fn ($row) => (string) $row->COLUMN_NAME, $indexColumns)
        );
    }
}
