<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin\V2\Product;

use App\Http\Requests\Admin\V2\Common\AdminFormRequest;
use Illuminate\Validation\Rule;

/**
 * 商品目录「同步上游」请求。
 *
 * 入口在商品目录树的二级分组 / 三级分组 / 商品节点的菜单上，
 * scope_type 决定同步范围：单个商品、三级分组下全部商品、
 * 二级分组下（含其全部三级分组）全部商品。
 *
 * 三个同步项默认全开（与弹窗默认全选一致）：
 *   - sync_description  商品描述（走描述同步链路）
 *   - sync_pricing      商品周期价格
 *   - sync_config_pricing  配置项价格
 *   - sync_config_options  配置项结构
 * 「同步价格」在弹窗里是商品价格 + 配置项价格两项一起勾。
 */
class ProductCatalogSyncRequest extends AdminFormRequest
{
    public function rules(): array
    {
        return [
            // products：批量条入口，按勾选的商品集合同步
            'scope_type' => ['required', 'string', Rule::in(['product', 'third_group', 'second_group', 'products'])],
            'scope_id' => ['required_unless:scope_type,products', 'integer', 'min:1'],
            'product_ids' => ['required_if:scope_type,products', 'array', 'min:1'],
            'product_ids.*' => ['required', 'integer', 'min:1'],
            'sync_description' => ['nullable', 'boolean'],
            'sync_pricing' => ['nullable', 'boolean'],
            'sync_config_options' => ['nullable', 'boolean'],
            'sync_config_pricing' => ['nullable', 'boolean'],
            'sync_trial' => ['nullable', 'boolean'],
        ];
    }

    protected function prepareForValidation(): void
    {
        // 三个同步项默认全选：前端不传（旧客户端）视为全开，
        // 显式传 false 才关闭——与弹窗复选框的默认态一致。
        $this->merge([
            'sync_description' => $this->flagWithDefault('sync_description'),
            'sync_pricing' => $this->flagWithDefault('sync_pricing'),
            'sync_config_options' => $this->flagWithDefault('sync_config_options'),
            'sync_config_pricing' => $this->flagWithDefault('sync_config_pricing'),
            'sync_trial' => $this->flagWithDefault('sync_trial'),
        ]);
    }

    /**
     * 布尔开关的缺省语义：键不存在或为 null 视为开启（默认全选），
     * 只有显式 false / "0" / 0 才关闭。
     */
    private function flagWithDefault(string $key): bool
    {
        if (! $this->exists($key) || $this->input($key) === null) {
            return true;
        }

        return filter_var($this->input($key), FILTER_VALIDATE_BOOL);
    }
}
