<?php

declare(strict_types=1);

namespace App\Services\Integrations\Payments;

use App\Exceptions\BusinessException;
use App\Models\AdminUser;
use App\Models\IntegrationPlugin;
use App\Models\IntegrationPluginBinding;
use App\Services\Integrations\Plugins\PluginConfigRepository;
use App\Services\Integrations\Plugins\PluginDomain;
use App\Services\Integrations\Plugins\PluginManifest;
use App\Services\Integrations\Plugins\PluginScanner;
use App\Support\DatabaseSchema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * 支付渠道实例（同一插件下的多套上游配置）。
 *
 * 背景：一个「易支付」插件可能要同时接多家上游（易支付本体 + GorixPay + 某个自建站），
 * 它们协议相同、只有接口地址与商户号不同。此前插件配置是「1 插件 = 1 套配置」，
 * 换一家就得把原来那套覆盖掉。
 *
 * 这里复用 `integration_plugin_bindings`：该表早已预留 `binding_type=payment`、
 * `binding_key`（在唯一键内）、`config_json`、`secret_json`，语义上就是「同一插件下的
 * 多个具名配置」。插件记录自身的配置继续保留，作为「第一个实例」/兜底：
 *
 * - 没有任何 binding 时，行为与改造前完全一致（读插件配置）；
 * - 有 binding 时，按 binding_key 取对应配置，插件配置作为缺省值补齐。
 *
 * 因此这个改造对存量部署是**零行为变化**的：不上多实例就永远走兜底分支。
 */
class PaymentChannelService
{
    public const BINDING_TYPE = 'payment';

    public const BINDABLE_TYPE = 'global';

    public function __construct(
        private readonly PluginConfigRepository $configRepository,
    ) {}

    /**
     * 列出某插件下的所有渠道实例；没有任何 binding 时返回一个「默认实例」投影，
     * 让管理端界面始终至少有一行可编辑。
     *
     * @return list<array<string, mixed>>
     */
    public function listForPlugin(IntegrationPlugin $plugin): array
    {
        $plugin = $this->ensureBindingTable($plugin);

        if (! $plugin instanceof IntegrationPlugin) {
            return [];
        }

        $bindings = $this->bindingQuery($plugin)->orderByDesc('status')->orderBy('priority')->orderBy('id')->get();

        if ($bindings->isEmpty()) {
            return [$this->defaultChannelProjection($plugin)];
        }

        $manifest = $this->manifestFor($plugin);

        return $bindings
            ->map(fn (IntegrationPluginBinding $binding): array => $this->channelProjection($binding, $manifest))
            ->values()
            ->all();
    }

    /**
     * 解析某个渠道实例的完整配置（含密钥）。`$channelKey` 为空时走插件自身配置，
     * 即改造前的行为。
     *
     * @return array<string, mixed>
     */
    public function resolvedConfig(IntegrationPlugin $plugin, ?string $channelKey = null): array
    {
        $pluginConfig = $this->configRepository->resolvedConfig($plugin);
        $channelKey = trim((string) $channelKey);

        if ($channelKey === '') {
            return $pluginConfig;
        }

        $binding = $this->findBinding($plugin, $channelKey);
        if (! $binding instanceof IntegrationPluginBinding) {
            return $pluginConfig;
        }

        return array_merge(
            $pluginConfig,
            $binding->config_json ?? [],
            $this->decodeSecrets((string) ($binding->secret_json ?? ''))
        );
    }

    /**
     * 默认渠道的 key（优先级最高且启用的那个）。供「下单时没指定渠道」的调用方兜底。
     */
    public function defaultChannelKey(IntegrationPlugin $plugin): ?string
    {
        $binding = $this->bindingQuery($plugin)
            ->where('status', 1)
            ->orderBy('priority')
            ->orderBy('id')
            ->first();

        return $binding instanceof IntegrationPluginBinding ? (string) $binding->binding_key : null;
    }

