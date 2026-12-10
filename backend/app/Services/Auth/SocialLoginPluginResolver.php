<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Contracts\Integrations\Social\SocialLoginProvider;
use App\Exceptions\BusinessException;
use App\Services\Integrations\Plugins\PluginDomain;
use App\Services\Integrations\Plugins\PluginFileLoader;
use App\Services\Integrations\Plugins\PluginScanner;

/**
 * 把「social / rainbow」解析成 SocialLoginProvider 实例。
 *
 * 控制器与业务层只依赖接口；插件的具体类名不出现在它们任何一处，
 * 这样 PHPStan 做全量静态分析时不会因为插件命名空间不在 autoload 里而报错
 * （插件类由插件机制在运行时 require，静态期不可见）。
 */
class SocialLoginPluginResolver
{
    public const DEFAULT_PROVIDER = 'rainbow';

    private const DOMAIN = PluginDomain::SOCIAL;

    public function __construct(
        private readonly PluginScanner $scanner,
        private readonly PluginFileLoader $fileLoader,
    ) {}

    /**
     * 解析指定第三方登录插件。
     *
     * @throws BusinessException 插件目录缺失或入口类未实现契约
     */
    public function resolve(string $slug = self::DEFAULT_PROVIDER): SocialLoginProvider
    {
        $slug = trim($slug);

        if ($slug === '') {
            $slug = self::DEFAULT_PROVIDER;
        }

        $manifest = $this->scanner->find(self::DOMAIN, $slug);

        if ($manifest === null) {
            throw new BusinessException('第三方登录插件未安装，请联系站点管理员', 42200, 422);
        }

        $this->fileLoader->ensureLoaded($manifest);

        $class = $manifest->entryClass;

        if (! class_exists($class)) {
            throw new BusinessException('第三方登录插件入口类缺失，请重新安装插件', 42200, 422);
        }

        $instance = app($class);

        if (! $instance instanceof SocialLoginProvider) {
            throw new BusinessException('第三方登录插件未实现所需契约，请升级插件', 42200, 422);
        }

        return $instance;
    }
}
