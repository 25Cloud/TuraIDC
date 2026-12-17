<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin\V2\Alert;

use App\Http\Requests\Admin\V2\Common\AdminFormRequest;

class SaveAlertConfigRequest extends AdminFormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'enabled' => ['sometimes', 'boolean'],

            // webhook 地址是敏感项：前端拿不到原文，提交空字符串表示「保留原值」。
            // 因此这里必须是 nullable + string，不能加 required 或 url 校验——
            // 空串是合法输入（表示不修改），且企微/钉钉/飞书的地址格式各不相同，
            // 统一按 url 校验会误伤（钉钉加签后带 &sign= 会被某些实现判非法）。
            'webhook_wecom' => ['sometimes', 'nullable', 'string', 'max:500'],
            'webhook_dingtalk' => ['sometimes', 'nullable', 'string', 'max:500'],
            'webhook_feishu' => ['sometimes', 'nullable', 'string', 'max:500'],
            'secret_dingtalk' => ['sometimes', 'nullable', 'string', 'max:200'],
            'secret_feishu' => ['sometimes', 'nullable', 'string', 'max:200'],

            'scene_supplier_low_balance_enabled' => ['sometimes', 'boolean'],
            'scene_provision_failed_enabled' => ['sometimes', 'boolean'],
            'scene_queue_backlog_enabled' => ['sometimes', 'boolean'],
            'scene_payment_callback_anomaly_enabled' => ['sometimes', 'boolean'],
            'scene_schedule_task_failed_enabled' => ['sometimes', 'boolean'],

            'throttle_minutes' => ['sometimes', 'integer', 'min:1', 'max:1440'],
            'timeout_seconds' => ['sometimes', 'integer', 'min:3', 'max:60'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'enabled' => '启用运维告警',
            'webhook_wecom' => '企业微信 webhook 地址',
            'webhook_dingtalk' => '钉钉 webhook 地址',
            'webhook_feishu' => '飞书 webhook 地址',
            'secret_dingtalk' => '钉钉加签密钥',
            'secret_feishu' => '飞书加签密钥',
            'throttle_minutes' => '重复告警间隔',
            'timeout_seconds' => '请求超时',
        ];
    }
}
