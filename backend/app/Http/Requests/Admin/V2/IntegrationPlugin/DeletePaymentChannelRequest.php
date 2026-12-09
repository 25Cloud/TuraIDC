<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin\V2\IntegrationPlugin;

use App\Http\Requests\Admin\V2\Common\AdminFormRequest;

class DeletePaymentChannelRequest extends AdminFormRequest
{
    public function rules(): array
    {
        return [
            'channel' => ['required', 'string', 'max:120'],
            'page' => ['prohibited'],
            'page_size' => ['prohibited'],
            'pageSize' => ['prohibited'],
            'per_page' => ['prohibited'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function validationData(): array
    {
        return array_merge(parent::validationData(), [
            'channel' => $this->route('channel'),
        ]);
    }
}
