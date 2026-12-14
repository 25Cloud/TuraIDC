<?php

declare(strict_types=1);

namespace App\Services\Automation\Heartbeat\Contracts;

/**
 * 上游插件可选契约：同时接管本供应商的商品库存与服务状态同步，也接收库存补刷。
 * 只同步其中一项的任务不能声明此接口，否则会使另一项失去核心任务兜底。
 */
interface UpstreamInventoryAndServiceSyncTask extends ScheduledTask
{
    /** 实现类必须覆盖为清单的 info.key；常量使校验和注册读取同一份声明。 */
    public const string SYNC_PROVIDER_KEY = '';
}
