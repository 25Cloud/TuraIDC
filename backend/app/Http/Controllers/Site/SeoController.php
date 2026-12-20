<?php

declare(strict_types=1);

namespace App\Http\Controllers\Site;

use App\Http\Controllers\Controller;
use App\Services\Integrations\Plugins\PluginRuntimeRegistry;
use App\Services\Site\SeoRenderService;
use Illuminate\Http\Response;

/**
 * 官网 SEO 渲染出口。
 * Nginx 将官网公开路径（/、/products、落地页、公告/帮助等）转发到
 * /seo/www/{path}，由 Laravel 读数据库动态渲染完整 HTML 供搜索引擎采集。
 */
class SeoController extends Controller
{
    public function __construct(
        private readonly SeoRenderService $seoRenderService,
        private readonly PluginRuntimeRegistry $pluginRuntimeRegistry,
    ) {}

    public function render(string $path = ''): Response
    {
        $rendered = $this->seoRenderService->render($path);

        return response($rendered['html'], $rendered['status'], [
            'Content-Type' => 'text/html; charset=UTF-8',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function robots(): Response
    {
        return response($this->seoRenderService->robots(), 200, [
            'Content-Type' => 'text/plain; charset=UTF-8',
        ]);
    }

    public function sitemap(): Response
    {
        return response($this->seoRenderService->sitemap(), 200, [
            'Content-Type' => 'application/xml; charset=UTF-8',
        ]);
    }

    /**
     * IndexNow 钥匙文件（Nginx 把 /indexnow-key.txt 转发到这里）。
     *
     * 密钥属于 SEO 插件的配置，所以这里只是插件能力的出口：插件没装/没启用/密钥为空时
     * 一律 404——绝不能返回一个空文件，那会让提交侧以为「钥匙有效但内容不对」。
     */
    public function indexNowKey(): Response
    {
        $key = '';

        try {
            $result = $this->pluginRuntimeRegistry->execute('addons', 'seo', 'seo.indexnow.key');
            $key = trim((string) ($result['data']['key'] ?? ''));
        } catch (\Throwable) {
            // 插件未安装或未启用：交给下面的 404
        }

        if ($key === '') {
            abort(404);
        }

        return response($key, 200, [
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Cache-Control' => 'public, max-age=600',
        ]);
    }
}
