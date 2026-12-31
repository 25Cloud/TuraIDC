<?php

namespace App\Http\Requests\Admin\V2\UserService;

use App\Constants\ServiceStatus;
use App\Http\Requests\Admin\V2\Common\AdminFormRequest;
use App\Support\UpstreamInstanceId;
use Illuminate\Validation\Rule;

class UpdateUserServiceMetaRequest extends AdminFormRequest
{
    private const EXTENSION_TRIGGER_FIELDS = ['extend_days', 'expected_expires_at'];

    private const EXTENSION_ALLOWED_FIELDS = ['extend_days', 'expected_expires_at', 'reason'];

    public function rules(): array
    {
        if ($this->hasAny(self::EXTENSION_TRIGGER_FIELDS)) {
            return [
                'extend_days' => ['bail', 'required', 'integer:strict', 'between:1,3650'],
                'expected_expires_at' => ['bail', 'required', 'date_format:Y-m-d H:i:s'],
                'reason' => ['nullable', 'string', 'max:200'],
            ];
        }

        return [
            'status' => ['sometimes', 'required', 'integer', Rule::in(array_keys(ServiceStatus::$labels))],
            'amount' => ['nullable', 'numeric', 'min:0', 'max:99999999.99'],
            'supplier_id' => ['nullable', 'integer', 'min:1'],
            'upstream_product_id' => ['nullable', 'integer', 'min:1'],
            'upstream_host_id' => ['nullable', function (string $attribute, mixed $value, \Closure $fail): void {
                if ($value === null || $value === '') {
                    return;
                }
                if (UpstreamInstanceId::normalize($value) === null) {
                    $fail('请输入有效的上游主机 ID');
                }
            }],
            'service_name' => ['nullable', 'string', 'max:120'],
            'custom_hostname' => ['nullable', 'string', 'max:200'],

            'locked_pricing' => ['nullable', 'array'],
            'locked_pricing.monthly' => ['nullable', 'array'],
            'locked_pricing.monthly.enabled' => ['nullable', 'boolean'],
            'locked_pricing.monthly.manual_amount' => ['nullable', 'numeric', 'min:0', 'max:99999999.99'],
            'locked_pricing.quarterly' => ['nullable', 'array'],
            'locked_pricing.quarterly.enabled' => ['nullable', 'boolean'],
            'locked_pricing.quarterly.manual_amount' => ['nullable', 'numeric', 'min:0', 'max:99999999.99'],
            'locked_pricing.semiannually' => ['nullable', 'array'],
            'locked_pricing.semiannually.enabled' => ['nullable', 'boolean'],
            'locked_pricing.semiannually.manual_amount' => ['nullable', 'numeric', 'min:0', 'max:99999999.99'],
            'locked_pricing.annually' => ['nullable', 'array'],
            'locked_pricing.annually.enabled' => ['nullable', 'boolean'],
            'locked_pricing.annually.manual_amount' => ['nullable', 'numeric', 'min:0', 'max:99999999.99'],

            // clear_locked_pricing=true 时恢复默认购买快照定价
            'clear_locked_pricing' => ['nullable', 'boolean'],
            'clear_custom_hostname' => ['nullable', 'boolean'],
            'clear_manual_status' => ['sometimes', 'boolean'],
            ...$this->allPaginationRules(),
        ];
    }

    public function messages(): array
    {
        return [
            'extend_days.required' => '请输入加时天数',
            'extend_days.integer' => '加时天数必须是整数',
            'extend_days.between' => '单次可加时 1 至 3650 天',
            'expected_expires_at.required' => '缺少原到期时间，请刷新后重试',
            'expected_expires_at.date_format' => '原到期时间格式不正确，请刷新后重试',
            'reason.string' => '加时原因格式不正确',
            'reason.max' => '加时原因不能超过 200 个字符',
            'status.required' => '请选择实例状态',
            'status.integer' => '实例状态格式不正确',
            'status.in' => '请选择有效的实例状态',
            'clear_manual_status.boolean' => '清除人工状态参数格式不正确',
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator): void {
            if ($this->hasAny(self::EXTENSION_TRIGGER_FIELDS) && $this->except(self::EXTENSION_ALLOWED_FIELDS) !== []) {
                $validator->errors()->add('extend_days', '加时请单独提交，不能同时修改其他信息');
            }
            if ($this->boolean('clear_manual_status') && $this->has('status')) {
                $validator->errors()->add('clear_manual_status', '清除人工状态覆盖与设置状态请分开操作');
            }
        });
    }

    public function payload(): array
    {
        $validated = $this->validated();
        if (isset($validated['extend_days'])) {
            $reason = trim((string) ($validated['reason'] ?? ''));

            return [
                'extend_days' => (int) $validated['extend_days'],
                'expected_expires_at' => (string) $validated['expected_expires_at'],
                'reason' => $reason !== '' ? $reason : null,
            ];
        }

        $lockedPricing = null;
        if (! empty($validated['clear_locked_pricing'])) {
            $lockedPricing = null;
        } elseif (isset($validated['locked_pricing']) && is_array($validated['locked_pricing'])) {
            $allowedCycles = ['monthly', 'quarterly', 'semiannually', 'annually'];
            $lockedPricing = [];

            foreach ($allowedCycles as $cycle) {
                $entry = $validated['locked_pricing'][$cycle] ?? null;
                if (! is_array($entry)) {
                    continue;
                }

                $lockedPricing[$cycle] = [
                    'enabled' => ! empty($entry['enabled']),
                    'manual_amount' => isset($entry['manual_amount']) && $entry['manual_amount'] !== ''
                        ? round((float) $entry['manual_amount'], 2)
                        : null,
                ];
            }
        }

        return [
            ...(array_key_exists('status', $validated) ? ['status' => (int) $validated['status']] : []),
            'amount' => isset($validated['amount']) && $validated['amount'] !== ''
                ? round((float) $validated['amount'], 2)
                : null,
            'supplier_id' => isset($validated['supplier_id'])
                ? (int) $validated['supplier_id']
                : null,
            'upstream_product_id' => isset($validated['upstream_product_id'])
                ? (int) $validated['upstream_product_id']
                : null,
            'upstream_host_id' => isset($validated['upstream_host_id'])
                ? UpstreamInstanceId::normalize($validated['upstream_host_id'])
                : null,
            ...(array_key_exists('service_name', $validated)
                ? ['service_name' => trim((string) ($validated['service_name'] ?? ''))]
                : []),
            ...(array_key_exists('custom_hostname', $validated)
                ? ['custom_hostname' => trim((string) ($validated['custom_hostname'] ?? ''))]
                : []),
            'locked_pricing' => $lockedPricing,
            'clear_locked_pricing' => ! empty($validated['clear_locked_pricing']),
            'clear_custom_hostname' => ! empty($validated['clear_custom_hostname']),
            'clear_manual_status' => ! empty($validated['clear_manual_status']),
        ];
    }
}
