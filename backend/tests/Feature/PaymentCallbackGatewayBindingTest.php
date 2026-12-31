<?php

declare(strict_types=1);
// Portions Copyright © 2026 Hitmux LLC.

namespace Tests\Feature;

use App\Constants\InvoiceStatus;
use App\Constants\OrderStatus;
use App\Constants\PaymentGatewayCode;
use App\Constants\PaymentStatus;
use App\Contracts\Integrations\Payments\PaymentGatewayInterface;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Payment;
use App\Models\User;
use App\Services\Finance\AdminOrderNotificationService;
use App\Services\Finance\CouponService;
use App\Services\Finance\FinanceDocumentService;
use App\Services\Finance\InvoiceService;
use App\Services\Finance\PaymentService;
use App\Services\Integrations\Payments\PaymentGatewayManager;
use App\Services\Integrations\Payments\PaymentGatewayRegistry;
use App\Services\Order\PaidOrderBusinessFlowDispatcher;
use App\Services\Provisioning\ProvisionService;
use App\Services\Provisioning\ServiceRenewService;
use App\Services\Referral\ReferralService;
use ReflectionMethod;
use Tests\TestCase;

/**
 * 支付回调必须绑定「回调网关」与「支付记录渠道」。
 *
 * 缺这道校验时，回调只按 payment_no 查单，任一网关的密钥就等于「确认任意渠道支付」的
 * 权限：拿易支付的 MD5 商户密钥向易支付回调端点提交一笔 alipay 渠道的 PENDING 单号，
 * 两道验签都用易支付密钥、因此都通过，账单随即被标记已付并触发开通。
 */
class PaymentCallbackGatewayBindingTest extends TestCase
{
    /**
     * 跨网关伪造回调必须被拒绝：alipay 渠道的支付单不接受 epay 的回调。
     */
    public function test_gateway_notify_rejects_payment_from_another_gateway(): void
    {
        [$user, $order, $invoice] = $this->createUserOrderInvoice('crossgw', '66.00');
        $payment = $this->createPendingPayment($user, $order, $invoice, PaymentGatewayCode::ALIPAY, '66.00');

        // 攻击者持有易支付密钥，因此易支付侧验签必然通过
        $epay = $this->makeFakePaymentGateway([
            'key' => PaymentGatewayCode::EPAY,
            'verify_notify' => true,
            'matches_merchant' => true,
        ]);

        $accepted = $this->makePaymentService($epay)->handleGatewayNotify(PaymentGatewayCode::EPAY, [
            'out_trade_no' => (string) $payment->payment_no,
            'trade_status' => 'TRADE_SUCCESS',
            'trade_no' => 'FORGED-'.strtoupper(bin2hex(random_bytes(4))),
            'money' => '66.00',
            // 商户号照常匹配（回调确实是「本站」收到的），这样拒绝只可能来自跨网关绑定
            'pid' => 'mock-pid',
        ]);

        $this->assertFalse($accepted, '跨网关回调必须被拒绝');
        $this->assertDatabaseHas('payments', [
            'id' => (int) $payment->id,
            'status' => PaymentStatus::PENDING,
        ]);
        $this->assertDatabaseHas('invoices', [
            'id' => (int) $invoice->id,
            'status' => InvoiceStatus::UNPAID,
            'paid_amount' => '0.00',
        ]);
        $this->assertDatabaseHas('orders', [
            'id' => (int) $order->id,
            'status' => OrderStatus::PENDING,
        ]);
    }

    /**
     * 带可匹配商户号的跨网关回调同样被拒，且拒绝发生在商户号比对**之前**。
     *
     * 顺序是「先绑定、后商户号」：绑定不匹配直接返回，`matchesMerchantId` 一次都不调。
     * 这条钉住这个顺序——既保证商户号闸门变严不会让绑定校验失效，也保证绑定校验
     * 不是靠商户号兜底。商户号缺失的场景见 test_gateway_notify_rejects_callback_without_merchant_id。
     */
    public function test_gateway_notify_rejects_cross_gateway_before_merchant_check(): void
    {
        [$user, $order, $invoice] = $this->createUserOrderInvoice('nomerch', '42.00');
        $payment = $this->createPendingPayment($user, $order, $invoice, PaymentGatewayCode::ALIPAY, '42.00');

        $epay = $this->makeFakePaymentGateway([
            'key' => PaymentGatewayCode::EPAY,
            'verify_notify' => true,
            'matches_merchant' => true,
        ]);

        $accepted = $this->makePaymentService($epay)->handleGatewayNotify(PaymentGatewayCode::EPAY, [
            'out_trade_no' => (string) $payment->payment_no,
            'trade_status' => 'TRADE_SUCCESS',
            'trade_no' => 'FORGED-'.strtoupper(bin2hex(random_bytes(4))),
            'money' => '42.00',
            'pid' => 'mock-pid',
        ]);

        $this->assertFalse($accepted);
        $this->assertSame(
            0,
            $epay->countCalls('matchesMerchantId'),
            '绑定校验必须先于商户号校验返回，不能靠商户号兜底'
        );
        $this->assertDatabaseHas('payments', [
            'id' => (int) $payment->id,
            'status' => PaymentStatus::PENDING,
        ]);
    }

