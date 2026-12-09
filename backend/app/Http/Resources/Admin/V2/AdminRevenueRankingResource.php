<?php

declare(strict_types=1);

namespace App\Http\Resources\Admin\V2;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AdminRevenueRankingResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $payload = is_array($this->resource) ? $this->resource : [];

        return [
            'start_date' => (string) ($payload['start_date'] ?? ''),
            'end_date' => (string) ($payload['end_date'] ?? ''),
            'summary' => $this->summary($payload['summary'] ?? null),
            'list' => $this->items($payload['list'] ?? null),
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
            'total_invoices' => (int) ($summary['total_invoices'] ?? 0),
            'customer_count' => (int) ($summary['customer_count'] ?? 0),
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
                'user_id' => (int) ($item['user_id'] ?? 0),
                'display_name' => (string) ($item['display_name'] ?? ''),
                'email' => (string) ($item['email'] ?? ''),
                'total_amount' => $this->money($item['total_amount'] ?? '0.00'),
                'invoice_count' => (int) ($item['invoice_count'] ?? 0),
                'last_paid_at' => $item['last_paid_at'] ?? null,
            ])
            ->values()
            ->all();
    }

    private function money(mixed $value): string
    {
        return number_format((float) $value, 2, '.', '');
    }
}
