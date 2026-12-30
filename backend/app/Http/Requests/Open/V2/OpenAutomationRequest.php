<?php

declare(strict_types=1);

namespace App\Http\Requests\Open\V2;

use App\Exceptions\BusinessException;
use App\Services\OpenApi\OpenWebhookService;
use Illuminate\Foundation\Http\FormRequest;

/**
 * 开放接口批处理与 Webhook 请求校验。
 *
 * 写操作只接受 JSON 布尔 confirm=true、明确的目标编号确认与 16–64 位
 * idempotency_key；GET 只接受规则中列明查询键。幂等占用在鉴权后的服务层
 * 执行（FormRequest 不依赖自定义 api_key 属性，避免破坏既有认证链路）。
 */
final class OpenAutomationRequest extends FormRequest
{
    public function validationData(): array
    {
        $write = $this->isMethod('post');
        $input = $write ? $this->json()->all() : $this->query->all();
        $allowed = array_filter(
            array_keys($this->rules()),
            static fn (string $key): bool => ! str_contains($key, '.')
        );

        if (array_diff_key($input, array_flip($allowed))
            || ($write && (! $this->isJson() || $this->query->count() > 0 || ($input['confirm'] ?? null) !== true))) {
            throw new BusinessException('请按文档提交参数，写操作需用 JSON 明确确认');
        }

        if ($write) {
            foreach (['batch', 'webhook', 'delivery'] as $target) {
                if ($this->route($target) !== null
                    && ($input['confirm_'.$target.'_id'] ?? null) !== (int) $this->route($target)) {
                    throw new BusinessException('请确认路径中的目标编号');
                }
            }
        }

        return $input;
    }

    protected function passedValidation(): void
    {
        if (! $this->isMethod('post')) {
            return;
        }
        $data = $this->validated();
        if (isset($data['service_ids']) && (int) $data['confirm_count'] !== count($data['service_ids'])) {
            throw new BusinessException('请确认实例数量');
        }
    }

    public function rules(): array
    {
        return self::rulesFor($this->route()->getActionMethod());
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public static function rulesFor(string $method): array
    {
        $page = [
            'page' => ['sometimes', 'integer', 'between:1,10000'],
            'page_size' => ['sometimes', 'integer', 'between:1,50'],
        ];
        $id = ['required', 'integer:strict', 'min:1'];
        $write = [
            'confirm' => ['required', 'accepted'],
            'idempotency_key' => ['required', 'string', 'regex:/\A[A-Za-z0-9_-]{16,64}\z/'],
        ];
        $batch = $write + [
            'service_ids' => ['required', 'array', 'list', 'min:1', 'max:10'],
            'service_ids.*' => ['required', 'integer:strict', 'min:1', 'distinct:strict'],
            'confirm_count' => $id,
        ];
        $hook = $write + ['confirm_webhook_id' => $id];

        return match ($method) {
            'statuses' => ['service_ids' => ['required', 'string', 'regex:/\A[1-9][0-9]{0,17}(?:,[1-9][0-9]{0,17}){0,49}\z/']],
            'power' => $batch + ['action' => ['required', 'string', 'in:on,off,reboot']],
            'autoRenew' => $batch + ['auto_renew' => ['required', 'integer:strict', 'in:0,1']],
            'renew' => $batch + ['billing_cycle' => ['required', 'string', 'max:30']],
            'batches', 'hooks', 'deliveries' => $page,
            'cancel' => $write + ['confirm_batch_id' => $id],
            'create' => $write + [
                'endpoint' => ['required', 'string', 'max:512'],
                'events' => ['required', 'array', 'list', 'min:1', 'max:4'],
                'events.*' => ['required', 'string', 'distinct:strict', 'in:'.implode(',', array_keys(OpenWebhookService::EVENTS))],
            ],
            'verify', 'ping', 'pause', 'revoke' => $hook,
            'retry' => $hook + ['confirm_delivery_id' => $id],
            default => [],
        };
    }
}
