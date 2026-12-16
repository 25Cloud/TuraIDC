<?php

declare(strict_types=1);

namespace TuraIDC\Plugins\Gateways\WechatPay\Lib;

use App\Exceptions\BusinessException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * 微信支付 V3 客户端（JSAPI / Native / H5 共用）。
 *
 * 为什么用 V3 而不是 V2：V2 用 MD5/HMAC 签名、XML 报文，官方已停止新增商户；
 * V3 用 SHA256-RSA2048 + JSON + AES-256-GCM 回调加密，是新商户唯一可选。
 *
 * V3 的四个易错点，每一个都会导致「签名不通过」且报错信息极难定位：
 *
 * 1. **签名串必须精确**：`HTTP方法\nURL\n时间戳\n随机串\n报文主体\n`
 *    每行以 \n 结尾（含最后一行），URL 必须带 query string 且不做 URL 编码。
 *
 * 2. **Authorization 头格式固定**：
 *    `WECHATPAY2-SHA256-RSA2048 mchid="...",nonce_str="...",signature="...",timestamp="...",serial_no="..."`
 *
 * 3. **回调验签用平台证书公钥**，不是商户私钥；且必须先解密 resource
 *    （AES-256-GCM，key 为 APIv3 密钥）。
 *
 * 4. **金额单位是分**（整数），不是元。项目内部一律用分，避免浮点。
 */
class WechatPayClient
{
    /** 平台证书缓存 key 前缀 */
    private const CERT_CACHE_PREFIX = 'wechat_pay:platform_cert:';

    /** 平台证书缓存时长（秒）：微信建议 12 小时轮换检查 */
    private const CERT_CACHE_TTL = 43200;

    private string $appId;

    private string $mchId;

    private string $serialNo;

    private string $privateKey;

    private string $apiV3Key;

    private string $platformCert;

    private string $notifyUrl;

    private string $gateway;

