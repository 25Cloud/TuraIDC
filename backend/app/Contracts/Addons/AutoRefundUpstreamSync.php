<?php

declare(strict_types=1);

namespace App\Contracts\Addons;

/**
 * 自助退款插件的「上游可见性复查」能力。
 *
 * 为什么是接口而不是直接调插件类：插件类不在 composer autoload 内（运行时由
 * `PluginFileLoader` 装载），核心引用它们会让静态分析直接报「unknown class」，
 * 而且 `PluginBoundaryTest` 明确禁止插件逻辑落进 `app/`。核心只能依赖契约。
 *
 * 能做什么、不能做什么（重要）：
 * 上游 `api.php` 只有 query / submit / cancel 三个动作，**没有按申请查状态的接口**，
 * `zjfm` 工单协议连工单号都不回。所以这里只能做「推断式复查」——
 * 上游退款成立会销毁实例，该 hostid 从 query 列表消失。
 *
 * 推断结果**只能用于提示**，实现方不得据此改状态或动钱。
 */
interface AutoRefundUpstreamSync
{
    /** 插件是否已安装并启用，且上游通道配置齐全。 */
    public function syncable(): bool;

    /**
     * 复查已提交到上游的申请在上游是否仍可见。
     *
     * @param  int  $olderThanMinutes  只复查提交时间早于该分钟数的申请，避免刚提交就被误判
     * @param  int  $limit  单次最多复查多少条
     * @param  bool  $apply  false 时只统计不写台账（dry-run）
     * @return array{
     *     checked: int,
     *     present: int,
     *     absent: int,
     *     skipped: int,
     *     applied: bool,
     *     message: string,
     *     absent_applications: array<int, array{id: int, application_no: string, service_id: int, upstream_product_id: string}>
     * }
     */
    public function recheckUpstreamPresence(int $olderThanMinutes, int $limit, bool $apply): array;
}
