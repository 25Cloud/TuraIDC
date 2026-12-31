<?php

declare(strict_types=1);
// Copyright © 2026 Hitmux LLC.
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace Tests\Feature\Security;

use App\Constants\PaymentGatewayCode;
use App\Constants\PaymentStatus;
use App\Contracts\Integrations\Payments\PaymentGatewayInterface;
use App\Http\Middleware\VerifyPaymentCallbackSignature;
use App\Models\AccountTransaction;
use App\Models\Payment;
use App\Models\User;
use App\Services\Finance\AdminOrderNotificationService;
use App\Services\Finance\CouponService;
use App\Services\Finance\FinanceDocumentService;
use App\Services\Finance\InvoiceService;
use App\Services\Finance\PaymentService;
use App\Services\Integrations\Payments\Data\PaymentPrecreateRequest;
use App\Services\Integrations\Payments\Data\PaymentPrecreateResult;
use App\Services\Integrations\Payments\Data\PaymentQueryResult;
use App\Services\Integrations\Payments\Data\PaymentRefundRequest;
use App\Services\Integrations\Payments\Data\PaymentRefundResult;
use App\Services\Integrations\Payments\PaymentGatewayManager;
use App\Services\Integrations\Payments\PaymentGatewayRegistry;
use App\Services\Integrations\Plugins\PaymentGatewayBindingResolver;
use App\Services\Order\PaidOrderBusinessFlowDispatcher;
use App\Services\Provisioning\ProvisionService;
use App\Services\Provisioning\ServiceRenewService;
use App\Services\Referral\ReferralService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Route;
use Tests\TestCase;
use TuraIDC\Plugins\Gateways\DemoPay\Lib\DemoPayService;

require_once __DIR__.'/../../../plugins/gateways/demo_pay/lib/DemoPayService.php';

/**
 * 支付回调安全不变量回归测试：
 * 1. 空密钥必须拒绝签发/验签（即使用空串手工算出 HMAC 也不得放行）；
 * 2. 伪造签名或缺失签名必须被回调中间件拒绝；
 * 3. 金额篡改回调即使签名合法也必须拒绝入账；
 * 4. 重复投递合法回调必须保持账务幂等（余额与流水绝不双倍入账）。
 */
class PaymentCallbackSecurityInvariantTest extends TestCase
{
    use DatabaseTransactions;

    public function test_empty_gateway_secret_rejects_both_signing_and_empty_key_hmac_verification(): void
    {
        $demoPay = new DemoPayService;
        $payload = [
            'out_trade_no' => 'PAYEMPTY001',
            'trade_no' => 'TRADE-EMPTY-001',
            'trade_status' => 'TRADE_SUCCESS',
            'total_amount' => '88.00',
        ];

        // 1. 签发侧：空密钥/纯空白密钥必须直接拒绝签发
        try {
            DemoPayService::signPayload($payload, '   ');
            $this->fail('空密钥时 DemoPayService::signPayload() 必须拒绝签发');
        } catch (\InvalidArgumentException $exception) {
            $this->assertStringContainsString('secret_key', $exception->getMessage());
        }

        // 2. 验签侧：攻击者尝试用空串作为 HMAC 密钥手工拼装签名（不经由业务签发逻辑）
        $forged = $payload;
        ksort($forged);
        $payload['demo_sign'] = hash_hmac('sha256', http_build_query($forged), '');

        $gateway = $this->wrapDemoPayGateway($demoPay, [
            'enabled' => true,
            'secret_key' => '',
            'merchant_id' => 'demo_merchant',
        ]);

        $middleware = $this->makeVerifyMiddleware($gateway);
        $reachedNext = false;
        $response = $middleware->handle($this->makeNotifyRequest($payload), function () use (&$reachedNext) {
            $reachedNext = true;

            return response('success', 200);
        });

        $this->assertFalse($reachedNext, '密钥未配置时必须拒绝放行回调');
        $this->assertSame('fail', $response->getContent());
    }

