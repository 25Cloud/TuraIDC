<?php

declare(strict_types=1);

namespace App\Support;

/**
 * 商品开通方式（对齐魔方 auto_setup 的四档语义）。
 *
 * - MANUAL(0)：手动开通，管理员在后台处理；
 * - AFTER_PAYMENT(1)：付款到账后自动开通（handlePaidInvoice 的既有链路）；
 * - AFTER_REVIEW(2)：审核通过后自动开通——订单审核流尚未建立，该值目前
 *   按手动处理（不自动开通），不会静默给货；审核流落地后接入自动触发；
 * - ON_ORDER(3)：下单即开通（未付款先给货）。与账单状态机的交互（未付账单
 *   与已开通服务的共存、支付回调防重复开通）需要产品级设计，行为同样按
 *   手动处理，未在运行时启用。
 *
 * 数据层先就绪（int 列直接扩值，无迁移），运行时对未知值一律按手动处理，
 * 确保新值入库后不会触发意外的自动开通。
 */
class ProductAutoSetup
{
    public const MANUAL = 0;

    public const AFTER_PAYMENT = 1;

    public const AFTER_REVIEW = 2;

    public const ON_ORDER = 3;

    /** @return list<int> */
    public static function values(): array
    {
        return [self::MANUAL, self::AFTER_PAYMENT, self::AFTER_REVIEW, self::ON_ORDER];
    }

    public static function label(int $value): string
    {
        return match ($value) {
            self::AFTER_PAYMENT => '付款后自动开通',
            self::AFTER_REVIEW => '审核通过后自动开通',
            self::ON_ORDER => '下单即开通',
            default => '手动开通',
        };
    }

    /**
     * 运行时判定：是否走「支付成功后自动开通」。
     * 目前只有 AFTER_PAYMENT 会自动开通；AFTER_REVIEW / ON_ORDER 在各自
     * 流程落地前按手动处理（安全默认，绝不静默给货）。
     */
    public static function autoProvisionsAfterPayment(int $value): bool
    {
        return $value === self::AFTER_PAYMENT;
    }
}