    /**
     * 新建或更新一个渠道实例。
     *
     * `$secrets` 里只包含本次提交的密钥字段；未提交的密钥保留原值，避免编辑基本字段时
     * 把已保存的私钥清空（与插件配置页「留空表示不修改」保持一致）。
     *
     * @param  array<string, mixed>  $config
     * @param  array<string, mixed>  $secrets
     * @return array<string, mixed>
     */
    public function save(
        IntegrationPlugin $plugin,
        string $channelKey,
        string $name,
        array $config,
        array $secrets = [],
        int $status = 1,
        int $priority = 0,
        ?AdminUser $admin = null,
    ): array {
        $channelKey = trim($channelKey);
        throw_if($channelKey === '', new BusinessException('渠道标识不能为空', 42200));
        throw_if(mb_strlen($channelKey) > 120, new BusinessException('渠道标识过长', 42200));

        $manifest = $this->manifestFor($plugin);
        $this->assertChannelConfigValid($manifest, $channelKey, $config, $secrets);

        $existing = $this->findBinding($plugin, $channelKey);
        $existingSecrets = $existing instanceof IntegrationPluginBinding
            ? $this->decodeSecrets((string) ($existing->secret_json ?? ''))
            : [];
        $mergedSecrets = $this->mergeSecrets($existingSecrets, $secrets);

        $payload = [
            'domain' => PluginDomain::PAYMENT,
            'plugin_id' => (int) $plugin->id,
            'binding_type' => self::BINDING_TYPE,
            'bindable_type' => self::BINDABLE_TYPE,
            'bindable_id' => 0,
            'binding_key' => $channelKey,
            'provider_key' => (string) $plugin->plugin_key,
            'priority' => $priority,
            'status' => $status,
            'config_json' => array_merge($config, ['name' => trim($name) !== '' ? trim($name) : $channelKey]),
            'secret_json' => $mergedSecrets === [] ? null : Crypt::encryptString((string) json_encode($mergedSecrets, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)),
            'has_secret_json' => array_map(static fn (mixed $v): bool => $v !== null && $v !== '', $mergedSecrets),
            'updated_by' => $admin?->id,
        ];

        $binding = DB::transaction(function () use ($existing, $payload, $admin): IntegrationPluginBinding {
            if ($existing instanceof IntegrationPluginBinding) {
                $existing->forceFill($payload)->save();

                return $existing->refresh();
            }

            return IntegrationPluginBinding::query()->create($payload + ['created_by' => $admin?->id]);
        });

        return $this->channelProjection($binding, $manifest);
    }

    public function delete(IntegrationPlugin $plugin, string $channelKey): void
    {
        $binding = $this->findBinding($plugin, trim($channelKey));
        throw_if(! $binding instanceof IntegrationPluginBinding, new BusinessException('渠道不存在', 40400));

        $binding->delete();
    }

