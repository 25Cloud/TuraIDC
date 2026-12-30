<?php

declare(strict_types=1);

namespace App\Http\Requests\OpenApi;

use Illuminate\Foundation\Http\FormRequest;

/**
 * 单个 API 密钥的调用报告筛选（客户端/管理端共用）。
 *
 * user_id 一律禁止传入：客户端只能读登录用户自己的密钥；管理端也按密钥编号定位，
 * 不存在借报告接口跨用户枚举的入口。
 */
final class UsageReportRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $to = ['sometimes', 'date_format:Y-m-d'];
        if ($this->filled('from')) {
            $to[] = 'after_or_equal:from';
        }

        return [
            'page' => ['sometimes', 'integer', 'between:1,1000000'],
            'page_size' => ['sometimes', 'integer', 'between:1,100'],
            'path' => ['sometimes', 'string', 'max:250'],
            'request_id' => ['sometimes', 'string', 'max:64'],
            'status' => ['sometimes', 'string', 'regex:/\A(?:errors|[1-5]xx|[1-5][0-9]{2})\z/'],
            'business_code' => ['sometimes', 'integer'],
            'from' => ['sometimes', 'date_format:Y-m-d'],
            'to' => $to,
            'export' => ['sometimes', 'boolean'],
            'user_id' => ['missing'],
        ];
    }
}
