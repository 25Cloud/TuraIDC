<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin\V2\Finance;

use App\Http\Requests\Admin\V2\Common\AdminFormRequest;
use App\Http\Requests\Concerns\HasDateRangeFilter;
use Illuminate\Support\Carbon;

class SummarizePaymentFeeRequest extends AdminFormRequest
{
    use HasDateRangeFilter;

    public function rules(): array
    {
        return [
            'start_date' => ['required', 'date_format:Y-m-d'],
            'end_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:start_date'],
            'gateway_key' => ['nullable', 'string', 'max:50'],
            'date_range' => ['prohibited'],
        ];
    }

    public function gatewayKey(): ?string
    {
        return $this->validated()['gateway_key'] ?? null;
    }

    public function periodStart(): Carbon
    {
        return Carbon::parse((string) $this->validated()['start_date'])->startOfDay();
    }

    public function periodEnd(): Carbon
    {
        return Carbon::parse((string) $this->validated()['end_date'])->endOfDay();
    }
}
