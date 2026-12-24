<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\Integrations\Plugins\PluginFileLoader;
use App\Services\Integrations\Plugins\PluginScanner;
use Tests\TestCase;
use TuraIDC\Plugins\Gateways\AliPay\Lib\AlipayClient;

/**
 * 支付宝当面付异步通知验签的「签名串歧义」护栏。
 *
 * 支付宝的待签名串是 urldecode(http_build_query($params))：键或值里带 & / =
 * 就能让同一串签名被重新切分成另一组参数（同平台其他商户的合法回调可被改写
 * 成指向本站账单）；数组/对象不被签名串覆盖却会被下游当标量消费。两类都必须拒。
 */
class AlipayNotifyAmbiguityTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $manifest = app(PluginScanner::class)->requireManifest('payment', 'ali_pay');
        app(PluginFileLoader::class)->ensureLoaded($manifest);
    }

    /**
     * @return array{private_key:string, public_key:string}
     */
    private function rsaKeyPair(): array
    {
        $configPath = tempnam(sys_get_temp_dir(), 'turaidc-openssl-');
        $config = "[req]\ndistinguished_name=req_distinguished_name\n[req_distinguished_name]\n";
        file_put_contents($configPath, $config);

        try {
            $key = openssl_pkey_new([
                'config' => $configPath,
                'private_key_bits' => 2048,
                'private_key_type' => OPENSSL_KEYTYPE_RSA,
            ]);
            openssl_pkey_export($key, $privateKey, null, ['config' => $configPath]);
            $details = openssl_pkey_get_details($key);

            // AlipayClient 的配置口径是纯 base64 公钥体（它会自己补 PEM 头）
            $rawPublicKey = preg_replace('/-----[^-]+-----|\s+/', '', (string) $details['key']);

            return ['private_key' => $privateKey, 'public_key' => (string) $rawPublicKey];
        } finally {
            if (is_file($configPath)) {
                unlink($configPath);
            }
        }
    }

    private function sign(array $payload, string $privateKey): string
    {
        $params = $payload;
        unset($params['sign'], $params['sign_type']);
        ksort($params);
        $pairs = [];
        foreach ($params as $key => $value) {
            if ($value === null || $value === '' || is_array($value) || is_object($value)) {
                continue;
            }
            $pairs[] = $key.'='.(string) $value;
        }
        openssl_sign(urldecode(http_build_query($params)), $signature, $privateKey, OPENSSL_ALGO_SHA256);

        return base64_encode($signature);
    }

    public function test_valid_rsa_notify_verifies_and_ambiguous_fields_are_rejected(): void
    {
        $keys = $this->rsaKeyPair();
        $client = new AlipayClient([
            'alipay_app_id' => '2026000000000001',
            'alipay_public_key' => $keys['public_key'],
        ]);

        $payload = [
            'app_id' => '2026000000000001',
            'out_trade_no' => 'PAY202612240001',
            'trade_no' => 'ALI202612240001',
            'trade_status' => 'TRADE_SUCCESS',
            'total_amount' => '12.30',
            'sign_type' => 'RSA2',
        ];
        $payload['sign'] = $this->sign($payload, $keys['private_key']);

        $this->assertTrue($client->verifyNotify($payload), '合法签名必须通过');

        // 把 pid 风格的值塞进相邻字段：签名串字节不变（同平台另一商户的合法回调被改写）
        $forged = $payload;
        $forged['app_id'] = '2026000000000001&x=1';
        $this->assertFalse($client->verifyNotify($forged), '值里带 & 的字段必须拒绝');

        $withArray = $payload;
        $withArray['total_amount'] = ['12.30'];
        $this->assertFalse($client->verifyNotify($withArray), '数组字段必须拒绝');
    }
}
