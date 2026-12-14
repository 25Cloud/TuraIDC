<?php

declare(strict_types=1);

namespace App\Http\Requests\Client\V2\OAuth;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StartOAuthRequest extends FormRequest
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
        return [
            'intent' => ['nullable', 'string', Rule::in(['login', 'bind'])],
            'redirect_to' => ['nullable', 'string', 'max:255'],
        ];
    }
}
