<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin\V2\IntegrationPlugin;

use App\Http\Requests\Admin\V2\Common\AdminFormRequest;
use Illuminate\Validation\Rule;

class SavePaymentChannelRequest extends AdminFormRequest
{
    public function rules(): array
    {
        return [
            'channel_key' => ['required', 'string', 'max:120', 'regex:/^[a-zA-Z0-9_.:-]+$/'],
            'name' => ['nullable', 'string', 'max:120'],
            'status' => ['nullable', 'integer', Rule::in([0, 1])],
            'priority' => ['nullable', 'integer', 'min:0', 'max:65535'],
            'config' => ['nullable', 'array'],
            'secrets' => ['nullable', 'array'],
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
}
