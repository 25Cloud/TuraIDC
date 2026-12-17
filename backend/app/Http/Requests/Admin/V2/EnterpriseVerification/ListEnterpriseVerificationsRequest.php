<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin\V2\EnterpriseVerification;

use App\Models\EnterpriseVerification;
use App\Http\Requests\Admin\V2\Common\AdminFormRequest;
use Illuminate\Validation\Rule;

class ListEnterpriseVerificationsRequest extends AdminFormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'status' => ['sometimes', 'nullable', 'string', Rule::in(array_keys(EnterpriseVerification::STATUS_LABELS))],
            'keyword' => ['sometimes', 'nullable', 'string', 'max:80'],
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
            'status' => '审核状态',
            'keyword' => '关键字',
            'start_date' => '开始日期',
            'end_date' => '结束日期',
        ];
    }
}
