<?php

declare(strict_types=1);

namespace App\Services\Integrations\Payments;

use App\Constants\PaymentGatewayCode;
use App\Contracts\Integrations\Payments\PaymentGatewayInterface;
use Illuminate\Support\Facades\Log;

final readonly class PaymentGatewayManager
{
    public function __construct(
        private PaymentGatewayRegistry $registry,
    ) {}

    public function gateway(?string $key = null): PaymentGatewayInterface
    {
        $selectedKey = trim((string) ($key ?: config('integrations.payments.default', PaymentGatewayCode::ALIPAY)));

        return $this->registry->get($selectedKey);
    }

    public function alipay(): PaymentGatewayInterface
    {
        return $this->gateway(PaymentGatewayCode::ALIPAY);
    }

    /**
     * @return array<int, PaymentGatewayInterface>
     */
    public function availableThirdPartyGateways(): array
    {
        $available = [];

        foreach ($this->registry->all() as $gateway) {
            $key = PaymentGatewayCode::normalize($gateway->key());
            if (! PaymentGatewayCode::isThirdParty($key)) {
                continue;
            }

            try {
                if (! $gateway->isEnabled()) {
                    continue;
                }
            } catch (\Throwable $exception) {
                Log::warning('[payment] skip unavailable gateway while listing client payment methods', [
                    'gateway' => $key,
                    'message' => $exception->getMessage(),
                ]);

                continue;
            }

            $available[] = $gateway;
        }

        return $available;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function availableThirdPartyGatewayOptions(): array
    {
        $options = collect($this->availableThirdPartyGateways())
            ->flatMap(fn (PaymentGatewayInterface $gateway): array => $this->gatewayPaymentOptions($gateway))
            ->values()
            ->all();

        // 出口统一过展示目录：改名/补图标/排序/过滤下架。插件自己拼的渠道名到不了用户面前。
        return app(PaymentMethodCatalogService::class)->forClient($options);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function gatewayPaymentOptions(PaymentGatewayInterface $gateway): array
    {
        $key = PaymentGatewayCode::normalize($gateway->key());
        $options = [];

        if (method_exists($gateway, 'paymentOptions')) {
            $options = collect($gateway->paymentOptions())
                ->map(fn (array $option): ?array => $this->normalizeGatewayOption($option, $key))
                ->filter()
                ->values()
                ->all();
        }

        return $options !== [] ? $options : [$this->defaultGatewayOption($key)];
    }

    /**
     * @param  array<string, mixed>  $option
     * @return array<string, mixed>|null
     */
    private function normalizeGatewayOption(array $option, string $gatewayKey): ?array
    {
        $key = PaymentGatewayCode::normalize((string) ($option['key'] ?? $gatewayKey));
        if ($key === '' || ! PaymentGatewayCode::isThirdParty($key)) {
            return null;
        }

        $name = trim((string) ($option['name'] ?? ''));
        $label = trim((string) ($option['label'] ?? ''));
        $paymentType = trim((string) ($option['payment_type'] ?? ''));
        $optionKey = trim((string) ($option['option_key'] ?? ''));
        // 上游口径的支付类型名（支付宝 / 微信支付）。只给管理端与日志看，用户端展示名一律走目录
        $upstreamLabel = trim((string) ($option['upstream_label'] ?? ''));

        if ($optionKey === '') {
            $optionKey = $paymentType !== '' ? "{$key}:{$paymentType}" : $key;
        }

        // 不再拿插件名（$gateway->name()）兜底：那正是「易支付 - 微信」这类文案的收口
        $fallback = PaymentMethodCatalogService::FALLBACK_DISPLAY_NAME;
        $payload = [
            'key' => $key,
            'name' => $name !== '' ? $name : ($label !== '' ? $label : $fallback),
            'label' => $label !== '' ? $label : ($name !== '' ? $name : $fallback),
            'option_key' => $optionKey,
        ];

        if ($paymentType !== '') {
            $payload['payment_type'] = $paymentType;
        }

        if ($upstreamLabel !== '') {
            $payload['upstream_label'] = $upstreamLabel;
        }

        return $payload;
    }

    /**
     * @return array<string, mixed>
     */
    private function defaultGatewayOption(string $key): array
    {
        // 没有 paymentOptions 的网关（一插件一方式）同样不暴露插件名
        return [
            'key' => $key,
            'name' => PaymentMethodCatalogService::FALLBACK_DISPLAY_NAME,
            'label' => PaymentGatewayCode::label($key),
            'option_key' => $key,
        ];
    }
}