    public function test_forged_and_missing_signatures_are_rejected_while_valid_manual_hmac_passes(): void
    {
        $secret = 'configured-demo-pay-secret-2026';
        $gateway = $this->wrapDemoPayGateway(new DemoPayService, [
            'enabled' => true,
            'secret_key' => $secret,
            'merchant_id' => 'demo_merchant',
        ]);
        $middleware = $this->makeVerifyMiddleware($gateway);

        $basePayload = [
            'out_trade_no' => 'PAYVERIFY001',
            'trade_no' => 'TRADE-VERIFY-001',
            'trade_status' => 'TRADE_SUCCESS',
            'total_amount' => '50.00',
        ];

        // 1. 缺失签名
        $called = false;
        $missingResp = $middleware->handle($this->makeNotifyRequest($basePayload), function () use (&$called) {
            $called = true;

            return response('success', 200);
        });
        $this->assertFalse($called);
        $this->assertSame('fail', $missingResp->getContent());

        // 2. 伪造签名
        $called = false;
        $forgedPayload = $basePayload + ['demo_sign' => str_repeat('a', 64)];
        $forgedResp = $middleware->handle($this->makeNotifyRequest($forgedPayload), function () use (&$called) {
            $called = true;

            return response('success', 200);
        });
        $this->assertFalse($called);
        $this->assertSame('fail', $forgedResp->getContent());

        // 3. 阳性对照：按协议手工拼装 HMAC-SHA256 签名
        $called = false;
        $signed = $basePayload;
        ksort($signed);
        $validPayload = $basePayload + [
            'demo_sign' => hash_hmac('sha256', http_build_query($signed), $secret),
        ];
        $validResp = $middleware->handle($this->makeNotifyRequest($validPayload), function () use (&$called) {
            $called = true;

            return response('success', 200);
        });
        $this->assertTrue($called, '合法签名必须通过中间件放行');
        $this->assertSame('success', $validResp->getContent());
    }

