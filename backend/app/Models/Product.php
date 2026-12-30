<?php

declare(strict_types=1);

namespace App\Models;

use App\Constants\BillingCycle;
use App\Constants\ProductType;
use App\Services\Integrations\Plugins\PluginBindingResolver;
use App\Services\ProductCatalog\ProductDisplayNameResolver;
use App\Support\ProductPayType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * @property array|null $setup_fees 每周期独立初装费（JSON 列，casts array）
 * @property string|null $pay_type 付款类型（recurring/free/onetime/day/hour）
 */
class Product extends Model
{
    use SoftDeletes;

    public const CONSOLE_TEMPLATE_COMPUTE = 'compute';

    public const CONSOLE_TEMPLATE_PORT_MAPPING = 'port_mapping';

    /** CDN 专用控制台：流量 / 加速区域 / 防护能力 / 面板入口，不含云主机语义 */
    public const CONSOLE_TEMPLATE_CDN = 'cdn';

    /**
     * 虚拟主机专用控制台：主机档案 / 空间与站点 / 面板登录 / 账单。
     * 与 CDN 同为面板型产品 —— 没有 CPU / 内存，也没有电源、开关机、重装、
     * 安全组、VNC 这些云主机语义，操作入口全部由上游自定义区域承载。
     */
    public const CONSOLE_TEMPLATE_VIRTUALHOST = 'virtualhost';

    /**
     * 全部合法的控制台模板值。
     *
     * 归一化统一走这里，避免各处硬编码 if/else 漏掉某个模板
     * （历史上 port_mapping 就是在各处重复判断才容易漏）。
     */
    public const CONSOLE_TEMPLATES = [
        self::CONSOLE_TEMPLATE_COMPUTE,
        self::CONSOLE_TEMPLATE_PORT_MAPPING,
        self::CONSOLE_TEMPLATE_CDN,
        self::CONSOLE_TEMPLATE_VIRTUALHOST,
    ];

    /**
     * products 表列清单缓存，按连接名分组，避免重复 getColumnListing 调用。
     *
     * @var array<string, list<string>>
     */
    protected static array $productColumnsCache = [];

    private const BILLING_CYCLE_MONTHS = BillingCycle::RENEWABLE_MONTHS;

    protected $fillable = [
        'product_group_id',
        'service_type_code',
        'product_type', 'type',
        'console_template',
        'custom_display_name', 'remark', 'description',
        'description_sync_enabled',
        'pricing', 'cpu_model',
        'setup_fee', 'setup_fees', 'config_options', 'purchase_requires', 'stock', 'status',
        'sort_order', 'auto_setup', 'allow_qty', 'pay_type', 'referral_reward_rate',
        'product_discount_group_id',
        'trial_enabled', 'trial_days', 'trial_price', 'trial_once_per_user',
        'trial_cycle_type', 'trial_max_per_user', 'trial_num_rule', 'trial_conditions',
    ];

    protected function casts(): array
    {
        return [
            'pricing' => 'array',
            'config_options' => 'array',
            'purchase_requires' => 'array',
            'setup_fee' => 'decimal:2',
            'setup_fees' => 'array',
            'stock' => 'integer',
            'status' => 'integer',
            'sort_order' => 'integer',
            'auto_setup' => 'integer',
            'allow_qty' => 'integer',
            'product_group_id' => 'integer',
            'description_sync_enabled' => 'integer',
            'description_synced_at' => 'datetime',
            'product_discount_group_id' => 'integer',
            'trial_enabled' => 'integer',
            'trial_days' => 'integer',
            'trial_price' => 'decimal:2',
            'trial_once_per_user' => 'integer',
            'trial_cycle_type' => 'string',
            'trial_max_per_user' => 'integer',
            'trial_num_rule' => 'integer',
            'trial_conditions' => 'array',
        ];
    }

    protected static function booted(): void {}

