<?php

declare(strict_types=1);

namespace App\Contracts\Integrations\Social;

use App\Exceptions\BusinessException;

/**
 * 第三方登录插件的应用层契约。
 *
 * 为什么需要这层：插件类不在 composer autoload 里（由插件机制运行时装载），
 * 控制器若直接 `use TuraIDC\Plugins\Social\Rainbow\RainbowPlugin`，PHPStan 全量分析时
 * 那个类不存在，会报「unknown class」并把所有方法调用判为无效。
 *
 * 有了接口，控制器只依赖接口；具体实现由 SocialLoginPluginResolver 在运行时按
 * 字符串解析（domain/slug -> manifest -> 实例），静态分析看不到插件类。
 */
interface SocialLoginProvider
{
    /** 插件标识，与 user_social_bindings.provider 对应 */
    public function key(): string;

    /** 展示名 */
    public function label(): string;

    /** 是否已启用且至少勾选了一个渠道 */
    public function isEnabled(): bool;

    /**
     * 实际可用的渠道（配置勾选 ∩ 插件支持的）。
     *
     * @return array<int, string>
     */
    public function enabledChannels(): array;

    /**
     * 渠道值 -> 展示名。
     *
     * @return array<string, string>
     */
    public function channelLabels(): array;

    /**
     * 是否允许首次登录自动建号。
     */
    public function autoRegisterEnabled(): bool;

    /**
     * 取第三方授权跳转地址。
     *
     * @throws BusinessException
     */
    public function authorizeUrl(string $channel, string $redirectUri, string $state): string;

    /**
     * 用 authorization code 换第三方用户信息。
     *
     * @return array{social_uid: string, nickname: string, avatar: string, gender: string, location: string, ip: string, raw: array<string, mixed>}
     *
     * @throws BusinessException
     */
    public function fetchUser(string $channel, string $code): array;
}