    /**
     * 把插件自身配置回填成一条默认渠道。用于「已在使用单配置的存量部署」平滑升级：
     * 回填后管理端能看到原来的配置，不会出现「列表为空以为配置没了」。
     *
     * @return array<string, mixed>
     */
    public function backfillFromPluginConfig(IntegrationPlugin $plugin): array
    {
        $existing = $this->bindingQuery($plugin)->count();
        throw_if($existing > 0, new BusinessException('已有渠道实例，无需回填', 42200));

        $config = $this->configRepository->resolvedConfig($plugin);
        $channelKey = (string) $plugin->plugin_key;

        return $this->save(
            $plugin,
            $channelKey,
            (string) ($plugin->name ?? $channelKey),
            $this->stripSecrets($config),
            $this->extractSecrets($plugin, $config),
            1,
            0,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function defaultChannelProjection(IntegrationPlugin $plugin): array
    {
        $config = $this->configRepository->resolvedConfig($plugin);
        // manifest 必须传：stripSecrets 靠它识别哪些字段是密钥，漏传会把商户密钥原样下发
        $manifest = $this->manifestFor($plugin);

        return [
            'channel_key' => (string) $plugin->plugin_key,
            'name' => (string) ($plugin->name ?? $plugin->plugin_key),
            'status' => (int) $plugin->status,
            'priority' => 0,
            'is_default_config' => true,
            'config' => $this->stripSecrets($config, $manifest),
            'has_secret_values' => array_map(
                static fn (mixed $v): bool => $v !== null && $v !== '',
                $this->extractSecrets($plugin, $config)
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function channelProjection(IntegrationPluginBinding $binding, ?PluginManifest $manifest): array
    {
        // config_json 由模型 casts 成 array，null 时视为空配置
        $config = $binding->config_json ?? [];
        $secrets = $this->decodeSecrets((string) ($binding->secret_json ?? ''));

        return [
            'channel_key' => (string) $binding->binding_key,
            'name' => (string) (data_get($config, 'name') ?? $binding->binding_key),
            'status' => (int) $binding->status,
            'priority' => (int) $binding->priority,
            'is_default_config' => false,
            'config' => $this->stripSecrets($config, $manifest),
            'has_secret_values' => array_map(static fn (mixed $v): bool => $v !== null && $v !== '', $secrets),
        ];
    }

    private function findBinding(IntegrationPlugin $plugin, string $channelKey): ?IntegrationPluginBinding
    {
        if (! $this->hasBindingTable()) {
            return null;
        }

        return $this->bindingQuery($plugin)->where('binding_key', $channelKey)->first();
    }

    /**
     * @return Builder<IntegrationPluginBinding>
     */
    private function bindingQuery(IntegrationPlugin $plugin)
    {
        return IntegrationPluginBinding::query()
            ->where('domain', PluginDomain::PAYMENT)
            ->where('binding_type', self::BINDING_TYPE)
            ->where('plugin_id', (int) $plugin->id);
    }

    private function hasBindingTable(): bool
    {
        return DatabaseSchema::hasTable('integration_plugin_bindings');
    }

    /**
     * 表不存在时（极早期安装）返回 null，调用方据此退回「只有插件配置」的旧行为。
     */
    private function ensureBindingTable(IntegrationPlugin $plugin): ?IntegrationPlugin
    {
        return $this->hasBindingTable() ? $plugin : null;
    }

    private function manifestFor(IntegrationPlugin $plugin): ?PluginManifest
    {
        try {
            return app(PluginScanner::class)
                ->requireManifest((string) $plugin->domain, (string) $plugin->slug);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function stripSecrets(array $config, ?PluginManifest $manifest = null): array
    {
        $secretKeys = $this->secretKeys($manifest);
        if ($secretKeys === []) {
            return $config;
        }

        foreach ($secretKeys as $key) {
            unset($config[$key]);
        }

        return $config;
    }

    /**
     * @return array<string, mixed>
     */
    private function extractSecrets(IntegrationPlugin $plugin, array $config): array
    {
        $secretKeys = $this->secretKeys($this->manifestFor($plugin));
        $secrets = [];
        foreach ($secretKeys as $key) {
            if (array_key_exists($key, $config)) {
                $secrets[$key] = $config[$key];
            }
        }

        return $secrets;
    }

    /**
     * @return list<string>
     */
    private function secretKeys(?PluginManifest $manifest): array
    {
        if (! $manifest instanceof PluginManifest) {
            return [];
        }

        $keys = [];
        foreach ($manifest->configSchema as $item) {
            if (! (bool) ($item['secret'] ?? false)) {
                continue;
            }
            $key = trim((string) ($item['key'] ?? ''));
            if ($key !== '' && ! $this->isDisplayOnly($item)) {
                $keys[] = $key;
            }
        }

        return $keys;
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function isDisplayOnly(array $item): bool
    {
        return in_array((string) ($item['type'] ?? ''), ['notice', 'divider'], true);
    }

    /**
     * @param  array<string, mixed>  $existing
     * @param  array<string, mixed>  $submitted
     * @return array<string, mixed>
     */
    private function mergeSecrets(array $existing, array $submitted): array
    {
        $merged = $existing;
        foreach ($submitted as $key => $value) {
            // 空值表示「不修改」，与插件配置页一致；显式清空应通过专门操作，不做隐式删除
            if ($value === null || $value === '') {
                continue;
            }
            $merged[$key] = $value;
        }

        return $merged;
    }

    /**
     * @param  array<string, mixed>  $config
     * @param  array<string, mixed>  $secrets
     */
    private function assertChannelConfigValid(?PluginManifest $manifest, string $channelKey, array $config, array $secrets): void
    {
        if (! $manifest instanceof PluginManifest) {
            return;
        }

        $resolved = array_merge($config, $secrets);
        foreach ($manifest->configSchema as $item) {
            if (! (bool) ($item['required'] ?? false) || $this->isDisplayOnly($item)) {
                continue;
            }

            $key = trim((string) ($item['key'] ?? ''));
            if ($key === '') {
                continue;
            }

            // enabled 这类开关有默认值，不需要强制提交
            if (in_array($key, ['enabled'], true)) {
                continue;
            }

            $value = $resolved[$key] ?? null;
            if ($value === null || $value === '' || $value === []) {
                throw new BusinessException("渠道「{$channelKey}」缺少必填项：".(string) ($item['title'] ?? $key), 42200);
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeSecrets(string $payload): array
    {
        if (trim($payload) === '') {
            return [];
        }

        try {
            $decoded = json_decode(Crypt::decryptString($payload), true, 512, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            return [];
        }

        return is_array($decoded) ? $decoded : [];
    }
}
