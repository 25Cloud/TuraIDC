<?php

declare(strict_types=1);

namespace App\Http\Resources\Admin\V2;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AdminAnnualRevenueSummaryResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $summary = is_array($this->resource) ? $this->resource : [];

        return [
            'start_date' => (string) ($summary['start_date'] ?? ''),
            'end_date' => (string) ($summary['end_date'] ?? ''),
            'summary' => $this->summary($summary['summary'] ?? null),
            'list' => $this->items($summary['list'] ?? null),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function summary(mixed $summary): array
    {
        $summary = is_array($summary) ? $summary : [];

        return [
            'total_amount' => $this->money($summary['total_amount'] ?? '0.00'),
            'total_quantity' => (int) ($summary['total_quantity'] ?? 0),
            'total_invoices' => (int) ($summary['total_invoices'] ?? 0),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected function items(mixed $items): array
    {
        return collect(is_array($items) ? $items : [])
            ->filter(fn (mixed $item): bool => is_array($item))
            ->map(fn (array $item): array => [
                'month' => (string) ($item['month'] ?? ''),
                'amount' => $this->money($item['amount'] ?? '0.00'),
                'quantity' => (int) ($item['quantity'] ?? 0),
                'invoice_count' => (int) ($item['invoice_count'] ?? 0),
            ])
            ->values()
            ->all();
    }

    private function money(mixed $value): string
    {
        return number_format((float) $value, 2, '.', '');
    }
}
