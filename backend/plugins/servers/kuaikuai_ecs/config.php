<?php

declare(strict_types=1);

use App\Services\Upstream\Contracts\ProvidesBatchStatusSync;
use App\Services\Upstream\Contracts\ProvidesBrowserConsole;
use App\Services\Upstream\Contracts\ProvidesCatalogStockSnapshot;
use App\Services\Upstream\Contracts\ProvidesConsoleAccess;
use App\Services\Upstream\Contracts\ProvidesConsoleActionPolicy;
use App\Services\Upstream\Contracts\ProvidesConsoleCatalog;
use App\Services\Upstream\Contracts\ProvidesConsoleRuntime;
use App\Services\Upstream\Contracts\ProvidesDirectInvoiceRenewal;
use App\Services\Upstream\Contracts\ProvidesManagedProductImport;
use App\Services\Upstream\Contracts\ProvidesOrderProvisioning;
use App\Services\Upstream\Contracts\ProvidesProvisioning;
use App\Services\Upstream\Contracts\ProvidesRenewal;
use App\Services\Upstream\Contracts\ProvidesStatusSync;
use App\Services\Upstream\Contracts\ValidatesUpstreamPurchase;
use TuraIDC\Plugins\Servers\KuaikuaiEcs\KuaikuaiEcsPlugin;

/**
 * 快快弹性云上游插件清单（Phase A：目录导入、开通、状态同步、续费与基础控制）。
 *
 * 升级 / 安全组 / 快照策略属于 Phase B，尚未声明能力，避免平台调用未落地的方法。
 */
return [
    'info' => [
        'domain' => 'upstream',
        'slug' => 'kuaikuai_ecs',
        'key' => 'kuaikuai_ecs',
        'name' => '快快弹性云',
        'version' => '1.0.0',
        'entry' => KuaikuaiEcsPlugin::class,
        'capabilities' => [
            ProvidesConsoleCatalog::class,
            ProvidesProvisioning::class,
            ProvidesOrderProvisioning::class,
            ProvidesRenewal::class,
            ProvidesDirectInvoiceRenewal::class,
            ProvidesStatusSync::class,
            ProvidesBatchStatusSync::class,
            ProvidesConsoleRuntime::class,
            ProvidesConsoleAccess::class,
            ProvidesBrowserConsole::class,
            ProvidesConsoleActionPolicy::class,
            ValidatesUpstreamPurchase::class,
            ProvidesManagedProductImport::class,
            ProvidesCatalogStockSnapshot::class,
        ],
    ],
    'config' => [],
];
