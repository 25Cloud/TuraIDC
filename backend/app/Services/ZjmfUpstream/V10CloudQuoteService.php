<?php

declare(strict_types=1);

namespace App\Services\ZjmfUpstream;

use App\Constants\BillingCycle;
use App\Exceptions\BusinessException;
use App\Models\User;
use App\Services\Finance\CheckoutService;
use App\Support\Money;

final class V10CloudQuoteService
{
    public function __construct(
        private readonly V10ProductOptions $options,
        private readonly CheckoutService $checkout,
    ) {}

    /** 原版周期按单台试算。财务会给 price 加回 discount，已经折后的代理价不能再次还原。 */
    public function durations(V10CloudOptions $cloud, User $user, array $data): array
    {
        [$config] = $this->resolve($cloud, $data);
        $rows = [];
        foreach (V10CatalogService::cycles($cloud->product) as $months => $cycle) {
            $calculated = $this->calculate($cloud, $user, $data, $config, $cycle);
            $rows[] = [
                'id' => $months, 'name' => BillingCycle::label($cycle), 'name_show' => BillingCycle::label($cycle),
                'num' => $months, 'unit' => 'month', 'is_default' => (int) ($rows === []),
                'price' => Money::format($calculated['price']), 'discount' => 0,
            ];
        }

        return $rows;
    }

    public function quote(V10CloudOptions $cloud, User $user, array $data): array
    {
        [$config, $details] = $this->resolve($cloud, $data);
        $cycle = V10CatalogService::cycles($cloud->product)[(int) $data['config_options']['duration_id']] ?? throw new BusinessException('计费周期不可用');
        $calculated = $this->calculate($cloud, $user, $data, $config, $cycle);
        $quote = $calculated['quote'];
        $rate = $calculated['rate'];
        $price = $calculated['price'];
        $quantity = max((int) ($quote['quantity'] ?? 1), 1);
        // 续费沿用同一折扣拆分：仅 base + 可折扣配置参与代理折扣，豁免配置原样叠加，初装费只在首购收取。
        $discountableUnit = Money::divide((float) ($quote['discountable_config_amount'] ?? 0), $quantity);
        $exemptUnit = Money::divide((float) ($quote['discount_exempt_config_amount'] ?? 0), $quantity);
        $renew = Money::add(Money::round((float) ($quote['unit_base_amount'] ?? 0) + $discountableUnit) * $rate, $exemptUnit);
        $preview = $this->preview($quote, $details, $rate, $price, $renew, $cycle);
        $start = now();

        return [
            'price' => Money::format($price), 'price_total' => Money::format($price),
            'base_price' => Money::format($price), 'discount' => '0.00',
            'renew_price' => Money::format($renew), 'renew_price_total' => Money::format($renew),
            'billing_cycle' => BillingCycle::label($cycle), 'billing_cycle_name' => BillingCycle::label($cycle),
            'duration' => BillingCycle::advance($start, $cycle)->getTimestamp() - $start->getTimestamp(),
            'description' => implode("\n", array_map(static fn (array $row) => $row['name'].'：'.$row['value'], $preview)),
            'preview' => $preview, 'ontrial' => 0, 'host_billing_cycle' => 'recurring_prepayment',
        ];
    }

    private function resolve(V10CloudOptions $cloud, array $data): array
    {
        $stock = (int) $cloud->product->stock;
        if ($stock >= 0 && $stock < (int) $data['qty']) {
            throw new BusinessException('商品库存不足');
        }

        return $this->options->selection($cloud->product, [
            'configoption' => $cloud->selection($data['config_options']),
        ], nativeCloud: true);
    }

    /**
     * 与站内结算共用 CheckoutService::priceQuoteForUser()：标准价直接取原价；
     * 代理价只对 base + setup + discountable_config_amount 打折，is_discount=false 的
     * 配置不参与折扣，折后原样叠加。
     *
     * @return array{price: float, rate: float, quote: array<string, mixed>, pricing: array<string, mixed>}
     */
    private function calculate(V10CloudOptions $cloud, User $user, array $data, array $config, string $cycle): array
    {
        $product = $cloud->product;
        $quote = $this->checkout->quote($product, $cycle, $config, (int) $data['qty']);
        $pricing = $this->checkout->priceQuoteForUser(
            $product,
            $user,
            $quote,
            ($data['price_basis'] ?? 'agent') === 'standard'
        );

        return [
            'price' => $pricing['amount'],
            'rate' => $pricing['rate'],
            'quote' => $quote,
            'pricing' => $pricing,
        ];
    }

    /**
     * 明细只做展示分摊：配置项按是否豁免分别折后计算，末行“初装费”取首购价与续费口径的差额，
     * “基础配置”吸收各明细的分位舍入差，保证明细合计严格等于 data.price。
     */
    private function preview(array $quote, array $details, float $rate, float $price, float $renewTotal, string $cycle): array
    {
        $items = [];
        foreach ((array) ($quote['items'] ?? []) as $item) {
            if (! is_array($item)) {
                continue;
            }
            $field = (string) ($item['field'] ?? '');
            if ($field === '') {
                continue;
            }
            $items[$field] = [
                'amount' => (float) ($item['amount'] ?? 0),
                'exempt' => (bool) ($item['discount_exempt'] ?? false),
            ];
        }

        $rows = [];
        $base = $renewTotal;
        foreach ($details as $detail) {
            $item = $items[(string) $detail['field']] ?? null;
            $amount = 0.0;
            if ($item !== null) {
                $amount = $item['exempt']
                    ? Money::round($item['amount'])
                    : Money::round($item['amount'] * $rate);
            }
            $base = Money::subtract($base, $amount);
            $rows[] = [
                'name' => $detail['option_name'] ?: $detail['field'],
                'value' => (string) last(explode('^', $detail['suboption_name'])),
                'price' => Money::format($amount),
            ];
        }
        // 各项分摊后把分位差额留在基础价；初装费参与折扣基数，差额即折后初装费。
        array_unshift($rows, ['name' => '基础配置', 'value' => BillingCycle::label($cycle), 'price' => Money::format($base)]);
        if ((float) ($quote['setup_fee'] ?? 0) > 0) {
            $rows[] = ['name' => '初装费', 'value' => '一次性', 'price' => Money::format(Money::subtract($price, $renewTotal))];
        }

        return $rows;
    }
}
