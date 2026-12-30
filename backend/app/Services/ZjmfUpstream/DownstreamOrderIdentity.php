<?php

declare(strict_types=1);

namespace App\Services\ZjmfUpstream;

use App\Constants\InvoiceType;
use App\Constants\OrderType;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\ZjmfUpstreamBinding;
use App\Support\Money;

/**
 * 魔方财务原生新购订单身份：V10 选择魔方财务用 zjmf10:n，智简魔方本地代理用 zjmf10:l。
 *
 * 旧财务协议（zjmf10:）不在此列，三类订单互不认领。站点标识保留子目录并忽略默认端口与末尾斜杠。
 */
final class DownstreamOrderIdentity
{
    public static function normalizeSite(string $url): ?string
    {
        $parts = parse_url($url);
        $scheme = strtolower($parts['scheme'] ?? '');
        if (empty($parts['host']) || ! in_array($scheme, ['http', 'https'], true)
            || array_intersect(['user', 'pass', 'query', 'fragment'], array_keys($parts))) {
            return null;
        }
        $port = $parts['port'] ?? null;
        $suffix = $port && $port !== ($scheme === 'https' ? 443 : 80) ? ':'.$port : '';

        return $scheme.'://'.strtolower($parts['host']).$suffix.rtrim($parts['path'] ?? '', '/');
    }

    public static function isPurchaseOrder(Order $order): bool
    {
        if ($order->type !== OrderType::NEW) {
            return false;
        }
        $invoice = $order->relationLoaded('invoice')
            ? $order->getRelation('invoice')
            : Invoice::query()->where('order_id', $order->id)->where('user_id', $order->user_id)
                ->where(fn ($query) => $query->where('idempotency_key', 'like', 'zjmf10:n%')
                    ->orWhere('idempotency_key', 'like', 'zjmf10:l%'))->first();

        return $invoice instanceof Invoice && self::isPurchaseInvoice($invoice);
    }

    public static function isPurchaseInvoice(Invoice $invoice): bool
    {
        return InvoiceType::normalize((string) $invoice->type) === InvoiceType::NEW_PURCHASE
            && (str_starts_with((string) $invoice->idempotency_key, 'zjmf10:n')
                || str_starts_with((string) $invoice->idempotency_key, 'zjmf10:l'));
    }

    public static function isNativePurchase(Invoice $invoice): bool
    {
        return self::isPurchaseInvoice($invoice) && str_starts_with((string) $invoice->idempotency_key, 'zjmf10:n');
    }

    public static function isLocalPurchase(Invoice $invoice): bool
    {
        return self::isPurchaseInvoice($invoice) && str_starts_with((string) $invoice->idempotency_key, 'zjmf10:l');
    }

    public static function nativeKey(int $userId, string $url, int $hostId): string
    {
        return 'zjmf10:n'.substr(hash('sha256', json_encode([$userId, $url, $hostId], JSON_THROW_ON_ERROR)), 0, 56);
    }

    public static function localKey(int $userId, string $url, int $hostId): string
    {
        return 'zjmf10:l'.substr(hash('sha256', json_encode([$userId, $url, $hostId], JSON_THROW_ON_ERROR)), 0, 56);
    }

    public static function localIdentity(string $key, int $clientId, string $token, int $nodeId, int $productId): string
    {
        return hash('sha256', json_encode([$key, $clientId, $token, $nodeId, $productId], JSON_THROW_ON_ERROR));
    }

    public static function nativeIdentity(string $key, int $clientId, string $token): string
    {
        return hash('sha256', json_encode([$key, $clientId, $token], JSON_THROW_ON_ERROR));
    }

    /** 原版收到零金额会跳过支付直接报告成功。只允许按初次结算的正金额整笔支付。 */
    public static function matchesAmount(Invoice $invoice, ZjmfUpstreamBinding $binding): bool
    {
        return Money::round($invoice->amount) > 0 && Money::equals($invoice->paid_amount, 0)
            && Money::format($invoice->amount) === ($binding->payload['amount'] ?? null);
    }

    public static function bindingMatches(Invoice $invoice, ZjmfUpstreamBinding $binding): bool
    {
        if ($binding->isFinanceLocal()) {
            $key = self::localKey((int) $invoice->user_id, $binding->downstream_url, (int) $binding->downstream_id);
            $client = (int) ($binding->payload['downstream_client_id'] ?? 0);
            $node = (int) ($binding->payload['direct_upstream_node_id'] ?? 0);

            return (int) $binding->user_id === (int) $invoice->user_id && $invoice->idempotency_key === $key
                && $client > 0 && $node > 0 && trim($binding->downstream_token) !== ''
                && hash_equals(self::localIdentity($key, $client, $binding->downstream_token, $node, (int) $invoice->product_id),
                    (string) ($binding->payload['identity'] ?? ''));
        }
        if (! $binding->isFinanceUsingV10()) {
            return false;
        }
        $key = self::nativeKey((int) $invoice->user_id, $binding->downstream_url, (int) $binding->downstream_id);
        if ((int) $binding->user_id !== (int) $invoice->user_id || $invoice->idempotency_key !== $key) {
            return false;
        }
        $clientId = (int) ($binding->payload['downstream_client_id'] ?? 0);

        return $clientId > 0 && trim($binding->downstream_token) !== ''
            && hash_equals(self::nativeIdentity($key, $clientId, $binding->downstream_token), (string) ($binding->payload['identity'] ?? ''));
    }
}
