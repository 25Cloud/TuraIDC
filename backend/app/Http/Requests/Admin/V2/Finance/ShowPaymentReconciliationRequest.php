<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin\V2\Finance;

use App\Http\Requests\Admin\V2\Common\AdminFormRequest;
use App\Models\PaymentReconciliationItem;
use Illuminate\Validation\Rule;

class ShowPaymentReconciliationRequest extends AdminFormRequest
{
    public function rules(): array
    {
        return [
            'mismatch_type' => ['nullable', Rule::in(array_keys(PaymentReconciliationItem::typeLabels()))],
            'resolved' => ['nullable', Rule::in(['all', 'unresolved', 'resolved'])],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function filters(): array
    {
        return $this->safe()->only(['mismatch_type', 'resolved']);
    }
}
