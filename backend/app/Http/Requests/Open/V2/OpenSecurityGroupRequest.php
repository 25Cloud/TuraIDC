<?php

declare(strict_types=1);

namespace App\Http\Requests\Open\V2;

use App\Exceptions\BusinessException;
use Illuminate\Foundation\Http\FormRequest;

/**
 * 开放接口安全组请求校验。
 *
 * 读请求只接受规则列明的查询键；写请求只接受 JSON 布尔 confirm=true、路径目标
 * 确认编号与 16–64 位 idempotency_key；幂等占用在鉴权后的锁内由服务执行。
 */
final class OpenSecurityGroupRequest extends FormRequest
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
            foreach (['service', 'group', 'rule'] as $target) {
                if ($this->route($target) !== null
                    && ($input['confirm_'.$target.'_id'] ?? null) !== (int) $this->route($target)) {
                    throw new BusinessException('请确认路径中的目标编号');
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
        $group = ['confirm_group_id' => ['required', 'integer:strict', 'min:1']];
        $rule = ['confirm_rule_id' => ['required', 'integer:strict', 'min:1']];

        return match ($method) {
            'groups' => ['fresh' => ['sometimes', 'boolean']],
            'rules' => [],
            'createGroup' => $write + [
                'name' => ['required', 'string', 'max:100'],
                'description' => ['nullable', 'string', 'max:255'],
            ],
            'applyGroup', 'deleteGroup' => $write + $group,
            'createRule' => $write + $group + [
                'direction' => ['required', 'string', 'max:20'],
                'protocol' => ['required', 'string', 'max:50'],
                'port' => ['required', 'string', 'max:100'],
                'ip' => ['required', 'string', 'max:100'],
                'description' => ['nullable', 'string', 'max:255'],
            ],
            'deleteRule' => $write + $group + $rule,
            default => [],
        };
    }
}
