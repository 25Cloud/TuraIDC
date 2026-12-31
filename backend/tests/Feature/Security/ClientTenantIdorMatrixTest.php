<?php

declare(strict_types=1);
// Copyright © 2026 Hitmux LLC.
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace Tests\Feature\Security;

use App\Constants\FinanceLedgerEventType;
use App\Constants\InvoiceStatus;
use App\Constants\OrderStatus;
use App\Constants\PaymentGatewayCode;
use App\Constants\PaymentStatus;
use App\Constants\ServiceStatus;
use App\Http\Middleware\VerifyPaymentCallbackSignature;
use App\Models\AccountTransaction;
use App\Models\ApiKey;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Service;
use App\Models\Ticket;
use App\Models\TicketReply;
use App\Models\User;
use App\Models\UserNotification;
use App\Services\Finance\CheckoutSecurityService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * 客户端私有资源的跨租户隔离（IDOR）巡检与认证中间件守卫测试。
 *
 * 目标：
 * 1. 自动核对 api/v2/client 下所有携带私有资源路径参数的路由均受 auth:sanctum + ensure.client 保护；
 * 2. 针对订单、账单、支付、流水、服务主机、工单、API Key、通知构建跨租户读写矩阵，
 *    断言租户 B 访问/篡改租户 A 的资源一律返回 403/404，且不产生任何数据库副作用。
 */
class ClientTenantIdorMatrixTest extends TestCase
{
    use DatabaseTransactions;

    /**
     * 明确审计过的非 Sanctum 参数化客户端入口（公开 OAuth、回调验签或短时效票据路由）。
     * 任何新增的 api/v2/client/* 参数化路由默认必须绑定 auth:sanctum + ensure.client，
     * 确属公开/票据入口的必须在此显式登记并经安全审计。
     *
     * @var list<string>
     */
    private const AUDITED_PUBLIC_OR_TICKET_CLIENT_URIS = [
        'api/v2/client/auth/social/{channel}/redirect',
        'api/v2/client/auth/social/{channel}/callback',
        'api/v2/client/auth/social/oauth/{provider}/start',
        'api/v2/client/payment/notify/{gateway}',
        'api/v2/client/services/{service}/console-area/content',
        'api/v2/client/services/{service}/console-area/asset',
        'api/v2/client/services/{service}/console-area/actions',
        'api/v2/client/vnc-tokens/{token}',
    ];

    public function test_client_private_resource_routes_require_sanctum_and_client_middleware(): void
    {
        $unprotected = [];
        $paymentNotifyVerified = false;

        /** @var LaravelRoute $route */
        foreach (Route::getRoutes() as $route) {
            $uri = ltrim($route->uri(), '/');
            if (! str_starts_with($uri, 'api/v2/client/')) {
                continue;
            }
            if (! preg_match('/\{[^}]+\}/', $uri)) {
                continue;
            }

            $middlewares = $route->gatherMiddleware();

            if ($uri === 'api/v2/client/payment/notify/{gateway}') {
                $paymentNotifyVerified = in_array(VerifyPaymentCallbackSignature::class, $middlewares, true)
                    || in_array('verify.payment.callback', $middlewares, true);

                continue;
            }

            if (in_array($uri, self::AUDITED_PUBLIC_OR_TICKET_CLIENT_URIS, true)) {
                continue;
            }

            if (! in_array('auth:sanctum', $middlewares, true) || ! in_array('ensure.client', $middlewares, true)) {
                $unprotected[] = implode('|', $route->methods()).' /'.$uri;
            }
        }

        $this->assertTrue($paymentNotifyVerified, '支付回调路由必须绑定 VerifyPaymentCallbackSignature 中间件');
        $this->assertSame(
            [],
            $unprotected,
            '发现未受 auth:sanctum + ensure.client 保护的客户端参数化路由：'.implode(', ', $unprotected)
        );
    }

