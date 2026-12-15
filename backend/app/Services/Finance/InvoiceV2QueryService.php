<?php

declare(strict_types=1);

namespace App\Services\Finance;

use App\Constants\InvoiceStatus;
use App\Constants\InvoiceType;
use App\Models\Invoice;
use App\Models\Product;
use App\Support\SqlLike;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

class InvoiceV2QueryService
{
    public function __construct(
        private readonly InvoiceService $invoices,
    ) {}

    /**
     * @param  array<string, mixed>  $filters
     */
    public function paginateAdminInvoices(array $filters): LengthAwarePaginator
    {
        return $this->invoices->adminList($filters, $this->pageSize($filters));
    }

    /**
     * @return array<string, mixed>
     */
    public function adminInvoiceDetail(int $id): array
    {
        return $this->invoices->adminDetail($id);
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function paginateClientInvoices(int $userId, array $filters): LengthAwarePaginator
    {
        // 子账户：成员要能看到主账号的账单，因此按可见用户集合过滤。
        // 主账号场景下集合只有一个元素，与原来的单值查询等价。
        $visibleUserIds = $this->visibleUserIdsFor($userId);

        $query = Invoice::query()
            ->with($this->invoiceRelations())
            ->whereIn('user_id', $visibleUserIds)
            ->orderByDesc('id');

        $this->applyClientFilters($query, $filters);

        $paginator = $query->paginate($this->pageSize($filters));
        $paginator->setCollection(
            $paginator->getCollection()->map(fn (Invoice $invoice): array => $this->invoices->adminListItem($invoice))
        );

        return $paginator;
    }

    public function findClientInvoice(int $userId, int $id): Invoice
    {
        return Invoice::query()
            ->with($this->invoiceRelations())
            ->whereIn('user_id', $this->visibleUserIdsFor($userId))
            ->findOrFail($id);
    }

    /**
     * 解析可见用户集合。
     *
     * 传进来的只有 userId（调用方从登录态拿），这里回查 User 后交给 TeamScopeService。
     * 不用 User::find 抛异常：用户不存在时返回原 id，让后续查询自然返回空，
     * 语义上等价于「看不到任何资源」而不是 500。
     *
     * @return array<int, int>
     */
    private function visibleUserIdsFor(int $userId): array
    {
        $user = \App\Models\User::query()->find($userId);

        if (! $user instanceof \App\Models\User) {
            return [$userId];
        }

        return app(\App\Services\User\TeamScopeService::class)->visibleUserIds($user);
    }

    /**
     * @return array<string, mixed>
     */
    public function clientInvoiceDetail(Invoice $invoice): array
    {
        return $this->invoices->clientDetail($invoice);
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function applyClientFilters(Builder $query, array $filters): void
    {
        if (($filters['status'] ?? null) === InvoiceStatus::REFUNDED) {
            $query->where(function (Builder $builder): void {
                $builder->whereHas('payments', fn (Builder $paymentQuery): Builder => $paymentQuery->where('status', 3))
                    ->orWhere('status', InvoiceStatus::REFUNDED);
            });
        } elseif (array_key_exists('status', $filters) && $filters['status'] !== null && $filters['status'] !== '') {
            $query->where('status', (int) $filters['status']);
        }

        $types = $this->normalizeInvoiceTypeFilters((string) ($filters['type'] ?? ''));
        if ($types !== []) {
            $query->whereIn('type', $types);
        }

        $keyword = trim((string) ($filters['keyword'] ?? ''));
        if ($keyword !== '') {
            $query->where(function (Builder $builder) use ($keyword): void {
                $builder->where('invoice_no', 'like', SqlLike::contains($keyword))
                    ->orWhereHas('order', function (Builder $orderQuery) use ($keyword): void {
                        $orderQuery->where('order_no', 'like', SqlLike::contains($keyword));
                    })
                    ->orWhereHas('payments', function (Builder $paymentQuery) use ($keyword): void {
                        $paymentQuery->where('payment_no', 'like', SqlLike::contains($keyword))
                            ->orWhere('trade_no', 'like', SqlLike::contains($keyword));
                    });
            });
        }

        $this->applyDateFilter($query, $filters);
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function applyDateFilter(Builder $query, array $filters): void
    {
        $start = trim((string) ($filters['start_date'] ?? ''));
        $end = trim((string) ($filters['end_date'] ?? ''));

        if ($start === '' && $end === '') {
            return;
        }

        if ($start !== '' && $end !== '') {
            $query->whereBetween('created_at', [
                CarbonImmutable::parse($start)->startOfDay(),
                CarbonImmutable::parse($end)->endOfDay(),
            ]);

            return;
        }

        if ($start !== '') {
            $query->where('created_at', '>=', CarbonImmutable::parse($start)->startOfDay());

            return;
        }

        $query->where('created_at', '<=', CarbonImmutable::parse($end)->endOfDay());
    }

    /**
     * @return list<string>
     */
    private function normalizeInvoiceTypeFilters(string $typeFilter): array
    {
        $types = [];

        foreach (explode(',', $typeFilter) as $type) {
            $normalized = trim($type);
            if ($normalized === '') {
                continue;
            }

            if (in_array($normalized, ['new', 'normal'], true)) {
                $types[] = InvoiceType::NEW_PURCHASE;
                $types[] = 'normal';

                continue;
            }

            $types[] = $normalized;
        }

        return array_values(array_unique($types));
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function pageSize(array $filters): int
    {
        return max(1, min((int) ($filters['page_size'] ?? 20), 100));
    }

    /**
     * @return array<int, string>
     */
    private function invoiceRelations(): array
    {
        $productColumns = implode(',', $this->productProjectionColumns());

        return [
            'user:id,email,nickname,phone',
            'order:id,order_no,status,type,service_id,paid_at,product_id,billing_cycle,amount,discount,paid_amount,quantity,product_spec_snapshot,product_type_snapshot,config_snapshot,config_pricing_snapshot',
            'order.product:'.$productColumns,
            'order.product.productGroup:id,second_product_group_id,name',
            'order.product.productGroup.secondProductGroup:id,first_product_group_id,name',
            'order.product.productGroup.secondProductGroup.firstProductGroup:id,code,name',
            'product:'.$productColumns,
            'product.productGroup:id,second_product_group_id,name',
            'product.productGroup.secondProductGroup:id,first_product_group_id,name',
            'product.productGroup.secondProductGroup.firstProductGroup:id,code,name',
            'service:id,name,status,expires_at',
            // callbacks 必须一起预加载：列表项要读支付回调（trace_id/operator 等），
            // 不预加载就会按 payment 逐条查 payment_callbacks（实测 20 行账单 9 次）。
            'payments.callbacks',
            'items',
        ];
    }

    /**
     * @return list<string>
     */
    private function productProjectionColumns(): array
    {
        return array_values(array_unique(array_merge(
            ['id'],
            Product::optionalSelectColumns([
                'product_type',
                'service_type_code',
                'product_group_id',
                'custom_display_name',
                'remark',
                'config_options',
                'purchase_requires',
            ])
        )));
    }
}
