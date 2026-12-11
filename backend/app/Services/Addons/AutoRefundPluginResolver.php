<?php

declare(strict_types=1);

namespace App\Services\Addons;

use App\Contracts\Addons\AutoRefundUpstreamSync;
use App\Exceptions\BusinessException;
use App\Services\Integrations\Plugins\PluginDomain;
use App\Services\Integrations\Plugins\PluginFileLoader;
use App\Services\Integrations\Plugins\PluginScanner;
use App\Support\OptionalFeature;

/**
 * 把「addons / auto_refund」解析成 AutoRefundUpstreamSync 实例。
 *
 * 与 `SocialLoginPluginResolver` 同一套路：核心只依赖接口，插件类名不出现在核心任何一处。
 * 插件类不在 composer autoload 里（运行时 require），静态期不可见，直接引用会让 PHPStan 报错。
 */
class AutoRefundPluginResolver
{
    public const SLUG = 'auto_refund';

    private const DOMAIN = PluginDomain::ADDONS;

    public function __construct(
        private readonly PluginScanner $scanner,
        private readonly PluginFileLoader $fileLoader,
    ) {}

    /**
     * 解析自助退款插件；未安装或未实现契约时返回 null（调用方按「无能力」处理，不抛错）。
     */
    public function resolve(): ?AutoRefundUpstreamSync
    {
        // 先看管理员是否装且启用：插件被停用/卸载后命令必须静默跳过，
        // 否则「上游地址都没配」的站点会每轮定时任务都白跑一次外网请求。
        if (! OptionalFeature::enabled(OptionalFeature::AUTO_REFUND)) {
            return null;
        }

        $manifest = $this->scanner->find(self::DOMAIN, self::SLUG);

        if ($manifest === null) {
            return null;
        }

        $this->fileLoader->ensureLoaded($manifest);

        $class = $manifest->entryClass;

        if (! class_exists($class)) {
            return null;
        }

        $instance = app($class);

        return $instance instanceof AutoRefundUpstreamSync ? $instance : null;
    }

    /**
     * 解析并断言可用，供明确需要该能力的入口使用。
     *
     * @throws BusinessException 插件缺失或能力不足
     */
    public function resolveOrFail(): AutoRefundUpstreamSync
    {
        $sync = $this->resolve();

        if ($sync === null) {
            throw new BusinessException('自助退款插件未安装或版本过旧（缺少上游复查能力），请先安装并升级插件', 42200);
        }

        return $sync;
    }
}
