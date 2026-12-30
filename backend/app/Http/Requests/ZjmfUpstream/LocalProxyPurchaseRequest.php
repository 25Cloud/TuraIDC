<?php

declare(strict_types=1);

namespace App\Http\Requests\ZjmfUpstream;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

final class LocalProxyPurchaseRequest extends FormRequest
{
    public function isRenewalPayment(): bool
    {
        return $this->route('action') === 'pay' && $this->has('enough');
    }

    public function rules(): array
    {
        $id = 'required|integer|min:1';
        // 本地续费付款只有账单号和两个余额标记。新购仍须原始绑定和完整快照。
        if ($this->isRenewalPayment()) {
            return ['invoiceid' => $id, 'use_credit' => 'required|integer|in:1', 'enough' => 'required|integer|in:1'];
        }
        // 原版 testLink/清空购物车可以带空参；带绑定时按完整身份查原单或启动本地身份。
        if ($this->route('action') === 'clear' && $this->all() === []) {
            return [];
        }
        $rules = [
            'downstream_system_type' => 'required|string|in:finance',
            'downstream_url' => 'required|string|max:255|url:http,https',
            'downstream_token' => 'required|string|size:32|alpha_num:ascii',
            'downstream_id' => $id,
            'downstream_host_id' => $id,
            'downstream_client_id' => $id,
            'price_basis' => 'required|string|in:agent',
            'product_uid' => ['required', 'string', 'regex:/^[0-9a-f]{64}$/D'],
            'config_hash' => ['required', 'string', 'regex:/^[0-9a-f]{64}$/D'],
            'config_version' => $id,
            'config_version_source' => 'required|string|in:upstream,local',
            'direct_upstream_node_id' => $id,
            'direct_upstream_product_id' => $id,
        ];
        if ($this->route('action') === 'clear') {
            return $rules;
        }
        if ($this->route('action') === 'settle') {
            return $rules + ['positions' => 'required|array|list|size:1', 'positions.0' => 'required|integer|in:0'];
        }
        if ($this->route('action') === 'pay') {
            return $rules + ['invoiceid' => $id, 'use_credit' => 'required|integer|in:1'];
        }

        $custom = filter_var($this->input('config_options.recommend_config_id', 0), FILTER_VALIDATE_INT) === 0;
        $options = [
            'recommend_config_id' => $custom ? 'sometimes|integer|in:0' : $id,
            'image_id' => $id, 'duration_id' => $id,
            'data_center_id' => 'sometimes|integer|min:1', 'line_id' => 'sometimes|integer|min:1',
            'network_type' => 'sometimes|string|in:normal,vpc',
            'system_disk' => 'sometimes|array:size,disk_limit_id,disk_type',
            'system_disk.size' => 'required_with:config_options.system_disk|integer|min:1',
            'data_disk' => 'nullable|array|list|max:1',
            'data_disk.*' => 'array:size,disk_limit_id,disk_type',
            'data_disk.*.size' => 'required|integer|min:0',
            'vpc' => 'nullable|array:id,ips', 'vpc.ips' => 'prohibited',
            'security_group_protocol' => 'prohibited',
            'system_disk.disk_type' => 'prohibited', 'data_disk.*.disk_type' => 'prohibited',
        ];
        foreach (['cpu', 'memory', 'bw', 'ip_num', 'ipv6_num', 'peak_defence'] as $key) {
            $options[$key] = 'nullable|integer|min:0';
        }
        foreach (['ssh_key_id', 'security_group_id', 'system_disk.disk_limit_id', 'data_disk.*.disk_limit_id',
            'gpu_num', 'flow', 'backup_num', 'snap_num', 'resource_package_id', 'ip_mac_bind_enable', 'nat_acl_limit_enable',
            'nat_web_limit_enable', 'ipv6_num_enable', 'line_spec_id', 'app_preset_id', 'auto_renew', 'port', 'rand_port'] as $key) {
            $options[$key] = 'nullable|integer|in:0';
        }
        if ($custom) {
            $options = array_replace($options, [
                'data_center_id' => $id,
                'line_id' => $id,
                // 仅允许自动规划（id=0/不传），禁止财务硬编码已有网络编号或 IP。
                'network_type' => 'required|string|in:normal,vpc',
                'peak_defence' => 'nullable|integer|in:0',
                // 这是商品固定配额，不是可购买的附加项。
                'nat_acl_limit' => 'sometimes|integer|min:0',
                'nat_acl_limit_enable' => 'nullable|integer|in:0,1',
            ]);
        }
        // 允许财务回传本站自动规划逻辑编号（0 表示自动分配），归属与版本在加购/结算/付款时重查。
        $options['vpc.id'] = 'nullable|integer|min:0';
        // 表单中的回显字段不参与报价，也不写入购物车、账单或绑定。
        foreach (['notes', 'name', 'password', 're_password'] as $key) {
            $options[$key] = 'nullable|string|max:255';
        }
        $keys = [];
        foreach ($options as $key => $rule) {
            $rules['config_options.'.$key] = $rule;
            if (! str_contains($key, '.')) {
                $keys[] = $key;
            }
        }

        return $rules + [
            'product_id' => $id, 'qty' => 'required|integer|in:1',
            'config_options' => 'required|array:'.implode(',', $keys),
            // 两版购物车都会冻结默认促销表单。只接受新购场景和空值，不能让下游改变上游实付。
            'customfield' => 'sometimes|array:scene,promo_code,billing_cycle_time,event_promotion',
            'customfield.scene' => 'sometimes|string|in:new',
            'customfield.promo_code' => 'prohibited',
            'customfield.billing_cycle_time' => 'prohibited',
            'customfield.event_promotion' => 'prohibited',
            'self_defined_field' => 'prohibited',
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            $input = $this->all();
            $keys = array_filter(array_keys($this->rules()), static fn ($key) => ! str_contains($key, '.'));
            if (array_diff(array_keys($input), $keys) || $this->query->count() > 0) {
                $validator->errors()->add('request', '交易参数不符合接口要求');
            }
            array_walk_recursive($input, static function ($value) use ($validator): void {
                if ($value !== null && ! is_int($value) && ! is_string($value)) {
                    $validator->errors()->add('request', '交易字段格式无效');
                }
            });
            if ($validator->errors()->isEmpty() && isset($input['downstream_id'], $input['downstream_host_id'])
                && ((int) $input['downstream_id'] !== (int) $input['downstream_host_id']
                    || (isset($input['product_id']) && (int) $input['product_id'] !== (int) $input['direct_upstream_product_id']))) {
                $validator->errors()->add('request', '下游主机或直接上游商品不一致');
            }
            if ($validator->errors()->isEmpty() && isset($input['config_options'])) {
                $options = $input['config_options'];
                if ((int) ($options['recommend_config_id'] ?? 0) === 0
                    && (int) $options['line_id'] !== (int) $options['data_center_id']) {
                    $validator->errors()->add('config_options.line_id', '商品区域与线路不一致');
                }
            }
        }];
    }
}
