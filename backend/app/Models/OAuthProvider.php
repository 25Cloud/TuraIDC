<?php

declare(strict_types=1);

namespace App\Models;

use App\Casts\LegacyEncrypted;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * 第三方登录提供商配置。
 *
 * @property int $id
 * @property string $code
 * @property string $name
 * @property string $driver
 * @property bool $enabled
 * @property string $client_id
 * @property string $client_secret_cipher
 * @property string $auth_url
 * @property string $token_url
 * @property string $userinfo_url
 * @property string $scopes
 * @property string $issuer
 * @property bool $auto_register
 * @property int $sort_order
 * @property string $icon
 */
class OAuthProvider extends Model
{
    /**
     * 显式指定表名：Eloquent 的蛇形转换会把 OAuthProvider 拆成
     * o_auth_providers，而迁移建的表是 oauth_providers。
     */
    protected $table = 'oauth_providers';

    public const DRIVER_GITHUB = 'github';

    public const DRIVER_OIDC = 'oidc';

    public const DRIVER_OAUTH2 = 'oauth2';

    public const DRIVERS = [self::DRIVER_GITHUB, self::DRIVER_OIDC, self::DRIVER_OAUTH2];

    protected $fillable = [
        'code',
        'name',
        'driver',
        'enabled',
        'client_id',
        'client_secret_cipher',
        'auth_url',
        'token_url',
        'userinfo_url',
        'scopes',
        'issuer',
        'auto_register',
        'email_claim_enabled',
        'sort_order',
        'icon',
    ];

    protected $hidden = ['client_secret_cipher'];

    /**
     * 密钥必须加密落库：数据库备份、慢查询日志、误开的 SQL 回显都不该带出明文
     * client_secret（上游服务商的密钥一旦泄露，等于任何人都能冒充我们的应用）。
     */
    protected function casts(): array
    {
        return [
            'client_secret_cipher' => LegacyEncrypted::class,
            'enabled' => 'boolean',
            'auto_register' => 'boolean',
            'email_claim_enabled' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    /**
     * @param  Builder<OAuthProvider>  $query
     * @return Builder<OAuthProvider>
     */
    public function scopeEnabled(Builder $query): Builder
    {
        return $query->where('enabled', true);
    }

    /**
     * @param  Builder<OAuthProvider>  $query
     * @return Builder<OAuthProvider>
     */
    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('sort_order')->orderBy('id');
    }

    /**
     * 是否配齐了能发起授权的凭据。
     *
     * 后台允许存「草稿」（先填名字后填密钥），这类记录不能出现在用户端按钮里，
     * 否则点进去必然报错。
     */
    public function isConfigured(): bool
    {
        return trim($this->client_id) !== ''
            && trim((string) $this->client_secret_cipher) !== ''
            && trim($this->auth_url) !== '';
    }
}
