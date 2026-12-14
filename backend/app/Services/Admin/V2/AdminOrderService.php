<?php

declare(strict_types=1);

namespace App\Services\Admin\V2;

use App\Exceptions\BusinessException;
use App\Models\Invoice;
use App\Models\User;
use App\Services\Finance\CheckoutService;
use App\Services\Finance\InvoiceService;
use App\Services\Finance\PaymentService;
use App\Services\Site\SiteProductQuoteService;
use Illuminate\Support\Facades\Log;

/**
 * 后台代客下单。
 *
 * 前台下单链路（报价 → 签报价令牌 → 带令牌建单）本身就是一套防止「价格被客户端篡改」
 * 的设计；后台代客下单没有绕开它，而是把同一条链路换个发起人重跑一遍：
 *
 *  1. `quote()` 复用 SiteProductQuoteService，因此会员折扣、代理折扣、优惠券
 *     与前台完全同一套算法，不会出现「后台看到的价和客户自己下单不一样」；
 *  2. 报价令牌仍绑定被代下单的客户（`user_id`），建单时由 `CheckoutService::create()`
 *     校验令牌与最终金额，管理员无法在提交阶段悄悄改价；
 *  3. 建单仍走 `CheckoutService::create()`，库存校验、幂等、账单生成、
 *     下单通知等既有行为一个不少。
 *
 * 与前台唯一的差别是操作上下文：`actor_type=admin`，操作人写入账单/订单留痕。
 */
class AdminOrderService
{
    public function __construct(
        private readonly SiteProductQuoteService $quoteService,
        private readonly CheckoutService $checkoutService,
        private readonly InvoiceService $invoiceService,
    ) {}

    /**
     * 代客报价。
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function quote(User $user, array $data, array $context = []): array
    {
        $productId = (int) ($data['product_id'] ?? 0);
        $payload = $this->quoteService->resolveQuotePayload(
            $productId,
            [
                'billing_cycle' => (string) ($data['billing_cycle'] ?? ''),
                'config' => (array) ($data['config'] ?? []),
                'quantity' => (int) ($data['quantity'] ?? 1),
                'user_coupon_id' => $data['user_coupon_id'] ?? null,
            ],
            [
                'user_id' => (int) $user->id,
                'request_id' => (string) ($context['trace_id'] ?? ''),
                'ip_address' => (string) ($context['ip_address'] ?? ''),
                'user' => $user,
            ]
        );

        throw_if(! is_array($payload), new BusinessException('商品不存在或已下架'));

        return array_merge(['product_id' => $productId], $payload);
    }

    /**
     * 代客建单。
     *
     * @param  array<string, mixed>  $data
     * @return array{invoice: Invoice, settled: bool}
     */
    public function create(User $user, array $data, array $context = []): array
    {
        $settle = (string) ($data['settle'] ?? 'invoice');
        $remark = trim((string) ($data['remark'] ?? ''));

        // 幂等键由后端生成：代客下单是管理员的单次手动动作，不像前台下单需要跨重试复用；
        // 这里固定用「报价令牌」当幂等键——同一张报价令牌天然只能建一次单。
        $idempotencyKey = 'admin-order:'.sha1((string) ($data['quote_token'] ?? ''));

        $invoice = $this->checkoutService->create(
            (int) $user->id,
            [
                'product_id' => (int) ($data['product_id'] ?? 0),
                'billing_cycle' => (string) ($data['billing_cycle'] ?? ''),
                'quantity' => (int) ($data['quantity'] ?? 1),
                'config' => (array) ($data['config'] ?? []),
                'quote_token' => (string) ($data['quote_token'] ?? ''),
                'user_coupon_id' => $data['user_coupon_id'] ?? null,
            ],
            array_merge($context, [
                'actor_type' => 'admin',
                'idempotency_key' => $idempotencyKey,
            ])
        );

        if ($remark !== '' && $invoice->order_id) {
            $invoice->order()->update(['remark' => $remark]);
        }

        if ($settle !== 'paid') {
            return ['invoice' => $invoice->refresh(), 'settled' => false];
        }

        // 线下已收款：标记账单已支付（与后台「手动入账」同一个方法）。
        //
        // 这里刻意不传 sync_business_flow：该开关会要求「同步开通成功」，开通走的是上游接口，
        // 一旦上游慢/失败就会把整笔代客下单回滚成 500。账单入账与开通因此解耦。
        $paid = $this->invoiceService->markPaidManually($invoice, [
            'amount' => (string) $invoice->amount,
            'payment_gateway' => 'manual',
            'remark' => $remark !== '' ? $remark : '后台代客下单，线下已收款',
        ], $context);

        // markPaidManually 只在 sync_business_flow=true 时才派发履约，而上面按设计传了 false；
        // 若不在这里单独补一次，标记已付的订单会永远停在「未开通」（实测正是如此）。
        // handlePaidInvoice 默认走队列（ProcessPaidOrderFulfillmentJob），不会阻塞本次请求；
        // 派发失败也不回滚入账，由后台在订单详情重新触发开通。
        try {
            app(PaymentService::class)->handlePaidInvoice(
                $paid,
                'admin-order:'.$idempotencyKey
            );
        } catch (\Throwable $exception) {
            Log::warning('[代客下单] 账单已入账但履约派发失败，需人工重新开通', [
                'invoice_id' => (int) $paid->id,
                'order_id' => (int) ($paid->order_id ?? 0),
                'message' => $exception->getMessage(),
            ]);
        }

        return ['invoice' => $paid->refresh(), 'settled' => true];
    }
}
