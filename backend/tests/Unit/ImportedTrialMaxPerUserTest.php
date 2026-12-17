<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\ProductCatalog\ProductSyncService;
use PHPUnit\Framework\TestCase;

/**
 * 上游试用台数归一（对齐魔方 pay_ontrial_num）。
 *
 * 生产实测：NM（CNMCDN）供应商的 22 个 CDN 商品 pay_ontrial_status=1、
 * pay_ontrial_num=9999999999（用极大值表达「不限」），原样落库触发
 * SQLSTATE[22003] 1264 Out of range for products.trial_max_per_user（int），
 * 整批同步因首个商品失败而中断，表现为「上游开了试用但本地一直同步不下来」。
 */
class ImportedTrialMaxPerUserTest extends TestCase
{
    public function test_huge_value_becomes_unlimited(): void
    {
        // 生产值：9999999999 表达「不限」
        $this->assertSame(-1, ProductSyncService::normalizeImportedTrialMaxPerUser('9999999999'));
        $this->assertSame(-1, ProductSyncService::normalizeImportedTrialMaxPerUser(9999999999));
        // 超业务上限（1000）但仍在 int 内：早年落库的 999999 同样归一为不限
        $this->assertSame(-1, ProductSyncService::normalizeImportedTrialMaxPerUser(999999));
        $this->assertSame(-1, ProductSyncService::normalizeImportedTrialMaxPerUser(1001));
    }

    public function test_in_range_values_are_preserved(): void
    {
        $this->assertSame(1, ProductSyncService::normalizeImportedTrialMaxPerUser(1));
        $this->assertSame(3, ProductSyncService::normalizeImportedTrialMaxPerUser('3'));
        $this->assertSame(1000, ProductSyncService::normalizeImportedTrialMaxPerUser(1000));
        $this->assertSame(0, ProductSyncService::normalizeImportedTrialMaxPerUser(0));
        $this->assertSame(-1, ProductSyncService::normalizeImportedTrialMaxPerUser(-1));
    }

    public function test_missing_or_invalid_defaults_to_one(): void
    {
        // 未配置按魔方默认「每人 1 台」
        $this->assertSame(1, ProductSyncService::normalizeImportedTrialMaxPerUser(null));
        $this->assertSame(1, ProductSyncService::normalizeImportedTrialMaxPerUser(''));
        $this->assertSame(1, ProductSyncService::normalizeImportedTrialMaxPerUser('abc'));
        // 小于 -1 的负数没有语义，按默认 1 处理，避免意外放开
        $this->assertSame(1, ProductSyncService::normalizeImportedTrialMaxPerUser(-5));
    }
}
