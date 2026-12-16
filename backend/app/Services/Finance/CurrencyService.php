<?php

declare(strict_types=1);

namespace App\Services\Finance;

use App\Exceptions\BusinessException;
use App\Models\Currency;
use App\Models\ExchangeRate;
use App\Models\Setting;
use App\Support\Money;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * 多币种：汇率获取、换算与锁汇。
 *
 * 核心原则（决定了整个实现方式）：
 *
 * 1. **商品定价永远以本位币为准**。`products.pricing` 不动，多币种只影响
 *    展示与结算换算。改动计价链路（HandlesOrderCalculation 1464 行）风险极高，
 *    且商品定价本就不该跟着汇率浮动。
 *
 * 2. **账单必须锁汇**。下单时把汇率写进账单快照，之后汇率怎么变都不影响
 *    这张账单的应付金额。否则用户看到 100 USD 下单，付款时变成 105 USD。
 *
 * 3. **汇率只新增不覆盖**。历史账单要能按当时的汇率回溯，
 *    覆盖旧记录等于销毁历史依据。
 *
 * 4. **汇率精度 6 位小数**。JPY→CNY 约 0.048，只留 2 位会让小额换算严重失真。
 */
class CurrencyService
{
    private const SETTING_GROUP = 'currency';

    /** 汇率缓存时长（秒）：同一请求内多次换算不重复查库 */
    private const RATE_CACHE_TTL = 300;

    /** 汇率过期阈值（小时）：超过则触发自动刷新 */
    private const STALE_HOURS = 24;

    /**
     * 站点本位币代码。
     */
    public function baseCode(): string
    {
        $code = strtoupper(trim((string) Setting::getValue(self::SETTING_GROUP, 'base_code', Currency::DEFAULT_BASE)));

        return $code !== '' ? $code : Currency::DEFAULT_BASE;
    }

    /**
     * 当前是否启用了多币种（除本位币外还有可选币种）。
     */
    public function isMultiCurrencyEnabled(): bool
    {
        if (! $this->boolSetting('enabled', false)) {
            return false;
        }

        return Currency::query()
            ->where('enabled', true)
            ->where('is_base', false)
            ->exists();
    }

    /**
     * 某币种是否可用于结算。
     *
     * 本位币永远可用（它是定价基准）；其余币种必须 enabled。
     * 结算前必须过这道校验，否则用户能传任意三字母代码绕过可选列表。
     */
    public function isEnabledCurrency(string $code): bool
    {
        $normalized = strtoupper(trim($code));

        if ($normalized === '') {
            return false;
        }

        if ($normalized === $this->baseCode()) {
            return true;
        }

        return Currency::query()
            ->where('code', $normalized)
            ->where('enabled', true)
            ->exists();
    }

    /**
     * 前台可选币种列表。
     *
     * @return array<int, array<string, mixed>>
     */
    public function enabledCurrencies(): array
    {
        return Currency::query()
            ->where('enabled', true)
            ->orderByDesc('is_base')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get()
            ->map(static fn (Currency $currency): array => [
                'code' => (string) $currency->code,
                'name' => (string) $currency->name,
                'symbol' => (string) $currency->symbol,
                'decimals' => (int) $currency->decimals,
                'is_base' => (bool) $currency->is_base,
            ])
            ->all();
    }

    /**
     * 取汇率：1 单位 base 可兑换多少 quote。
     *
     * 同币种返回 1；找不到可用汇率时抛异常，**不静默回退 1**
     * ——静默回退会让 USD 账单按 CNY 金额收，是资金事故。
     */
    public function rate(string $baseCode, string $quoteCode): string
    {
        $base = strtoupper(trim($baseCode));
        $quote = strtoupper(trim($quoteCode));

        if ($base === '' || $quote === '') {
            throw new BusinessException('币种代码不能为空');
        }

        if ($base === $quote) {
            return '1.000000';
        }

        // 键里带版本号：切换本位币时递增版本，所有旧键自然失效
        $cacheKey = 'currency:rate:v'.$this->rateCacheVersion().':'.$base.':'.$quote;

        return Cache::remember($cacheKey, now()->addSeconds(self::RATE_CACHE_TTL), function () use ($base, $quote): string {
            return $this->resolveRateRecord($base, $quote)['rate'];
        });
    }

