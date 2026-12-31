<?php

declare(strict_types=1);

namespace App\Http\Requests\Open\V2;

use App\Exceptions\BusinessException;
use Illuminate\Foundation\Http\FormRequest;

/**
 * 开放接口快照策略请求校验：action 由路径决定，不接受 body 覆盖 action。
 * 写操作要求 JSON confirm=true、目标实例/策略确认与幂等 key。
 */
final class OpenSnapshotPolicyRequest extends FormRequest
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
            if (array_key_exists('action', $input) && (string) $input['action'] !== (string) $this->route()->getActionMethod()) {
                throw new BusinessException('请确认策略操作与路径一致');
            }
            if (($input['confirm_service_id'] ?? null) !== (int) $this->route('service')) {
                throw new BusinessException('请确认路径中的实例编号');
            }
            if ($this->route('policy') !== null) {
                if (($input['confirm_policy_id'] ?? null) !== (string) $this->route('policy')) {
                    throw new BusinessException('请确认路径中的策略编号');
                }
                if (array_key_exists('policy_id', $input) && (string) $input['policy_id'] !== (string) $this->route('policy')) {
                    throw new BusinessException('请确认路径中的策略编号');
                }
            }
        }

        return $input;
    }

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return self::rulesFor((string) $this->route()->getActionMethod());
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public static function rulesFor(string $method): array
    {
        $write = [
            'confirm' => ['required', 'accepted'],
            'idempotency_key' => ['required', 'string', 'regex:/\A[A-Za-z0-9_-]{16,64}\z/'],
            'confirm_service_id' => ['required', 'integer:strict', 'min:1'],
        ];
        $policy = [
            'confirm_policy_id' => ['required', 'string', 'max:128', 'regex:/\A[A-Za-z0-9_-]{1,128}\z/'],
            'policy_id' => ['sometimes', 'string', 'max:128', 'regex:/\A[A-Za-z0-9_-]{1,128}\z/'],
        ];
        $schedule = [
            'name' => ['required', 'string', 'max:64'],
            'weekdays' => ['required', 'array', 'min:1', 'max:7'],
            'weekdays.*' => ['required', 'integer', 'distinct:strict', 'between:1,7'],
            'hours' => ['required', 'array', 'min:1', 'max:24'],
            'hours.*' => ['required', 'integer', 'distinct:strict', 'between:0,23'],
            'keep_days' => ['required', 'integer', 'between:1,365'],
            'overwrite' => ['required', 'boolean'],
        ];
        $action = ['action' => ['sometimes', 'string', 'in:create,update,attach,detach,delete']];

        return match ($method) {
            'policies' => [],
            'create' => $write + $action + $schedule,
            'update' => $write + $action + $policy + $schedule,
            'attach', 'detach' => $write + $action + $policy + [
                'disk_key' => ['required', 'string', 'max:128', 'regex:/\A[A-Za-z0-9_-]{1,128}\z/'],
            ],
            'delete' => $write + $action + $policy,
            default => [],
        };
    }
}