    public function getProductTypeAttribute(mixed $value): string
    {
        [$firstGroup] = $this->resolvedProductGroupHierarchy();
        if ($firstGroup instanceof FirstProductGroup) {
            return ProductType::businessValueForFirstGroup($firstGroup, $value);
        }

        $normalized = trim((string) ($value ?? ''));
        if ($normalized !== '') {
            return ProductType::normalizeBusinessValue($normalized);
        }

        $serviceTypeCode = trim((string) ($this->attributes['service_type_code'] ?? ''));
        if ($serviceTypeCode !== '') {
            return ProductType::normalizeBusinessValue($serviceTypeCode);
        }

        return '';
    }

    public function getPricingAttribute(mixed $value): array
    {
        return $this->normalizeLegacyPricing($this->decodeJsonArrayAttribute($value));
    }

    public function getConfigOptionsAttribute(mixed $value): array
    {
        return $this->decodeJsonArrayAttribute($value);
    }

    public function getPurchaseRequiresAttribute(mixed $value): array
    {
        return $this->decodeJsonArrayAttribute($value);
    }

    public function getConsoleTemplateAttribute(mixed $value): string
    {
        return self::normalizeConsoleTemplate($value);
    }

    /**
     * 归一化控制台模板取值：合法值原样保留，其余一律回落 compute。
     *
     * 读属性、写属性、批量更新、目录入库都走这里，
     * 保证「新增一个模板」只需改 CONSOLE_TEMPLATES 一处。
     */
    public static function normalizeConsoleTemplate(mixed $value): string
    {
        $normalized = strtolower(trim((string) $value));

        return in_array($normalized, self::CONSOLE_TEMPLATES, true)
            ? $normalized
            : self::CONSOLE_TEMPLATE_COMPUTE;
    }

    public function getSupplierProductNameAttribute(mixed $value): ?string
    {
        $normalized = trim((string) $value);

        return $normalized === '' ? null : $normalized;
    }

    public function getRemarkAttribute(mixed $value): ?string
    {
        $normalized = trim((string) $value);

        return $normalized === '' ? null : $normalized;
    }

    public function getCustomDisplayNameAttribute(mixed $value): ?string
    {
        $normalized = trim((string) $value);

        return $normalized === '' ? null : $normalized;
    }

    public function getSupplierAttribute(): ?Supplier
    {
        if ((int) ($this->attributes['id'] ?? 0) <= 0) {
            return null;
        }

        try {
            return app(PluginBindingResolver::class)->supplierForProduct($this);
        } catch (\Throwable) {
            return null;
        }
    }

    public function setNameAttribute(mixed $value): void
    {
        unset($this->attributes['name']);
    }

    public function setSupplierProductNameAttribute(mixed $value): void
    {
        $normalized = trim((string) $value);
        $this->attributes['supplier_product_name'] = $normalized !== '' ? $normalized : null;
    }

    public function setCustomDisplayNameAttribute(mixed $value): void
    {
        $normalized = trim((string) $value);
        $this->attributes['custom_display_name'] = $normalized !== '' ? $normalized : null;
    }

    public function setRemarkAttribute(mixed $value): void
    {
        $normalized = trim((string) $value);
        $this->attributes['remark'] = $normalized !== '' ? $normalized : null;
    }

    public function setDescriptionAttribute(mixed $value): void
    {
        $normalized = trim((string) $value);
        $this->attributes['description'] = $normalized !== '' ? $normalized : null;
    }

    public function setConsoleTemplateAttribute(mixed $value): void
    {
        $this->attributes['console_template'] = self::normalizeConsoleTemplate($value);
    }

    public function getFirstProductGroupIdAttribute(): ?int
    {
        [$firstGroup] = $this->resolvedProductGroupHierarchy();

        return $firstGroup instanceof FirstProductGroup ? (int) $firstGroup->id : null;
    }

    public function getSecondProductGroupIdAttribute(): ?int
    {
        [, $secondGroup] = $this->resolvedProductGroupHierarchy();

        return $secondGroup instanceof SecondProductGroup ? (int) $secondGroup->id : null;
    }

