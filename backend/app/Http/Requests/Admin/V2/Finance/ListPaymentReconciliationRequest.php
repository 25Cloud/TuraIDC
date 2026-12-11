<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin\V2\Finance;

use App\Http\Requests\Admin\V2\Common\AdminFormRequest;
use App\Http\Requests\Concerns\HasDateRangeFilter;

class ListPaymentReconciliationRequest extends AdminFormRequest
{
    use HasDateRangeFilter;

    public function rules(): array
    {
        return [
            ...$this->paginationRules(),
            'gateway_key' => ['nullable', 'string', 'max:50'],
            ...$this->dateRangeRules(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function filters(): array
    {
        return $this->safe()->only(['gateway_key', 'start_date', 'end_date']);
    }
}
