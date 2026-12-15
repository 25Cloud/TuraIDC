<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\V2;

use App\Http\Controllers\Controller;
use App\Services\Automation\CustomerCareService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 管理端客户关怀配置。
 *
 * 只改配置与手动触发，不直接指定发给谁——
 * 关怀是条件驱动的自动触达，人工指定收件人应该用群发（BroadcastController）。
 */
class CustomerCareController extends Controller
{
    public function __construct(
        private readonly CustomerCareService $service,
    ) {}

    /**
     * 读取配置。
     */
    public function config(): JsonResponse
    {
        return $this->success($this->service->config());
    }

    /**
     * 保存配置。
     */
    public function save(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'enabled' => ['sometimes', 'boolean'],
            'expiring_enabled' => ['sometimes', 'boolean'],
            'expiring_days' => ['sometimes', 'integer', 'min:1', 'max:90'],
            'low_balance_enabled' => ['sometimes', 'boolean'],
            'low_balance_threshold' => ['sometimes', 'numeric', 'min:0', 'max:99999999'],
            'inactive_enabled' => ['sometimes', 'boolean'],
            'inactive_days' => ['sometimes', 'integer', 'min:7', 'max:365'],
            'churn_days' => ['sometimes', 'integer', 'min:30', 'max:730'],
            'dedupe_days' => ['sometimes', 'integer', 'min:1', 'max:90'],
        ]);

        $this->service->saveConfig($validated);

        return $this->success($this->service->config(), '客户关怀配置已保存');
    }

    /**
     * 手动执行一轮（配置后立刻验证，不用等次日定时任务）。
     */
    public function run(): JsonResponse
    {
        return $this->success(['summary' => $this->service->run()], '关怀触达已执行');
    }
}
