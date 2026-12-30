<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin\V2\Ticket;

use App\Http\Requests\Admin\V2\Common\AdminFormRequest;

class BatchCloseTicketsRequest extends AdminFormRequest
{
    /** 单次最多关闭的工单数，与后台列表最大分页（100）一致 */
    public const MAX_TICKETS = 100;

    public function rules(): array
    {
        return [
            'ticket_ids' => ['required', 'array', 'min:1', 'max:'.self::MAX_TICKETS],
            'ticket_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
            'page' => ['prohibited'],
            'page_size' => ['prohibited'],
            'pageSize' => ['prohibited'],
            'per_page' => ['prohibited'],
        ];
    }

    /**
     * @return list<int>
     */
    public function ticketIds(): array
    {
        $validated = $this->validated();

        return collect((array) ($validated['ticket_ids'] ?? []))
            ->map(static fn (mixed $id): int => (int) $id)
            ->values()
            ->all();
    }
}
