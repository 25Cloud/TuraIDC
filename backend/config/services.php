<?php

declare(strict_types=1);

return [
    // 上游服务商 API（本系统被魔方财务作为上游对接）。
    'zjmf_upstream' => [
        'enabled' => (bool) env('ZJMF_UPSTREAM_ENABLED', true),
        // 下游回推地址（downstream_url）的 SSRF 逃生口：逗号分隔，支持 *.example.com 通配。
        // 留空 = 一律拒绝内网/回环/保留地址；只有当下游与本站同处一个内网时才需要配。
        'downstream_allowed_hosts' => env('ZJMF_UPSTREAM_DOWNSTREAM_ALLOWED_HOSTS', ''),
    ],
];
