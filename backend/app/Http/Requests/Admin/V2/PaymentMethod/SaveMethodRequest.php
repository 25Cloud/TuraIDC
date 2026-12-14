<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin\V2\PaymentMethod;

use App\Http\Requests\Admin\V2\Common\AdminFormRequest;
use App\Services\Integrations\Payments\PaymentMethodCatalogService;
use Closure;

/**
 * 新建/编辑展示方式。
 *
 * `icon` 是注入面：只放行两种形态——已知令牌（前端渲染本地品牌图标）或 http(s) 图片地址。
 * `javascript:` / `data:` 这类能被塞进 `<img src>` 或再被拼进 HTML 的协议一律拒绝，
 * 前端渲染也必须用 `<img>` 而不是 `v-html`。
 */
class SaveMethodRequest extends AdminFormRequest
{
    public function rules(): array
    {
        return [
            'method_key' => ['required', 'string', 'max:32', 'regex:/^[a-z0-9_]{1,32}$/'],
            'display_name' => ['required', 'string', 'max:50'],
            'icon' => ['nullable', 'string', 'max:255', $this->iconRule()],
            'description' => ['nullable', 'string', 'max:255'],
            'enabled' => ['nullable', 'boolean'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:65535'],
            'page' => ['prohibited'],
            'page_size' => ['prohibited'],
            'pageSize' => ['prohibited'],
            'per_page' => ['prohibited'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function payload(): array
    {
        return $this->validated();
    }

    private function iconRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            $icon = trim((string) $value);
            if ($icon === '') {
                return;
            }

            if (in_array($icon, PaymentMethodCatalogService::ICON_TOKENS, true)) {
                return;
            }

            // 只认 http(s)：data:/javascript:/file: 等协议在这里就挡掉，不留到渲染层
            if (! preg_match('#^https?://#i', $icon)) {
                $fail('图标只允许填写 '.implode(' / ', PaymentMethodCatalogService::ICON_TOKENS).' 之一，或以 http:// 、https:// 开头的图片地址。');

                return;
            }

            if (filter_var($icon, FILTER_VALIDATE_URL) === false) {
                $fail('图标地址不是合法的 URL。');
            }
        };
    }
}
