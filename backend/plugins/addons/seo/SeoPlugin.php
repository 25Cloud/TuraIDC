<?php

declare(strict_types=1);

namespace TuraIDC\Plugins\Addons\Seo;

use TuraIDC\Plugins\Addons\Seo\Logic\SeoManager;

/**
 * SEO 插件入口。
 *
 * 平台只认 `execute(array $request): array`；具体动作分派在 Logic\SeoManager，
 * 入口类保持薄层，方便以后把动作拆到更多子模块而不动插件清单。
 */
class SeoPlugin
{
    public function __construct(
        private readonly SeoManager $manager,
    ) {}

    /**
     * @param  array<string, mixed>  $request
     * @return array<string, mixed>
     */
    public function execute(array $request): array
    {
        return $this->manager->execute($request);
    }

    /**
     * @return array<string, mixed>
     */
    public function healthCheck(): array
    {
        return $this->manager->healthCheck();
    }
}