    /**
     * 解析实际采用的汇率记录（直接、反向、缓存一致）。
     *
     * 单独抽出来是为了让 rate() 与 lockSnapshot() 走**同一条**解析路径：
     * 之前 lockSnapshot 另查一次「最新来源」，而 rate() 可能用的是反向汇率，
     * 于是快照里 source 为空——审计时无法说明这个汇率从哪来。
     *
     * @return array{rate: string, source: string}
     */
    private function resolveRateRecord(string $base, string $quote): array
    {
        // 先查直接汇率
        $direct = $this->latestRate($base, $quote);
        if ($direct !== null) {
            return ['rate' => $direct, 'source' => $this->latestRateSource($base, $quote)];
        }

        // 再查反向汇率，取倒数。多数 API 只提供单向报价。
        $reverse = $this->latestRate($quote, $base);
        if ($reverse !== null && (float) $reverse > 0) {
            return [
                'rate' => $this->formatRate(1 / (float) $reverse),
                // 来源记反向那条记录的来源：这个汇率确实由它推算而来
                'source' => $this->latestRateSource($quote, $base),
            ];
        }

        throw new BusinessException(
            sprintf('缺少 %s → %s 的汇率，请先在「币种与汇率」中同步或手工录入', $base, $quote)
        );
    }

    /**
     * 换算金额。
     *
     * 返回字符串金额，精度按目标币种小数位。
     *
     * 用「整数分 × 汇率（百万分之一为单位）」做大整数运算，
     * 全程不进浮点：float 在 1234567890123.45 这类大额上会丢末位，
     * 而账单金额要与支付网关逐分核对。
     */
    public function convert(mixed $amount, string $fromCode, string $toCode): string
    {
        $from = strtoupper(trim($fromCode));
        $to = strtoupper(trim($toCode));
        $decimals = $this->decimalsOf($to);

        if ($from === $to) {
            return Money::formatWithDecimals($amount, $decimals);
        }

        return $this->convertWithRate($amount, $this->rate($from, $to), $to);
    }

    /**
     * 用指定汇率换算金额。
     *
     * 锁汇场景专用：调用方已经拿到锁定时的汇率，
     * 再走 convert() 会重新读一次 rate()，两次之间缓存过期或汇率更新时，
     * 快照里的 rate 与 settle_amount 会来自不同汇率——账单自相矛盾。
     *
     * @param  string  $rate  已量化的 6 位小数汇率
     */
    public function convertWithRate(mixed $amount, string $rate, string $toCode): string
    {
        $to = strtoupper(trim($toCode));
        $decimals = $this->decimalsOf($to);

        // 汇率固定 6 位小数 → 转成百万分之一整数
        $rateMicro = (int) str_replace('.', '', $rate);

        // 金额转整数分（两位小数）
        $amountCents = Money::toCents($amount);

        // 统一在「1e-6 目标单位」这个刻度上运算，最后再折回目标币种最小单位。
        //
        //   amountCents（源币种分） × rateMicro / 1e6 = 目标币种的「分」
        //
        // 目标币种 2 位小数时，这个结果就是目标分，直接输出。
        // 目标币种 0 位小数（JPY）时，目标最小单位是「元」而不是「分」，
        // 所以要把结果再乘 100（1 元 = 100 分）才是日元整数。
        $scaled = $amountCents * $rateMicro;

        if ($decimals >= 2) {
            $targetMinor = intdiv($scaled, 10 ** 6);
            // 四舍五入：余数过半则进一
            if (($scaled % (10 ** 6)) * 2 >= 10 ** 6) {
                $targetMinor++;
            }

            return Money::fromCents($targetMinor);
        }

        // decimals < 2：目标最小单位比「分」大。
        //
        // scaled 的单位是「源币种分 × 1e6」。折到目标最小单位要除以
        // 1e6 再乘以「1 分等于多少个目标最小单位」：
        //   - 目标 0 位小数（JPY）：1 分 = 0.01 元 → 除 1e6 再除 100 = 除 1e8
        //   - 目标 1 位小数：1 分 = 0.1 角 → 除 1e6 再除 10 = 除 1e7
        // 统一写成 10 ** (6 + (2 - decimals))。
        $minorScale = 10 ** (6 + (2 - $decimals));
        $targetMinor = intdiv($scaled, $minorScale);
        if (($scaled % $minorScale) * 2 >= $minorScale) {
            $targetMinor++;
        }

        if ($decimals === 0) {
            return (string) $targetMinor;
        }

        // 1 位小数：targetMinor 是「角」，需要还原成带小数点的金额
        return Money::formatWithDecimals(
            $targetMinor / (10 ** $decimals),
            $decimals
        );
    }

