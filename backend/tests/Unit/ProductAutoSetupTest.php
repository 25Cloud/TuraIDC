<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\ProductAutoSetup;
use PHPUnit\Framework\TestCase;

/**
 * 商品开通方式四档（对齐魔方 auto_setup）。
 *
 * 关键契约：AFTER_REVIEW / ON_ORDER 在各自流程（订单审核流、下单即开通与
 * 账单状态机的交互）落地前按手动处理——autoProvisionsAfterPayment 只认
 * AFTER_PAYMENT，绝不静默给货。未知值一律回落手动。
 */
class ProductAutoSetupTest extends TestCase
{
    public function test_values_cover_four_modes(): void
    {
        $this->assertSame([0, 1, 2, 3], ProductAutoSetup::values());
    }

    public function test_only_after_payment_auto_provisions(): void
    {
        $this->assertTrue(ProductAutoSetup::autoProvisionsAfterPayment(ProductAutoSetup::AFTER_PAYMENT));
        $this->assertFalse(ProductAutoSetup::autoProvisionsAfterPayment(ProductAutoSetup::MANUAL));
        // 未落地流程的两档：按手动处理，不自动开通
        $this->assertFalse(ProductAutoSetup::autoProvisionsAfterPayment(ProductAutoSetup::AFTER_REVIEW));
        $this->assertFalse(ProductAutoSetup::autoProvisionsAfterPayment(ProductAutoSetup::ON_ORDER));
    }

    public function test_unknown_value_falls_back_to_manual(): void
    {
        $this->assertFalse(ProductAutoSetup::autoProvisionsAfterPayment(99));
        $this->assertFalse(ProductAutoSetup::autoProvisionsAfterPayment(-1));
        $this->assertSame('手动开通', ProductAutoSetup::label(99));
    }
}
