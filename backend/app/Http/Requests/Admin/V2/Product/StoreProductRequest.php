<?php

namespace App\Http\Requests\Admin\V2\Product;

use App\Http\Requests\Admin\V2\Common\AdminFormRequest;
use App\Models\Product;
use App\Models\ThirdProductGroup;
use Illuminate\Validation\Rule;

class StoreProductRequest extends AdminFormRequest
{
    public function rules(): array
    {
        return [
            'name' => ['nullable', 'string', 'max:255'],
            'display_name' => ['nullable', 'string', 'max:255'],
            'custom_display_name' => ['nullable', 'string', 'max:255'],
            'product_type' => ['nullable', 'string', 'max:50'],
            'service_type_code' => ['nullable', 'string', 'max:50'],
            'console_template' => ['nullable', 'string', Rule::in(Product::CONSOLE_TEMPLATES)],
            'first_product_group_id' => ['nullable', 'integer', 'min:1'],
            'second_product_group_id' => ['nullable', 'integer', 'min:1'],
            'third_product_group_id' => ['required', 'integer', 'min:1', Rule::exists((new ThirdProductGroup)->getTable(), 'id')],
            'product_discount_group_id' => ['nullable', 'integer', 'exists:product_discount_groups,id'],
            'cpu_model' => ['nullable', 'string', 'max:120'],
            'cpu_turbo' => ['nullable', 'string', 'max:40'],
            'remark' => ['nullable', 'string', 'max:255'],
            // 描述是富文本片段，落库前由 ProductDescriptionService 过白名单消毒。
            // 这里只限长度：HTML 体积本身没有业务上限，text 列上限 65535 字节。
            'description' => ['nullable', 'string', 'max:60000'],
            'pricing' => ['required', 'array'],
            'pricing.monthly' => ['nullable', 'numeric', 'min:0'],
            'pricing.quarterly' => ['nullable', 'numeric', 'min:0'],
            'pricing.semiannually' => ['nullable', 'numeric', 'min:0'],
            'pricing.annually' => ['nullable', 'numeric', 'min:0'],
            'setup_fee' => ['nullable', 'numeric', 'min:0'],
            // 每周期独立初装费（对齐魔方定价表）：键 = BillingCycle 值
            'setup_fees' => ['nullable', 'array'],
            'setup_fees.monthly' => ['nullable', 'numeric', 'min:0'],
            'setup_fees.quarterly' => ['nullable', 'numeric', 'min:0'],
            'setup_fees.semiannually' => ['nullable', 'numeric', 'min:0'],
            'setup_fees.annually' => ['nullable', 'numeric', 'min:0'],
            'setup_fees.biennially' => ['nullable', 'numeric', 'min:0'],
            'setup_fees.triennially' => ['nullable', 'numeric', 'min:0'],
            'config_options' => ['nullable', 'array'],
            'purchase_requires' => ['nullable', 'array'],
            'purchase_requires.require_verification' => ['nullable', 'boolean'],
            'purchase_requires.require_phone' => ['nullable', 'boolean'],
            'purchase_requires.provision_hostname' => ['nullable', 'array'],
            'purchase_requires.provision_hostname.mode' => ['nullable', 'string', Rule::in(['system', 'fixed', 'prefix'])],
            'purchase_requires.provision_hostname.value' => ['nullable', 'string', 'max:200'],
            'purchase_requires.provision_hostname.length' => ['nullable', 'integer', 'min:4', 'max:63'],
            // 单账户持有上限（对齐魔方 clientscount / clientscount_rule）
            'purchase_requires.max_per_user' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'purchase_requires.max_per_user_rule' => ['nullable', 'string', Rule::in(['active', 'any'])],
            // 密码生成规则（对齐魔方 password_rule_*）
            'purchase_requires.provision_credential_rule' => ['nullable', 'array'],
            'purchase_requires.provision_credential_rule.enabled' => ['nullable', 'boolean'],
            'purchase_requires.provision_credential_rule.length' => ['nullable', 'integer', 'min:6', 'max:20'],
            'purchase_requires.provision_credential_rule.uppercase' => ['nullable', 'boolean'],
            'purchase_requires.provision_credential_rule.lowercase' => ['nullable', 'boolean'],
            'purchase_requires.provision_credential_rule.digits' => ['nullable', 'boolean'],
            'purchase_requires.provision_credential_rule.special' => ['nullable', 'boolean'],
            // 主机名允许字符集（对齐魔方 host_rule_upper/lower/num）
            // 配置项级 is_discount（对齐魔方）：勾选的配置项金额不参与折扣
            'config_options.*.discount_exempt' => ['nullable', 'boolean'],
            'purchase_requires.provision_hostname_charset' => ['nullable', 'array'],
            'purchase_requires.provision_hostname_charset.uppercase' => ['nullable', 'boolean'],
            'purchase_requires.provision_hostname_charset.lowercase' => ['nullable', 'boolean'],
            'purchase_requires.provision_hostname_charset.digits' => ['nullable', 'boolean'],
            'stock' => ['nullable', 'integer', 'min:-1'],
            'allow_qty' => ['nullable', 'boolean'],
            // 付款类型（对齐魔方 pay_type）：free=免费领取 onetime=一次性买断
            'pay_type' => ['nullable', 'string', 'max:20'],
            // 商品级推介佣金率（百分比，0-100；留空 = 跟随会员等级/全局费率）
            'referral_reward_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'status' => ['nullable', 'in:0,1'],
            // 试用：开关 + 天数 + 试用价 + 每人限一次。
            // 天数为 0 时后端视为不提供试用（Product::hasTrial 要求两者同时成立）。
            'trial_enabled' => ['nullable', 'boolean'],
            'trial_days' => ['nullable', 'integer', 'min:0', 'max:365'],
            // 试用必须有价：站点不卖 0 元，试用价 0 只会生成一张没有支付入口的 0 元账单。
            // 只有显式开启试用时才强制必填且大于 0；普通商品不传试用价仍可正常保存。
            'trial_price' => array_merge(
                ['nullable', 'numeric', 'max:100000'],
                $this->boolean('trial_enabled') ? ['required', 'gt:0'] : [],
            ),
            'trial_once_per_user' => ['nullable', 'boolean'],
            // 试用资格（对齐魔方 pay_ontrial_condition / num / num_rule / cycle_type）
            'trial_cycle_type' => ['nullable', 'string', Rule::in(['day', 'hour'])],
            'trial_max_per_user' => ['nullable', 'integer', 'min:-1', 'max:1000'],
            'trial_num_rule' => ['nullable', 'boolean'],
            'trial_conditions' => ['nullable', 'array'],
            'trial_conditions.*' => ['string', Rule::in(['email', 'phone', 'wechat', 'realname'])],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:999999'],
            // 四档开通方式（对齐魔方）：2=审核通过后自动、3=下单即开通，
            // 运行时在审核流/即时开通落地前按手动处理（见 ProductAutoSetup）
            'auto_setup' => ['nullable', 'in:0,1,2,3'],
            'upstream_binding' => ['nullable', 'array'],
            'upstream_binding.supplier_id' => ['nullable', 'integer', 'exists:suppliers,id'],
            'upstream_binding.upstream_product_id' => ['nullable'],
            'upstream_binding.max_monthly_cost' => ['sometimes', 'required', 'regex:/^\d{1,8}(?:\.\d{1,2})?$/D', 'numeric', 'min:0.01'],
            ...$this->allPaginationRules(),
        ];
    }