    /**
     * 币种小数位。
     */
    public function decimalsOf(string $code): int
    {
        $currency = Currency::query()->where('code', strtoupper($code))->first();

        return $currency instanceof Currency ? max(0, min((int) $currency->decimals, 4)) : 2;
    }

    /**
     * 锁汇快照：写进账单，之后汇率变化不影响该账单。
     *
     * @return array<string, mixed>
     */
    public function lockSnapshot(string $fromCode, string $toCode): array
    {
        $from = strtoupper(trim($fromCode));
        $to = strtoupper(trim($toCode));

        // 与 rate() 走同一条解析路径，拿到的 rate 与 source 必然一致。
        // 之前另查一次「最新来源」：rate() 可能用了反向汇率，
        // 而 source 查的是正向，于是快照里 source 为空，审计无法追溯。
        $resolved = $this->resolveRateRecord($from, $to);

        return [
            'from' => $from,
            'to' => $to,
            'rate' => $resolved['rate'],
            'locked_at' => now()->toDateTimeString(),
            // 记录来源便于审计：这张账单的汇率是 API 拉的还是手工录的
            'source' => $resolved['source'],
        ];
    }

    /**
     * 同步汇率（默认走 API）。
     *
     * @return array<string, mixed>
     */
    public function syncRates(?string $providerKey = null): array
    {
        $provider = $providerKey ?? $this->stringSetting('provider', 'exchangerate_host');
        $base = $this->baseCode();

        $targets = Currency::query()
            ->where('enabled', true)
            ->where('is_base', false)
            ->pluck('code')
            ->map(static fn ($code): string => strtoupper((string) $code))
            ->all();

        if ($targets === []) {
            return ['status' => 'skipped', 'reason' => 'no_target_currency', 'saved' => 0];
        }

        try {
            $rates = $this->fetchFromProvider($provider, $base, $targets);
        } catch (\Throwable $exception) {
            Log::warning('[汇率] 拉取失败，保留历史汇率', [
                'provider' => $provider,
                'base' => $base,
                'message' => $exception->getMessage(),
            ]);

            // 拉取失败不抛给调用方：汇率是旁路数据，失败时沿用上次的值，
            // 不能让定时任务因此失败。
            return [
                'status' => 'failed',
                'provider' => $provider,
                'message' => $exception->getMessage(),
                'saved' => 0,
            ];
        }

        $saved = 0;
        foreach ($rates as $quoteCode => $rate) {
            if ($rate <= 0) {
                continue;
            }

            ExchangeRate::query()->create([
                'base_code' => $base,
                'quote_code' => strtoupper($quoteCode),
                'rate' => $this->formatRate($rate),
                'source' => ExchangeRate::SOURCE_API,
                'effective_at' => now(),
                'fetched_at' => now(),
            ]);

            $this->forgetRate($base, strtoupper($quoteCode));
            $saved++;
        }

        Setting::setValue(self::SETTING_GROUP, 'last_synced_at', now()->toDateTimeString());

        return ['status' => 'ok', 'provider' => $provider, 'base' => $base, 'saved' => $saved];
    }