    private bool $enabled;

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(private readonly array $config = [])
    {
        $this->appId = $this->configString('app_id');
        $this->mchId = $this->configString('mch_id');
        $this->serialNo = $this->configString('serial_no');
        $this->privateKey = $this->normalizePem($this->configString('private_key'));
        $this->apiV3Key = $this->configString('api_v3_key');
        $this->platformCert = $this->normalizePem($this->configString('platform_cert'));
        $this->gateway = rtrim($this->configString('gateway') ?: 'https://api.mch.weixin.qq.com', '/');
        $this->notifyUrl = $this->resolveNotifyUrl();
        $this->enabled = $this->configBool('wechat_pay_enabled');
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    /**
     * 商户号校验：回调里带 mchid，必须与配置一致。
     *
     * 不校验的话，攻击者可以拿自己的商户号伪造回调（虽然还有验签，
     * 但多一道校验成本极低）。
     */
    public function matchesMerchantId(?string $merchantId): bool
    {
        if ($merchantId === null || trim($merchantId) === '') {
            return false;
        }

        return trim($merchantId) === $this->mchId;
    }

    /**
     * 创建支付订单（Native 扫码）。
     *
     * Native 是 PC 端最通用的方式：返回二维码链接，前端渲染成二维码。
     * JSAPI 需要 openid，H5 需要特定场景，第一版先做 Native。
     *
     * @return array{code_url: string, out_trade_no: string}
     */
    public function nativePay(string $outTradeNo, int $amountCents, string $description, ?string $expireAt = null): array
    {
        $this->assertConfigured();

        $payload = [
            'appid' => $this->appId,
            'mchid' => $this->mchId,
            'description' => mb_substr($description, 0, 127),
            'out_trade_no' => $outTradeNo,
            'notify_url' => $this->notifyUrl,
            'amount' => [
                // 微信要求整数分，这里不做任何浮点转换
                'total' => $amountCents,
                'currency' => 'CNY',
            ],
        ];

        if ($expireAt !== null && $expireAt !== '') {
            $payload['time_expire'] = $expireAt;
        }

        $response = $this->request('POST', '/v3/pay/transactions/native', $payload);

        $codeUrl = (string) ($response['code_url'] ?? '');
        if ($codeUrl === '') {
            throw new BusinessException('微信支付下单失败：未返回支付二维码');
        }

        return [
            'code_url' => $codeUrl,
            'out_trade_no' => $outTradeNo,
        ];
    }

    /**
     * 查询订单。
     *
     * @return array<string, mixed>
     */
    public function query(string $outTradeNo): array
    {
        $this->assertConfigured();

        return $this->request('GET', '/v3/pay/transactions/out-trade-no/'.rawurlencode($outTradeNo).'?mchid='.$this->mchId);
    }

    /**
     * 申请退款。
     *
     * @return array<string, mixed>
     */
    public function refund(string $outTradeNo, int $refundCents, int $totalCents, string $reason, string $outRefundNo): array
    {
        $this->assertConfigured();

        return $this->request('POST', '/v3/refund/domestic/refunds', [
            'out_trade_no' => $outTradeNo,
            'out_refund_no' => $outRefundNo,
            'reason' => mb_substr($reason, 0, 80),
            'amount' => [
                'refund' => $refundCents,
                'total' => $totalCents,
                'currency' => 'CNY',
            ],
        ]);
    }

    /**
     * 验证回调签名。
     *
     * 微信回调带三个签名相关头：Wechatpay-Timestamp / Wechatpay-Nonce / Wechatpay-Signature。
     * 验签串为：`时间戳\n随机串\n报文主体\n`
     *
     * 注意：这里的报文主体必须是**原始 body 字符串**，不能是 json_decode 后重新编码的
     * ——重新编码会改变空格与转义，签名必然不通过。
     *
     * @param  array<string, string>  $headers  已小写化的头
     */
    public function verifyNotify(array $headers, string $rawBody): bool
    {
        if ($this->platformCert === '') {
            Log::warning('[微信支付] 未配置平台证书，无法验签，拒绝该回调');

            return false;
        }

        $timestamp = (string) ($headers['wechatpay-timestamp'] ?? '');
        $nonce = (string) ($headers['wechatpay-nonce'] ?? '');
        $signature = (string) ($headers['wechatpay-signature'] ?? '');

        if ($timestamp === '' || $nonce === '' || $signature === '') {
            return false;
        }

        // 时间戳容差 5 分钟：防重放。微信官方要求校验。
        if (abs(time() - (int) $timestamp) > 300) {
            Log::warning('[微信支付] 回调时间戳超出容差，可能为重放', ['timestamp' => $timestamp]);

            return false;
        }

        $message = $timestamp."\n".$nonce."\n".$rawBody."\n";
        $publicKey = openssl_pkey_get_public($this->platformCert);
        if ($publicKey === false) {
            Log::error('[微信支付] 平台证书解析失败');

            return false;
        }

        $decoded = base64_decode($signature, true);
        if ($decoded === false) {
            return false;
        }

        $verified = openssl_verify($message, $decoded, $publicKey, OPENSSL_ALGO_SHA256);

        return $verified === 1;
    }

    /**
     * 解密回调中的 resource 字段。
     *
     * 微信 V3 回调的订单信息是加密的（AES-256-GCM），key 为 APIv3 密钥。
     * 不做解密只能拿到密文，无法判断金额与商户号。
     *
     * @param  array<string, mixed>  $resource
     * @return array<string, mixed>
     */
    public function decryptResource(array $resource): array
    {
        $ciphertext = (string) ($resource['ciphertext'] ?? '');
        $nonce = (string) ($resource['nonce'] ?? '');
        $associatedData = (string) ($resource['associated_data'] ?? '');

        if ($ciphertext === '' || $nonce === '' || $this->apiV3Key === '') {
            throw new BusinessException('微信支付回调缺少解密参数');
        }

        $cipherRaw = base64_decode($ciphertext, true);
        if ($cipherRaw === false) {
            throw new BusinessException('微信支付回调密文格式错误');
        }

        // GCM 模式下密文尾部 16 字节是 auth tag
        $tagLength = 16;
        if (strlen($cipherRaw) <= $tagLength) {
            throw new BusinessException('微信支付回调解密失败：密文过短');
        }

        $tag = substr($cipherRaw, -$tagLength);
        $cipher = substr($cipherRaw, 0, -$tagLength);

        $plain = openssl_decrypt(
            $cipher,
            'aes-256-gcm',
            $this->apiV3Key,
            OPENSSL_RAW_DATA,
            $nonce,
            $tag,
            $associatedData
        );

        if ($plain === false) {
            throw new BusinessException('微信支付回调解密失败：请检查 APIv3 密钥是否正确');
        }

        $decoded = json_decode($plain, true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * 发起 V3 请求。
     *
     * @param  array<string, mixed>|null  $payload
     * @return array<string, mixed>
     */
    private function request(string $method, string $path, ?array $payload = null): array
    {
        $body = $payload === null ? '' : (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $headers = [
            'Accept' => 'application/json',
            'Content-Type' => 'application/json',
            'Authorization' => $this->buildAuthorization($method, $path, $body),
        ];

        try {
            $request = Http::timeout(30)->withHeaders($headers);

            $response = $method === 'GET'
                ? $request->get($this->gateway.$path)
                : $request->withBody($body, 'application/json')->send($method, $this->gateway.$path);
        } catch (\Throwable $exception) {
            Log::error('[微信支付] 请求异常', [
                'path' => $path,
                'message' => $exception->getMessage(),
            ]);

            throw new BusinessException('微信支付接口请求失败：'.$exception->getMessage());
        }

        $decoded = json_decode((string) $response->body(), true);
        $decoded = is_array($decoded) ? $decoded : [];

        if (! $response->successful()) {
            $message = (string) ($decoded['message'] ?? $response->body());

            Log::warning('[微信支付] 接口返回失败', [
                'path' => $path,
                'status' => $response->status(),
                'code' => (string) ($decoded['code'] ?? ''),
                'message' => $message,
            ]);

            throw new BusinessException('微信支付接口错误：'.$message);
        }

        return $decoded;
    }

    /**
     * 构造 Authorization 头。
     *
     * 签名串格式：`HTTP方法\nURL\n时间戳\n随机串\n报文主体\n`
     * URL 必须包含 query string（如 `?mchid=xxx`），且不做 URL 编码。
     */
    private function buildAuthorization(string $method, string $path, string $body): string
    {
        $timestamp = (string) time();
        $nonce = bin2hex(random_bytes(16));

        $message = $method."\n".$path."\n".$timestamp."\n".$nonce."\n".$body."\n";

        $privateKey = openssl_pkey_get_private($this->privateKey);
        if ($privateKey === false) {
            throw new BusinessException('微信支付商户私钥格式错误，请检查是否完整粘贴 PEM 内容');
        }

        $signature = '';
        if (! openssl_sign($message, $signature, $privateKey, OPENSSL_ALGO_SHA256)) {
            throw new BusinessException('微信支付请求签名失败');
        }

        return sprintf(
            'WECHATPAY2-SHA256-RSA2048 mchid="%s",nonce_str="%s",signature="%s",timestamp="%s",serial_no="%s"',
            $this->mchId,
            $nonce,
            base64_encode($signature),
            $timestamp,
            $this->serialNo
        );
    }

    /**
     * 回调 URL：必须指向后端 API。
     *
     * 与支付宝同理，微信服务器直接 POST 到后端，前端域名没有这个路由。
     */
    private function resolveNotifyUrl(): string
    {
        $explicit = $this->configString('notify_url');
        if ($explicit !== '') {
            return $explicit;
        }

        $base = rtrim((string) config('app.url', ''), '/');

        return $base.'/api/v2/client/payment/wechat/notify';
    }

    private function assertConfigured(): void
    {
        if (! $this->enabled) {
            throw new BusinessException('微信支付未启用');
        }

        $missing = [];
        if ($this->appId === '') {
            $missing[] = 'AppID';
        }
        if ($this->mchId === '') {
            $missing[] = '商户号';
        }
        if ($this->serialNo === '') {
            $missing[] = '证书序列号';
        }
        if ($this->privateKey === '') {
            $missing[] = '商户私钥';
        }
        if ($this->apiV3Key === '') {
            $missing[] = 'APIv3 密钥';
        }

        if ($missing !== []) {
            throw new BusinessException('微信支付配置不完整，缺少：'.implode('、', $missing));
        }
    }

    /**
     * 归一化 PEM：用户常从网页复制时丢掉换行或带多余空格。
     *
     * 私钥不归一化的话 openssl 会直接失败，而报错只说"格式错误"，
     * 用户根本不知道是换行问题。
     */
    private function normalizePem(string $pem): string
    {
        $pem = trim($pem);
        if ($pem === '') {
            return '';
        }

        // 已有正确换行则原样返回
        if (str_contains($pem, "\n")) {
            return $pem;
        }

        // 单行 PEM（换行被吃掉）：在 header/footer 后补换行，body 每 64 字符折行
        $pem = str_replace(['-----BEGIN PRIVATE KEY-----', '-----BEGIN PUBLIC KEY-----', '-----BEGIN CERTIFICATE-----'], [
            "-----BEGIN PRIVATE KEY-----\n",
            "-----BEGIN PUBLIC KEY-----\n",
            "-----BEGIN CERTIFICATE-----\n",
        ], $pem);

        $pem = str_replace(['-----END PRIVATE KEY-----', '-----END PUBLIC KEY-----', '-----END CERTIFICATE-----'], [
            "\n-----END PRIVATE KEY-----",
            "\n-----END PUBLIC KEY-----",
            "\n-----END CERTIFICATE-----",
        ], $pem);

        return trim($pem);
    }

    private function configString(string $key): string
    {
        return trim((string) ($this->config[$key] ?? ''));
    }

    private function configBool(string $key): bool
    {
        return in_array($this->config[$key] ?? false, [true, 1, '1', 'true', 'on'], true);
    }
}
