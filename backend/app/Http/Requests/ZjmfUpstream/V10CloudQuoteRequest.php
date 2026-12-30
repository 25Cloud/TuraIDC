<?php

declare(strict_types=1);

namespace App\Http\Requests\ZjmfUpstream;

use Illuminate\Foundation\Http\FormRequest;

class V10CloudQuoteRequest extends FormRequest
{
    public function validationData(): array
    {
        // 周期接口平铺配置，试算和加购才套 config_options。下游 id 是财务本地编号。
        if ($this->is('*/mf_cloud/duration')) {
            return ['config_options' => $this->all(), 'price_basis' => $this->input('price_basis', 'agent'), 'qty' => 1];
        }

        return $this->all();
    }

    public function rules(): array
    {
        $cart = $this->is('*/console/v1/cart');
        $rules = [
            'product_id' => $cart ? 'required|integer|min:1' : 'sometimes|integer|in:'.$this->route('id'),
            // 财务新购页固定为单台，结算服务也只允许一次创建一个实例。
            'qty' => 'required|integer|in:1',
            'price_basis' => $cart ? 'sometimes|in:agent' : 'sometimes|in:agent,standard',
            'config_options' => 'required|array',
            'config_options.duration_id' => $this->is('*/mf_cloud/duration') ? 'nullable|integer' : 'required|integer|min:1',
            'config_options.image_id' => 'required|integer|min:1',
            'config_options.network_type' => 'nullable|string|in:normal,vpc',
            'config_options.system_disk' => 'nullable|array:size,disk_type,disk_limit_id',
            'config_options.system_disk.size' => 'required_with:config_options.system_disk|integer|min:1',
            'config_options.data_disk' => 'nullable|array|list|max:1',
            'config_options.data_disk.*' => 'array:size,disk_type,disk_limit_id',
            'config_options.data_disk.*.size' => 'required|integer|min:0',
            'config_options.vpc' => 'nullable|array:id,ips',
            'self_defined_field' => 'prohibited',
            'upstream_product' => 'missing',
            'positions' => 'missing',
        ];
        foreach (['data_center_id', 'line_id', 'recommend_config_id', 'cpu', 'memory', 'bw', 'ip_num', 'ipv6_num', 'peak_defence'] as $key) {
            $rules['config_options.'.$key] = 'nullable|integer|min:0';
        }
        foreach (['vpc.id', 'vpc.ips', 'security_group_id', 'security_group_protocol', 'ssh_key_id',
            'system_disk.disk_type', 'data_disk.*.disk_type', 'configoption'] as $key) {
            $rules['config_options.'.$key] = 'prohibited';
        }
        foreach (['gpu_num', 'flow', 'backup_num', 'snap_num', 'resource_package_id', 'system_disk.disk_limit_id',
            'data_disk.*.disk_limit_id', 'ip_mac_bind_enable', 'nat_acl_limit_enable', 'nat_web_limit_enable', 'ipv6_num_enable'] as $key) {
            $rules['config_options.'.$key] = 'nullable|in:0';
        }
        foreach (['price', 'price_total', 'renew_price', 'amount', 'setup_fee', 'downstream_host_id', 'downstream_client_id',
            'downstream_token', 'downstream_system_type', 'downstream_url'] as $key) {
            $rules[$key] = 'missing';
            $rules['config_options.'.$key] = 'missing';
        }

        return $rules;
    }

    public function messages(): array
    {
        return [
            'qty.in' => '当前暂不支持一次购买多个服务实例，请分次下单',
            'config_options.vpc.id.prohibited' => '仅支持自动分配 VPC 网络',
            'config_options.vpc.ips.prohibited' => '请使用 VPC 自动规划，当前商品不支持自定义网段',
        ];
    }
}
