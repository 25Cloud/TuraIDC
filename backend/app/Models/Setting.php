<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class Setting extends Model
{
    public $timestamps = false;

    private const TABLE_NAME = 'settings';

    private const ENCRYPTED_PREFIX = 'enc:';

    private const CACHE_TTL_SECONDS = 600;

    // 魔方财务搬迁的历史模板里残留的品牌占位（IDC Finance），
    // 展示时统一替换为后台配置的当前站点名（app.name 在启动时被 settings.site_name 覆盖）。
    private const BRAND_PLACEHOLDER_PREFIX = 'IDC Finance';

    private const SENSITIVE_KEYS = [
        'verification_key',
        'email_password',
        'sms_access_key',
        'sms_secret_key',
        'geetest_captcha_key',
        'alipay_private_key',
        'alipay_public_key',
        // AI 网关密钥（group=ai）：只存密文，接口只回 has_value 与掩码
        'provider_api_key',
        // 运维告警 webhook（group=alert）：地址里带 key / access_token / hook 凭证，
        // 泄露即可被任意人往运维群里发消息，按凭据处理
        'webhook_wecom',
        'webhook_dingtalk',
        'webhook_feishu',
        'secret_dingtalk',
        'secret_feishu',
    ];

    /**
     * @var array<string, bool>
     */
    private static array $tableExistsCache = [];

    public static function getValue(string $group, string $key, $default = null)
    {
        $values = static::getGroupRawValues($group);

        if (! array_key_exists($key, $values)) {
            return static::normalizeDisplayValue($key, $default);
        }

        return static::normalizeDisplayValue(
            $key,
            static::decodeValue($key, $values[$key])
        );
    }

    public static function setValue(string $group, string $key, $value): void
    {
        static::writeValue($group, $key, $value);
        static::forgetGroupCache($group);
    }

    /**
     * 批量写入同一分组的多个键值，只清一次缓存。
     *
     * 典型场景：后台保存整组设置、首次把默认配置回填到数据库。
     *
     * @param  array<string, mixed>  $values
     */
    public static function setValues(string $group, array $values): void
    {
        if ($values === []) {
            return;
        }

        DB::transaction(function () use ($group, $values) {
            foreach ($values as $key => $value) {
                static::writeValue($group, (string) $key, $value);
            }
        });

        static::forgetGroupCache($group);
    }

    public static function forgetCachedGroup(string $group): void
    {
        static::forgetGroupCache($group);
    }

    /**
     * 清掉所有已知分组的进程缓存。
     *
     * 设置整组走 Cache::remember（TTL 600s）。测试在同一进程里跑几百个用例、
     * 库会被各种方式改写（直接删行、事务回滚），缓存里的旧值会跨用例存活——
     * 典型症状是「单跑绿、整批红」，例如流量包总开关被前面的用例关掉后，
     * 后面的用例读到的仍是关闭状态。测试基类每个用例起点调用它。
     */
    public static function forgetAllCachedGroups(): void
    {
        $groups = DB::table(self::TABLE_NAME)
            ->select('group_key')
            ->distinct()
            ->pluck('group_key')
            ->map(fn ($group) => (string) $group)
            ->all();

        foreach ($groups as $group) {
            // self:: 而非 static::：forgetGroupCache 是 private，子类重写时 static:: 会解析到
            // 子类作用域而不可见，PHPStan 也会按「不安全调用」报错。
            self::forgetGroupCache($group);
        }
    }

    private static function writeValue(string $group, string $key, mixed $value): void
    {
        $encoded = static::encodeValue($key, static::normalizeDisplayValue($key, $value));

        DB::table(self::TABLE_NAME)->updateOrInsert(
            ['group_key' => $group, 'item_key' => $key],
            ['item_value' => $encoded]
        );
    }

    public static function isSensitiveKey(string $key): bool
    {
        return in_array(trim($key), self::SENSITIVE_KEYS, true);
    }

    private static function encodeValue(string $key, mixed $value): mixed
    {
        if (! static::isSensitiveKey($key)) {
            return $value;
        }

        $raw = (string) $value;
        if ($raw === '') {
            return '';
        }

        if (str_starts_with($raw, self::ENCRYPTED_PREFIX)) {
            return $raw;
        }

        return self::ENCRYPTED_PREFIX.Crypt::encryptString($raw);
    }

    private static function decodeValue(string $key, mixed $value): mixed
    {
        if (! static::isSensitiveKey($key)) {
            return $value;
        }

        $raw = (string) $value;
        if ($raw === '') {
            return '';
        }

        if (! str_starts_with($raw, self::ENCRYPTED_PREFIX)) {
            return $raw;
        }

        try {
            return Crypt::decryptString(substr($raw, strlen(self::ENCRYPTED_PREFIX)));
        } catch (\Throwable) {
            return '';
        }
    }

    private static function normalizeDisplayValue(string $key, mixed $value): mixed
    {
        // 统计代码等原样片段不做品牌占位替换：管理员粘贴的 JS 字符串里若恰好出现
        // 平台名占位字面量（注释、域名），被替换后会静默改写代码语义。
        if (self::isRawCodeKey($key) || static::isSensitiveKey($key) || ! is_string($value) || $value === '') {
            return $value;
        }

        $siteName = trim((string) config('app.name', ''));
        if ($siteName === '') {
            return $value;
        }

        return str_replace(
            [self::BRAND_PLACEHOLDER_PREFIX.' 平台', self::BRAND_PLACEHOLDER_PREFIX],
            [$siteName.'平台', $siteName],
            $value
        );
    }

    private static function isRawCodeKey(string $key): bool
    {
        return in_array($key, ['analytics_head_code'], true);
    }

    /**
     * @return array<string, mixed>
     */
    private static function getGroupRawValues(string $group): array
    {
        if (! static::settingsTableExists()) {
            return [];
        }

        $cacheKey = static::groupCacheKey($group);

        try {
            $values = Cache::remember($cacheKey, now()->addSeconds(self::CACHE_TTL_SECONDS), function () use ($group) {
                return DB::table(self::TABLE_NAME)
                    ->where('group_key', $group)
                    ->orderBy('id')
                    ->get(['item_key', 'item_value'])
                    ->mapWithKeys(fn ($item) => [
                        (string) ($item->item_key ?? '') => $item->item_value,
                    ])
                    ->all();
            });
        } catch (QueryException $exception) {
            static::markSettingsTableMissing($exception, $group);

            return [];
        }

        return is_array($values) ? $values : [];
    }

    private static function settingsTableExists(): bool
    {
        $connectionName = (new static)->getConnectionName() ?: config('database.default', 'default');

        if (array_key_exists($connectionName, self::$tableExistsCache)) {
            return self::$tableExistsCache[$connectionName];
        }

        try {
            return self::$tableExistsCache[$connectionName] = Schema::connection($connectionName)->hasTable(self::TABLE_NAME);
        } catch (\Throwable $exception) {
            Log::warning('[settings] 检查 settings 表失败，回退到默认配置', [
                'connection' => $connectionName,
                'message' => $exception->getMessage(),
                'exception' => $exception::class,
            ]);

            return self::$tableExistsCache[$connectionName] = false;
        }
    }

    private static function markSettingsTableMissing(QueryException $exception, string $group): void
    {
        $connectionName = (new static)->getConnectionName() ?: config('database.default', 'default');
        self::$tableExistsCache[$connectionName] = false;

        Log::warning('[settings] 读取 settings 表失败，回退到默认配置', [
            'group' => $group,
            'connection' => $connectionName,
            'message' => $exception->getMessage(),
            'exception' => $exception::class,
        ]);
    }

    private static function forgetGroupCache(string $group): void
    {
        Cache::forget(static::groupCacheKey($group));
    }

    private static function groupCacheKey(string $group): string
    {
        // 设置分组名都是代码硬编码的短英文常量（basic、notification 等），
        // 直接拼接即可：可读性更好，省一次 md5 运算
        return 'settings:group:'.$group;
    }
}
