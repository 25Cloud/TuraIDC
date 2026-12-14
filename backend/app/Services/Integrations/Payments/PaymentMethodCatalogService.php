<?php

declare(strict_types=1);

namespace App\Services\Integrations\Payments;

use App\Exceptions\BusinessException;
use App\Models\PaymentMethod;
use App\Support\DatabaseSchema;

/**
 * 支付方式展示目录：用户端看到的「支付宝」「微信」只从这里取。
 *
 * 改造前用户端的支付方式文案是插件渠道名与上游支付类型拼出来的
 * （`PaymentGatewayManager::normalizeGatewayOption()` 里 `$name ?: $gatewayName`），
 * 所以会出现「易支付 - 微信」「GorixPay - 支付宝」这类把服务商名字泄给用户的文案。
 *
 * 现在的口径：
 * - 插件只负责报告「我支持哪些上游支付类型」，`name` 留空，不再拼渠道名；
 * - 展示名、图标、第二行说明、排序、启用状态全部来自 `payment_methods`；
 * - 目录按 `method_key` 与选项的 `payment_type`（缺省时用网关 `key`）对齐。
 *
 * 本期 `method_key` 就是传给上游的 `payment_type`（受插件侧白名单约束），
 * 因此「自定义一个新 slug 并让它真正生效」不在本期范围内。
 */
final class PaymentMethodCatalogService
{
    /**
     * 展示名兜底：目录里查不到时用户端只能看到这句，绝不回落到插件名/渠道名。
     */
    public const FALLBACK_DISPLAY_NAME = '在线支付';

    /**
     * 允许的图标令牌（前端映射到本地品牌图标）。除这些令牌外只接受 http(s) 图片地址。
     */
    public const ICON_TOKENS = ['alipay', 'wxpay', 'unionpay', 'card'];

    /**
     * 目录里查不到时的兜底展示名：只覆盖「支付方式」本身的名字（支付宝 / 微信支付），
     * 不含任何服务商名。历史支付记录必须仍然看得懂，也不能因为目录被清空就退化。
     */
    public const BUILTIN_DISPLAY_NAMES = [
        'alipay' => '支付宝',
        'wxpay' => '微信支付',
    ];

    /**
     * 默认播种的两条方式，与迁移里的种子保持一致；「初始化默认两种方式」按钮也用它。
     */
    public const DEFAULTS = [
        ['method_key' => 'alipay', 'display_name' => '支付宝', 'icon' => 'alipay', 'sort_order' => 10],
        ['method_key' => 'wxpay', 'display_name' => '微信支付', 'icon' => 'wxpay', 'sort_order' => 20],
    ];

    /**
     * 把网关选项过一遍展示目录：改名、补图标、按目录排序，并过滤未登记或已禁用的方式。
     *
     * 除 `name` / `label` / `icon` 外的字段（`key`、`option_key`、`payment_type`、
     * `upstream_label` 等）原样保留——下单链路靠它们定位上游，形状不能变。
     *
     * @param  array<int, array<string, mixed>>  $options
     * @return list<array<string, mixed>>
     */
    public function forClient(array $options): array
    {
        $options = array_values(array_filter($options, static fn (mixed $option): bool => is_array($option)));
        if ($options === []) {
            return [];
        }

        // 表不存在（极早期安装）时不能把用户端的支付方式全清空：退化为「不改名、只去渠道名」
        if (! $this->hasTable()) {
            return array_map(fn (array $option): array => $this->decorateWithoutCatalog($option), $options);
        }

        $ranked = [];
        $rank = 0;
        foreach (PaymentMethod::query()->ordered()->get() as $method) {
            $ranked[(string) $method->method_key] = ['method' => $method, 'rank' => $rank];
            $rank++;
        }

        $rows = [];
        foreach ($options as $position => $option) {
            $slug = $this->resolveSlug($option);
            if ($slug === '' || ! isset($ranked[$slug])) {
                // 未登记的方式不展示：管理员没配过展示名的渠道不该凭空出现在用户面前
                continue;
            }

            /** @var PaymentMethod $method */
            $method = $ranked[$slug]['method'];
            if (! $method->enabled) {
                continue;
            }

            $rows[] = [
                'sort' => (int) $method->sort_order,
                'rank' => $ranked[$slug]['rank'],
                'position' => $position,
                'option' => $this->decorateWithCatalog($option, $method, $slug),
            ];
        }

        usort($rows, static fn (array $left, array $right): int => [$left['sort'], $left['rank'], $left['position']]
            <=> [$right['sort'], $right['rank'], $right['position']]);

        return array_values(array_map(static fn (array $row): array => $row['option'], $rows));
    }

    /**
     * 管理端列表（含禁用行）：编辑要能看到并重新启用，所以不过滤。
     *
     * @return list<array<string, mixed>>
     */
    public function listForAdmin(): array
    {
        if (! $this->hasTable()) {
            return [];
        }

        return PaymentMethod::query()
            ->ordered()
            ->get()
            ->map(fn (PaymentMethod $method): array => $this->projection($method))
            ->values()
            ->all();
    }