    /**
     * 手工录入汇率（source=manual，优先级高于 API：后写入的自然成为最新）。
     */
    public function setManualRate(string $baseCode, string $quoteCode, string $rate, string $operator = ''): ExchangeRate
    {
        $base = strtoupper(trim($baseCode));
        $quote = strtoupper(trim($quoteCode));

        throw_if($base === '' || $quote === '', new BusinessException('币种代码不能为空'));
        throw_if($base === $quote, new BusinessException('基准币种与报价币种不能相同'));

        // 先量化再校验：0.0000004 通过「> 0」检查，但保留 6 位后变成 0.000000，
        // 落库就是一条无效汇率，后续换算会除零或得到 0。
        $quantized = $this->formatRate((float) $rate);
        throw_if(
            (float) $quantized <= 0,
            new BusinessException('汇率过小，保留六位小数后为零；请检查是否填错单位（如把 0.048 填成 0.000048）')
        );

        $record = ExchangeRate::query()->create([
            'base_code' => $base,
            'quote_code' => $quote,
            'rate' => $quantized,
            'source' => ExchangeRate::SOURCE_MANUAL,
            'effective_at' => now(),
            'fetched_at' => now(),
        ]);

        $this->forgetRate($base, $quote);

        Log::info('[汇率] 手工录入', [
            'base' => $base,
            'quote' => $quote,
            'rate' => $rate,
            'operator' => $operator,
        ]);

        return $record;
    }

    /**
     * 汇率列表（按币种对取最新一条）。
     *
     * @return array<int, array<string, mixed>>
     */
    public function rateOverview(): array
    {
        $base = $this->baseCode();

        $codes = Currency::query()
            ->where('enabled', true)
            ->where('is_base', false)
            ->orderBy('sort_order')
            ->pluck('code')
            ->map(static fn ($code): string => strtoupper((string) $code))
            ->all();

        $rows = [];
        foreach ($codes as $code) {
            $latest = ExchangeRate::query()
                ->where('base_code', $base)
                ->where('quote_code', $code)
                ->latest('fetched_at')
                ->first();

            $rows[] = [
                'base_code' => $base,
                'quote_code' => $code,
                'rate' => $latest instanceof ExchangeRate ? (string) $latest->rate : '',
                'source' => $latest instanceof ExchangeRate ? (string) $latest->source : '',
                'source_label' => $latest instanceof ExchangeRate ? $latest->sourceLabel() : '',
                'fetched_at' => $latest instanceof ExchangeRate
                    ? optional($latest->fetched_at)->format('Y-m-d H:i:s')
                    : null,
                'stale' => ! $latest instanceof ExchangeRate
                    || ($latest->fetched_at !== null && $latest->fetched_at->lt(now()->subHours(self::STALE_HOURS))),
            ];
        }

        return $rows;
    }

    /**
     * 配置。
     *
     * @return array<string, mixed>
     */
    public function config(): array
    {
        return [
            'enabled' => $this->boolSetting('enabled', false),
            'base_code' => $this->baseCode(),
            'provider' => $this->stringSetting('provider', 'exchangerate_host'),
            'api_key' => '', // 敏感项不回显
            'api_key_configured' => $this->stringSetting('api_key', '') !== '',
            'auto_sync' => $this->boolSetting('auto_sync', true),
            'last_synced_at' => $this->stringSetting('last_synced_at', ''),
        ];
    }

