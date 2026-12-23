<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin\V2\OAuth;

use App\Models\OAuthProvider;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SaveOAuthProviderRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $id = $this->route('provider');
        $id = is_object($id) ? (int) $id->id : (int) $id;

        return [
            'code' => [
                'required', 'string', 'max:50', 'regex:/^[a-z0-9][a-z0-9_-]*$/',
                // code 会写进 user_social_bindings.provider，改了会让已绑定的账号变孤儿
                Rule::unique('oauth_providers', 'code')->ignore($id),
            ],
            'name' => ['required', 'string', 'max:100'],
            'driver' => ['required', 'string', Rule::in(OAuthProvider::DRIVERS)],
            'enabled' => ['nullable', 'boolean'],
            'client_id' => ['nullable', 'string', 'max:255'],
            // 留空表示「不修改既有密钥」；填写时按新值覆盖
            'client_secret' => ['nullable', 'string', 'max:255'],
            'auth_url' => ['nullable', 'string', 'max:500', 'url'],
            'token_url' => ['nullable', 'string', 'max:500', 'url'],
            'userinfo_url' => ['nullable', 'string', 'max:500', 'url'],
            'scopes' => ['nullable', 'string', 'max:255'],
            'issuer' => ['nullable', 'string', 'max:500', 'url'],
            'auto_register' => ['nullable', 'boolean'],
            'email_claim_enabled' => ['nullable', 'boolean'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:65535'],
            'icon' => ['nullable', 'string', 'max:100'],
        ];
    }
}