    /**
     * 层级校验必须给中文、可操作的说法。
     *
     * `products.product_group_id` 外键指向 third_product_groups，商品只能挂在三级分组下；
     * 默认的 Laravel 文案在英文 locale 下是「The third product group id field is required.」，
     * 前端再被过滤成「参数验证失败」，管理员根本不知道该做什么。
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'trial_price.gt' => '开启试用必须填写大于 0 的试用价（站点不提供 0 元试用）',
            'trial_price.numeric' => '试用价必须是数字',
            'third_product_group_id.required' => '请选择三级分类：商品必须挂载到三级分组下（二级分组下需要先建三级分组）',
            'third_product_group_id.integer' => '三级分类不合法，请重新选择',
            'third_product_group_id.min' => '三级分类不合法，请重新选择',
            'third_product_group_id.exists' => '所选三级分类不存在或已被删除，请刷新后重新选择',
            'pricing.required' => '请至少配置一个计费周期的价格',
            'pricing.array' => '计费周期价格格式不正确',
            'pricing.monthly.numeric' => '月付价格必须是数字',
            'pricing.quarterly.numeric' => '季付价格必须是数字',
            'pricing.semiannually.numeric' => '半年付价格必须是数字',
            'pricing.annually.numeric' => '年付价格必须是数字',
            'console_template.in' => '用户控制台模板不在允许范围内',
            'product_discount_group_id.exists' => '所选商品折扣分组不存在',
            'upstream_binding.supplier_id.exists' => '所选供应商不存在',
        ];
    }
}
