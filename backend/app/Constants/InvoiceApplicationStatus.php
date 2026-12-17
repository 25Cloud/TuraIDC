<?php

declare(strict_types=1);

namespace App\Constants;

/**
 * 开票申请状态。
 *
 * 状态机（只允许这几种流转，服务层强制校验）：
 *
 *   pending --approve--> approved --issue--> issued --ship--> shipped
 *      |                    |                  |
 *      +--reject--> rejected+--reject--> rejected
 *      |
 *      +--cancel--> cancelled
 *
 * 已 issued / shipped 的申请不可取消，只能作废发票（走 tax_invoices.status = voided）。
 * 原因：发票一经开出就有税务编号，取消申请单会让「已开票」事实失去载体。
 */
final class InvoiceApplicationStatus
{
    /** 待审核 */
    public const PENDING = 'pending';

    /** 已审核，待开具 */
    public const APPROVED = 'approved';

    /** 已开具 */
    public const ISSUED = 'issued';

    /** 已寄出（纸质票） */
    public const SHIPPED = 'shipped';

    /** 已驳回 */
    public const REJECTED = 'rejected';

    /** 已取消（用户主动撤回，仅待审核可撤） */
    public const CANCELLED = 'cancelled';

    /**
     * @var array<string, string>
     */
    public const LABELS = [
        self::PENDING => '待审核',
        self::APPROVED => '待开具',
        self::ISSUED => '已开具',
        self::SHIPPED => '已寄出',
        self::REJECTED => '已驳回',
        self::CANCELLED => '已取消',
    ];

    /**
     * 占用账单的「活跃」状态集合。
     *
     * 判定「这张账单是否已开票」时只查这些状态：被驳回或取消的申请
     * 不占用账单，用户可以重新提交。
     *
     * @var array<int, string>
     */
    public const OCCUPYING = [
        self::PENDING,
        self::APPROVED,
        self::ISSUED,
        self::SHIPPED,
    ];

    public static function label(string $status): string
    {
        return self::LABELS[$status] ?? $status;
    }

    /**
     * 是否允许用户取消。
     */
    public static function canCancel(string $status): bool
    {
        return $status === self::PENDING;
    }

    /**
     * 是否允许审核。
     */
    public static function canApprove(string $status): bool
    {
        return $status === self::PENDING;
    }

    /**
     * 是否允许开具。
     */
    public static function canIssue(string $status): bool
    {
        return $status === self::APPROVED;
    }

    /**
     * 是否允许驳回。
     */
    public static function canReject(string $status): bool
    {
        return $status === self::PENDING || $status === self::APPROVED;
    }

    /**
     * 是否允许标记寄出。
     */
    public static function canShip(string $status): bool
    {
        return $status === self::ISSUED;
    }
}