    public function test_amount_tampering_and_duplicate_recharge_callback_preserve_ledger_invariants(): void
    {
        $secret = 'recharge-invariant-secret-2026';
        $user = $this->createClientUser('10.00');
        $payment = Payment::query()->create([
            'payment_no' => Payment::generatePaymentNo(),
            'user_id' => (int) $user->id,
            'order_id' => null,
            'invoice_id' => null,
            'gateway' => PaymentGatewayCode::EPAY,
            'amount' => '50.00',
            'status' => PaymentStatus::PENDING,
        ]);

        $gateway = $this->wrapDemoPayGateway(new DemoPayService, [
            'enabled' => true,
            'secret_key' => $secret,
            'merchant_id' => 'demo_merchant',
        ], PaymentGatewayCode::EPAY);
        $paymentService = $this->makePaymentService($gateway);

        // 1. 金额篡改（少付 1.00 与多付 99.00）及商户号不匹配，即使携带合法签名也必须拒绝
        foreach ([
            ['money' => '1.00', 'pid' => 'demo_merchant', 'trade_no' => 'DEMO-UNDERPAY-001', 'label' => '少付篡改'],
            ['money' => '99.00', 'pid' => 'demo_merchant', 'trade_no' => 'DEMO-OVERPAY-001', 'label' => '多付篡改'],
            ['money' => '50.00', 'pid' => 'wrong_merchant', 'trade_no' => 'DEMO-WRONGPID-001', 'label' => '商户号不匹配'],
        ] as $badCase) {
            $tamperedParams = [
                'out_trade_no' => (string) $payment->payment_no,
                'trade_no' => $badCase['trade_no'],
                'trade_status' => 'TRADE_SUCCESS',
                'money' => $badCase['money'],
                'pid' => $badCase['pid'],
            ];
            $tamperedParams['demo_sign'] = $this->manualSign($tamperedParams, $secret);

            $tamperedAccepted = $paymentService->handleGatewayNotify(PaymentGatewayCode::EPAY, $tamperedParams);
            $this->assertFalse($tamperedAccepted, "{$badCase['label']}回调必须拒绝入账");
        }

        $this->assertSame(PaymentStatus::PENDING, (int) $payment->refresh()->status);
        $this->assertSame('10.00', (string) $user->refresh()->balance);
        $this->assertSame(
            0,
            AccountTransaction::query()->where('user_id', (int) $user->id)->count()
        );

        // 2. 合法首次回调：余额精确增加 50.00（10.00 -> 60.00），写入 1 条流水
        $validParams = [
            'out_trade_no' => (string) $payment->payment_no,
            'trade_no' => 'DEMO-VALID-001',
            'trade_status' => 'TRADE_SUCCESS',
            'money' => '50.00',
            'pid' => 'demo_merchant',
        ];
        $validParams['demo_sign'] = $this->manualSign($validParams, $secret);

        $firstAccepted = $paymentService->handleGatewayNotify(PaymentGatewayCode::EPAY, $validParams);
        $this->assertTrue($firstAccepted, '合法首次充值回调应当入账');
        $this->assertSame(PaymentStatus::SUCCESS, (int) $payment->refresh()->status);
        $this->assertSame('60.00', (string) $user->refresh()->balance);
        $this->assertSame(
            1,
            AccountTransaction::query()->where('user_id', (int) $user->id)->count()
        );

        // 3. 重复重放同一回调（含换 trade_no 重放）：应幂等确认且余额保持 60.00、流水仍为 1 条
        $this->assertTrue($paymentService->handleGatewayNotify(PaymentGatewayCode::EPAY, $validParams));

        $replayWithNewTradeNo = $validParams;
        $replayWithNewTradeNo['trade_no'] = 'DEMO-REPLAY-002';
        unset($replayWithNewTradeNo['demo_sign']);
        $replayWithNewTradeNo['demo_sign'] = $this->manualSign($replayWithNewTradeNo, $secret);
        $this->assertTrue($paymentService->handleGatewayNotify(PaymentGatewayCode::EPAY, $replayWithNewTradeNo));

        $this->assertSame(PaymentStatus::SUCCESS, (int) $payment->refresh()->status);
        $this->assertSame('60.00', (string) $user->refresh()->balance, '重复回调绝不得造成余额双倍入账');
        $this->assertSame(
            1,
            AccountTransaction::query()->where('user_id', (int) $user->id)->count(),
            '重复回调绝不得写入第二条充值流水'
        );
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function manualSign(array $params, string $secret): string
    {
        unset($params['demo_sign']);
        ksort($params);

        return hash_hmac('sha256', http_build_query($params), $secret);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function makeNotifyRequest(array $payload): Request
    {
        $request = Request::create('/api/v2/client/payment/notify/demo_pay', 'POST', $payload);
        $route = new Route('POST', '/api/v2/client/payment/notify/{gateway}', static fn () => response('ok'));
        $route->bind($request);
        $request->setRouteResolver(static fn () => $route);

        return $request;
    }

    private function makeVerifyMiddleware(PaymentGatewayInterface $gateway): VerifyPaymentCallbackSignature
    {
        return new VerifyPaymentCallbackSignature(
            new PaymentGatewayManager(new PaymentGatewayRegistry([$gateway])),
            app(PaymentGatewayBindingResolver::class),
        );
    }

    private function makePaymentService(PaymentGatewayInterface $gateway): PaymentService
    {
        return new PaymentService(
            $this->createMock(ProvisionService::class),
            new PaymentGatewayManager(new PaymentGatewayRegistry([$gateway])),
            $this->createMock(ServiceRenewService::class),
            $this->createMock(ReferralService::class),
            $this->createMock(PaidOrderBusinessFlowDispatcher::class),
            $this->createMock(AdminOrderNotificationService::class),
            $this->createMock(CouponService::class),
            new InvoiceService,
            null,
            null,
            $this->createMock(FinanceDocumentService::class),
        );
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private function wrapDemoPayGateway(DemoPayService $service, array $config, ?string $gatewayKeyOverride = null): PaymentGatewayInterface
    {
        return new readonly class($service, $config, $gatewayKeyOverride) implements PaymentGatewayInterface
        {
            /** @param array<string, mixed> $config */
            public function __construct(
                private DemoPayService $service,
                private array $config,
                private ?string $gatewayKeyOverride = null,
            ) {}

            public function key(): string
            {
                return $this->gatewayKeyOverride ?? $this->service->key();
            }

            public function name(): string
            {
                return $this->service->name();
            }

            public function isEnabled(): bool
            {
                return $this->service->isEnabled($this->config);
            }

            public function supportsRefund(): bool
            {
                return true;
            }

            public function matchesMerchantId(?string $merchantId): bool
            {
                return $this->service->matchesMerchantId($merchantId, $this->config);
            }

            public function precreate(PaymentPrecreateRequest $request): PaymentPrecreateResult
            {
                return $this->service->precreate($request);
            }

            public function query(string $outTradeNo): PaymentQueryResult
            {
                return $this->service->query($outTradeNo);
            }

            public function refund(PaymentRefundRequest $request): PaymentRefundResult
            {
                return $this->service->refund($request);
            }

            public function verifyNotify(array $payload): bool
            {
                return $this->service->verifyNotify($payload, $this->config);
            }

            public function buildNotifyResponse(bool $success): Response
            {
                return $this->service->buildNotifyResponse($success);
            }
        };
    }

    private function createClientUser(string $balance): User
    {
        $suffix = bin2hex(random_bytes(4));
        $user = User::query()->create([
            'email' => 'payinv-'.$suffix.'@example.test',
            'password' => 'Temp@123456',
            'phone' => '13'.str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT),
            'status' => 1,
            'nickname' => 'PayInvariant',
        ]);
        $user->forceFill(['balance' => $balance])->save();

        return $user;
    }
}