    /**
     * 新建或更新一条展示方式。`$id` 为空即新建。
     *
     * `method_key`（slug）创建后不可修改：它同时是发给上游的 `payment_type`，
     * 改名会让历史支付记录与上游对应关系一起断掉。需要换 slug 请新建一条。
     *
     * @return array<string, mixed>
     */
    public function save(
        string $methodKey,
        string $displayName,
        ?string $icon,
        ?string $description,
        bool $enabled,
        int $sortOrder,
        ?int $id = null,
    ): array {
        $methodKey = strtolower(trim($methodKey));
        $displayName = trim($displayName);

        throw_if($methodKey === '', new BusinessException('支付方式标识不能为空', 42200));
        throw_if($displayName === '', new BusinessException('支付方式展示名不能为空', 42200));
        throw_if(! $this->hasTable(), new BusinessException('支付方式目录表不存在，请先执行数据库迁移', 42200));

        $icon = trim((string) $icon);
        $description = trim((string) $description);

        $payload = [
            'method_key' => $methodKey,
            'display_name' => $displayName,
            'icon' => $icon !== '' ? $icon : null,
            'description' => $description !== '' ? $description : null,
            'enabled' => $enabled,
            'sort_order' => $sortOrder,
        ];

        if ($id === null) {
            throw_if(
                PaymentMethod::query()->where('method_key', $methodKey)->exists(),
                new BusinessException('已存在相同标识的支付方式', 42200)
            );

            $method = PaymentMethod::query()->create($payload);
        } else {
            $method = PaymentMethod::query()->find($id);
            throw_if(! $method instanceof PaymentMethod, new BusinessException('支付方式不存在', 40400, 404));
            throw_if(
                (string) $method->method_key !== $methodKey,
                new BusinessException('支付方式标识创建后不可修改，需要换标识请新建一条', 42200)
            );

            $method->fill($payload)->save();
            $method->refresh();
        }

        return $this->projection($method);
    }

    public function delete(int $id): void
    {
        throw_if(! $this->hasTable(), new BusinessException('支付方式目录表不存在，请先执行数据库迁移', 42200));

        $method = PaymentMethod::query()->find($id);
        throw_if(! $method instanceof PaymentMethod, new BusinessException('支付方式不存在', 40400, 404));

        // 展示目录只影响「用户端有没有这个入口」，删掉不会动任何历史支付记录
        $method->delete();
    }

    /**
     * 补齐默认两种方式（已存在的不覆盖，避免把管理员改过的展示名重置回默认值）。
     *
     * @return list<array<string, mixed>>
     */
    public function ensureDefaults(): array
    {
        if (! $this->hasTable()) {
            return [];
        }

        foreach (self::DEFAULTS as $row) {
            if (PaymentMethod::query()->where('method_key', $row['method_key'])->exists()) {
                continue;
            }

            PaymentMethod::query()->create([
                'method_key' => $row['method_key'],
                'display_name' => $row['display_name'],
                'icon' => $row['icon'],
                'description' => null,
                'enabled' => true,
                'sort_order' => $row['sort_order'],
            ]);
        }

        return $this->listForAdmin();
    }

    /**
     * 按 slug 取展示名。账单/流水里的「支付方式」列用它，
     * 禁用行也要返回名字——历史记录不该因为下架就变成空白。
     */
    public function displayNameFor(string $methodKey): ?string
    {
        $methodKey = strtolower(trim($methodKey));
        if ($methodKey === '') {
            return null;
        }

        if ($this->hasTable()) {
            $method = PaymentMethod::query()->where('method_key', $methodKey)->first();
            if ($method instanceof PaymentMethod) {
                $displayName = trim((string) ($method->display_name ?? ''));

                return $displayName !== '' ? $displayName : self::FALLBACK_DISPLAY_NAME;
            }
        }

        // 目录没登记（老部署 / 该行被删）：支付宝与微信仍有确定的名字，其余交给调用方回退
        return self::BUILTIN_DISPLAY_NAMES[$methodKey] ?? null;
    }

    /**
     * 选项对应的目录 slug：有 `payment_type` 用它（同一插件下多种支付方式），
     * 否则用网关 key（支付宝这类一插件一方式的场景）。
     *
     * @param  array<string, mixed>  $option
     */
    private function resolveSlug(array $option): string
    {
        $paymentType = strtolower(trim((string) ($option['payment_type'] ?? '')));
        if ($paymentType !== '') {
            return $paymentType;
        }

        return strtolower(trim((string) ($option['key'] ?? '')));
    }

    /**
     * 表不存在时的退化分支：不改名，只保证 `name` 不为空。
     *
     * @param  array<string, mixed>  $option
     * @return array<string, mixed>
     */
    private function decorateWithoutCatalog(array $option): array
    {
        $name = trim((string) ($option['name'] ?? ''));
        $label = trim((string) ($option['label'] ?? ''));

        return [
            ...$option,
            'name' => $name !== '' ? $name : ($label !== '' ? $label : self::FALLBACK_DISPLAY_NAME),
            'label' => $label !== '' ? $label : ($name !== '' ? $name : self::FALLBACK_DISPLAY_NAME),
        ];
    }

    /**
     * @param  array<string, mixed>  $option
     * @return array<string, mixed>
     */
    private function decorateWithCatalog(array $option, PaymentMethod $method, string $slug): array
    {
        $displayName = trim((string) ($method->display_name ?? ''));
        $displayName = $displayName !== '' ? $displayName : self::FALLBACK_DISPLAY_NAME;
        $description = trim((string) ($method->description ?? ''));
        $icon = trim((string) ($method->icon ?? ''));

        return [
            ...$option,
            'method_key' => $slug,
            'name' => $displayName,
            'label' => $description !== '' ? $description : $displayName,
            'icon' => $icon,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function projection(PaymentMethod $method): array
    {
        return [
            'id' => (int) $method->id,
            'method_key' => (string) $method->method_key,
            'display_name' => (string) $method->display_name,
            'icon' => (string) ($method->icon ?? ''),
            'description' => (string) ($method->description ?? ''),
            'enabled' => (bool) $method->enabled,
            'sort_order' => (int) $method->sort_order,
            'updated_at' => $method->updated_at?->format('Y-m-d H:i:s'),
        ];
    }

    private function hasTable(): bool
    {
        return DatabaseSchema::hasTable('payment_methods');
    }
}