    public function test_cross_tenant_read_and_mutate_requests_are_rejected_without_side_effects(): void
    {
        $victim = $this->createClientUser('victim', '100.00');
        $attacker = $this->createClientUser('attacker', '200.00');

        $product = Product::query()->create([
            'name' => 'IDOR Guard Product',
            'product_type' => 'server',
            'pricing' => ['monthly' => '25.00'],
            'setup_fee' => '0.00',
            'config_options' => [],
            'purchase_requires' => [],
            'stock' => -1,
            'status' => 1,
            'auto_setup' => 0,
        ]);

        $order = Order::query()->create([
            'order_no' => 'IDORORD'.strtoupper(bin2hex(random_bytes(4))),
            'user_id' => (int) $victim->id,
            'product_id' => (int) $product->id,
            'type' => 'new',
            'amount' => '25.00',
            'discount' => '0.00',
            'paid_amount' => '0.00',
            'billing_cycle' => 'monthly',
            'status' => OrderStatus::PENDING,
        ]);

        $invoice = Invoice::query()->create([
            'invoice_no' => 'IDORINV'.strtoupper(bin2hex(random_bytes(4))),
            'user_id' => (int) $victim->id,
            'order_id' => (int) $order->id,
            'type' => 'normal',
            'amount' => '25.00',
            'paid_amount' => '0.00',
            'status' => InvoiceStatus::UNPAID,
            'due_date' => now()->addDay(),
        ]);

        $payment = Payment::query()->create([
            'payment_no' => Payment::generatePaymentNo(),
            'user_id' => (int) $victim->id,
            'order_id' => (int) $order->id,
            'invoice_id' => (int) $invoice->id,
            'gateway' => PaymentGatewayCode::ALIPAY,
            'amount' => '25.00',
            'status' => PaymentStatus::PENDING,
        ]);

        $ledger = AccountTransaction::query()->create([
            'user_id' => (int) $victim->id,
            'account_type' => 'balance',
            'event_type' => FinanceLedgerEventType::RECHARGE,
            'change_amount' => '100.00',
            'currency' => 'CNY',
            'balance_after' => '100.00',
            'source_type' => 'payment',
            'source_id' => (int) $payment->id,
            'remark' => 'victim ledger entry',
            'operator' => 'system',
        ]);

        $service = Service::query()->create([
            'user_id' => (int) $victim->id,
            'product_id' => (int) $product->id,
            'order_id' => (int) $order->id,
            'invoice_id' => (int) $invoice->id,
            'name' => 'Victim Primary Server',
            'domain' => 'victim-'.bin2hex(random_bytes(3)).'.example.test',
            'billing_cycle' => 'monthly',
            'amount' => '25.00',
            'status' => ServiceStatus::ACTIVE,
            'provision_data' => ['remark' => 'original-remark'],
            'expires_at' => now()->addMonth(),
        ]);

        $ticket = Ticket::query()->create([
            'user_id' => (int) $victim->id,
            'service_id' => (int) $service->id,
            'department' => 'technical',
            'subject' => 'Victim Private Ticket',
            'priority' => 1,
            'status' => 0,
        ]);

        $reply = TicketReply::query()->create([
            'ticket_id' => (int) $ticket->id,
            'user_id' => (int) $victim->id,
            'content' => 'Victim private reply body',
            'is_staff' => false,
            'sender_type' => 'client',
            'sender_name' => $victim->nickname,
            'created_at' => now(),
        ]);

        $apiKey = ApiKey::query()->create([
            'api_access_version' => 1,
            'user_id' => (int) $victim->id,
            'name' => 'Victim API Key',
            'key_prefix' => 'tura_'.bin2hex(random_bytes(4)),
            'secret_hash' => hash('sha256', 'victim-synthetic-secret'),
            'secret_last4' => '9999',
            'scopes' => ['services:read'],
            'status' => ApiKey::STATUS_ENABLED,
        ]);

        $notification = UserNotification::query()->create([
            'user_id' => (int) $victim->id,
            'type' => 'system',
            'title' => 'Victim Private Alert',
            'content' => 'Sensitive alert body',
            'read_at' => null,
        ]);

        $checkoutSecurity = app(CheckoutSecurityService::class);
        $victimPaySession = $checkoutSecurity->issueInvoicePaymentSession($invoice->refresh(), (int) $victim->id);
        $victimSessionToken = (string) ($victimPaySession['session_token'] ?? '');
        $victimInvoicePollToken = (string) ($checkoutSecurity->issueInvoicePaymentPollToken($payment, $invoice, (int) $victim->id)['poll_token'] ?? '');
        $victimRechargePollToken = (string) ($checkoutSecurity->issueRechargePollToken($payment, (int) $victim->id)['poll_token'] ?? '');

        $this->assertNotSame('', $victimSessionToken, '租户 A 支付会话令牌不应为空');
        $this->assertNotSame('', $victimInvoicePollToken, '租户 A 账单轮询令牌不应为空');
        $this->assertNotSame('', $victimRechargePollToken, '租户 A 充值轮询令牌不应为空');

        // 阳性对照：租户 A 自己能正常读取核心资源详情
        Sanctum::actingAs($victim);
        $this->getJson("/api/v2/client/orders/{$order->id}")->assertOk();
        $this->getJson("/api/v2/client/invoices/{$invoice->id}")->assertOk();
        $this->getJson("/api/v2/client/payments/{$payment->id}")->assertOk();
        $this->getJson("/api/v2/client/services/{$service->id}")->assertOk();
        $this->getJson("/api/v2/client/tickets/{$ticket->id}")->assertOk();

        // 攻击视角：切换到租户 B，逐一尝试读取与篡改租户 A 的全部资源
        Sanctum::actingAs($attacker);

        /** @var list<array{0: string, 1: string, 2?: array<string, mixed>}> $matrix */
        $matrix = [
            // 订单
            ['GET', "/api/v2/client/orders/{$order->id}"],
            ['POST', "/api/v2/client/orders/{$order->id}/cancellations"],
            // 账单 / 发票（含携带租户 A 真实支付会话与轮询令牌尝试跨租户支付/查询）
            ['GET', "/api/v2/client/invoices/{$invoice->id}"],
            ['POST', "/api/v2/client/invoices/{$invoice->id}/cancellations"],
            ['POST', "/api/v2/client/invoices/{$invoice->id}/pay/balance", ['payment_session_token' => $victimSessionToken]],
            ['POST', "/api/v2/client/invoices/{$invoice->id}/pay/alipay", ['payment_session_token' => $victimSessionToken]],
            ['GET', "/api/v2/client/invoices/{$invoice->id}/pay/alipay/status?payment_no={$payment->payment_no}&poll_token={$victimInvoicePollToken}"],
            // 支付 / 财务流水 / 充值状态（携带租户 A 真实轮询令牌）
            ['GET', "/api/v2/client/payments/{$payment->id}"],
            ['GET', "/api/v2/client/finance/ledger/{$ledger->id}"],
            ['GET', "/api/v2/client/recharge/{$payment->payment_no}/status?poll_token={$victimRechargePollToken}"],
            // 服务主机读与写
            ['GET', "/api/v2/client/services/{$service->id}"],
            ['GET', "/api/v2/client/services/{$service->id}/connection"],
            ['GET', "/api/v2/client/services/{$service->id}/runtime"],
            ['GET', "/api/v2/client/services/{$service->id}/config"],
            ['GET', "/api/v2/client/services/{$service->id}/operation-logs"],
            ['GET', "/api/v2/client/services/{$service->id}/vnc"],
            ['PUT', "/api/v2/client/services/{$service->id}/name", ['name' => 'Hijacked Server']],
            ['PUT', "/api/v2/client/services/{$service->id}/remark", ['remark' => 'Hijacked Remark']],
            ['POST', "/api/v2/client/services/{$service->id}/power-actions", ['action' => 'reboot']],
            ['POST', "/api/v2/client/services/{$service->id}/password-resets", ['password' => 'Hijack@123456', 'password_confirmation' => 'Hijack@123456']],
            // 工单与回复
            ['GET', "/api/v2/client/tickets/{$ticket->id}"],
            ['GET', "/api/v2/client/tickets/{$ticket->id}/replies"],
            ['POST', "/api/v2/client/tickets/{$ticket->id}/replies", ['content' => 'Injected reply']],
            ['POST', "/api/v2/client/tickets/{$ticket->id}/closures"],
            ['POST', "/api/v2/client/tickets/{$ticket->id}/reopen"],
            ['POST', "/api/v2/client/tickets/{$ticket->id}/replies/{$reply->id}/recalls"],
            // API Key
            ['PUT', "/api/v2/client/api-keys/{$apiKey->id}", ['name' => 'Hijacked Key']],
            ['PUT', "/api/v2/client/api-keys/{$apiKey->id}/status", ['status' => ApiKey::STATUS_DISABLED]],
            ['DELETE', "/api/v2/client/api-keys/{$apiKey->id}"],
            ['GET', "/api/v2/client/api-keys/{$apiKey->id}/usage-logs"],
            // 站内通知
            ['PUT', "/api/v2/client/notifications/{$notification->id}/read-state", ['read' => true]],
        ];

        $unexpected = [];

        foreach ($matrix as $entry) {
            $method = $entry[0];
            $uri = $entry[1];
            $payload = $entry[2] ?? [];

            $response = $this->json($method, $uri, $payload);
            $status = $response->getStatusCode();

            if (! in_array($status, [403, 404], true)) {
                $unexpected[] = "{$method} {$uri} => HTTP {$status}: ".substr((string) $response->getContent(), 0, 180);
            }
        }

        $this->assertSame(
            [],
            $unexpected,
            "以下跨租户请求未返回 403/404：\n".implode("\n", $unexpected)
        );

        // 完整性断言：租户 A 的任何资源都未被篡改
        $this->assertSame(OrderStatus::PENDING, (int) $order->refresh()->status);
        $this->assertSame(InvoiceStatus::UNPAID, (int) $invoice->refresh()->status);
        $this->assertSame('Victim Primary Server', (string) $service->refresh()->name);
        $this->assertSame('original-remark', (string) ($service->provision_data['remark'] ?? ''));
        $this->assertSame(0, (int) $ticket->refresh()->status);
        $this->assertSame(1, TicketReply::query()->where('ticket_id', (int) $ticket->id)->count());
        $this->assertNull($reply->refresh()->recalled_at);
        $this->assertNotNull($apiKey->refresh());
        $this->assertNull($apiKey->deleted_at);
        $this->assertSame('Victim API Key', (string) $apiKey->name);
        $this->assertSame(ApiKey::STATUS_ENABLED, (string) $apiKey->status);
        $this->assertNull($notification->refresh()->read_at);
        $this->assertSame('100.00', (string) $victim->refresh()->balance);
        $this->assertSame('200.00', (string) $attacker->refresh()->balance);
    }

    private function createClientUser(string $prefix, string $balance): User
    {
        $suffix = bin2hex(random_bytes(4));
        $user = User::query()->create([
            'email' => $prefix.'-'.$suffix.'@example.test',
            'password' => 'Temp@123456',
            'phone' => '13'.str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT),
            'status' => 1,
            'nickname' => $prefix,
        ]);
        $user->forceFill(['balance' => $balance])->save();

        return $user;
    }
}