    /**
     * 支付宝专属回调入口同样要绑定：不接受非 alipay 渠道的支付单。
     */
    public function test_alipay_notify_rejects_non_alipay_payment(): void
    {
        [$user, $order, $invoice] = $this->createUserOrderInvoice('alipaybind', '30.00');
        $payment = $this->createPendingPayment($user, $order, $invoice, PaymentGatewayCode::EPAY, '30.00');

        $alipay = $this->makeFakePaymentGateway([
            'verify_notify' => true,
            'matches_merchant' => true,
        ]);

        $accepted = $this->makePaymentService($alipay)->handleAlipayNotify([
            'app_id' => 'mock-app-id',
            'out_trade_no' => (string) $payment->payment_no,
            'trade_status' => 'TRADE_SUCCESS',
            'trade_no' => 'FORGED-'.strtoupper(bin2hex(random_bytes(4))),
            'total_amount' => '30.00',
        ]);

        $this->assertFalse($accepted, '支付宝回调不得确认易支付渠道的支付单');
        $this->assertDatabaseHas('payments', [
            'id' => (int) $payment->id,
            'status' => PaymentStatus::PENDING,
        ]);
    }

    /**
     * 比对必须走 normalize，不能裸比字符串。
     *
     * 当前所有网关插件的 key() 返回的都已是归一化值（目录名 ali_pay，key() 返回
     * 'alipay'），而 PaymentGatewayRegistry 按 key() 索引，所以能通过 resolveGateway
     * 的 $gateway 恒等于归一化值——normalize 对今天的取值是幂等的。
     *
     * 但 `PaymentGatewayCode::normalize()` 里明确保留了 alipay_f2f / ali_pay / yipay / yi_pay 四个别名映射
     * （后两个是 epay 改名前的历史编码），`payments.gateway_key` 存的又是归一化值。一旦某个插件的 key() 改回
     * 别名形态（常量 ALIPAY_F2F_PLUGIN 就是为此存在的），裸比字符串会把该网关全部正常
     * 回调判为不匹配而拒付。这条用例钉住别名口径，避免后来者把 normalize 当冗余删掉。
     */
    public function test_gateway_binding_resolves_plugin_slug_aliases(): void
    {
        [$user, $order, $invoice] = $this->createUserOrderInvoice('alias', '15.00');
        $alipayPayment = $this->createPendingPayment($user, $order, $invoice, PaymentGatewayCode::ALIPAY, '15.00');

        // 库里存的是归一化值
        $this->assertSame(PaymentGatewayCode::ALIPAY, $alipayPayment->gatewayKey());

        foreach (['alipay', 'ali_pay', 'alipay_f2f'] as $alias) {
            $this->assertTrue(
                $this->paymentBelongsToGateway($alipayPayment, $alias),
                "支付宝别名 {$alias} 必须能匹配 gateway_key=alipay 的支付单"
            );
        }

        foreach (['yipay', 'yi_pay', 'demo_pay', 'wechat', ''] as $other) {
            $this->assertFalse(
                $this->paymentBelongsToGateway($alipayPayment, $other),
                "非支付宝网关 {$other} 不得匹配 gateway_key=alipay 的支付单"
            );
        }

        $epayPayment = $this->createPendingPayment($user, $order, $invoice, PaymentGatewayCode::EPAY, '15.00');
        foreach (['yipay', 'yi_pay'] as $alias) {
            $this->assertTrue($this->paymentBelongsToGateway($epayPayment, $alias));
        }
        $this->assertFalse($this->paymentBelongsToGateway($epayPayment, 'alipay'));
    }

