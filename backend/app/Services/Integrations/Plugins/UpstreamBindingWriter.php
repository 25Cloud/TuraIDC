<?php

declare(strict_types=1);

namespace App\Services\Integrations\Plugins;

use App\Models\Product;
use App\Models\Supplier;
use App\Services\Integrations\Plugins\Concerns\PersistsBindingRowsOnChange;
use App\Services\Upstream\ProviderKey;
use App\Services\Upstream\ProviderRegistry;
use App\Services\Upstream\Support\WebSessionCookieParser;
use App\Support\DatabaseSchema;
use App\Support\VersionedJson;
use Illuminate\Support\Facades\DB;

class UpstreamBindingWriter
{
    use PersistsBindingRowsOnChange;

    /**
     * @param  array<string, mixed>|null  $bindingPayload
     */
    public function syncSupplierBinding(Supplier $supplier, ?array $bindingPayload = null): ?int
    {
        if (! $this->hasTables(['supplier_plugin_bindings', 'integration_plugins'])) {
            return null;
        }

        $bindingPayload ??= [];
        $existingBinding = $this->existingSupplierBinding((int) $supplier->id);
        $providerKey = trim((string) ($bindingPayload['provider_key'] ?? $existingBinding?->provider_key ?? ''));
        $pluginId = $this->pluginIdForProvider($providerKey);
        if ($providerKey === '' || $pluginId === null) {
            return null;
        }

        $environment = $this->nullableString(
            $bindingPayload['environment'] ?? $existingBinding?->environment ?? null,
            60
        ) ?? 'production';
        $identity = [
            'supplier_id' => (int) $supplier->id,
            'plugin_id' => $pluginId,
            'environment' => $environment,
        ];
        $existingRow = $this->findBindingRow('supplier_plugin_bindings', $identity);

        $existingSecrets = $this->existingSupplierSecrets((int) $supplier->id, $pluginId, $environment);
        $providerConfig = is_array($bindingPayload['provider_config'] ?? null)
            ? (array) $bindingPayload['provider_config']
            : (is_array($existingSecrets['provider_config'] ?? null) ? (array) $existingSecrets['provider_config'] : []);
        $apiKey = $this->nullableString($bindingPayload['api_key'] ?? null, 255);
        if ($apiKey === null) {
            $apiKey = $this->nullableString($existingSecrets['api_key'] ?? null, 255);
        }

        // 上游 Web 会话 Cookie 纳入加密存储：优先 bindingPayload 显式提交，
        // 其次从供应商 notes 的会话 Cookie 行提取迁入（历史明文），最后保留既有 secret。
        $webSessionCookie = $this->nullableString($bindingPayload['web_session_cookie'] ?? null, 4000);
        if ($webSessionCookie === null) {
            $webSessionCookie = $this->nullableString(
                $this->webSessionCookieFromNotes((string) ($supplier->notes ?? '')),
                4000
            );
        }
        if ($webSessionCookie === null) {
            $webSessionCookie = $this->nullableString($existingSecrets['web_session_cookie'] ?? null, 4000);
        }

        $now = now();
        $secretPayload = [
            'api_key' => $apiKey,
            'web_session_cookie' => $webSessionCookie,
            'provider_config' => $providerConfig,
        ];
        $payload = [
            'supplier_id' => (int) $supplier->id,
            'plugin_id' => $pluginId,
            'provider_key' => $providerKey,
            'environment' => $environment,
            'status' => (int) ($bindingPayload['status'] ?? $existingBinding?->status ?? $supplier->status ?? 0),
            'ticket_delivery_enabled' => $providerKey === ProviderKey::ZJMF_FINANCE_API
                ? (int) ($bindingPayload['ticket_delivery_enabled'] ?? $existingBinding?->ticket_delivery_enabled ?? 0)
                : 0,
            'priority' => (int) ($bindingPayload['priority'] ?? $existingBinding?->priority ?? $supplier->sort_order ?? 0),
            'base_url' => $this->nullableString($bindingPayload['base_url'] ?? $existingBinding?->base_url ?? null, 255),
            'account_name' => $this->nullableString($bindingPayload['account_name'] ?? $existingBinding?->account_name ?? null, 120),
            'config_json' => $this->encodeJson([
                'legacy_supplier_code' => $this->nullableString($supplier->code ?? null, 120),
                'provider_config_present' => $providerConfig !== [],
                'source' => 'supplier_upsert',
            ]),
            'secret_json' => $this->stableEncryptedSecrets(
                $existingRow->secret_json ?? null,
                $secretPayload,
                $existingSecrets
            ),
            'has_secret_json' => $this->encodeJson($this->supplierSecretMap($providerKey, $secretPayload)),
            'updated_at' => $now,
        ];

        if ($existingRow === null) {
            $bindingId = (int) DB::table('supplier_plugin_bindings')
                ->insertGetId(array_merge($payload, ['created_at' => $now]));

            return $bindingId > 0 ? $bindingId : null;
        }

        // 定时同步与「确保绑定存在」路径会反复调用本方法，数据没变就不落 UPDATE：
        // 无条件重写会为每行产生完整的前后镜像 binlog，是绑定表写入放大的直接来源。
        $this->updateBindingRowOnChange('supplier_plugin_bindings', $existingRow, $payload);

        return (int) $existingRow->id;
    }

