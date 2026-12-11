<?php

declare(strict_types=1);

namespace TuraIDC\Plugins\Addons\AutoRefund;

use App\Contracts\Addons\AutoRefundUpstreamSync;
use TuraIDC\Plugins\Addons\AutoRefund\Logic\AutoRefundStatus;
use TuraIDC\Plugins\Addons\AutoRefund\Services\AutoRefundService;

/**
 * 自助退款插件入口。
 *
 * 平台按 addon 约定通过 PluginRuntimeRegistry 调 `execute()`，只用于
 * **无副作用的状态自检**（是否启用、配置是否就绪、上游地址是否已配置）。
 *
 * 真正的业务动作全部走本插件 Provider 注册的
 * `/api/v2/{client,admin}/auto-refund/*` 接口：
 * 那里有 `execute()` 拿不到的登录态、权限与请求上下文。
 * 尤其注意：`execute()` 里**绝不发上游请求**——它会在插件扫描、启用、
 * 后台列表等时机被调用，一次网络请求就足以把整个后台拖慢。
 *
 * 另外实现 `AutoRefundUpstreamSync`：核心的定时命令需要「复查上游可见性」这项能力，
 * 而核心不能直接依赖插件类（插件类不在 composer autoload 内，静态期不可见），
 * 只能通过契约拿到。这里只做委托，逻辑仍在 AutoRefundService。
 */
final class AutoRefundPlugin implements AutoRefundUpstreamSync
{
    public function __construct(
        private readonly AutoRefundStatus $status,
        private readonly AutoRefundService $service,
    ) {}

    /**
     * @param  array<string, mixed>  $request
     * @return array{success: bool, action: string, message: string, data: array<string, mixed>}
     */
    public function execute(array $request): array
    {
        $action = trim((string) ($request['action'] ?? 'auto_refund.status'));

        return $this->status->handle($action === '' ? 'auto_refund.status' : $action);
    }

    /**
     * 数据表就绪 **且** 上游通道配置齐全才算可复查。
     *
     * 只查表会让「装了插件但没配 api_key」的站点每轮定时任务都白跑一次：
     * 复查唯一的数据来源就是上游 query，没配置就没有任何可做的事。
     */
    public function syncable(): bool
    {
        return $this->service->tableReady() && $this->service->upstreamBridgeReady();
    }

    /**
     * @return array{checked: int, present: int, absent: int, skipped: int, applied: bool, message: string, absent_applications: array<int, array<string, mixed>>}
     */
    public function recheckUpstreamPresence(int $olderThanMinutes, int $limit, bool $apply): array
    {
        return $this->service->recheckUpstreamPresence($olderThanMinutes, $limit, $apply);
    }
}