    public function getThirdProductGroupIdAttribute(): ?int
    {
        [, , $thirdGroup] = $this->resolvedProductGroupHierarchy();

        return $thirdGroup instanceof ThirdProductGroup ? (int) $thirdGroup->id : null;
    }

    public function getNameAttribute(mixed $value): string
    {
        $customDisplayName = $this->getCustomDisplayNameAttribute($this->attributes['custom_display_name'] ?? null);
        if ($customDisplayName !== null) {
            return $customDisplayName;
        }

        $normalized = trim((string) $value);
        if ($normalized !== '') {
            return $normalized;
        }

        try {
            // products 表没有 name 列，所以每次读 $product->name 必然走到这里。
            // 此前这里 new 一个解析器，导致解析器自带的 customDisplayNameCache 永不命中：
            // 实测 12 行服务列表（仅 1 个商品）产生 49 次 products.custom_display_name 查询。
            // 改用容器单例后同一商品只查一次。
            $display = app(ProductDisplayNameResolver::class)->resolveForProduct($this);

            return trim((string) ($display['product_display_name'] ?? ''));
        } catch (\Throwable) {
            return '';
        }
    }

    /**
     * 商品所属分组。product_group_id 物理指向三级分组表 third_product_groups.id
     * （一级/二级表仅作分类导航层），列名沿用历史约定以保持 API 与数据兼容。
     */
    public function productGroup(): BelongsTo
    {
        return $this->belongsTo(ThirdProductGroup::class, 'product_group_id');
    }

    /**
     * 不带泛型时 Larastan 只能把关联推断成基类 Model，
     * 调用方（AdminProductDetailResource）访问 id/name/code 等属性会被判为未定义属性。
     *
     * @return BelongsTo<ProductDiscountGroup, $this>
     */
    public function productDiscountGroup(): BelongsTo
    {
        return $this->belongsTo(ProductDiscountGroup::class, 'product_discount_group_id');
    }