    /** 同网关的正常回调不受影响。 */
    public function test_same_gateway_notify_is_accepted(): void
    {
        [$user, $order, $invoice] = $this->createUserOrderInvoice('samegw', '88.00');
        $payment = $this->createPendingPayment($user, $order, $invoice, PaymentGatewayCode::EPAY, '88.00');

        $epay = $this->makeFakePaymentGateway([
            'key' => PaymentGatewayCode::EPAY,
            'verify_notify' => true,
            'matches_merchant' => true,
        ]);

        $accepted = $this->makePaymentService($epay)->handleGatewayNotify(PaymentGatewayCode::EPAY, [
            'out_trade_no' => (string) $payment->payment_no,
            'trade_status' => 'TRADE_SUCCESS',
            'trade_no' => 'OK-'.strtoupper(bin2hex(random_bytes(4))),
            'money' => '88.00',
            'pid' => 'mock-pid',
        ]);

        $this->assertTrue($accepted, '同网关正常回调必须放行');
        $this->assertDatabaseHas('payments', [
            'id' => (int) $payment->id,
            'status' => PaymentStatus::SUCCESS,
        ]);
        $this->assertDatabaseHas('invoices', [
            'id' => (int) $invoice->id,
            'status' => InvoiceStatus::PAID,
        ]);
    }

    /**
     * 同网关、金额正确、验签通过，但回调不带商户号（pid / app_id / mch_id）必须拒绝。
     *
     * 缺省放行会让同平台的其他商户凭平台签名（RSA 模式下平台公钥对所有商户通用）
     * 伪造出本站的回调。这里除商户号外所有校验都满足。
     */
    public function test_gateway_notify_rejects_callback_without_merchant_id(): void
    {
        [$user, $order, $invoice] = $this->createUserOrderInvoice('nomid', '77.00');
        $payment = $this->createPendingPayment($user, $order, $invoice, PaymentGatewayCode::EPAY, '77.00');

        $epay = $this->makeFakePaymentGateway([
            'key' => PaymentGatewayCode::EPAY,
            'verify_notify' => true,
            // 即使网关侧对任何商户号都匹配，缺失商户号也不能放行
            'matches_merchant' => true,
        ]);
        $service = $this->makePaymentService($epay);

        $base = [
            'out_trade_no' => (string) $payment->payment_no,
            'trade_status' => 'TRADE_SUCCESS',
            'trade_no' => 'NOMID-'.strtoupper(bin2hex(random_bytes(4))),
            'money' => '77.00',
        ];

        // 完全不带 / 空串 / 纯空白 / 数组（is_scalar 为 false）都视为缺失
        foreach ([[], ['pid' => ''], ['pid' => '   '], ['pid' => ['mock-pid']]] as $extra) {
            $accepted = $service->handleGatewayNotify(PaymentGatewayCode::EPAY, array_merge($base, $extra));

            $this->assertFalse($accepted, '缺少商户号的回调必须被拒绝');
        }

        $this->assertSame(0, $epay->countCalls('matchesMerchantId'), '商户号缺失时不应走到网关的商户号比对');
        $this->assertDatabaseHas('payments', [
            'id' => (int) $payment->id,
            'status' => PaymentStatus::PENDING,
        ]);
        $this->assertDatabaseHas('invoices', [
            'id' => (int) $invoice->id,
            'status' => InvoiceStatus::UNPAID,
            'paid_amount' => '0.00',
        ]);
    }

    /** 带了商户号但与网关配置不一致，同样拒绝（与「缺失」是两条不同的拒绝路径）。 */
    public function test_gateway_notify_rejects_callback_with_mismatched_merchant_id(): void
    {
        [$user, $order, $invoice] = $this->createUserOrderInvoice('badmid', '55.00');
        $payment = $this->createPendingPayment($user, $order, $invoice, PaymentGatewayCode::EPAY, '55.00');

        $epay = $this->makeFakePaymentGateway([
            'key' => PaymentGatewayCode::EPAY,
            'verify_notify' => true,
            'matches_merchant' => fn (?string $merchantId): bool => $merchantId === 'mock-pid',
        ]);

        $accepted = $this->makePaymentService($epay)->handleGatewayNotify(PaymentGatewayCode::EPAY, [
            'out_trade_no' => (string) $payment->payment_no,
            'trade_status' => 'TRADE_SUCCESS',
            'trade_no' => 'BADMID-'.strtoupper(bin2hex(random_bytes(4))),
            'money' => '55.00',
            'pid' => 'other-merchant',
        ]);

        $this->assertFalse($accepted);
        $this->assertSame(1, $epay->countCalls('matchesMerchantId'));
        $this->assertDatabaseHas('payments', [
            'id' => (int) $payment->id,
            'status' => PaymentStatus::PENDING,
        ]);
    }

