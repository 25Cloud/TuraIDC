<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin\V2\Alert;

use App\Constants\AlertChannel;
use App\Http\Requests\Admin\V2\Common\AdminFormRequest;
use Illuminate\Validation\Rule;

class TestAlertChannelRequest extends AdminFormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            // 不传 channel 表示测试全部已配置通道；传了则只测指定通道。
            'channel' => ['sometimes', 'nullable', 'string', Rule::in(AlertChannel::all())],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'channel' => '告警通道',
        ];
    }
}