    public function supplier(): HasOne
    {
        return $this->hasOne(Supplier::class, 'id', 'id')->whereRaw('1 = 0');
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    public function services(): HasMany
    {
        return $this->hasMany(Service::class);
    }

    public function upstreamBindings(): HasMany
    {
        return $this->hasMany(ProductUpstreamBinding::class, 'product_id');
    }

    public function scopeOnSale($query)
    {
        return $query->where('products.status', 1);
    }

    public function scopeOfType($query, string $type)
    {
        return $query->where('product_type', ProductType::normalizeBusinessValue($type));
    }

    public function scopeInProductGroupTree(Builder $query, int $groupId): Builder
    {
        return $this->scopeInCurrentProductGroup($query, $groupId);
    }

    public function scopeInFirstProductGroup(Builder $query, int $groupId): Builder
    {
        if ($groupId <= 0) {
            return $query->whereRaw('1 = 0');
        }

        return $query->whereIn(
            $query->qualifyColumn('product_group_id'),
            ThirdProductGroup::query()
                ->select('third_product_groups.id')
                ->join(
                    'second_product_groups',
                    'second_product_groups.id',
                    '=',
                    'third_product_groups.second_product_group_id'
                )
                ->where('second_product_groups.first_product_group_id', $groupId)
        );
    }

    public function scopeInSecondProductGroup(Builder $query, int $groupId): Builder
    {
        if ($groupId <= 0) {
            return $query->whereRaw('1 = 0');
        }

        return $query->whereIn(
            $query->qualifyColumn('product_group_id'),
            ThirdProductGroup::query()
                ->select('third_product_groups.id')
                ->where('second_product_group_id', $groupId)
        );
    }

    public function scopeInCurrentProductGroup(Builder $query, int $groupId): Builder
    {
        return $groupId > 0
            ? $query->where('product_group_id', $groupId)
            : $query->whereRaw('1 = 0');
    }

    /**
     * @param  list<string>  $visibleProductTypes
     */
    public function scopeWithVisibleProductGroupPath(Builder $query, array $visibleProductTypes): Builder
    {
        if ($visibleProductTypes === []) {
            return $query->whereRaw('1 = 0');
        }

        return $query->whereIn('product_group_id', self::rootProductGroupSubquery()
            ->where('leaf.is_visible', 1)
            ->where('parent.is_visible', 1)
            ->where('root.is_visible', 1)
            ->whereIn('root.code', $visibleProductTypes));
    }

    public function scopeUnderRootProductGroup(Builder $query, ?string $code = null, ?string $productType = null): Builder
    {
        $code = trim((string) $code);
        $productType = trim((string) $productType);

        if ($code === '' && $productType === '') {
            return $query;
        }

        return $query->whereIn('product_group_id', self::rootProductGroupSubquery()
            ->when($code !== '', fn (Builder $builder) => $builder->where('root.code', $code))
            ->when($productType !== '', fn (Builder $builder) => $builder->where('root.product_type', ProductType::normalizeBusinessValue($productType))));
    }

    private static function rootProductGroupSubquery(): Builder
    {
        return ThirdProductGroup::query()
            ->select('leaf.id')
            ->from('third_product_groups as leaf')
            ->join('second_product_groups as parent', 'parent.id', '=', 'leaf.second_product_group_id')
            ->join('first_product_groups as root', 'root.id', '=', 'parent.first_product_group_id');
    }

    public function getPriceByBillingCycle(string $cycle): float
    {
        $pricing = $this->pricing;

        if (array_key_exists($cycle, $pricing)) {
            return round((float) ($pricing[$cycle] ?? 0), 2);
        }

        $monthly = $pricing['monthly'] ?? null;
        $months = self::BILLING_CYCLE_MONTHS[$cycle] ?? 0;

        if ($monthly === null || $months <= 0 || ! is_numeric($monthly)) {
            return 0;
        }

        return round((float) $monthly * $months, 2);
    }

    /**
     * 按计费周期取初装费（对齐魔方定价表「每周期两个数：初装费 + 价格」）。
     *
     * 优先读 setup_fees[cycle]（管理端按周期配置的独立初装费）；该周期未配置
     * 时回落全局 setup_fee 列（既有语义，存量商品不受影响）；都没有按 0 计。
     */
    /**
     * 商品级推介佣金率（对齐魔方商品编辑的「推介佣金」）。
     *
     * 返回 null 表示跟随会员等级/全局费率（存量商品行为）；返回 > 0 的
     * 百分比表示覆盖等级费率。0 与负值一律视为「未配置」。
     */
    public function referralRewardRate(): ?float
    {
        // casts decimal:2 → 已是 float|null；直连 DB 的字符串形态也按数值处理
        /** @var float|string|null $raw */
        $raw = $this->referral_reward_rate ?? null;
        if ($raw === null) {
            return null;
        }

        $rate = round((float) $raw, 2);

        return $rate > 0 ? $rate : null;
    }

    /**
     * 付款类型（对齐魔方 pay_type）：未知值回落 recurring，
     * 不改变存量商品行为。
     */
    public function payType(): string
    {
        return ProductPayType::normalize($this->pay_type ?? null);
    }

    /**
     * setup_fees 的解码视图：JSON 列经 casts 是数组，未经 casts（旧读法/直连）
     * 可能是 JSON 字符串——两种形态都归一成数组。
     */
    public function setupFeesArray(): array
    {
        /** @var array|string|null $raw casts 下是数组；直连 DB/旧读法可能是 JSON 字符串 */
        $raw = $this->setup_fees ?? null;

        if (is_array($raw)) {
            return $raw;
        }

        if (is_string($raw) && $raw !== '') {
            $decoded = json_decode($raw, true);

            return is_array($decoded) ? $decoded : [];
        }

        return [];
    }

    public function getSetupFeeByBillingCycle(?string $cycle = null): float
    {
        $fees = $this->setupFeesArray();
        $key = trim((string) $cycle);

        if ($key !== '' && isset($fees[$key]) && is_numeric($fees[$key])) {
            return round(max((float) $fees[$key], 0), 2);
        }

        return round(max((float) ($this->setup_fee ?? 0), 0), 2);
    }

    /**
     * 是否提供试用：开关打开、时长 > 0、且每人台数不为 0 才算。
     *
     * 三个条件缺一不可：
     *   - trial_days=0 时试用服务立刻到期，开通即暂停，比不提供更糟；
     *   - trial_max_per_user=0 表示「不允许试用」（魔方 pay_ontrial_num 同语义）。
     */
    public function hasTrial(): bool
    {
        return (int) ($this->trial_enabled ?? 0) === 1
            && (int) ($this->trial_days ?? 0) > 0
            && $this->trialMaxPerUser() !== 0
            // 试用必须有价：站点没有任何 0 元商品，试用价 0.00 只可能是
            // 配置漏填或上游 ontrial=-1（未配置）被误当成免费，绝不能放行。
            && round((float) ($this->trial_price ?? 0), 2) > 0;
    }

    /**
     * 试用时长单位：day / hour（对齐魔方 pay_ontrial_cycle_type）。
     */
    public function trialCycleType(): string
    {
        $type = strtolower(trim((string) ($this->trial_cycle_type ?? 'day')));

        return in_array($type, ['day', 'hour'], true) ? $type : 'day';
    }

    /**
     * 每人最多可持有的试用台数：-1 表示不限，0 表示不允许试用。
     */
    public function trialMaxPerUser(): int
    {
        // 直接读原始属性：限列查询可能没带上这一列，cast 之后 PHPStan 认为恒为 int，
        // 但运行时确实可能是 null（未选列），这里按「未配置」处理。
        $raw = $this->attributes['trial_max_per_user'] ?? null;

        // 旧数据只有 trial_once_per_user（1/0）：未填新列时按它换算
        if ($raw === null) {
            return (int) ($this->trial_once_per_user ?? 1) === 1 ? 1 : -1;
        }

        return (int) $raw;
    }

    /**
     * 试用次数统计口径：1=只统计已开通服务；0=统计全部（含已暂停/到期）。
     * 对齐魔方 pay_ontrial_num_rule。
     */
    public function trialCountsActiveOnly(): bool
    {
        return (int) ($this->trial_num_rule ?? 0) === 1;
    }

    /**
     * 试用资格：email / phone / wechat / realname 的子集（对齐 pay_ontrial_condition）。
     *
     * @return list<string>
     */
    public function trialConditions(): array
    {
        $allowed = ['email', 'phone', 'wechat', 'realname'];
        $conditions = (array) ($this->trial_conditions ?? []);

        return array_values(array_intersect($allowed, array_map(
            static fn ($item): string => strtolower(trim((string) $item)),
            $conditions
        )));
    }

    /**
     * 试用价（试用周期的应付金额），未配置试用返回 0。
     */
    public function trialPrice(): float
    {
        if (! $this->hasTrial()) {
            return 0;
        }

        return round((float) ($this->trial_price ?? 0), 2);
    }

    /**
     * 试用到期时间：从给定时间推进 trial_days 天；不可试用返回 null。
     *
     * 不走 BillingCycle::advance（试用不属于自然月周期，月数为 0 会返回 null），
     * 这里按天推进——与魔方财务 pay_ontrial_cycle_type=day 的语义一致。
     */
    public function trialExpiry(?Carbon $from = null): ?Carbon
    {
        if (! $this->hasTrial()) {
            return null;
        }

        $base = ($from ?? now())->copy();

        return $this->trialCycleType() === 'hour'
            ? $base->addHours((int) $this->trial_days)
            : $base->addDays((int) $this->trial_days);
    }

    public function getTypeAttribute(): ?string
    {
        $value = $this->getProductTypeAttribute($this->attributes['product_type'] ?? null);

        return $value !== '' ? $value : null;
    }

    public function setTypeAttribute(?string $value): void
    {
        $this->attributes['product_type'] = $value;
    }

    private function normalizeLegacyPricing(array $pricing): array
    {
        return collect($pricing)
            ->filter(fn ($amount, $cycle) => is_string($cycle) && $cycle !== '')
            ->mapWithKeys(fn ($amount, $cycle) => [
                (string) $cycle => is_numeric($amount) ? number_format((float) $amount, 2, '.', '') : '0.00',
            ])
            ->all();
    }

    private function decodeJsonArrayAttribute(mixed $value): array
    {
        if (is_array($value)) {
            return $value;
        }

        if (is_string($value) && trim($value) !== '') {
            $decoded = json_decode($value, true);

            return is_array($decoded) ? $decoded : [];
        }

        return [];
    }

    public static function optionalSelectColumns(array $columns): array
    {
        $connectionName = (new static)->getConnectionName() ?: config('database.default', 'default');

        try {
            $available = self::cachedProductColumns($connectionName);

            return array_values(array_filter(
                $columns,
                static fn (string $column): bool => in_array(strtolower($column), $available, true)
            ));
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * 按连接缓存 products 表的列清单（小写），避免在单次请求/测试中
     * 重复触发 getColumnListing（SQLite 下为 pragma_table_xinfo）造成 N+1 表结构查询。
     */
    protected static function cachedProductColumns(string $connectionName): array
    {
        if (isset(self::$productColumnsCache[$connectionName])) {
            return self::$productColumnsCache[$connectionName];
        }

        $columns = array_map('strtolower', DB::connection($connectionName)->getSchemaBuilder()->getColumnListing('products'));

        return self::$productColumnsCache[$connectionName] = $columns;
    }

    public static function buildIdcMirrorPayload(self $product, ?string $slug = null): array
    {
        $connection = $product->getConnection();
        $schema = $connection->getSchemaBuilder();
        $payload = [];

        $encodeJson = static fn (array $value): string => json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $setIfColumnExists = static function (string $column, mixed $value) use (&$payload, $schema): void {
            if ($schema->hasColumn('products', $column)) {
                $payload[$column] = $value;
            }
        };

        $setIfColumnExists('product_type', (string) ($product->product_type ?: 'other'));
        $setIfColumnExists('console_template', $product->console_template);
        $setIfColumnExists('product_group_id', (int) ($product->product_group_id ?? 0) ?: null);
        $setIfColumnExists('custom_display_name', $product->custom_display_name);
        $setIfColumnExists('remark', $product->remark);
        $setIfColumnExists('pricing', $encodeJson((array) ($product->pricing ?? [])));
        $setIfColumnExists('setup_fee', number_format((float) ($product->setup_fee ?? 0), 2, '.', ''));
        $setIfColumnExists('config_options', $encodeJson((array) ($product->config_options ?? [])));
        $setIfColumnExists('purchase_requires', $encodeJson((array) ($product->purchase_requires ?? [])));
        $setIfColumnExists('stock', (int) ($product->stock ?? -1));
        $setIfColumnExists('status', (int) ($product->status ?? 1));
        $setIfColumnExists('sort_order', (int) ($product->sort_order ?? 0));
        $setIfColumnExists('auto_setup', (int) ($product->auto_setup ?? 0));
        $setIfColumnExists('deleted_at', null);
        $setIfColumnExists('created_at', $product->created_at ?? now());
        $setIfColumnExists('updated_at', $product->updated_at ?? now());

        return $payload;
    }

    /**
     * @return array{0:?FirstProductGroup,1:?SecondProductGroup,2:?ThirdProductGroup}
     */
    public function resolvedProductGroupHierarchy(): array
    {
        $third = $this->relationLoaded('productGroup') ? $this->productGroup : null;
        $second = $third?->relationLoaded('secondProductGroup') ? $third->secondProductGroup : null;
        $first = $second?->relationLoaded('firstProductGroup') ? $second->firstProductGroup : null;

        return [$first, $second, $third];
    }
}