    public function test_gateway_notify_rejects_success_without_trade_reference(): void
    {
        [$user, $order, $invoice] = $this->createUserOrderInvoice('missingtrade', '12.00');
        $payment = $this->createPendingPayment($user, $order, $invoice, PaymentGatewayCode::EPAY, '12.00');

        $gateway = $this->makeFakePaymentGateway([
            'key' => PaymentGatewayCode::EPAY,
            'verify_notify' => true,
            'matches_merchant' => true,
        ]);

        $accepted = $this->makePaymentService($gateway)->handleGatewayNotify(PaymentGatewayCode::EPAY, [
            'out_trade_no' => (string) $payment->payment_no,
            'trade_status' => 'TRADE_SUCCESS',
            'trade_no' => '   ',
            'money' => '12.00',
            'pid' => 'mock-pid',
        ]);

        $this->assertFalse($accepted);
        $this->assertSame(PaymentStatus::PENDING, (int) $payment->refresh()->status);
        $this->assertSame(InvoiceStatus::UNPAID, (int) $invoice->refresh()->status);
    }

    public function test_gateway_recharge_notify_rejects_success_without_trade_reference(): void
    {
        [$user, $order, $invoice] = $this->createUserOrderInvoice('missingrechargeref', '14.00');
        $payment = $this->createPendingPayment($user, $order, $invoice, PaymentGatewayCode::EPAY, '14.00');
        $payment->forceFill(['invoice_id' => null])->save();

        $gateway = $this->makeFakePaymentGateway([
            'key' => PaymentGatewayCode::EPAY,
            'verify_notify' => true,
            'matches_merchant' => true,
        ]);

        $accepted = $this->makePaymentService($gateway)->handleGatewayNotify(PaymentGatewayCode::EPAY, [
            'out_trade_no' => (string) $payment->payment_no,
            'trade_status' => 'TRADE_SUCCESS',
            'trade_no' => '   ',
            'money' => '14.00',
            'pid' => 'mock-pid',
        ]);

        $this->assertFalse($accepted);
        $this->assertSame(PaymentStatus::PENDING, (int) $payment->refresh()->status);
        $this->assertSame('0.00', (string) $user->refresh()->balance);
    }

    public function test_alipay_notify_rejects_success_without_trade_reference(): void
    {
        [$user, $order, $invoice] = $this->createUserOrderInvoice('missingalipaytrade', '13.00');
        $payment = $this->createPendingPayment($user, $order, $invoice, PaymentGatewayCode::ALIPAY, '13.00');

        $gateway = $this->makeFakePaymentGateway([
            'key' => PaymentGatewayCode::ALIPAY,
            'verify_notify' => true,
            'matches_merchant' => true,
        ]);

        $accepted = $this->makePaymentService($gateway)->handleAlipayNotify([
            'app_id' => 'mock-app-id',
            'out_trade_no' => (string) $payment->payment_no,
            'trade_status' => 'TRADE_SUCCESS',
            'trade_no' => '',
            'total_amount' => '13.00',
        ]);

        $this->assertFalse($accepted);
        $this->assertSame(PaymentStatus::PENDING, (int) $payment->refresh()->status);
        $this->assertSame(InvoiceStatus::UNPAID, (int) $invoice->refresh()->status);
    }

