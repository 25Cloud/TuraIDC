<?php

declare(strict_types=1);

namespace App\Http\Requests\Client\V2\TaxInvoice;

use App\Constants\InvoiceApplicationStatus;
use App\Http\Requests\Client\V2\Common\ClientFormRequest;
use Illuminate\Validation\Rule;

class ListTaxInvoiceApplicationsRequest extends ClientFormRequest
{
    public function rules(): array
    {
        return [
            'status' => ['sometimes', 'nullable', 'string', Rule::in(array_keys(InvoiceApplicationStatus::LABELS))],
            'page' => ['nullable', 'integer', 'min:1'],
            'page_size' => ['nullable', 'integer', 'min:1', 'max:50'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'status' => '申请状态',
        ];
    }
}
