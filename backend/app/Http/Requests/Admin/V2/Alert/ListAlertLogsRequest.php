<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin\V2\Alert;

use App\Constants\AlertChannel;
use App\Constants\AlertLevel;
use App\Constants\AlertScene;
use App\Http\Requests\Admin\V2\Common\AdminFormRequest;
use Illuminate\Validation\Rule;

class ListAlertLogsRequest extends AdminFormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'scene' => ['sometimes', 'nullable', 'string', Rule::in(array_keys(AlertScene::LABELS))],
            'level' => ['sometimes', 'nullable', 'string', Rule::in(array_keys(AlertLevel::LABELS))],
            'channel' => ['sometimes', 'nullable', 'string', Rule::in(AlertChannel::all())],
            // 布尔筛选用 nullable：前端清空筛选会传 null
            'success' => ['sometimes', 'nullable', 'boolean'],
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
            'scene' => '告警场景',
            'level' => '告警级别',
            'channel' => '告警通道',
            'success' => '发送结果',
            'start_date' => '开始日期',
            'end_date' => '结束日期',
        ];
    }
}
