<?php

declare(strict_types=1);

use TuraIDC\Plugins\Addons\Seo\Lib\SeoIndexNowScheduledTask;
use TuraIDC\Plugins\Addons\Seo\SeoPlugin;

return [
    'info' => [
        'domain' => 'addons',
        'slug' => 'seo',
        'key' => 'seo',
        'name' => 'SEO 收录加速（IndexNow）',
        'version' => '1.0.0',
        'entry' => SeoPlugin::class,
        'capabilities' => [
            'addon.indexnow',
            'addon.scheduled_task',
        ],
        'extra' => [
            // 每小时扫一次最近变更的地址推给 IndexNow；插件停用后任务自动消失，
            // 核心不需要知道这个插件装没装（见 docs/develop/plugins/index.md 第 7 节）
            'scheduled_tasks' => [
                SeoIndexNowScheduledTask::class,
            ],
        ],
    ],
    'config' => [
        'intro' => [
            'title' => '关于这项功能',
            'type' => 'notice',
            'theme' => 'info',
            'content' => 'IndexNow 会把「内容变了」直接告诉 Bing、Yandex、Seznam 等引擎，不必等它们按 sitemap 轮询。它只加速发现，不保证收录，也不影响 Google（Google 不支持 IndexNow）。钥匙文件由核心在 /indexnow-key.txt 提供，内容必须与这里填的密钥一致。',
        ],
        'enabled' => [
            'title' => '启用主动提交',
            'type' => 'switch',
            'value' => true,
            'description' => '关闭后仍保留配置与定时任务，但不再向外提交任何地址。',
        ],
        'key' => [
            'title' => 'IndexNow 密钥',
            'type' => 'text',
            'required' => true,
            'placeholder' => '32 位十六进制，例如 6ebfd90b89672e322e4b2aae61ff854a',
            'description' => '生成方式：任意 8-128 位字母数字串。密钥本身是公开的（就明摆在 /indexnow-key.txt），不需要保密，但改它会让旧提交失效。',
        ],
        'endpoint' => [
            'title' => '提交接口',
            'type' => 'url',
            'value' => 'https://api.indexnow.org/indexnow',
            'description' => '默认走官方聚合入口，一次提交分发到所有参与引擎。也可改成单个引擎的地址，例如 https://www.bing.com/indexnow。',
        ],
        'batch_size' => [
            'title' => '单批 URL 上限',
            'type' => 'number',
            'value' => 1000,
            'description' => '协议允许单次 10000 条；留余量避免网关超时。',
        ],
        'max_urls_per_run' => [
            'title' => '每次增量提交上限',
            'type' => 'number',
            'value' => 500,
            'description' => '增量模式每次最多推多少条。商品批量改价时一次可能有上千条变更，截断到合理值避免触发限流。',
        ],
    ],
];