    /**
     * @param  array<string, mixed>|null  $upstreamSnapshot
     * @param  array<int, mixed>|array<string, mixed>|null  $optionSchema
     */
    public function syncProductBinding(
        Product $product,
        ?Supplier $supplier = null,
        mixed $upstreamProductId = null,
        ?array $upstreamSnapshot = null,
        ?array $optionSchema = null,
        ?array $productConfig = null,
    ): ?int {
        if (! $this->hasTables(['supplier_plugin_bindings', 'product_upstream_bindings', 'integration_plugins'])) {
            return null;
        }

        $existingProductBindingId = $this->existingProductBindingId((int) $product->id);
        $supplier ??= app(PluginBindingResolver::class)->supplierForProduct($product);
        if (! $supplier instanceof Supplier) {
            return $existingProductBindingId;
        }

        $supplierBindingId = $this->syncSupplierBinding($supplier) ?? $this->existingSupplierBindingId($supplier);
        if ($supplierBindingId === null) {
            return null;
        }

        $supplierBinding = DB::table('supplier_plugin_bindings')->where('id', $supplierBindingId)->first();
        if ($supplierBinding === null) {
            return null;
        }

        $resolvedUpstreamProductId = trim((string) ($upstreamProductId ?? ''));
        // 魔方云可按节点与镜像开通，不要求远端套餐 ID；其它 provider 仍必须有 SKU。
        $isProviderOnlyBinding = $resolvedUpstreamProductId === ''
            && trim((string) ($supplierBinding->provider_key ?? '')) === ProviderKey::MOFANG_CLOUD_API;
        if ($isProviderOnlyBinding) {
            // 已有带远端套餐号的绑定（原生 V10/其他采购商品）时，不带 SKU 的同步只是确保绑定存在，
            // 绝不能另外插入一条空 SKU 的 provider-only 记录改变解析结果。
            $hasRemoteProduct = DB::table('product_upstream_bindings')
                ->where('product_id', (int) $product->id)
                ->where('upstream_product_id', '<>', '')
                ->exists();
            if ($hasRemoteProduct) {
                return $existingProductBindingId;
            }
        }
        if ($resolvedUpstreamProductId === '' && ! $isProviderOnlyBinding) {
            return $existingProductBindingId;
        }

        $now = now();
        $identity = [
            'product_id' => (int) $product->id,
            'supplier_plugin_binding_id' => $supplierBindingId,
            'upstream_product_id' => $resolvedUpstreamProductId,
        ];
        $existingRow = $this->findBindingRow('product_upstream_bindings', $identity);
        $storedPolicy = VersionedJson::decodeToArray($existingRow->provision_policy_json ?? null);
        $policy = $storedPolicy ?? [];
        $policy['purchase_requires'] = (array) ($product->purchase_requires ?? []);
        if ($productConfig !== null) {
            // 只合并本次显式提供的采购配置，保留既有 product_config 字段（如 max_cycle_costs）。
            $policy['product_config'] = array_replace(
                is_array($policy['product_config'] ?? null) ? $policy['product_config'] : [],
                $productConfig,
            );
        }

        $payload = [
            'product_id' => (int) $product->id,
            'supplier_plugin_binding_id' => $supplierBindingId,
            'plugin_id' => (int) $supplierBinding->plugin_id,
            'provider_key' => (string) $supplierBinding->provider_key,
            'upstream_product_id' => $resolvedUpstreamProductId,
            'upstream_product_snapshot_json' => $this->encodeJson($upstreamSnapshot ?? [
                'name' => $product->supplier_product_name ?: $product->name,
                'source' => $isProviderOnlyBinding ? 'provider_only_binding' : 'product_sync',
                'remote_product_id_available' => ! $isProviderOnlyBinding,
            ]),
            'option_schema_json' => $this->encodeJson($optionSchema ?? (array) ($product->config_options ?? [])),
            'auto_setup' => (int) ($product->auto_setup ?? 0) === 1 ? 1 : 0,
            'status' => (int) ($product->status ?? 0),
            'last_synced_at' => $isProviderOnlyBinding ? null : $now,
            'last_sync_error' => null,
            'updated_at' => $now,
        ];
        // 库存/快照同步只更新自己的列；采购策略未变化时不回写整列，
        // 避免整列覆盖抹掉管理员保存的 product_config.max_cycle_costs 等设置。
        if ($storedPolicy === null || $policy != $storedPolicy) {
            $payload['provision_policy_json'] = $this->encodeJson($policy);
        }

        if ($existingRow === null) {
            $bindingId = (int) DB::table('product_upstream_bindings')
                ->insertGetId(array_merge($payload, ['created_at' => $now]));

            return $bindingId > 0 ? $bindingId : null;
        }

        // 库存同步每个槽位都会为全部已绑定商品回写快照，服务详情每次访问也会调到这里；
        // 快照里的 synced_at 与 last_synced_at 属易变字段，不参与比对，
        // 否则「数据没变」也会被判定成有变化，等于没有收敛写入。
        $this->updateBindingRowOnChange('product_upstream_bindings', $existingRow, $payload);

        return (int) $existingRow->id;
    }

