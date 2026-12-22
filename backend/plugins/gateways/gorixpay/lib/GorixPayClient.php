<?php

declare(strict_types=1);

namespace TuraIDC\Plugins\Gateways\Gorixpay\Lib;

use App\Constants\PaymentGatewayCode;
use App\Exceptions\BusinessException;
use App\Services\Integrations\Payments\Data\PaymentRefundRequest;
use App\Services\System\GatewayLogService;
use App\Support\DatabaseSchema;
use App\Support\SensitiveDataSanitizer;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class GorixPayClient
{
    private const PAYMENT_TYPE_LABELS = [
        'alipay' => '支付宝',
        'wxpay' => '微信支付',
    ];

    private const SIGN_TYPE_MD5 = 'MD5';

    private const SIGN_TYPE_RSA = 'RSA';

    /** 协议版本：V1 = MD5 单向签名，V2 = RSA-SHA256 双向签名（默认） */
    public const VERSION_V1 = 'V1';

    public const VERSION_V2 = 'V2';

    private const SUPPORTED_SIGN_TYPES = [
        self::SIGN_TYPE_MD5,
        self::SIGN_TYPE_RSA,
    ];

    private string $merchantId;

    private string $merchantKey;

    private string $merchantPrivateKey;

    private string $platformPublicKey;

    private string $signType;

    /**
     * @var array<int, string>
     */
    private array $paymentTypes;

    private string $apiBaseUrl;

    private string $notifyUrl;

    private string $returnUrl;

    private string $siteName;

    private bool $enabled;

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(private readonly array $config = [])
    {
        $this->merchantId = $this->configString('merchant_id');
        $this->merchantKey = $this->configString('merchant_key');
        $this->merchantPrivateKey = $this->configString('merchant_private_key');
        $this->platformPublicKey = $this->configString('platform_public_key');
        $this->signType = $this->resolveSignTypeByVersion();
        $this->paymentTypes = $this->resolvePaymentTypes();
        $this->apiBaseUrl = $this->resolveApiBaseUrl();
        $this->notifyUrl = $this->resolveNotifyUrl();
        $this->returnUrl = $this->resolveReturnUrl();
        $this->siteName = $this->resolveSiteName();
        $this->enabled = $this->configBool('enabled', true);
    }

    public function isEnabled(): bool
    {
        return $this->enabled
            && $this->merchantId !== ''
            && $this->hasSigningCredentials()
            && $this->apiBaseUrl !== ''
            && $this->notifyUrl !== ''
            && $this->returnUrl !== ''
            && $this->paymentTypes !== [];
    }

    public function matchesMerchantId(?string $merchantId): bool
    {
        $actual = trim((string) $merchantId);

        // 商户号未配置时一律拒绝，与 ali_pay 保持同口径，避免空配置下任意来源回调被放行
        if ($this->merchantId === '') {
            return false;
        }

        return $actual !== '' && hash_equals($this->merchantId, $actual);
    }

    /**
     * @return array<string, mixed>
     */
    public function precreate(string $outTradeNo, float $amount, string $subject, ?string $paymentType = null): array
    {
        $selectedPaymentType = $this->selectPaymentType($paymentType);
        // V1 与 V2 是两组不同接口：V1 走 mapi.php（MD5 单向签名），V2 走
        // /api/pay/create 且必带 timestamp、响应要验签（GorixPay 文档 4.1/4.2）。
        if ($this->signType === self::SIGN_TYPE_RSA) {
            return $this->precreateV2($outTradeNo, $amount, $subject, $selectedPaymentType);
        }

        $payload = [
            'pid' => $this->merchantId,
            'type' => $selectedPaymentType,
            'out_trade_no' => $outTradeNo,
            'notify_url' => $this->notifyUrl,
            'return_url' => $this->returnUrl,
            'name' => mb_substr(str_replace(['&', '='], ' ', $subject !== '' ? $subject : $outTradeNo), 0, 100),
            'money' => number_format($amount, 2, '.', ''),
            'clientip' => $this->resolveClientIp(),
            'device' => 'pc',
            'param' => $outTradeNo,
            'sign_type' => $this->signType,
        ];

        if ($this->siteName !== '') {
            $payload['sitename'] = $this->siteName;
        }

        $payload['sign'] = $this->sign($payload);
        $result = $this->request('post', $this->endpoint('mapi.php'), $payload);

        if (! $this->isSuccessCode($result['code'] ?? null)) {
            $this->recordFailure('precreate', (string) ($result['msg'] ?? '预下单失败'), $outTradeNo, $payload, $result);
            throw new BusinessException('GorixPay 预下单失败，请稍后重试');
        }

        $qrCode = $this->firstString($result, ['qrcode', 'img', 'payurl', 'urlscheme']);
        if ($qrCode === '') {
            $this->recordFailure('precreate', '预下单响应缺少支付链接', $outTradeNo, $payload, $result);
            throw new BusinessException('GorixPay 预下单响应异常，请联系管理员处理');
        }

        $this->recordSuccess('precreate', $outTradeNo, $payload, $result);

        return [
            'qr_code' => $qrCode,
            'out_trade_no' => $outTradeNo,
            'raw' => $result,
        ];
    }

    /**
     * V2 下单：POST /api/pay/create，商户私钥签名 + timestamp，响应用平台公钥验签。
     *
     * 响应必须验签：pay_info 决定用户被导去哪个收银台，不验签等于把跳转地址交给
     * 任何能伪造响应的一方（文档 2.3：平台响应由平台私钥签名）。
     *
     * @return array<string, mixed>
     */
    private function precreateV2(string $outTradeNo, float $amount, string $subject, string $selectedPaymentType): array
    {
        $payload = [
            'pid' => $this->merchantId,
            'type' => $selectedPaymentType,
            // web = 跳平台收银台；文档 4.2 的 method 取值之一
            'method' => 'web',
            'out_trade_no' => $outTradeNo,
            'notify_url' => $this->notifyUrl,
            'return_url' => $this->returnUrl,
            'name' => mb_substr(str_replace(['&', '='], ' ', $subject !== '' ? $subject : $outTradeNo), 0, 100),
            'money' => number_format($amount, 2, '.', ''),
            'clientip' => $this->resolveClientIp(),
            'param' => $outTradeNo,
            // V2 必填，平台允许 ±300 秒漂移
            'timestamp' => (string) time(),
            'sign_type' => self::SIGN_TYPE_RSA,
        ];

        $payload['sign'] = $this->sign($payload);
        $result = $this->request('post', $this->endpoint('api/pay/create'), $payload);

        if (! $this->verifyV2Response($result)) {
            $this->recordFailure('precreate', 'V2 下单响应验签失败', $outTradeNo, $payload, $result);
            throw new BusinessException('GorixPay 下单响应验签失败，请联系管理员');
        }

        if (! $this->isSuccessCode($result['code'] ?? null)) {
            $this->recordFailure('precreate', (string) ($result['msg'] ?? '预下单失败'), $outTradeNo, $payload, $result);
            throw new BusinessException('GorixPay 预下单失败，请稍后重试');
        }

        $qrCode = $this->firstString($result, ['pay_info', 'qrcode', 'img', 'payurl', 'urlscheme']);
        if ($qrCode === '' && is_array($result['pay_info'] ?? null)) {
            // pay_type 不是 jump/qrcode/urlscheme 时，pay_info 是对象而非 URL 字符串
            $qrCode = $this->firstString((array) $result['pay_info'], ['url', 'pay_url', 'jump_url', 'qrcode']);
        }

        if ($qrCode === '') {
            $this->recordFailure('precreate', '预下单响应缺少支付链接', $outTradeNo, $payload, $result);
            throw new BusinessException('GorixPay 预下单响应异常，请联系管理员处理');
        }

        $this->recordSuccess('precreate', $outTradeNo, $payload, $result);

        return [
            'qr_code' => $qrCode,
            'out_trade_no' => $outTradeNo,
            'raw' => $result,
        ];
    }

    /**
     * 只报告「本渠道支持哪些上游支付类型」，不拼渠道名。
     *
     * 用户端展示名与图标由支付方式展示目录（`payment_methods`）决定，
     * 这里拼「GorixPay - 支付宝」会直接把服务商名字泄漏给用户。
     * `upstream_label` 保留给管理端与日志，用户端不渲染。
     *
     * @return array<int, array<string, string>>
     */
    public function paymentOptions(): array
    {
        return collect($this->paymentTypes)
            ->map(fn (string $paymentType): array => [
                'key' => PaymentGatewayCode::GORIXPAY,
                'name' => '',
                'label' => self::PAYMENT_TYPE_LABELS[$paymentType],
                'option_key' => PaymentGatewayCode::GORIXPAY.':'.$paymentType,
                'payment_type' => $paymentType,
                'upstream_label' => self::PAYMENT_TYPE_LABELS[$paymentType],
            ])
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function query(string $outTradeNo): array
    {
        if ($this->signType === self::SIGN_TYPE_RSA) {
            return $this->queryV2($outTradeNo);
        }

        $payload = [
            'act' => 'order',
            'pid' => $this->merchantId,
            'out_trade_no' => $outTradeNo,
        ];
        $payload = $this->withApiCredentials($payload);

        $result = $this->request('get', $this->endpoint('api.php'), $payload);

        if ((string) ($result['code'] ?? '') !== '1') {
            $this->recordFailure('query', (string) ($result['msg'] ?? '订单查询失败'), $outTradeNo, $payload, $result);
            throw new BusinessException('GorixPay 订单查询失败，请稍后重试');
        }

        $tradeStatus = (int) ($result['status'] ?? 0) === 1 ? 'TRADE_SUCCESS' : 'WAIT_BUYER_PAY';

        return [
            'trade_status' => $tradeStatus,
            'trade_no' => (string) ($result['trade_no'] ?? ''),
            'out_trade_no' => (string) ($result['out_trade_no'] ?? $outTradeNo),
            'total_amount' => number_format((float) ($result['money'] ?? 0), 2, '.', ''),
            'raw' => $result,
        ];
    }

    /**
     * V2 查询：`POST /api/pay/query`，商户私钥签名 + timestamp，响应验签。
     *
     * `status` 是易支付数字状态：0 未支付、1 已支付、2 已关闭/失败（文档 4.3）。
     *
     * @return array<string, mixed>
     */
    private function queryV2(string $outTradeNo): array
    {
        $payload = [
            'pid' => $this->merchantId,
            'out_trade_no' => $outTradeNo,
            'timestamp' => (string) time(),
            'sign_type' => self::SIGN_TYPE_RSA,
        ];
        $payload['sign'] = $this->sign($payload);

        $result = $this->request('post', $this->endpoint('api/pay/query'), $payload);

        if (! $this->verifyV2Response($result)) {
            $this->recordFailure('query', 'V2 查询响应验签失败', $outTradeNo, $payload, $result);
            throw new BusinessException('GorixPay 订单查询响应验签失败，请联系管理员');
        }

        if (! $this->isSuccessCode($result['code'] ?? null)) {
            $this->recordFailure('query', (string) ($result['msg'] ?? '订单查询失败'), $outTradeNo, $payload, $result);
            throw new BusinessException('GorixPay 订单查询失败，请稍后重试');
        }

        $tradeStatus = (int) ($result['status'] ?? 0) === 1 ? 'TRADE_SUCCESS' : 'WAIT_BUYER_PAY';

        return [
            'trade_status' => $tradeStatus,
            'trade_no' => (string) ($result['trade_no'] ?? ''),
            'out_trade_no' => (string) ($result['out_trade_no'] ?? $outTradeNo),
            'total_amount' => number_format((float) ($result['money'] ?? 0), 2, '.', ''),
            'raw' => $result,
        ];
    }

    /**
     * 原路退款。按签名方式分派到 V1 或 V2 接口。
     *
     * V1（MD5）走 `api.php?act=refund`：无幂等键、只能「申请退款」不能查。
     * V2（RSA）走 `pay/refund`：带 `out_refund_no` 幂等，且可用 `pay/refundquery` 回查。
     *
     * 两者不是同一个接口，协议上也各只有一种签名方式，所以按 sign_type 分派即可，
     * 不需要额外的「接口版本」配置项。
     *
     * @return array<string, mixed>
     */
    public function refund(PaymentRefundRequest $request): array
    {
        $refund = $this->signType === self::SIGN_TYPE_RSA
            ? $this->refundV2($request)
            : $this->refundV1($request);

        return $refund['payload'];
    }

    /**
     * V1 退款：`api.php?act=refund`。
     *
     * 成功码是 `code=0`（易支付 V1 约定：0 成功、1 失败），与下单接口的
     * 「1 成功」正好相反——历史上这里按 `code!=='1'` 判断，把成功当成了失败。
     *
     * @return array{payload: array<string, mixed>, confirmed: bool}
     */
    private function refundV1(PaymentRefundRequest $request): array
    {
        $payload = [
            'act' => 'refund',
            'pid' => $this->merchantId,
            'out_trade_no' => $request->outTradeNo,
            'money' => number_format($request->refundAmount, 2, '.', ''),
        ];

        if ($request->tradeNo !== null && trim($request->tradeNo) !== '') {
            $payload['trade_no'] = trim($request->tradeNo);
        }
        $payload = $this->withApiCredentials($payload);

        $result = $this->request('post', $this->endpoint('api.php'), $payload);

        if (! $this->isRefundSuccessCode($result['code'] ?? null)) {
            $this->recordFailure('refund', (string) ($result['msg'] ?? '退款失败'), $request->outTradeNo, $payload, $result);
            throw new BusinessException('GorixPay 退款失败：'.((string) ($result['msg'] ?? '') ?: '请稍后重试'));
        }

        $this->recordSuccess('refund', $request->outTradeNo, $payload, $result);

        return [
            'confirmed' => $this->v1RefundConfirmed($request->outTradeNo),
            'payload' => [
                'trade_no' => (string) ($result['trade_no'] ?? $request->tradeNo ?? ''),
                'out_trade_no' => $request->outTradeNo,
                'refund_fee' => number_format($request->refundAmount, 2, '.', ''),
                'fund_change' => '',
                'gmt_refund_pay' => '',
                'raw' => $result,
            ],
        ];
    }

    /**
     * V2 退款：`pay/refund`，带 `out_refund_no` 幂等、`timestamp` 防重放、平台响应验签。
     *
     * 注意响应验签失败不能当成「退款失败」——钱可能已经退了。这里只记日志并标记
     * `verified=false`，由调用方通过 `refundquery` 对账，避免重复退款。
     *
     * @return array{payload: array<string, mixed>, confirmed: bool}
     */
    private function refundV2(PaymentRefundRequest $request): array
    {
        $payload = [
            'pid' => $this->merchantId,
            'money' => number_format($request->refundAmount, 2, '.', ''),
            'timestamp' => (string) time(),
            'sign_type' => self::SIGN_TYPE_RSA,
        ];

        if ($request->tradeNo !== null && trim($request->tradeNo) !== '') {
            $payload['trade_no'] = trim($request->tradeNo);
        } else {
            $payload['out_trade_no'] = $request->outTradeNo;
        }

        // 幂等键：同一笔退款重试必须复用同一个 out_refund_no，否则平台会当成两笔。
        $outRefundNo = trim((string) ($request->outRequestNo ?? ''));
        if ($outRefundNo !== '') {
            $payload['out_refund_no'] = mb_substr($outRefundNo, 0, 64);
        }

        $payload['sign'] = $this->sign($payload);

        $result = $this->request('post', $this->endpoint('api/pay/refund'), $payload);

        if (! $this->isRefundSuccessCode($result['code'] ?? null)) {
            $this->recordFailure('refund', (string) ($result['msg'] ?? '退款失败'), $request->outTradeNo, $payload, $result);
            throw new BusinessException('GorixPay 退款失败：'.((string) ($result['msg'] ?? '') ?: '请稍后重试'));
        }

        $verified = $this->verifyV2Response($result);
        if (! $verified) {
            Log::warning('[GorixPay] V2 退款响应验签失败，退款结果待对账', SensitiveDataSanitizer::sanitize([
                'out_trade_no' => $request->outTradeNo,
                'out_refund_no' => $outRefundNo,
                'response' => $result,
            ]));
        }

        $this->recordSuccess('refund', $request->outTradeNo, $payload, $result);

        $status = trim((string) ($result['status'] ?? ''));

        return [
            // V2 的 status 语义由平台定义：成功受理即认为已发起，钱到账与否交给 refundquery。
            'confirmed' => $verified && in_array($status, ['1', '2', 'success', 'SUCCESS'], true),
            'payload' => [
                'trade_no' => (string) ($result['trade_no'] ?? $request->tradeNo ?? ''),
                'out_trade_no' => $request->outTradeNo,
                'refund_fee' => number_format($request->refundAmount, 2, '.', ''),
                'refund_no' => (string) ($result['refund_no'] ?? ''),
                'out_request_no' => $outRefundNo,
                'fund_change' => '',
                'gmt_refund_pay' => '',
                'verified' => $verified,
                'raw' => $result,
            ],
        ];
    }

    /**
     * V2 退款状态回查：`pay/refundquery`。
     *
     * @return array<string, mixed>
     */
    public function refundQuery(string $outRefundNo, ?string $refundNo = null): array
    {
        $payload = [
            'pid' => $this->merchantId,
            'timestamp' => (string) time(),
            'sign_type' => self::SIGN_TYPE_RSA,
        ];

        if ($refundNo !== null && trim($refundNo) !== '') {
            $payload['refund_no'] = trim($refundNo);
        } else {
            $payload['out_refund_no'] = $outRefundNo;
        }

        $payload['sign'] = $this->sign($payload);

        $result = $this->request('post', $this->endpoint('api/pay/refundquery'), $payload);

        if (! $this->isRefundSuccessCode($result['code'] ?? null)) {
            $this->recordFailure('refund_query', (string) ($result['msg'] ?? '退款查询失败'), $outRefundNo, $payload, $result);
            throw new BusinessException('GorixPay 退款查询失败，请稍后重试');
        }

        return [
            'refund_no' => (string) ($result['refund_no'] ?? ''),
            'out_refund_no' => (string) ($result['out_refund_no'] ?? $outRefundNo),
            'trade_no' => (string) ($result['trade_no'] ?? ''),
            'out_trade_no' => (string) ($result['out_trade_no'] ?? ''),
            'money' => number_format((float) ($result['money'] ?? 0), 2, '.', ''),
            'status' => (string) ($result['status'] ?? ''),
            'verified' => $this->verifyV2Response($result),
            'raw' => $result,
        ];
    }

    /**
     * V1 退款是否已确认到账。
     *
     * V1 退款接口只表示「受理」，不保证钱已退。若上游支持订单查询，则用查询结果里的
     * 已退金额交叉验证；查询不可用时保守返回 false，由调用方按「已受理待确认」处理，
     * 而不是谎称已到账。
     */
    private function v1RefundConfirmed(string $outTradeNo): bool
    {
        try {
            $query = $this->query($outTradeNo);
        } catch (\Throwable) {
            return false;
        }

        $raw = is_array($query['raw'] ?? null) ? $query['raw'] : [];
        $refundMoney = (float) ($raw['refundmoney'] ?? $raw['refund_money'] ?? 0);

        return $refundMoney > 0;
    }

    /**
     * 退款类接口的成功码。易支付 V1 的 `act=refund` 与 V2 全部接口都以 `code=0` 表示成功，
     * 与下单接口 `code=1` 不同，两者不能共用同一个判断。
     */
    private function isRefundSuccessCode(mixed $code): bool
    {
        return in_array((string) ($code ?? ''), ['0', '200'], true);
    }

    /**
     * 校验 V2 响应签名。响应体是不带 `sign` 的 JSON 对象 + `sign`/`sign_type`/`timestamp`，
     * 待签名串规则与请求一致。
     *
     * @param  array<string, mixed>  $payload
     */
    private function verifyV2Response(array $payload): bool
    {
        if ($this->platformPublicKey === '') {
            return false;
        }

        $sign = trim((string) ($payload['sign'] ?? ''));
        if ($sign === '') {
            return false;
        }

        return $this->verifyRsaSignature($payload, $sign);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function verifyNotify(array $payload): bool
    {
        $sign = trim((string) ($payload['sign'] ?? ''));
        $signType = $this->normalizeSignType((string) ($payload['sign_type'] ?? $this->signType));

        if ($sign === '') {
            return false;
        }

        // 签名串无转义，带 & / = 的字段可被用来重新切分参数，必须先于验签拒绝
        if ($this->hasAmbiguousSignedField($payload)) {
            return false;
        }

        if ($signType === self::SIGN_TYPE_MD5) {
            return $this->merchantKey !== '' && hash_equals(strtolower($sign), $this->sign($payload, self::SIGN_TYPE_MD5));
        }

        return $this->platformPublicKey !== '' && $this->verifyRsaSignature($payload, $sign);
    }

    private function configString(string $key, string $default = ''): string
    {
        $value = $this->config[$key] ?? null;

        return trim((string) (($value !== null && $value !== '') ? $value : $default));
    }

    private function configBool(string $key, bool $default): bool
    {
        $value = $this->config[$key] ?? null;
        if ($value !== null && $value !== '') {
            return filter_var($value, FILTER_VALIDATE_BOOL);
        }

        return $default;
    }

    private function normalizeSignType(string $signType): string
    {
        $normalized = strtoupper(trim($signType));

        return in_array($normalized, self::SUPPORTED_SIGN_TYPES, true) ? $normalized : self::SIGN_TYPE_MD5;
    }

    /**
     * 把用户选的「协议版本」翻译成对内的签名方式：V1→MD5、V2→RSA，默认 V2。
     *
     * 刻意不让 version 决定验签方向：GorixPay 文档第 5 节写明，商户一旦在平台
     * 生成 V2 RSA 密钥，后续异步通知会自动切成 `sign_type=RSA`。所以
     * verifyNotify 仍按通知自带的 sign_type 分派，version 只管「我们怎么签」。
     * 非法值或空值一律回落到 V2——V2 有双向签名与时间戳，是更安全的一侧。
     */
    private function resolveSignTypeByVersion(): string
    {
        $version = strtoupper(trim($this->configString('version', self::VERSION_V2)));

        return $version === self::VERSION_V1 ? self::SIGN_TYPE_MD5 : self::SIGN_TYPE_RSA;
    }

    private function hasSigningCredentials(): bool
    {
        if ($this->signType === self::SIGN_TYPE_MD5) {
            return $this->merchantKey !== '';
        }

        return $this->merchantPrivateKey !== '' && $this->platformPublicKey !== '';
    }

    /**
     * @return array<int, string>
     */
    private function resolvePaymentTypes(): array
    {
        if (array_key_exists('payment_types', $this->config)) {
            return $this->normalizePaymentTypes($this->config['payment_types']);
        }

        $legacyPaymentType = $this->normalizePaymentType($this->configString('payment_type', 'alipay'));

        return $legacyPaymentType !== null ? [$legacyPaymentType] : ['alipay'];
    }

    /**
     * @return array<int, string>
     */
    private function normalizePaymentTypes(mixed $value): array
    {
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            $value = is_array($decoded) ? $decoded : explode(',', $value);
        }

        if (! is_array($value)) {
            return [];
        }

        return collect($value)
            ->map(fn ($item): ?string => $this->normalizePaymentType((string) $item))
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    private function selectPaymentType(?string $paymentType): string
    {
        $requestedPaymentType = $this->normalizePaymentType((string) $paymentType);
        if ($requestedPaymentType !== null) {
            if (in_array($requestedPaymentType, $this->paymentTypes, true)) {
                return $requestedPaymentType;
            }

            throw new BusinessException('当前 GorixPay 未启用该支付方式');
        }

        $selectedPaymentType = $this->paymentTypes[0] ?? null;
        if ($selectedPaymentType !== null) {
            return $selectedPaymentType;
        }

        throw new BusinessException('当前 GorixPay 未配置可用支付方式');
    }

    private function normalizePaymentType(string $paymentType): ?string
    {
        $normalized = strtolower(trim($paymentType));

        return array_key_exists($normalized, self::PAYMENT_TYPE_LABELS) ? $normalized : null;
    }

    private function resolveNotifyUrl(): string
    {
        $baseUrl = trim((string) config('app.url', ''));

        return $baseUrl !== '' ? rtrim($baseUrl, '/').'/api/v2/client/payment/notify/'.PaymentGatewayCode::GORIXPAY : '';
    }

    private function resolveReturnUrl(): string
    {
        $baseUrl = trim((string) config('app.client_console_url', ''));
        if ($baseUrl === '') {
            $baseUrl = trim((string) config('app.frontend_url', ''));
        }
        if ($baseUrl === '') {
            $baseUrl = trim((string) config('app.url', ''));
        }

        return $baseUrl !== '' ? rtrim($baseUrl, '/').'/client/recharge' : '';
    }

    private function resolveSiteName(): string
    {
        return mb_substr(trim((string) config('app.name', '图拉云')), 0, 50);
    }

    private function resolveApiBaseUrl(): string
    {
        $apiEndpoint = $this->configString('api_endpoint', $this->configString('api_base_url'));
        if ($apiEndpoint === '') {
            return '';
        }

        $parts = parse_url($apiEndpoint);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = trim((string) ($parts['host'] ?? ''));
        if (! in_array($scheme, ['http', 'https'], true) || $host === '') {
            return '';
        }

        return rtrim($apiEndpoint, '/');
    }

    private function resolveClientIp(): string
    {
        try {
            $ip = request()->ip();
        } catch (\Throwable) {
            $ip = null;
        }

        return trim((string) $ip) !== '' ? trim((string) $ip) : '127.0.0.1';
    }

    private function endpoint(string $path): string
    {
        if (preg_match('#/[^/]+\.php$#i', $this->apiBaseUrl) === 1) {
            // V2 的 `/api/pay/refund` 与 `api.php?s=pay/refund` 等价。若商户填的是
            // 具体 php 文件地址，多级路径要降级成 `?s=` 形式，否则会拼出
            // `.../api.php/pay/refund` 这种 404 地址。
            if (str_starts_with($path, 'api/') && substr_count($path, '/') >= 2) {
                $method = substr($path, 4);
                $base = preg_replace('#/[^/]+$#', '/api.php', $this->apiBaseUrl) ?: $this->apiBaseUrl;

                return $base.'?s='.$method;
            }

            return preg_replace('#/[^/]+$#', '/'.ltrim($path, '/'), $this->apiBaseUrl) ?: $this->apiBaseUrl;
        }

        return $this->apiBaseUrl.'/'.ltrim($path, '/');
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function request(string $method, string $url, array $payload): array
    {
        try {
            $response = $method === 'get'
                ? $this->buildHttpClient()->get($url, $payload)
                : $this->buildHttpClient()->post($url, $payload);
        } catch (ConnectionException $exception) {
            Log::error('[GorixPay] 网关请求失败', [
                'url' => $url,
                'message' => $exception->getMessage(),
                'exception' => $exception::class,
            ]);

            throw new BusinessException('GorixPay 网关暂时不可用，请稍后重试', 42200, 422);
        }

        $result = $response->json();
        if (! is_array($result)) {
            $result = json_decode($response->body(), true);
        }

        if (! is_array($result)) {
            Log::error('[GorixPay] 响应解析失败', [
                'http_status' => $response->status(),
                'body' => mb_substr($response->body(), 0, 500),
            ]);

            throw new BusinessException('GorixPay 响应异常，请稍后重试', 42200, 422);
        }

        Log::info('[GorixPay] 网关响应', SensitiveDataSanitizer::sanitize([
            'url' => $url,
            'method' => $method,
            'out_trade_no' => (string) ($payload['out_trade_no'] ?? ''),
            'response' => $result,
        ]));

        return $result;
    }

    private function isSuccessCode(mixed $code): bool
    {
        // V1 下单接口以 1（部分实现用 200）表示成功，V2 全部接口以 0 表示成功。
        // 退款类接口在 V1/V2 下都是 0，由 isRefundSuccessCode 单独判定。
        $allowed = $this->signType === self::SIGN_TYPE_RSA ? ['0'] : ['1', '200'];

        return in_array((string) $code, $allowed, true);
    }

    private function buildHttpClient(): PendingRequest
    {
        return Http::asForm()
            ->withOptions(['verify' => true])
            ->timeout(15)
            ->retry(1, 200);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function withApiCredentials(array $payload): array
    {
        if ($this->merchantKey !== '') {
            $payload['key'] = $this->merchantKey;
        }

        if ($this->signType === self::SIGN_TYPE_RSA) {
            $payload['sign_type'] = $this->signType;
            $payload['sign'] = $this->sign($payload);
        }

        return $payload;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function sign(array $payload, ?string $signType = null): string
    {
        $selectedSignType = $this->normalizeSignType($signType ?? (string) ($payload['sign_type'] ?? $this->signType));
        $content = $this->canonicalString($payload);

        return $selectedSignType === self::SIGN_TYPE_RSA
            ? $this->signRsa($content)
            : md5($content.$this->merchantKey);
    }

    private function signRsa(string $content): string
    {
        $privateKey = openssl_pkey_get_private($this->normalizePrivateKey($this->merchantPrivateKey));
        if ($privateKey === false) {
            throw new BusinessException('GorixPay RSA 商户私钥无效');
        }

        $signature = '';
        $signed = openssl_sign($content, $signature, $privateKey, OPENSSL_ALGO_SHA256);
        if (! $signed) {
            throw new BusinessException('GorixPay RSA 签名失败');
        }

        return base64_encode($signature);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function verifyRsaSignature(array $payload, string $sign): bool
    {
        $publicKey = openssl_pkey_get_public($this->normalizePublicKey($this->platformPublicKey));
        if ($publicKey === false) {
            return false;
        }

        $decodedSign = base64_decode($sign, true);
        if ($decodedSign === false) {
            return false;
        }

        return openssl_verify($this->canonicalString($payload), $decodedSign, $publicKey, OPENSSL_ALGO_SHA256) === 1;
    }

    private function normalizePrivateKey(string $key): string
    {
        $key = trim($key);
        if ($key === '' || str_contains($key, '-----BEGIN')) {
            return $key;
        }

        return "-----BEGIN PRIVATE KEY-----\n".chunk_split($key, 64, "\n").'-----END PRIVATE KEY-----';
    }

    private function normalizePublicKey(string $key): string
    {
        $key = trim($key);
        if ($key === '' || str_contains($key, '-----BEGIN')) {
            return $key;
        }

        return "-----BEGIN PUBLIC KEY-----\n".chunk_split($key, 64, "\n").'-----END PUBLIC KEY-----';
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function canonicalString(array $payload): string
    {
        unset($payload['sign'], $payload['sign_type']);
        ksort($payload, SORT_STRING);

        $pairs = [];
        foreach ($payload as $key => $value) {
            if ($value === null || $value === '' || is_array($value) || is_object($value)) {
                continue;
            }

            $pairs[] = $key.'='.(string) $value;
        }

        return implode('&', $pairs);
    }

    /**
     * 通知验签串是 `k=v&k=v` 直接拼接、不做转义，所以任何参与签名的键或值里只要带 `&` 或 `=`，
     * 同一条签名串就能被重新切分成另一组参数（例如把 param 改成 `x&pid=10001`，再删掉 pid，
     * 签名串字节不变）。RSA 模式下平台公钥对平台上的所有商户通用，这会让同平台另一个商户的
     * 合法回调被改写成本站的回调。出现这类字符的通知一律按验签失败处理。
     *
     * @param  array<string, mixed>  $payload
     */
    private function hasAmbiguousSignedField(array $payload): bool
    {
        unset($payload['sign'], $payload['sign_type']);

        foreach ($payload as $key => $value) {
            // 空值在 canonicalString() 里同样被跳过，保持原有语义
            if ($value === null || $value === '') {
                continue;
            }

            // 签名字段必须是标量：数组/对象不被签名串覆盖，却会被下游当标量消费，一律拒绝
            if (is_array($value) || is_object($value)) {
                return true;
            }

            if (preg_match('/[&=]/', (string) $key) === 1 || preg_match('/[&=]/', (string) $value) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<int, string>  $keys
     */
    private function firstString(array $payload, array $keys): string
    {
        foreach ($keys as $key) {
            $value = trim((string) ($payload[$key] ?? ''));
            if ($value !== '') {
                return $value;
            }
        }

        return '';
    }

    /**
     * @param  array<string, mixed>  $requestData
     * @param  array<string, mixed>  $responseData
     */
    private function recordSuccess(string $action, string $outTradeNo, array $requestData, array $responseData): void
    {
        if (! DatabaseSchema::hasTable('gateway_logs')) {
            return;
        }

        app(GatewayLogService::class)->recordSuccess(
            gateway: PaymentGatewayCode::GORIXPAY,
            action: $action,
            outTradeNo: $outTradeNo,
            tradeNo: (string) ($responseData['trade_no'] ?? ''),
            requestData: $this->sanitizeGatewayRequestData($requestData),
            responseData: $responseData,
        );
    }

    /**
     * @param  array<string, mixed>  $requestData
     * @param  array<string, mixed>  $responseData
     */
    private function recordFailure(string $action, string $message, string $outTradeNo, array $requestData, array $responseData): void
    {
        if (! DatabaseSchema::hasTable('gateway_logs')) {
            return;
        }

        app(GatewayLogService::class)->recordFailure(
            gateway: PaymentGatewayCode::GORIXPAY,
            action: $action,
            errorMsg: $message,
            outTradeNo: $outTradeNo,
            requestData: $this->sanitizeGatewayRequestData($requestData),
            responseData: $responseData,
        );
    }

    /**
     * 易支付查询/退款 API 的商户密钥字段名就是 key，通用脱敏器不会把普通 key
     * 全局视为敏感字段，这里在插件边界显式遮蔽。
     *
     * @param  array<string, mixed>  $requestData
     * @return array<string, mixed>
     */
    private function sanitizeGatewayRequestData(array $requestData): array
    {
        $sanitized = SensitiveDataSanitizer::sanitize($requestData);
        if (! is_array($sanitized)) {
            return [];
        }

        if (array_key_exists('key', $sanitized) && trim((string) $sanitized['key']) !== '') {
            $sanitized['key'] = '[REDACTED]';
        }

        return $sanitized;
    }
}
