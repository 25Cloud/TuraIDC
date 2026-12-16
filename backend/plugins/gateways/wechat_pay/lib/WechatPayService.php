<?php

declare(strict_types=1);

namespace TuraIDC\Plugins\Gateways\WechatPay\Lib;

/**
 * 微信支付插件服务：把平台统一的 action 协议映射到 V3 客户端。
 *
 * action 命名与 ali_pay / epay 保持一致，平台侧不需要为微信支付写特例分支。
 */
class WechatPayService
{
    public function key(): string
    {
        return 'wechat';
    }

    public function name(): string
    {
        return '微信支付';
    }

    /**
     * @param  array<string, mixed>  $request
     * @return array{success: bool, action: string, message?: string, data: array<string, mixed>}
     */
    public function execute(array $request): array
    {
        $action = trim((string) ($request['action'] ?? ''));
        $payload = is_array($request['payload'] ?? null) ? $request['payload'] : [];
        $config = is_array($request['config'] ?? null) ? $request['config'] : [];
        $client = new WechatPayClient($config);

        return match ($action) {
            'payment.is_enabled' => $this->success($action, [
                'enabled' => $client->isEnabled(),
            ]),
            'payment.matches_merchant' => $this->success($action, [
                'matched' => $client->matchesMerchantId(isset($payload['merchant_id']) ? (string) $payload['merchant_id'] : null),
            ]),
            'payment.native' => $this->success($action, $client->nativePay(
                outTradeNo: (string) ($payload['out_trade_no'] ?? ''),
                amountCents: (int) ($payload['amount_cents'] ?? 0),
                description: (string) ($payload['subject'] ?? ''),
                expireAt: isset($payload['expire_at']) ? (string) $payload['expire_at'] : null,
            )),
            'payment.query' => $this->success($action, $client->query(
                (string) ($payload['out_trade_no'] ?? '')
            )),
            'payment.refund' => $this->success($action, $client->refund(
                outTradeNo: (string) ($payload['out_trade_no'] ?? ''),
                refundCents: (int) ($payload['refund_amount_cents'] ?? 0),
                totalCents: (int) ($payload['total_amount_cents'] ?? 0),
                reason: (string) ($payload['refund_reason'] ?? ''),
                outRefundNo: (string) ($payload['out_refund_no'] ?? ''),
            )),
            // 回调验签需要原始 body 与头，与其它网关的参数形态不同
            'payment.verify_notify' => $this->success($action, [
                'verified' => $client->verifyNotify(
                    is_array($payload['headers'] ?? null) ? $payload['headers'] : [],
                    (string) ($payload['raw_body'] ?? '')
                ),
            ]),
            'payment.decrypt_resource' => $this->success($action, [
                'decrypted' => $client->decryptResource(
                    is_array($payload['resource'] ?? null) ? $payload['resource'] : []
                ),
            ]),
            default => $this->unsupported($action),
        };
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{success: bool, action: string, data: array<string, mixed>}
     */
    private function success(string $action, array $data): array
    {
        return ['success' => true, 'action' => $action, 'data' => $data];
    }

    /**
     * @return array{success: bool, action: string, message: string, data: array<string, mixed>}
     */
    private function unsupported(string $action): array
    {
        return ['success' => false, 'action' => $action, 'message' => 'Unsupported plugin action', 'data' => []];
    }
}