    /**
     * 保存配置。
     *
     * @param  array<string, mixed>  $payload
     */
    public function saveConfig(array $payload): void
    {
        $values = [];

        foreach (['enabled', 'auto_sync'] as $key) {
            if (array_key_exists($key, $payload)) {
                $values[$key] = in_array($payload[$key], [true, 1, '1', 'true', 'on'], true) ? '1' : '0';
            }
        }

        if (array_key_exists('base_code', $payload)) {
            $code = strtoupper(trim((string) $payload['base_code']));
            throw_if(strlen($code) !== 3, new BusinessException('币种代码必须是 3 位字母'));
            $values['base_code'] = $code;

            // 同步维护 currencies.is_base：这张表才是「哪个币种是本位币」的真源，
            // 而 settings.base_code 只是缓存了它。只改设置不建记录的话，
            // 全新库里 is_base 全为 false，isMultiCurrencyEnabled() 会把本位币
            // 当成普通币种，依赖 is_base 的保护（不可改代码/不可停用）全部失效。
            $this->ensureBaseCurrencyRecord($code);
        }

        if (array_key_exists('provider', $payload)) {
            $values['provider'] = trim((string) $payload['provider']);
        }

        // 敏感项：空值表示保留原值
        if (array_key_exists('api_key', $payload)) {
            $key = trim((string) $payload['api_key']);
            if ($key !== '') {
                $values['api_key'] = $key;
            }
        }

        if ($values !== []) {
            Setting::setValues(self::SETTING_GROUP, $values);
            Setting::forgetCachedGroup(self::SETTING_GROUP);

            // 改本位币后必须清掉全部汇率缓存。
            // 缓存键虽然含 base/quote（切本位币后键不同、不会直接读到旧值），
            // 但反向推算的缓存（quote→base 取倒数）会残留：
            // 例如从 CNY 切到 USD 后，USD→CNY 仍命中旧的「1/0.14」缓存，
            // 而那个值是按旧本位币算的，换算结果会偏。
            if (array_key_exists('base_code', $payload)) {
                $this->flushRateCache();
            }
        }
    }

    /**
     * 确保本位币在 currencies 表里存在且被标记为 is_base。
     *
     * 全表只允许一条 is_base=true：切换本位币时先把旧的清掉再置新的，
     * 两步放在同一事务里，避免中间态出现「零个本位币」。
     */
    private function ensureBaseCurrencyRecord(string $code): void
    {
        DB::transaction(function () use ($code): void {
            // 先把所有旧的 is_base 清掉（正常情况下只有一条）
            Currency::query()->where('is_base', true)->where('code', '!=', $code)->update(['is_base' => false]);

            $currency = Currency::query()->where('code', $code)->first();

            if ($currency instanceof Currency) {
                // 本位币必须启用：它不在前台可选列表里也照样参与换算
                $currency->forceFill(['is_base' => true, 'enabled' => true])->save();

                return;
            }

            // 新库里连币种记录都没有：建一条最小可用的
            Currency::query()->create([
                'code' => $code,
                'name' => $code,
                'symbol' => '',
                'decimals' => 2,
                'is_base' => true,
                'enabled' => true,
                'sort_order' => 0,
            ]);
        });
    }

    /**
     * 清空汇率缓存。
     *
     * 用 tag 或扫描不可靠（多数缓存驱动不支持按前缀删除），
     * 这里直接递增一个「汇率版本号」拼进缓存键：
     * 版本一变，所有旧键自然失效，无需枚举。
     */
    private function flushRateCache(): void
    {
        $version = (int) Cache::get('currency:rate_version', 1);
        Cache::forever('currency:rate_version', $version + 1);
    }

    /**
     * 当前汇率缓存版本号，拼进缓存键用于整体失效。
     */
    private function rateCacheVersion(): int
    {
        $version = Cache::get('currency:rate_version');

        return is_numeric($version) ? (int) $version : 1;
    }

