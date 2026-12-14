<?php

declare(strict_types=1);

namespace App\Http\Requests\Client\V2\OAuth;

use Illuminate\Foundation\Http\FormRequest;

class ExchangeOAuthCodeRequest extends FormRequest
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
            'code' => ['required', 'string', 'min:20', 'max:120'],
        ];
    }
}
