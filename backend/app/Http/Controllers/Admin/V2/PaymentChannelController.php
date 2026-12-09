<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\V2;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\V2\IntegrationPlugin\DeletePaymentChannelRequest;
use App\Http\Requests\Admin\V2\IntegrationPlugin\ListPaymentChannelsRequest;
use App\Http\Requests\Admin\V2\IntegrationPlugin\SavePaymentChannelRequest;
use App\Models\IntegrationPlugin;
use App\Services\Integrations\Payments\PaymentChannelService;
use Illuminate\Http\JsonResponse;

/**
 * 支付渠道实例管理（同一插件下的多套上游配置）。
 *
 * 与 `/integration-plugins/{plugin}/config` 的区别：那里是「插件本身的配置」，
 * 这里是「一个插件下配几家上游」。两者共存——没有渠道实例时插件配置即默认渠道。
 */
class PaymentChannelController extends Controller
{
    public function __construct(
        private readonly PaymentChannelService $channels,
    ) {}

    public function index(ListPaymentChannelsRequest $request, IntegrationPlugin $plugin): JsonResponse
    {
        return $this->success([
            'list' => $this->channels->listForPlugin($plugin),
            'default_channel' => $this->channels->defaultChannelKey($plugin),
        ]);
    }

    public function store(SavePaymentChannelRequest $request, IntegrationPlugin $plugin): JsonResponse
    {
        $payload = $request->payload();

        return $this->success([
            'channel' => $this->channels->save(
                $plugin,
                (string) $payload['channel_key'],
                (string) ($payload['name'] ?? ''),
                (array) ($payload['config'] ?? []),
                (array) ($payload['secrets'] ?? []),
                (int) ($payload['status'] ?? 1),
                (int) ($payload['priority'] ?? 0),
                $request->user(),
            ),
        ], '渠道已保存');
    }

    public function destroy(DeletePaymentChannelRequest $request, IntegrationPlugin $plugin, string $channel): JsonResponse
    {
        $this->channels->delete($plugin, $channel);

        return $this->success(null, '渠道已删除');
    }

    public function backfill(ListPaymentChannelsRequest $request, IntegrationPlugin $plugin): JsonResponse
    {
        return $this->success([
            'channel' => $this->channels->backfillFromPluginConfig($plugin),
        ], '已把插件配置回填为默认渠道');
    }
}
