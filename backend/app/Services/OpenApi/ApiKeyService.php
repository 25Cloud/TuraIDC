<?php

declare(strict_types=1);

namespace App\Services\OpenApi;

use App\Exceptions\BusinessException;
use App\Models\ApiKey;
use App\Models\User;
use App\Support\IpAllowlistMatcher;
use Illuminate\Support\Str;

class ApiKeyService
{
    /** 自动化读权限：只读域，不继承旧业务域的 write 语义。 */
    public const AUTOMATION_READ_SCOPES = [
        'batch_status',
        'batches',
        'webhooks',
        'deliveries',
        'notifications',
        'security_groups',
        'snapshot_policies',
    ];

    /** 自动化写权限：每个危险动作独立授予 write，旧 services:write 不自动扩权。 */
    public const AUTOMATION_WRITE_SCOPES = [
        'batch_power',
        'batch_auto_renew',
        'batch_renew_order',
        'batch_cancel',
        'webhook_manage',
        'webhook_retry',
        'security_group_manage',
        'snapshot_policy_manage',
    ];

    /**
     * 业务域 => 支持级别（旧域 write 蕴含 read；自动化域固定只读或只写）。
     * 旧 5 域保持原样，尤其 tickets:write 不被收窄。
     */
    public const SCOPE_DOMAINS = [
        'products',
        'orders',
        'services',
        'finance',
        'tickets',
        ...self::AUTOMATION_READ_SCOPES,
        ...self::AUTOMATION_WRITE_SCOPES,
    ];

    /** last_used_at 回写节流窗口（分钟）：该字段仅用于控制台展示，无需逐请求精度 */
    public const LAST_USED_THROTTLE_MINUTES = 5;

    public function __construct(
        private readonly OpenApiConfig $config,
    ) {}

    /** 生成完整密钥（明文仅此一次），返回 [model, plainSecret] */
    public function createForUser(
        User $user,
        string $name,
        array $scopes,
        ?string $expiresAt = null,
        array $ipAllowlist = [],
    ): array {
        $this->assertCanCreate($user);

        $plain = Str::random(32);
        $prefix = ApiKey::KEY_PREFIX.Str::lower(Str::random(8));

        $key = ApiKey::query()->create([
            'user_id' => (int) $user->id,
            'name' => $name,
            'key_prefix' => $prefix,
            'secret_hash' => $this->hashSecret($plain),
            'secret_last4' => Str::substr($plain, -4),
            'scopes' => $this->normalizeScopes($scopes),
            'expires_at' => $expiresAt ?: null,
            'ip_allowlist' => $ipAllowlist !== [] ? array_values($ipAllowlist) : null,
            'status' => ApiKey::STATUS_ENABLED,
        ]);

        return [$key, $plain];
    }

    /**
     * 开放接口密钥的前置校验。
     *
     * 这里约束的是「API 凭据」而不是网页上的资金操作，所以开关独立于账户级策略
     * （open_api.require_phone / require_verified，见 OpenApiConfig）；
     * 账户级要求（实名 / 手机号 / 邮箱是否强制）见 App\Services\Auth\AccountPolicyService。
     */
    public function assertCanCreate(User $user): void
    {
        if (! $this->config->enabled()) {
            throw new BusinessException('系统未开放 API 密钥功能', 40300, 403);
        }
        if ($this->config->requirePhone() && trim((string) $user->phone) === '') {
            throw new BusinessException('请先绑定手机号后再创建 API 密钥', 40300, 403);
        }
        if ($this->config->requireVerified() && ! $user->hasCompletedVerification()) {
            throw new BusinessException('请先完成实名认证后再创建 API 密钥', 40300, 403);
        }

        $count = ApiKey::query()->where('user_id', (int) $user->id)->count();
        if ($count >= $this->config->maxKeysPerUser()) {
            throw new BusinessException('API 密钥数量已达上限', 42200, 422);
        }
    }

    /** 校验密钥：返回 ApiKey 或抛异常 */
    public function resolve(string $secret): ApiKey
    {
        if ($secret === '') {
            throw new BusinessException('缺少 API 密钥', 40100, 401);
        }

        // 按 secret_hash 等值命中，而不是把全表 enabled 密钥载入内存逐行 hash_equals。
        // hashSecret() 是确定性的 sha256(secret + app.key)，同一明文恒映射到同一 hash，
        // 因此可直接用它做索引查找 —— 这正是 Laravel Sanctum 校验 token 的做法
        // （findToken 用 where('token', hash('sha256', $plain))）。
        // 时序安全：攻击者提交的是明文 secret，要让 secret_hash 命中必须先知道 app.key
        // 才能构造出目标 hash；数据库 B-tree 等值查找也不像逐字节 memcmp 那样按前缀短路。
        // 原实现的 O(n) 全表 + 每行实例化 ApiKey 模型，任意 Bearer 头即可触发，是 DoS 面。
        $candidate = ApiKey::query()
            ->where('secret_hash', $this->hashSecret($secret))
            ->where('status', ApiKey::STATUS_ENABLED)
            ->first();

        if (! $candidate) {
            throw new BusinessException('API 密钥无效或已被停用', 40100, 401);
        }

        if ($candidate->isExpired()) {
            throw new BusinessException('API 密钥已过期', 40100, 401);
        }

        return $candidate;
    }

