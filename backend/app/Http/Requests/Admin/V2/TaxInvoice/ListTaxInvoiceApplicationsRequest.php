<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin\V2\TaxInvoice;

use App\Constants\InvoiceApplicationStatus;
use App\Constants\InvoiceKind;
use App\Http\Requests\Admin\V2\Common\AdminFormRequest;
use Illuminate\Validation\Rule;

class ListTaxInvoiceApplicationsRequest extends AdminFormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'status' => ['sometimes', 'nullable', 'string', Rule::in(array_keys(InvoiceApplicationStatus::LABELS))],
            'invoice_kind' => ['sometimes', 'nullable', 'string', Rule::in(array_keys(InvoiceKind::LABELS))],
            'keyword' => ['sometimes', 'nullable', 'string', 'max:80'],
            'user_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'start_date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'end_date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'page_size' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'status' => '申请状态',
            'invoice_kind' => '发票类型',
            'keyword' => '关键字',
            'user_id' => '用户ID',
            'start_date' => '开始日期',
            'end_date' => '结束日期',
        ];
    }
}
