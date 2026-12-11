<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin\V2\Finance;

use App\Http\Requests\Admin\V2\Common\AdminFormRequest;

class ImportPaymentReconciliationRequest extends AdminFormRequest
{
    public function rules(): array
    {
        return [
            'gateway_key' => ['required', 'string', 'max:50'],
            'period_start' => ['required', 'date_format:Y-m-d'],
            'period_end' => ['required', 'date_format:Y-m-d', 'after_or_equal:period_start'],
            'format' => ['nullable', 'string', 'max:30'],
            // 两种提交方式：上传文件（推荐）或前端读成文本后直接贴 content
            'file' => ['nullable', 'file', 'max:10240'],
            'content' => ['nullable', 'string', 'max:5120'],
            'dry_run' => ['nullable', 'boolean'],
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator): void {
            if (! $this->hasFile('file') && trim((string) $this->input('content', '')) === '') {
                $validator->errors()->add('content', '请上传结算单文件或提供文件内容');
            }
        });
    }

    public function dryRun(): bool
    {
        return (bool) $this->input('dry_run', false);
    }
}
