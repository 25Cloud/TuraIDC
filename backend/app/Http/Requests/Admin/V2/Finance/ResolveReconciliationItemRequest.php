<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin\V2\Finance;

use App\Http\Requests\Admin\V2\Common\AdminFormRequest;

class ResolveReconciliationItemRequest extends AdminFormRequest
{
    public function rules(): array
    {
        return [
            'note' => ['required', 'string', 'max:500'],
        ];
    }

    public function note(): string
    {
        return (string) $this->validated()['note'];
    }
}