    /**
     * 清一对币种的正反向缓存。
     *
     * 必须清反向：汇率可能来自「取倒数」的推算路径，
     * 只清正向会让另一方向继续用旧值。
     */
    private function forgetRate(string $base, string $quote): void
    {
        $version = $this->rateCacheVersion();

        Cache::forget('currency:rate:v'.$version.':'.$base.':'.$quote);
        Cache::forget('currency:rate:v'.$version.':'.$quote.':'.$base);
    }

    /**
     * 从 provider 拉汇率。
     *
     * 只实现一个 provider（exchangerate.host，免密钥）作为默认；
     * 结构留了扩展位，新增 provider 只需加一个 case。
     *
     * @param  array<int, string>  $targets
     * @return array<string, float>
     */
    private function fetchFromProvider(string $provider, string $base, array $targets): array
    {
        $symbols = implode(',', $targets);

        return match ($provider) {
            'exchangerate_host' => $this->fetchExchangeRateHost($base, $symbols),
            default => throw new BusinessException('不支持的汇率接口：'.$provider),
        };
    }

    /**
     * exchangerate.host（免密钥，但可配 key 提高额度）。
     *
     * 返回结构：`{"result":"success","rates":{"USD":0.14}}`
     *
     * @return array<string, float>
     */
    private function fetchExchangeRateHost(string $base, string $symbols): array
    {
        $apiKey = $this->stringSetting('api_key', '');
        $url = 'https://api.exchangerate.host/latest';

        $params = [
            'base' => $base,
            'symbols' => $symbols,
        ];

        if ($apiKey !== '') {
            $params['access_key'] = $apiKey;
        }

        $response = Http::timeout(15)->acceptJson()->get($url, $params);

        if (! $response->successful()) {
            throw new BusinessException('汇率接口返回 HTTP '.$response->status());
        }

        $payload = $response->json();

        // 该服务在失败时也返回 200，用 result/success 字段区分
        $result = (string) ($payload['result'] ?? ($payload['success'] === true ? 'success' : ''));
        if ($result !== 'success') {
            throw new BusinessException('汇率接口返回失败：'.(string) ($payload['error']['info'] ?? '未知原因'));
        }

        // 成功响应必须带 rates 数组：缺字段说明接口契约变了，
        // 静默当成「0 条汇率」会让 syncRates 更新 last_synced_at 并报成功，
        // 而实际汇率一条没更新——运维看到「同步成功」却不知道数据是旧的。
        if (! array_key_exists('rates', $payload) || ! is_array($payload['rates'])) {
            throw new BusinessException('汇率接口返回缺少 rates 字段，可能接口契约已变更');
        }

        $rates = $payload['rates'];
        if ($rates === []) {
            throw new BusinessException('汇率接口返回的 rates 为空，未获取到任何汇率');
        }

        $out = [];
        foreach ($rates as $code => $rate) {
            if (is_numeric($rate)) {
                $out[strtoupper((string) $code)] = (float) $rate;
            }
        }

        return $out;
    }

    private function latestRate(string $base, string $quote): ?string
    {
        $record = ExchangeRate::query()
            ->where('base_code', $base)
            ->where('quote_code', $quote)
            ->latest('fetched_at')
            ->latest('id')
            ->first();

        return $record instanceof ExchangeRate ? (string) $record->rate : null;
    }

    private function latestRateSource(string $base, string $quote): string
    {
        $record = ExchangeRate::query()
            ->where('base_code', $base)
            ->where('quote_code', $quote)
            ->latest('fetched_at')
            ->latest('id')
            ->first();

        return $record instanceof ExchangeRate ? (string) $record->source : '';
    }

    private function formatRate(float $rate): string
    {
        return number_format($rate, 6, '.', '');
    }

    private function boolSetting(string $key, bool $default): bool
    {
        return in_array(
            Setting::getValue(self::SETTING_GROUP, $key, $default ? '1' : '0'),
            [true, 1, '1', 'true', 'on'],
            true
        );
    }

    private function stringSetting(string $key, string $default): string
    {
        return trim((string) Setting::getValue(self::SETTING_GROUP, $key, $default));
    }
}
