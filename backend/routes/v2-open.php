<?php

use App\Http\Controllers\Open\V2\OpenBatchController;
use App\Http\Controllers\Open\V2\OpenCatalogController;
use App\Http\Controllers\Open\V2\OpenFinanceController;
use App\Http\Controllers\Open\V2\OpenOrderController;
use App\Http\Controllers\Open\V2\OpenProductController;
use App\Http\Controllers\Open\V2\OpenSecurityGroupController;
use App\Http\Controllers\Open\V2\OpenServiceController;
use App\Http\Controllers\Open\V2\OpenSnapshotPolicyController;
use App\Http\Controllers\Open\V2\OpenTicketController;
use App\Http\Controllers\Open\V2\OpenWebhookController;
use Illuminate\Support\Facades\Route;

// 静态批量状态必须先于 /services/{service}。
Route::get('/services/batch-status', [OpenBatchController::class, 'statuses'])
    ->middleware(['api.key:batch_status,read']);

Route::post('/batches/power', [OpenBatchController::class, 'power'])
    ->middleware([
        'api.key:batch_power,write',
        'throttle:open-api-write',
        'throttle:5,1,open-automation-power',
    ]);
Route::post('/batches/auto-renew', [OpenBatchController::class, 'autoRenew'])
    ->middleware([
        'api.key:batch_auto_renew,write',
        'throttle:open-api-write',
        'throttle:5,1,open-automation-auto-renew',
    ]);
Route::post('/batches/renewals', [OpenBatchController::class, 'renew'])
    ->middleware([
        'api.key:batch_renew_order,write',
        'throttle:open-api-write',
        'throttle:5,1,open-automation-renew',
    ]);
Route::get('/batches', [OpenBatchController::class, 'batches'])
    ->middleware('api.key:batches,read');
Route::get('/batches/{batch}', [OpenBatchController::class, 'batch'])
    ->where('batch', '[1-9][0-9]{0,17}')
    ->middleware('api.key:batches,read');
Route::get('/batches/{batch}/items', [OpenBatchController::class, 'items'])
    ->where('batch', '[1-9][0-9]{0,17}')
    ->middleware('api.key:batches,read');
Route::post('/batches/{batch}/cancel', [OpenBatchController::class, 'cancel'])
    ->where('batch', '[1-9][0-9]{0,17}')
    ->middleware([
        'api.key:batch_cancel,write',
        'throttle:open-api-write',
        'throttle:5,1,open-automation-cancel',
    ]);

Route::get('/webhooks/events', [OpenWebhookController::class, 'events'])
    ->middleware('api.key:webhooks,read');
Route::get('/webhooks', [OpenWebhookController::class, 'hooks'])
    ->middleware('api.key:webhooks,read');
Route::post('/webhooks/create', [OpenWebhookController::class, 'create'])
    ->middleware([
        'api.key:webhook_manage,write',
        'throttle:open-api-write',
        'throttle:5,1,open-automation-webhook-create',
    ]);
Route::get('/webhooks/{webhook}', [OpenWebhookController::class, 'hook'])
    ->where('webhook', '[1-9][0-9]{0,17}')
    ->middleware('api.key:webhooks,read');
Route::post('/webhooks/{webhook}/verify', [OpenWebhookController::class, 'verify'])
    ->where('webhook', '[1-9][0-9]{0,17}')
    ->middleware([
        'api.key:webhook_manage,write',
        'throttle:open-api-write',
        'throttle:5,1,open-automation-webhook-verify',
    ]);
Route::post('/webhooks/{webhook}/test', [OpenWebhookController::class, 'ping'])
    ->where('webhook', '[1-9][0-9]{0,17}')
    ->middleware([
        'api.key:webhook_manage,write',
        'throttle:open-api-write',
        'throttle:5,1,open-automation-webhook-test',
    ]);
Route::post('/webhooks/{webhook}/pause', [OpenWebhookController::class, 'pause'])
    ->where('webhook', '[1-9][0-9]{0,17}')
    ->middleware([
        'api.key:webhook_manage,write',
        'throttle:open-api-write',
        'throttle:5,1,open-automation-webhook-pause',
    ]);
Route::post('/webhooks/{webhook}/revoke', [OpenWebhookController::class, 'revoke'])
    ->where('webhook', '[1-9][0-9]{0,17}')
    ->middleware([
        'api.key:webhook_manage,write',
        'throttle:open-api-write',
        'throttle:5,1,open-automation-webhook-revoke',
    ]);