    private function pluginIdForProvider(string $providerKey): ?int
    {
        if ($providerKey === '' || ! DatabaseSchema::hasTable('integration_plugins')) {
            return null;
        }

        $plugin = DB::table('integration_plugins')
            ->where('domain', PluginDomain::UPSTREAM)
            ->where(static function ($query) use ($providerKey): void {
                $query->where('plugin_key', $providerKey)
                    ->orWhere('slug', $providerKey);
            })
            ->orderByDesc('status')
            ->orderBy('id')
            ->first(['id']);

        return $plugin === null ? null : (int) $plugin->id;
    }

    private function existingSupplierBindingId(Supplier $supplier): ?int
    {
        $binding = $this->existingSupplierBinding((int) $supplier->id);

        return $binding === null ? null : (int) $binding->id;
    }

    private function existingSupplierBinding(int $supplierId): ?object
    {
        if ($supplierId <= 0 || ! DatabaseSchema::hasTable('supplier_plugin_bindings')) {
            return null;
        }

        return DB::table('supplier_plugin_bindings')
            ->where('supplier_id', $supplierId)
            ->orderByDesc('status')
            ->orderByDesc('priority')
            ->orderByDesc('id')
            ->first();
    }

    private function existingProductBindingId(int $productId): ?int
    {
        if ($productId <= 0 || ! DatabaseSchema::hasTable('product_upstream_bindings')) {
            return null;
        }

        $binding = DB::table('product_upstream_bindings')
            ->where('product_id', $productId)
            ->orderByDesc('status')
            ->orderByDesc('id')
            ->first(['id']);

        return $binding === null ? null : (int) $binding->id;
    }

    /**
     * @return array<string, mixed>
     */
    private function existingSupplierSecrets(int $supplierId, int $pluginId, string $environment = 'production'): array
    {
        if ($supplierId <= 0 || $pluginId <= 0) {
            return [];
        }

        $encrypted = DB::table('supplier_plugin_bindings')
            ->where('supplier_id', $supplierId)
            ->where('plugin_id', $pluginId)
            ->where('environment', $environment)
            ->value('secret_json');

        return $this->decryptBindingSecrets(is_string($encrypted) ? $encrypted : null);
    }

    /**
     * @param  array<int, string>  $tables
     */
    private function hasTables(array $tables): bool
    {
        foreach ($tables as $table) {
            if (! DatabaseSchema::hasTable($table)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<string, mixed>|null  $payload
     */
    private function encodeJson(?array $payload): ?string
    {
        if ($payload === null || $payload === []) {
            return null;
        }

        return json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * @param  array<string, mixed>  $secrets
     * @return array<string, bool>|null
     */
    private function hasSecretMap(array $secrets): ?array
    {
        $map = [];
        foreach ($secrets as $key => $value) {
            if ($value !== null && $value !== '' && $value !== []) {
                $map[$key] = true;
            }
        }

        return $map === [] ? null : $map;
    }

    /**
     * @param  array<string, mixed>  $secrets
     * @return array<string, bool>|null
     */
    private function supplierSecretMap(string $providerKey, array $secrets): ?array
    {
        $map = [];

        if ($this->nullableString($secrets['api_key'] ?? null, 255) !== null) {
            $map['api_key'] = true;
        }

        if ($this->nullableString($secrets['web_session_cookie'] ?? null, 4000) !== null) {
            $map['web_session_cookie'] = true;
        }

        $providerConfig = is_array($secrets['provider_config'] ?? null) ? (array) $secrets['provider_config'] : [];
        $descriptor = app(ProviderRegistry::class)->descriptor($providerKey);
        foreach ((array) ($descriptor?->supplierForm['fields'] ?? []) as $field) {
            if (! is_array($field) || ! (bool) ($field['secret'] ?? false)) {
                continue;
            }

            $key = trim((string) ($field['key'] ?? ''));
            if ($key === '' || $key === 'api_key') {
                continue;
            }

            if ($this->nullableString($providerConfig[$key] ?? null, 1000) !== null) {
                $map[$key] = true;
            }
        }

        return $map === [] ? null : $map;
    }

    /**
     * 从供应商 notes 提取会话 Cookie（JSON 或文本行），用于加密迁入 secret_json。
     */
    private function webSessionCookieFromNotes(string $notes): ?string
    {
        if (trim($notes) === '') {
            return null;
        }

        $cookie = app(WebSessionCookieParser::class)->parse($notes);

        return trim($cookie) !== '' ? $cookie : null;
    }

    private function nullableString(mixed $value, int $maxLength): ?string
    {
        $normalized = trim((string) ($value ?? ''));
        if ($normalized === '') {
            return null;
        }

        return mb_substr($normalized, 0, $maxLength);
    }
}