    public function test_gateway_and_alipay_notify_reject_boolean_and_array_trade_references(): void
    {
        foreach ([true, ['nested-trade']] as $index => $invalidTradeNo) {
            [$user, $order, $invoice] = $this->createUserOrderInvoice('invalidtradegw'.$index, '15.00');
            $payment = $this->createPendingPayment($user, $order, $invoice, PaymentGatewayCode::EPAY, '15.00');

            $gateway = $this->makeFakePaymentGateway([
                'key' => PaymentGatewayCode::EPAY,
                'verify_notify' => true,
                'matches_merchant' => true,
            ]);

            $accepted = $this->makePaymentService($gateway)->handleGatewayNotify(PaymentGatewayCode::EPAY, [
                'out_trade_no' => (string) $payment->payment_no,
                'trade_status' => 'TRADE_SUCCESS',
                'trade_no' => $invalidTradeNo,
                'money' => '15.00',
                'pid' => 'mock-pid',
            ]);

            $this->assertFalse($accepted);
            $this->assertSame(PaymentStatus::PENDING, (int) $payment->refresh()->status);
            $this->assertSame(InvoiceStatus::UNPAID, (int) $invoice->refresh()->status);

            [$alipayUser, $alipayOrder, $alipayInvoice] = $this->createUserOrderInvoice('invalidtradeali'.$index, '16.00');
            $alipayPayment = $this->createPendingPayment($alipayUser, $alipayOrder, $alipayInvoice, PaymentGatewayCode::ALIPAY, '16.00');

            $alipayGateway = $this->makeFakePaymentGateway([
                'key' => PaymentGatewayCode::ALIPAY,
                'verify_notify' => true,
                'matches_merchant' => true,
            ]);

            $alipayAccepted = $this->makePaymentService($alipayGateway)->handleAlipayNotify([
                'app_id' => 'mock-app-id',
                'out_trade_no' => (string) $alipayPayment->payment_no,
                'trade_status' => 'TRADE_SUCCESS',
                'trade_no' => $invalidTradeNo,
                'total_amount' => '16.00',
            ]);

            $this->assertFalse($alipayAccepted);
            $this->assertSame(PaymentStatus::PENDING, (int) $alipayPayment->refresh()->status);
            $this->assertSame(InvoiceStatus::UNPAID, (int) $alipayInvoice->refresh()->status);
        }
    }

    // ── 构造辅助 ──

    /** @return array{0: User, 1: Order, 2: Invoice} */
    private function createUserOrderInvoice(string $prefix, string $amount): array
    {
        $suffix = bin2hex(random_bytes(4));

        $user = User::query()->create([
            'email' => strtolower($prefix).'-'.$suffix.'@example.com',
            'password' => 'Temp@123456',
            'phone' => '13'.str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT),
            'status' => 1,
            'nickname' => $prefix,
        ]);
        $user->forceFill(['balance' => '0.00'])->save();

        $order = Order::query()->create([
            'order_no' => strtoupper($prefix).'ORD'.strtoupper($suffix),
            'user_id' => (int) $user->id,
            'type' => 'new',
            'amount' => $amount,
            'discount' => '0.00',
            'paid_amount' => '0.00',
            'billing_cycle' => 'monthly',
            'status' => OrderStatus::PENDING,
        ]);

        $invoice = Invoice::query()->create([
            'invoice_no' => strtoupper($prefix).'INV'.strtoupper($suffix),
            'user_id' => (int) $user->id,
            'order_id' => (int) $order->id,
            'type' => 'normal',
            'amount' => $amount,
            'paid_amount' => '0.00',
            'status' => InvoiceStatus::UNPAID,
            'due_date' => now()->addDay(),
        ]);

        return [$user, $order, $invoice];
    }

    private function createPendingPayment(
        User $user,
        Order $order,
        Invoice $invoice,
        string $gateway,
        string $amount,
    ): Payment {
        return Payment::query()->create([
            'payment_no' => Payment::generatePaymentNo(),
            'user_id' => (int) $user->id,
            'order_id' => (int) $order->id,
            'invoice_id' => (int) $invoice->id,
            'gateway' => $gateway,
            'amount' => $amount,
            'status' => PaymentStatus::PENDING,
        ]);
    }

    private function makePaymentService(?PaymentGatewayInterface $gateway = null): PaymentService
    {
        return new PaymentService(
            $this->createMock(ProvisionService::class),
            new PaymentGatewayManager(new PaymentGatewayRegistry([
                $gateway ?? $this->makeFakePaymentGateway(),
            ])),
            $this->createMock(ServiceRenewService::class),
            $this->createMock(ReferralService::class),
            $this->createMock(PaidOrderBusinessFlowDispatcher::class),
            $this->createMock(AdminOrderNotificationService::class),
            $this->createMock(CouponService::class),
            new InvoiceService,
            null,
            null,
            // 正常入账会走财务凭证落库，那不是本用例的关注点；不 mock 会让事务回滚。
            $this->createMock(FinanceDocumentService::class),
        );
    }

    private function paymentBelongsToGateway(Payment $payment, string $gateway): bool
    {
        $method = new ReflectionMethod(PaymentService::class, 'paymentBelongsToGateway');
        $method->setAccessible(true);

        return (bool) $method->invoke($this->makePaymentService(), $payment, $gateway);
    }
}
