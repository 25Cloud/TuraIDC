<?php

declare(strict_types=1);

$v10Products = trim((string) env('ZJMF_UPSTREAM_V10_PRODUCT_IDS', ''));

return [
    // 上游服务商 API（本系统被魔方财务作为上游对接）。
    'zjmf_upstream' => [
        'enabled' => (bool) env('ZJMF_UPSTREAM_ENABLED', true),
        // 下游回推地址（downstream_url）的 SSRF 逃生口：逗号分隔，支持 *.example.com 通配。
        // 留空 = 一律拒绝内网/回环/保留地址；只有当下游与本站同处一个内网时才需要配。
        'downstream_allowed_hosts' => env('ZJMF_UPSTREAM_DOWNSTREAM_ALLOWED_HOSTS', ''),
        // V10 原生供应商协议（预算/只读阶段）。目录、试算默认全部关闭，必须显式配置商品范围。
        // 只有单独的星号才自动纳入新上架商品；空值或混合输入不能意外放开整个目录。
        'v10_all_products' => $v10Products === '*',
        'v10_product_ids' => array_values(array_unique(array_map('intval', array_filter(
            array_map('trim', explode(',', $v10Products)),
            static fn (string $id): bool => filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) !== false,
        )))),
        // 自动新购开关保留给后续阶段；当前 main 不提供带绑定的 clear/settle/pay 路由。
        'v10_purchase_enabled' => env('ZJMF_UPSTREAM_V10_PURCHASE_ENABLED', false) === true,
    ],
];