    /**
     * 控制台代理模式：凭登录用户身份读取自己名下仍启用且未过期的密钥。
     *
     * 前端只能提交密钥编号，不能伪造归属；已删除、停用、过期或不属于当前用户的
     * 密钥统一拒绝，不泄露密钥是否存在。
     */
    public function activeOwnedKey(int $userId, int $keyId): ApiKey
    {
        $key = ApiKey::query()
            ->where('user_id', $userId)
            ->enabled()
            ->find($keyId);
        if (! $key instanceof ApiKey || $key->isExpired()) {
            throw new BusinessException('API 密钥不可用或已过期', 40300, 403);
        }

        return $key;
    }

    /** 校验 scope：write 蕴含 read */
    public function assertScope(ApiKey $key, string $domain, string $level): void
    {
        $scopes = is_array($key->scopes) ? $key->scopes : [];
        $granted = (string) ($scopes[$domain] ?? '');

        if (self::supportsScopeLevel($domain, $level)
            && self::supportsScopeLevel($domain, $granted)
            && ($granted === $level || ($level === 'read' && $granted === 'write'))) {
            return;
        }
        throw new BusinessException("当前密钥缺少 {$domain}:{$level} 权限", 40300, 403);
    }

    /** 校验 IP 白名单（支持精确 IP 与 CIDR 网段，见 IpAllowlistMatcher） */
    public function assertIpAllowed(ApiKey $key, string $ip): void
    {
        $allowlist = is_array($key->ip_allowlist) ? array_values(array_filter($key->ip_allowlist)) : [];
        if ($allowlist === [] || IpAllowlistMatcher::matchesAny($ip, $allowlist)) {
            return;
        }
        throw new BusinessException('当前 IP 不在密钥白名单内', 40300, 403);
    }

    /**
     * 记录最近一次使用时间。
     *
     * 节流：同一密钥在窗口期内只回写一次。原先每个请求都 UPDATE 一次 api_keys 行，
     * 高频调用下是稳定的写放大来源（行格式 binlog 下每次 UPDATE 都记整行前后镜像）；
     * 而 last_used_at 只用于控制台展示，分钟级精度已经足够。
     */
    public function touchLastUsed(ApiKey $key): void
    {
        $threshold = now()->subMinutes(self::LAST_USED_THROTTLE_MINUTES);

        if ($key->last_used_at !== null && $key->last_used_at->greaterThan($threshold)) {
            return;
        }

        $key->forceFill(['last_used_at' => now()])->saveQuietly();
    }

    public function normalizeScopes(array $scopes): array
    {
        $normalized = [];
        foreach (self::SCOPE_DOMAINS as $domain) {
            $value = (string) ($scopes[$domain] ?? '');
            if (self::supportsScopeLevel($domain, $value)) {
                $normalized[$domain] = $value;
            }
        }

        return $normalized;
    }

    /**
     * 自动化读域只支持 read、自动化写域只支持 write；旧 5 域保持 read/write 兼容。
     */
    public static function supportsScopeLevel(string $domain, string $level): bool
    {
        if (! in_array($domain, self::SCOPE_DOMAINS, true)) {
            return false;
        }
        if (in_array($domain, self::AUTOMATION_READ_SCOPES, true)) {
            return $level === 'read';
        }
        if (in_array($domain, self::AUTOMATION_WRITE_SCOPES, true)) {
            return $level === 'write';
        }

        return in_array($level, ['read', 'write'], true);
    }

    public function hashSecret(string $secret): string
    {
        return hash('sha256', $secret.config('app.key'));
    }

    /**
     * 部分更新：只改动 $payload 里显式出现的字段，缺失的字段一律保留原值。
     *
     * 用 array_key_exists 而非 isset/??：原实现对 expires_at / ip_allowlist 用
     * `isset(...) ? ... : null`，于是只带 {"name":"x"} 的部分更新会把这两项静默清成
     * null（密钥变成永不过期 + 不限 IP）—— 等于悄悄拆掉两道安全控制。
     * 语义边界：字段缺失 = 保留；字段显式为 null / '' / [] = 采纳其清空意图。
     * （已实测 UpdateApiKeyRequest：未提交的 nullable 字段不会进 validated()，
     * 故 array_key_exists 能可靠区分「缺失」与「显式清空」。）
     */
    public function update(ApiKey $key, array $payload): ApiKey
    {
        if (array_key_exists('name', $payload)) {
            $key->name = (string) $payload['name'];
        }

        if (array_key_exists('scopes', $payload)) {
            $key->scopes = $this->normalizeScopes((array) $payload['scopes']);
        }

        if (array_key_exists('expires_at', $payload)) {
            $expiresAt = $payload['expires_at'];
            $key->expires_at = ($expiresAt === '' || $expiresAt === null) ? null : $expiresAt;
        }

        if (array_key_exists('ip_allowlist', $payload)) {
            $ipAllowlist = $payload['ip_allowlist'];
            $key->ip_allowlist = (is_array($ipAllowlist) && $ipAllowlist !== [])
                ? array_values($ipAllowlist)
                : null;
        }

        $key->save();

        return $key;
    }
}
