<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\V2;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\V2\Alert\ListAlertLogsRequest;
use App\Http\Requests\Admin\V2\Alert\SaveAlertConfigRequest;
use App\Http\Requests\Admin\V2\Alert\TestAlertChannelRequest;
use App\Models\AlertLog;
use App\Services\System\AdminAlertService;
use App\Services\System\AlertService;
use App\Services\System\AlertSceneDetector;
use Illuminate\Http\JsonResponse;

/**
 * 运维告警配置与台账。
 *
 * 权限沿用 settings.view / settings.manage：告警配置本质是系统设置，
 * 不新增权限码可以避免动存量角色授权（新增码会让已有角色默认没有权限，
 * 上线后管理员发现自己进不去设置页）。
 */
class AlertController extends Controller
{
    public function __construct(
        private readonly AdminAlertService $adminAlertService,
        private readonly AlertService $alertService,
        private readonly AlertSceneDetector $detector,
    ) {}

    /**
     * 读取告警配置。
     */
    public function config(): JsonResponse
    {
        return $this->success($this->adminAlertService->config());
    }

    /**
     * 保存告警配置。
     */
    public function save(SaveAlertConfigRequest $request): JsonResponse
    {
        $this->adminAlertService->save($request->validated());

        return $this->success($this->adminAlertService->config(), '告警配置已保存');
    }

    /**
     * 发送通道测试消息。
     */
    public function test(TestAlertChannelRequest $request): JsonResponse
    {
        $channel = $request->validated()['channel'] ?? null;
        $results = $this->alertService->testChannel($channel === '' ? null : $channel);

        $allSuccess = $results !== [] && ! in_array(false, array_column($results, 'success'), true);

        return $this->success(
            ['results' => $results],
            $allSuccess ? '测试消息已发出' : '部分通道发送失败，请检查配置'
        );
    }

    /**
     * 手动触发一次巡检。
     *
     * 用途：配好告警后立刻验证链路是否通，不必等 15 分钟一次的心跳。
     */
    public function runPatrol(): JsonResponse
    {
        $summary = $this->detector->runAll();

        return $this->success(['summary' => $summary], '巡检已完成');
    }

    /**
     * 告警台账列表。
     */
    public function logs(ListAlertLogsRequest $request): JsonResponse
    {
        $paginator = $this->adminAlertService->paginateLogs(
            $request->validated(),
            (int) ($request->validated()['page_size'] ?? 20)
        );

        $list = array_map(static function (AlertLog $log): array {
            return [
                'id' => (int) $log->id,
                'scene' => (string) $log->scene,
                'scene_label' => $log->sceneLabel(),
                'level' => (string) $log->level,
                'level_label' => $log->levelLabel(),
                'title' => (string) $log->title,
                'context' => $log->context ?? [],
                'channel' => (string) $log->channel,
                'success' => (bool) $log->success,
                'error_message' => (string) $log->error_message,
                'created_at' => optional($log->created_at)->format('Y-m-d H:i:s'),
            ];
        }, $paginator->items());

        return $this->success([
            'list' => $list,
            'total' => $paginator->total(),
            'page' => $paginator->currentPage(),
            'page_size' => $paginator->perPage(),
        ]);
    }
}