Route::get('/webhooks/{webhook}/deliveries', [OpenWebhookController::class, 'deliveries'])
    ->where('webhook', '[1-9][0-9]{0,17}')
    ->middleware('api.key:deliveries,read');
Route::get('/webhooks/{webhook}/deliveries/{delivery}', [OpenWebhookController::class, 'delivery'])
    ->where('webhook', '[1-9][0-9]{0,17}')
    ->where('delivery', '[1-9][0-9]{0,17}')
    ->middleware('api.key:deliveries,read');
Route::post('/webhooks/{webhook}/deliveries/{delivery}/retry', [OpenWebhookController::class, 'retry'])
    ->where('webhook', '[1-9][0-9]{0,17}')
    ->where('delivery', '[1-9][0-9]{0,17}')
    ->middleware([
        'api.key:webhook_retry,write',
        'throttle:open-api-write',
        'throttle:5,1,open-automation-webhook-retry',
    ]);

Route::middleware(['api.key:products,read'])->group(function (): void {
    Route::get('/products', [OpenProductController::class, 'index']);
    // 静态路径必须先于 /products/{product}，否则 batch-quotes 会被当成商品编号。
    Route::get('/products/batch-quotes', [OpenCatalogController::class, 'batchQuotes'])
        ->middleware('throttle:10,1,open-batch-quotes');
    Route::get('/products/batch-purchase-options', [OpenCatalogController::class, 'batchPurchaseOptions']);
    Route::get('/products/reference-prices', [OpenCatalogController::class, 'referencePrices']);
    Route::get('/products/{product}', [OpenProductController::class, 'show'])->whereNumber('product');
    Route::get('/products/{product}/purchase-options', [OpenProductController::class, 'purchaseOptions'])->whereNumber('product');
    Route::get('/products/{product}/quotes', [OpenProductController::class, 'quotes'])->whereNumber('product');
});

Route::middleware(['api.key:orders,read'])->group(function (): void {
    Route::get('/orders', [OpenOrderController::class, 'index']);
    Route::get('/orders/{invoice}', [OpenOrderController::class, 'show']);
});

Route::middleware(['api.key:orders,write', 'throttle:open-api-write'])->group(function (): void {
    Route::post('/orders', [OpenOrderController::class, 'store']);
    Route::post('/orders/{invoice}/pay', [OpenOrderController::class, 'payByBalance']);
});

Route::middleware(['api.key:services,read'])->group(function (): void {
    Route::get('/services', [OpenServiceController::class, 'index']);
    Route::get('/services/{service}', [OpenServiceController::class, 'show']);
    Route::get('/services/{service}/renewals', [OpenServiceController::class, 'renewPreview']);
    Route::get('/services/{service}/reinstall-options', [OpenServiceController::class, 'reinstallOptions']);
    // 配置项升级预览 / 流量包档位：纯读，复用 services,read
    Route::get('/services/{service}/upgrades', [OpenServiceController::class, 'upgrades']);
    Route::get('/services/{service}/flow-packages', [OpenServiceController::class, 'flowPackages']);
});

Route::middleware(['api.key:services,write', 'throttle:open-api-write'])->group(function (): void {
    Route::post('/services/{service}/power', [OpenServiceController::class, 'power']);
    Route::post('/services/{service}/renew', [OpenServiceController::class, 'renew']);
    Route::post('/services/{service}/reinstall', [OpenServiceController::class, 'reinstall']);
    Route::post('/services/{service}/password-resets', [OpenServiceController::class, 'resetPassword']);
    // 升级报价 / 升级账单 / 流量包账单：都会产生可支付的账单，按写端点限流
    Route::post('/services/{service}/upgrades/quotes', [OpenServiceController::class, 'quoteUpgrade']);
    Route::post('/services/{service}/upgrades/orders', [OpenServiceController::class, 'createUpgradeOrder']);
    Route::post('/services/{service}/flow-packages/orders', [OpenServiceController::class, 'createFlowPackageOrder']);
});

// 安全组：独立 granular scopes，旧 services:write 不自动扩权。
Route::get('/services/{service}/security-groups', [OpenSecurityGroupController::class, 'groups'])
    ->where('service', '[1-9][0-9]{0,17}')
    ->middleware('api.key:security_groups,read');
Route::get('/services/{service}/security-groups/{group}/rules', [OpenSecurityGroupController::class, 'rules'])
    ->where(['service' => '[1-9][0-9]{0,17}', 'group' => '[1-9][0-9]{0,17}'])
    ->middleware('api.key:security_groups,read');
