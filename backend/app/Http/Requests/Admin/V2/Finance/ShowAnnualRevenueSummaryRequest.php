<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin\V2\Finance;

use App\Http\Requests\Admin\V2\Common\AdminFormRequest;

class ShowAnnualRevenueSummaryRequest extends AdminFormRequest
{
    public function rules(): array
    {
        return [
            'year' => ['nullable', 'integer', 'min:2000', 'max:2100'],
            'page' => ['prohibited'],
            'page_size' => ['prohibited'],
            'per_page' => ['prohibited'],
            'pageSize' => ['prohibited'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function filters(): array
    {
        return $this->validated();
    }
}