Route::post('/services/{service}/security-groups/create', [OpenSecurityGroupController::class, 'createGroup'])
    ->where('service', '[1-9][0-9]{0,17}')
    ->middleware([
        'api.key:security_group_manage,write',
        'throttle:open-api-write',
        'throttle:10,1,open-service-security-group-create',
    ]);
Route::post('/services/{service}/security-groups/{group}/apply', [OpenSecurityGroupController::class, 'applyGroup'])
    ->where(['service' => '[1-9][0-9]{0,17}', 'group' => '[1-9][0-9]{0,17}'])
    ->middleware([
        'api.key:security_group_manage,write',
        'throttle:open-api-write',
        'throttle:10,1,open-service-security-group-apply',
    ]);
Route::post('/services/{service}/security-groups/{group}/delete', [OpenSecurityGroupController::class, 'deleteGroup'])
    ->where(['service' => '[1-9][0-9]{0,17}', 'group' => '[1-9][0-9]{0,17}'])
    ->middleware([
        'api.key:security_group_manage,write',
        'throttle:open-api-write',
        'throttle:10,1,open-service-security-group-delete',
    ]);
Route::post('/services/{service}/security-groups/{group}/rules/create', [OpenSecurityGroupController::class, 'createRule'])
    ->where(['service' => '[1-9][0-9]{0,17}', 'group' => '[1-9][0-9]{0,17}'])
    ->middleware([
        'api.key:security_group_manage,write',
        'throttle:open-api-write',
        'throttle:10,1,open-service-security-rule-create',
    ]);
Route::post('/services/{service}/security-groups/{group}/rules/{rule}/delete', [OpenSecurityGroupController::class, 'deleteRule'])
    ->where(['service' => '[1-9][0-9]{0,17}', 'group' => '[1-9][0-9]{0,17}', 'rule' => '[1-9][0-9]{0,17}'])
    ->middleware([
        'api.key:security_group_manage,write',
        'throttle:open-api-write',
        'throttle:10,1,open-service-security-rule-delete',
    ]);

// 快照策略：独立 granular scopes；只有运行时实现 ProvidesSnapshotPolicies 才可用。
Route::get('/services/{service}/snapshot-policies', [OpenSnapshotPolicyController::class, 'policies'])
    ->where('service', '[1-9][0-9]{0,17}')
    ->middleware('api.key:snapshot_policies,read');
Route::post('/services/{service}/snapshot-policies/create', [OpenSnapshotPolicyController::class, 'create'])
    ->where('service', '[1-9][0-9]{0,17}')
    ->middleware([
        'api.key:snapshot_policy_manage,write',
        'throttle:open-api-write',
        'throttle:10,1,open-service-snapshot-policy-create',
    ]);
$policyRoutes = [
    'update' => 'open-service-snapshot-policy-update',
    'attach' => 'open-service-snapshot-policy-attach',
    'detach' => 'open-service-snapshot-policy-detach',
    'delete' => 'open-service-snapshot-policy-delete',
];
foreach ($policyRoutes as $action => $throttleName) {
    Route::post('/services/{service}/snapshot-policies/{policy}/'.$action, [OpenSnapshotPolicyController::class, $action])
        ->where(['service' => '[1-9][0-9]{0,17}', 'policy' => '[A-Za-z0-9_-]{1,128}'])
        ->middleware([
            'api.key:snapshot_policy_manage,write',
            'throttle:open-api-write',
            'throttle:10,1,'.$throttleName,
        ]);
}

Route::middleware(['api.key:tickets,read'])->group(function (): void {
    Route::get('/tickets', [OpenTicketController::class, 'index']);
    Route::get('/tickets/{ticket}', [OpenTicketController::class, 'show']);
    Route::get('/tickets/{ticket}/replies', [OpenTicketController::class, 'replies']);
});

Route::middleware(['api.key:tickets,write', 'throttle:open-api-write'])->group(function (): void {
    Route::post('/tickets', [OpenTicketController::class, 'store']);
    Route::post('/tickets/{ticket}/replies', [OpenTicketController::class, 'reply']);
});

Route::middleware(['api.key:finance,read'])->group(function (): void {
    Route::get('/balance', [OpenFinanceController::class, 'balance']);
});

Route::middleware(['api.key'])->group(function (): void {
    Route::get('/keys/self', [OpenServiceController::class, 'selfKey']);
    Route::post('/keys/self/disable', [OpenServiceController::class, 'disableSelfKey']);
});
