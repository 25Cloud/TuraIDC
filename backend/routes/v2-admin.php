<?php

use App\Http\Controllers\Admin\V2\AdminOrderController;
use App\Http\Controllers\Admin\V2\AgentGroupController;
use App\Http\Controllers\Admin\V2\AgentGroupDiscountController;
use App\Http\Controllers\Admin\V2\AuthController;
use App\Http\Controllers\Admin\V2\ContentArticleController;
use App\Http\Controllers\Admin\V2\ContentCategoryController;
use App\Http\Controllers\Admin\V2\CouponCampaignController;
use App\Http\Controllers\Admin\V2\CouponController;
use App\Http\Controllers\Admin\V2\CouponProductGroupController;
use App\Http\Controllers\Admin\V2\CpuModelCatalogController;
use App\Http\Controllers\Admin\V2\CustomerGroupController;
use App\Http\Controllers\Admin\V2\CustomerGroupDiscountController;
use App\Http\Controllers\Admin\V2\DashboardController;
use App\Http\Controllers\Admin\V2\DatabaseStatusController;
use App\Http\Controllers\Admin\V2\FinanceLedgerController;
use App\Http\Controllers\Admin\V2\FinanceMenuController;
use App\Http\Controllers\Admin\V2\HomeHeroController;
use App\Http\Controllers\Admin\V2\InstanceSpecCatalogController;
use App\Http\Controllers\Admin\V2\IntegrationPluginController;
use App\Http\Controllers\Admin\V2\InvoiceController;
use App\Http\Controllers\Admin\V2\LogController;
use App\Http\Controllers\Admin\V2\MediaFileController;
use App\Http\Controllers\Admin\V2\MemberLevelController;
use App\Http\Controllers\Admin\V2\OAuthProviderController;
use App\Http\Controllers\Admin\V2\OpenApiAdminController;
use App\Http\Controllers\Admin\V2\OpenApiDocsController;
use App\Http\Controllers\Admin\V2\OrderController;
use App\Http\Controllers\Admin\V2\PasskeyController;
use App\Http\Controllers\Admin\V2\PaymentChannelController;
use App\Http\Controllers\Admin\V2\PaymentMethodController;
use App\Http\Controllers\Admin\V2\PaymentReconciliationController;
use App\Http\Controllers\Admin\V2\ProductController;
use App\Http\Controllers\Admin\V2\ProductDescriptionController;
use App\Http\Controllers\Admin\V2\ProductDescriptionSyncController;
use App\Http\Controllers\Admin\V2\ProductDiscountGroupController;
use App\Http\Controllers\Admin\V2\ProductGroupController;
use App\Http\Controllers\Admin\V2\ProductSpecHighlightController;
use App\Http\Controllers\Admin\V2\ProductTypeController;
use App\Http\Controllers\Admin\V2\QueueJobController;
use App\Http\Controllers\Admin\V2\RedisStatusController;
use App\Http\Controllers\Admin\V2\ReferralController;
use App\Http\Controllers\Admin\V2\ReferralWithdrawalController;
use App\Http\Controllers\Admin\V2\RoleController;
use App\Http\Controllers\Admin\V2\ScheduleTaskController;
use App\Http\Controllers\Admin\V2\ServiceController;
use App\Http\Controllers\Admin\V2\SettingController;
use App\Http\Controllers\Admin\V2\StaffController;
use App\Http\Controllers\Admin\V2\SupplierController;
use App\Http\Controllers\Admin\V2\TicketController;
use App\Http\Controllers\Admin\V2\TicketDeliveryController;
use App\Http\Controllers\Admin\V2\TicketPreReplyController;
use App\Http\Controllers\Admin\V2\TwoFactorController;
use App\Http\Controllers\Admin\V2\UserController;
use App\Http\Controllers\Admin\V2\UserServiceController;
use App\Http\Controllers\Admin\V2\VerificationController;
use App\Support\AdminPermissions;
use Illuminate\Support\Facades\Route;

Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:5,1,v2-admin-login');

// 两步验证登录第二步：免鉴权（此时还没有正式 token），challenge_token 一次性。
// 命名限流器 admin-auth-2fa（5/分钟/IP）在 AppServiceProvider 注册。
Route::post('/login/2fa', [TwoFactorController::class, 'verifyLogin'])
    ->middleware('throttle:admin-auth-2fa');

// Passkey（WebAuthn）无密码登录：全部免鉴权（此时还没有 token），
// challenge 一次性 + 限流；断言通过即签发会话（Passkey 是强因子，不叠加 TOTP）。
Route::prefix('auth/passkey')->middleware('throttle:admin-auth-2fa')->group(function (): void {
    Route::post('/login/options', [PasskeyController::class, 'loginOptions']);
    Route::post('/login', [PasskeyController::class, 'login']);
});

Route::middleware(['auth:sanctum', 'ensure.admin'])->group(function (): void {
    Route::get('/auth/info', [AuthController::class, 'info']);
    Route::put('/auth/profile', [AuthController::class, 'updateProfile']);
    Route::put('/auth/password', [AuthController::class, 'updatePassword']);
    Route::post('/auth/logout', [AuthController::class, 'logout']);

    // 个人安全设置：两步验证自助管理（不限权限，任何管理员都能管自己的账号）
    Route::prefix('auth/2fa')->group(function (): void {
        Route::get('/status', [TwoFactorController::class, 'status']);
        Route::post('/setup', [TwoFactorController::class, 'setup']);
        Route::post('/enable', [TwoFactorController::class, 'enable']);
        Route::post('/disable', [TwoFactorController::class, 'disable']);
        Route::post('/recovery-codes', [TwoFactorController::class, 'regenerate']);
    });

    // 个人安全设置：Passkey 自助管理（添加 / 列表 / 删除，不限权限）
    Route::prefix('auth/passkey')->group(function (): void {
        Route::get('/', [PasskeyController::class, 'index']);
        Route::post('/register/options', [PasskeyController::class, 'registerOptions']);
        Route::post('/register', [PasskeyController::class, 'register']);
        Route::delete('/{credential}', [PasskeyController::class, 'destroy'])->whereNumber('credential');
    });

    Route::middleware(['permission:'.AdminPermissions::DASHBOARD_VIEW])->group(function (): void {
        Route::get('/dashboard/stats', [DashboardController::class, 'stats']);
        Route::get('/dashboard/recent-invoices', [DashboardController::class, 'recentInvoices']);
        Route::get('/dashboard/monthly-revenue', [DashboardController::class, 'monthlyRevenue']);
    });

    Route::middleware(['permission:'.AdminPermissions::ORDER_LIST])->group(function (): void {
        Route::get('/orders', [OrderController::class, 'index']);
    });

    Route::middleware(['permission:'.AdminPermissions::ORDER_DETAIL])->group(function (): void {
        Route::get('/orders/{order}', [OrderController::class, 'show']);
    });

    // 代客下单：报价与建单都要 order.manage，且带独立节流（报价会打上游库存接口）
    Route::middleware(['permission:'.AdminPermissions::ORDER_MANAGE])->group(function (): void {
        Route::post('/orders/quote', [AdminOrderController::class, 'quote'])->middleware('throttle:30,1,admin-order-quote');
        Route::post('/orders', [AdminOrderController::class, 'store'])->middleware('throttle:10,1,admin-order-store');
    });

    Route::middleware(['permission:'.AdminPermissions::INVOICE_LIST])->group(function (): void {
        Route::get('/invoices', [InvoiceController::class, 'index']);
        Route::get('/finance/ledger', [FinanceLedgerController::class, 'index']);
        Route::get('/finance/ledger/summary', [FinanceLedgerController::class, 'summary']);
        Route::get('/finance/recharges', [FinanceMenuController::class, 'recharges']);
        Route::get('/finance/renewal-orders', [FinanceMenuController::class, 'renewalOrders']);
        Route::get('/finance/upgrade-orders', [FinanceMenuController::class, 'upgradeOrders']);

        // 渠道对账：读权限挂 invoice.list，导入与标记已处理挂 invoice.manage
        Route::get('/finance/reconciliation-options', [PaymentReconciliationController::class, 'options']);
        Route::get('/finance/reconciliations', [PaymentReconciliationController::class, 'index']);
        Route::get('/finance/reconciliations/{id}', [PaymentReconciliationController::class, 'show'])->whereNumber('id');
    });

    Route::middleware(['permission:'.AdminPermissions::INVOICE_DETAIL])->group(function (): void {
        Route::get('/invoices/{invoice}', [InvoiceController::class, 'show']);
        Route::get('/finance/ledger/{id}', [FinanceLedgerController::class, 'show']);
    });

    Route::middleware(['permission:'.AdminPermissions::INVOICE_MANAGE])->group(function (): void {
        Route::post('/invoices/{invoice}/cancellations', [InvoiceController::class, 'cancel']);
        Route::post('/users/{user}/invoices/{invoice}/refunds', [UserController::class, 'refundInvoice']);

        // 导入结算单会写对账批次；标记已处理等于确认差异结论，都要 manage
        Route::post('/finance/reconciliations', [PaymentReconciliationController::class, 'import'])
            ->middleware('throttle:10,1,admin-payment-reconcile-import');
        Route::post('/finance/reconciliation-items/{id}/resolve', [PaymentReconciliationController::class, 'resolve'])
            ->whereNumber('id');
    });

    Route::middleware(['permission:'.AdminPermissions::FINANCE_REPORT])->group(function (): void {
        Route::get('/finance/new-customer-daily-summary', [FinanceMenuController::class, 'newCustomerDailySummary']);
        Route::get('/finance/product-income-summary', [FinanceMenuController::class, 'productIncomeSummary']);
        Route::get('/finance/annual-revenue-summary', [FinanceMenuController::class, 'annualRevenueSummary']);
        Route::get('/finance/revenue-ranking', [FinanceMenuController::class, 'revenueRanking']);

        // 手续费与净收入：属财务分析口径，与收入报表同级
        Route::get('/finance/payment-fee-summary', [PaymentReconciliationController::class, 'feeSummary']);
    });

    Route::middleware(['permission:'.AdminPermissions::USER_LIST])->group(function (): void {
        Route::get('/users', [UserController::class, 'index']);
    });

    Route::middleware(['permission:'.AdminPermissions::USER_DETAIL])->group(function (): void {
        Route::get('/users/{user}', [UserController::class, 'show']);
        Route::get('/users/{user}/services', [UserServiceController::class, 'index']);
        Route::get('/users/{user}/invoices', [UserController::class, 'invoices']);
        Route::get('/users/{user}/invoices/{invoice}', [UserController::class, 'invoiceDetail']);
        Route::get('/users/{user}/balance-logs', [UserController::class, 'balanceLogs']);
        Route::get('/users/{user}/tickets', [UserController::class, 'tickets']);
        Route::get('/users/{user}/operation-logs', [UserController::class, 'operationLogs']);
        Route::get('/users/{user}/sms-logs', [UserController::class, 'smsLogs']);
        Route::get('/users/{user}/email-logs', [UserController::class, 'emailLogs']);
        Route::get('/users/{user}/services/{service}/connection', [UserServiceController::class, 'connection']);
        Route::get('/users/{user}/services/{service}/remote-status', [UserServiceController::class, 'remoteStatus']);
        Route::get('/users/{user}/services/{service}/config', [UserServiceController::class, 'config']);
        Route::get('/users/{user}/services/{service}/console/capabilities', [UserServiceController::class, 'capabilities']);
        Route::get('/users/{user}/services/{service}/module-status', [UserServiceController::class, 'moduleStatus']);
        Route::get('/users/{user}/services/{service}/operation-logs', [UserServiceController::class, 'operationLogs']);
        Route::get('/users/{user}/services/{service}/monitor/batch', [UserServiceController::class, 'monitorBatch']);
        Route::get('/users/{user}/services/{service}/monitor', [UserServiceController::class, 'monitor']);
        Route::get('/users/{user}/services/{service}/traffic-packages', [UserServiceController::class, 'trafficPackages']);
        Route::get('/users/{user}/services/{service}/upgrades', [UserServiceController::class, 'upgradePreview']);
        Route::get('/users/{user}/services/{service}/nat-forwardings', [UserServiceController::class, 'natForwardings']);
        Route::get('/users/{user}/services/{service}/security-groups/{group}/rules', [UserServiceController::class, 'securityGroupRules']);
        Route::get('/users/{user}/services/{service}/security-groups', [UserServiceController::class, 'securityGroups']);
        Route::get('/users/{user}/services/{service}/vnc', [UserServiceController::class, 'vnc']);
        Route::get('/users/{user}/services/{service}', [UserServiceController::class, 'show']);
    });

    // 服务实例权限与用户管理解耦：这两条原本借 user.manage，等于「改实例主机名」
    // 必须连带用户的增删改、余额与登录态。os-options 只是实例配置用的只读下拉数据，走 view。
    Route::middleware(['permission:'.AdminPermissions::SERVICE_VIEW])->group(function (): void {
        Route::get('/os-options', [UserController::class, 'osOptions']);
    });

    Route::middleware(['permission:'.AdminPermissions::SERVICE_MANAGE])->group(function (): void {
        Route::post('/services/custom-hostnames/batch', [ServiceController::class, 'batchUpdateCustomHostnames']);
        Route::get('/upgrade-reconciliations', [UserServiceController::class, 'pendingDirectUpgradeReconciliations']);
        Route::post('/upgrade-reconciliations/{order}/confirm-success', [UserServiceController::class, 'confirmDirectUpgradeSuccess'])
            ->whereNumber('order')->middleware('throttle:6,1,admin-upgrade-reconcile-confirm');
        Route::post('/upgrade-reconciliations/{order}/confirm-failed', [UserServiceController::class, 'confirmDirectUpgradeFailure'])
            ->whereNumber('order')->middleware('throttle:6,1,admin-upgrade-reconcile-confirm');
    });

    Route::middleware(['permission:'.AdminPermissions::USER_MANAGE])->group(function (): void {
        Route::post('/users', [UserController::class, 'store']);
        Route::put('/users/{user}', [UserController::class, 'update']);
        Route::delete('/users/{user}', [UserController::class, 'destroy']);
        Route::patch('/users/{user}/status', [UserController::class, 'updateStatus']);
        Route::post('/users/{user}/services', [UserServiceController::class, 'store']);
        Route::post('/users/{user}/services/refresh-statuses', [UserServiceController::class, 'refreshStatuses']);
        Route::put('/users/{user}/services/{service}/meta', [UserServiceController::class, 'updateMeta']);
        Route::put('/users/{user}/services/{service}/product', [UserServiceController::class, 'changeProduct'])->middleware('throttle:10,1,admin-service-product-change');
        Route::post('/users/{user}/services/{service}/upstream-provision', [UserServiceController::class, 'provisionUpstream'])->middleware('throttle:6,1,admin-service-upstream-provision');
        Route::post('/users/{user}/services/{service}/termination', [UserServiceController::class, 'terminate'])->middleware('throttle:6,1,admin-service-termination');
        Route::delete('/users/{user}/services/{service}', [UserServiceController::class, 'destroy']);
        Route::post('/users/{user}/services/{service}/power-actions', [UserController::class, 'servicePower']);
        Route::post('/users/{user}/services/{service}/password-resets', [UserController::class, 'resetServicePassword']);
        Route::post('/users/{user}/services/{service}/refunds', [UserController::class, 'refundService']);
        Route::post('/users/{user}/services/{service}/suspend', [UserController::class, 'suspendService']);
        Route::post('/users/{user}/services/{service}/unsuspend', [UserController::class, 'unsuspendService']);
        Route::post('/users/{user}/services/{service}/reinstallations', [UserController::class, 'reinstallService']);
        Route::get('/users/{user}/services/{service}/reinstallations/options', [UserController::class, 'reinstallServiceOptions']);
        Route::get('/users/{user}/services/{service}/renewals', [UserController::class, 'renewServicePreview']);
        Route::post('/users/{user}/services/{service}/renewals', [UserController::class, 'renewServiceOrder']);
        Route::put('/users/{user}/services/{service}/renewals/auto', [UserServiceController::class, 'updateAutoRenew'])->middleware('throttle:6,1,admin-service-renew-auto');
        Route::put('/users/{user}/services/{service}/name', [UserServiceController::class, 'updateName'])->middleware('throttle:10,1,admin-service-meta');
        Route::put('/users/{user}/services/{service}/remark', [UserServiceController::class, 'updateRemark'])->middleware('throttle:10,1,admin-service-meta');
        Route::post('/users/{user}/services/{service}/rescue', [UserServiceController::class, 'rescue'])->middleware('throttle:6,1,admin-service-rescue');
        Route::post('/users/{user}/services/{service}/console/tickets', [UserServiceController::class, 'createAreaTicket'])->middleware('throttle:20,1,admin-service-area-ticket');
        Route::post('/users/{user}/services/{service}/traffic-packages/quote', [UserServiceController::class, 'quoteTrafficPackage'])->middleware('throttle:12,1,admin-service-traffic-package-quote');
        Route::post('/users/{user}/services/{service}/traffic-packages/orders', [UserServiceController::class, 'createTrafficPackageOrder'])->middleware('throttle:6,1,admin-service-traffic-package-order');
        Route::post('/users/{user}/services/{service}/upgrades/quotes', [UserServiceController::class, 'quoteHostUpgrade'])->middleware('throttle:12,1,admin-service-host-upgrade-quote');
        Route::post('/users/{user}/services/{service}/upgrades/orders', [UserServiceController::class, 'createHostUpgradeOrder'])->middleware('throttle:6,1,admin-service-host-upgrade-order');
        Route::post('/users/{user}/services/{service}/nat-forwardings', [UserServiceController::class, 'createNatForwarding'])->middleware('throttle:10,1,admin-service-nat-create');
        Route::delete('/users/{user}/services/{service}/nat-forwardings/{forwarding}', [UserServiceController::class, 'deleteNatForwarding'])->middleware('throttle:10,1,admin-service-nat-delete');
        Route::post('/users/{user}/services/{service}/security-groups/{group}/apply', [UserServiceController::class, 'applySecurityGroup'])->middleware('throttle:10,1,admin-service-security-group-apply');
        Route::post('/users/{user}/services/{service}/security-groups/{group}/rules', [UserServiceController::class, 'createSecurityRule'])->middleware('throttle:10,1,admin-service-security-rule-create');
        Route::delete('/users/{user}/services/{service}/security-groups/{group}/rules/{rule}', [UserServiceController::class, 'deleteSecurityRule'])->middleware('throttle:10,1,admin-service-security-rule-delete');
        Route::delete('/users/{user}/services/{service}/security-groups/{group}', [UserServiceController::class, 'deleteSecurityGroup'])->middleware('throttle:10,1,admin-service-security-group-delete');
        Route::post('/users/{user}/services/{service}/security-groups', [UserServiceController::class, 'createSecurityGroup'])->middleware('throttle:10,1,admin-service-security-group-create');
        Route::get('/users/{user}/services/{service}/snapshots', [UserServiceController::class, 'snapshots']);
        Route::post('/users/{user}/services/{service}/snapshots', [UserServiceController::class, 'createSnapshot'])->middleware('throttle:10,1,admin-service-snapshot-create');
        Route::delete('/users/{user}/services/{service}/snapshots/{snapshot}', [UserServiceController::class, 'deleteSnapshot'])->middleware('throttle:10,1,admin-service-snapshot-delete');
        Route::post('/users/{user}/services/{service}/snapshots/{snapshot}/restore', [UserServiceController::class, 'restoreSnapshot'])->middleware('throttle:10,1,admin-service-snapshot-restore');
        Route::get('/users/{user}/services/{service}/iso', [UserServiceController::class, 'isoPanel']);
        Route::post('/users/{user}/services/{service}/iso', [UserServiceController::class, 'mountIso'])->middleware('throttle:10,1,admin-service-iso-mount');
        Route::delete('/users/{user}/services/{service}/iso', [UserServiceController::class, 'unmountIso'])->middleware('throttle:10,1,admin-service-iso-unmount');
        Route::put('/users/{user}/services/{service}/iso/bootorder', [UserServiceController::class, 'setIsoBootOrder'])->middleware('throttle:10,1,admin-service-iso-bootorder');
        Route::post('/users/{user}/services/{service}/host-config', [UserServiceController::class, 'changeHostConfig'])->middleware('throttle:10,1,admin-service-host-config');
    });

    Route::middleware(['permission:'.AdminPermissions::USER_LOGIN_AS])->group(function (): void {
        Route::post('/users/{user}/login-as', [UserController::class, 'loginAs']);
    });

    Route::middleware(['permission:'.AdminPermissions::USER_RECHARGE])->group(function (): void {
        Route::post('/users/{user}/recharges', [UserController::class, 'recharge']);
    });

    Route::middleware(['permission:'.AdminPermissions::VERIFICATION_LIST])->group(function (): void {
        Route::get('/verifications', [VerificationController::class, 'index']);
        Route::get('/verifications/summary', [VerificationController::class, 'summary']);
        Route::get('/verifications/{user}/history', [VerificationController::class, 'history']);
        Route::get('/verifications/{user}', [VerificationController::class, 'show']);
    });

    Route::middleware(['permission:'.AdminPermissions::VERIFICATION_UNBIND])->group(function (): void {
        Route::post('/verifications/{user}/unbindings', [VerificationController::class, 'unbind']);
        Route::put('/verifications/{user}', [VerificationController::class, 'update']);
    });

    Route::middleware(['permission:'.AdminPermissions::TICKET_LIST])->group(function (): void {
        Route::get('/tickets/summary', [TicketController::class, 'summary']);
        Route::get('/tickets/admin-users', [TicketController::class, 'adminUsers']);
        Route::get('/tickets', [TicketController::class, 'index']);
        Route::get('/tickets/{ticket}/replies', [TicketController::class, 'replies']);
        Route::get('/tickets/{ticket}/upstream-delivery/logs', [TicketDeliveryController::class, 'ticketLogs']);
        Route::get('/tickets/{ticket}/upstream-delivery', [TicketDeliveryController::class, 'ticketStatus']);
        Route::get('/tickets/{ticket}', [TicketController::class, 'show']);
    });

    Route::middleware(['permission:'.AdminPermissions::TICKET_MANAGE])->group(function (): void {
        // 批量关闭：路径里没有 {ticket} 段，不会和单张关闭 /tickets/{ticket}/closures 混淆
        Route::post('/tickets/closures/batch', [TicketController::class, 'batchClose']);
        Route::post('/tickets/{ticket}/closures', [TicketController::class, 'close']);
        Route::post('/tickets/{ticket}/reopen', [TicketController::class, 'reopen'])->middleware('throttle:10,1,admin-ticket-reopen');
        Route::put('/tickets/{ticket}/assignment', [TicketController::class, 'assign']);
        Route::post('/tickets/{ticket}/upstream-delivery/callback-registration', [TicketDeliveryController::class, 'registerCallback']);
    });

    // 工单传递设置：规则、上游部门与上传防护配置归入独立权限，
    // ticket.delivery_manage 必须显式授予，不再由 ticket.manage 隐含。
    // 存量角色由迁移 2026_08_23_120000_backfill_ticket_delivery_manage_permission 补勾选。
    Route::middleware(['permission:'.AdminPermissions::TICKET_DELIVERY_MANAGE])->group(function (): void {
        Route::get('/ticket-delivery-departments', [TicketDeliveryController::class, 'upstreamDepartments']);
        Route::get('/ticket-delivery-rules', [TicketDeliveryController::class, 'index']);
        Route::post('/ticket-delivery-rules', [TicketDeliveryController::class, 'store']);
        Route::put('/ticket-delivery-rules/{rule}', [TicketDeliveryController::class, 'update']);
        Route::delete('/ticket-delivery-rules/{rule}', [TicketDeliveryController::class, 'destroy']);
        Route::get('/ticket-delivery-upload-guard', [TicketDeliveryController::class, 'uploadGuardConfig']);
        Route::post('/ticket-delivery-upload-guard', [TicketDeliveryController::class, 'saveUploadGuardConfig']);
    });

    // 工单预回复设置：独立权限 ticket.pre_reply_manage，必须显式授予，
    // 不与 ticket.manage 隐含。存量角色由迁移 2026_08_23_130000_backfill_ticket_pre_reply_manage_permission 补勾选。
    Route::middleware(['permission:'.AdminPermissions::TICKET_PRE_REPLY_MANAGE])->group(function (): void {
        Route::get('/ticket-pre-reply-settings', [TicketPreReplyController::class, 'show']);
        Route::post('/ticket-pre-reply-settings', [TicketPreReplyController::class, 'save']);
    });

    Route::middleware(['permission:'.AdminPermissions::TICKET_REPLY])->group(function (): void {
        Route::post('/tickets/upload-images', [TicketController::class, 'uploadImage']);
        Route::post('/tickets/{ticket}/replies', [TicketController::class, 'reply']);
        Route::post('/tickets/{ticket}/replies/{replyId}/recalls', [TicketController::class, 'recall']);
    });

    Route::middleware(['permission:'.AdminPermissions::PRODUCT_LIST])->group(function (): void {
        Route::get('/instance-spec-catalog', [InstanceSpecCatalogController::class, 'index']);
        Route::get('/cpu-model-catalog', [CpuModelCatalogController::class, 'index']);

        Route::get('/product-groups', [ProductGroupController::class, 'index']);
        Route::get('/product-groups/tree', [ProductGroupController::class, 'tree']);
        Route::get('/product-groups/{group}/children', [ProductGroupController::class, 'children']);
        Route::get('/product-groups/{group}', [ProductGroupController::class, 'show']);
        Route::get('/product-types', [ProductTypeController::class, 'index']);

        Route::get('/products/summary', [ProductController::class, 'summary']);
        Route::get('/products', [ProductController::class, 'index']);
        Route::get('/products/{product}/owners', [ProductController::class, 'owners']);
        Route::get('/products/{product}/spec-highlight', [ProductSpecHighlightController::class, 'show']);
        Route::get('/products/{product}/description', [ProductDescriptionController::class, 'show']);
        Route::get('/products/{product}', [ProductController::class, 'show']);
        Route::get('/services', [ServiceController::class, 'index']);
    });

    Route::middleware(['permission:'.AdminPermissions::PRODUCT_MANAGE])->group(function (): void {
        Route::post('/instance-spec-catalog', [InstanceSpecCatalogController::class, 'update']);
        Route::post('/cpu-model-catalog', [CpuModelCatalogController::class, 'update']);
        Route::post('/product-types/reorders', [ProductTypeController::class, 'reorder']);
        Route::post('/product-types', [ProductTypeController::class, 'store']);
        Route::put('/product-types/{productType}', [ProductTypeController::class, 'update']);
        Route::delete('/product-types/{productType}', [ProductTypeController::class, 'destroy']);
        Route::post('/product-groups/reorders', [ProductGroupController::class, 'reorder']);
        Route::post('/product-groups', [ProductGroupController::class, 'store']);
        Route::put('/product-groups/{group}', [ProductGroupController::class, 'update']);
        Route::delete('/product-groups/{group}', [ProductGroupController::class, 'destroy']);
        Route::delete('/product-groups/{group}/force', [ProductGroupController::class, 'forceDelete']);
        Route::post('/product-groups/{group}/batch-update-products', [ProductGroupController::class, 'batchUpdateProducts']);
        Route::post('/products', [ProductController::class, 'store']);
        Route::put('/products/{product}', [ProductController::class, 'update']);
        // 「按月价同步到其他周期」：一次性写价，服务层按 BillingCycle 月数换算（Issue #77）
        Route::put('/products/{product}/pricing/copy', [ProductController::class, 'copyPricing']);
        Route::delete('/products/{product}', [ProductController::class, 'destroy']);
        Route::post('/products/{product}/restorations', [ProductController::class, 'restore']);
        Route::delete('/products/{product}/force', [ProductController::class, 'forceDelete']);
        Route::post('/products/reorders', [ProductController::class, 'reorder']);
        Route::post('/products/split-previews', [ProductController::class, 'splitPreview']);
        Route::post('/products/splits', [ProductController::class, 'split']);
        Route::post('/products/category-batches', [ProductController::class, 'batchUpdateCategory']);
        Route::post('/products/provision-hostname-batches', [ProductController::class, 'batchUpdateProvisionHostname']);
        Route::post('/products/batch-update', [ProductController::class, 'batchUpdate']);
        Route::post('/products/batch-delete', [ProductController::class, 'batchDelete']);
        Route::post('/products/sort-order', [ProductController::class, 'sortOrder']);
        Route::post('/products/batch-force-delete', [ProductController::class, 'batchForceDelete']);
        Route::patch('/products/{product}/status', [ProductController::class, 'updateStatus']);
        Route::post('/products/{product}/spec-highlight', [ProductSpecHighlightController::class, 'update']);
    });

    // 券生命周期与商品目录解耦：查看/管理各自独立成组，
    // 存量角色的能力延续由回填迁移保证（见 database/migrations 对应文件）
    Route::middleware(['permission:'.AdminPermissions::COUPON_LIST])->group(function (): void {
        Route::get('/coupon-product-groups', [CouponProductGroupController::class, 'index']);
        Route::get('/coupon-product-groups/tree', [CouponProductGroupController::class, 'tree']);
        Route::get('/coupon-product-groups/{group}/children', [CouponProductGroupController::class, 'children']);
        Route::get('/coupon-product-groups/{group}/products', [CouponProductGroupController::class, 'products']);
        Route::get('/coupons/summary', [CouponController::class, 'summary']);
        Route::get('/coupons', [CouponController::class, 'index']);
        Route::get('/coupon-campaigns/summary', [CouponCampaignController::class, 'summary']);
        Route::get('/coupon-campaigns', [CouponCampaignController::class, 'index']);
    });

    Route::middleware(['permission:'.AdminPermissions::COUPON_MANAGE])->group(function (): void {
        Route::post('/coupon-product-groups/batch-products', [CouponProductGroupController::class, 'batchProducts']);
        Route::post('/coupons', [CouponController::class, 'store']);
        Route::put('/coupons/{coupon}', [CouponController::class, 'update']);
        Route::delete('/coupons/{coupon}', [CouponController::class, 'destroy']);
        Route::patch('/coupons/{coupon}/status', [CouponController::class, 'updateStatus']);
        Route::post('/coupon-campaigns', [CouponCampaignController::class, 'store']);
        Route::put('/coupon-campaigns/{couponCampaign}', [CouponCampaignController::class, 'update']);
        Route::delete('/coupon-campaigns/{couponCampaign}', [CouponCampaignController::class, 'destroy']);
        Route::patch('/coupon-campaigns/{couponCampaign}/status', [CouponCampaignController::class, 'updateStatus']);
        Route::post('/coupon-campaigns/{couponCampaign}/tasks', [CouponCampaignController::class, 'runTask']);
    });

    Route::middleware(['permission:'.AdminPermissions::PRODUCT_SYNC])->group(function (): void {
        Route::post('/products/traffic-package-pulls', [ProductController::class, 'pullTrafficPackageCatalog']);
        // 一键拉取已改异步：提交只拿 task_id，进度与结果由这条查询，避免上游慢把请求挂死
        Route::get('/products/traffic-package-pulls/{task}', [ProductController::class, 'trafficPackagePullStatus']);
        // 商品目录树的「同步上游」：按范围（商品 / 三级分组 / 二级分组）同步价格、配置与描述
        Route::post('/products/catalog-sync', [ProductController::class, 'catalogSync']);
        Route::post('/products/description/sync-batch', [ProductDescriptionSyncController::class, 'syncBatch']);
        Route::post('/products/description/auto-sync', [ProductDescriptionSyncController::class, 'autoSync']);
        Route::get('/products/description/sync-settings', [ProductDescriptionSyncController::class, 'settings']);
        Route::put('/products/description/sync-settings', [ProductDescriptionSyncController::class, 'updateSettings']);
        Route::post('/products/{product}/description/sync', [ProductDescriptionSyncController::class, 'syncProduct']);
        Route::post('/product-groups/{group}/description/sync', [ProductDescriptionSyncController::class, 'syncGroup']);
        Route::post('/product-groups/{group}/description/auto-sync', [ProductDescriptionSyncController::class, 'autoSyncGroup']);
    });

    Route::middleware(['permission:'.AdminPermissions::LOG_LIST])->group(function (): void {
        Route::get('/logs/{channel}', [LogController::class, 'index']);
        Route::get('/logs/{channel}/{log}', [LogController::class, 'show']);
        Route::get('/log-summaries/{channel}', [LogController::class, 'summary']);
        Route::get('/log-cleanups/overview', [LogController::class, 'cleanupOverview']);
    });

    Route::middleware(['permission:'.AdminPermissions::LOG_MANAGE])->group(function (): void {
        Route::post('/log-cleanups', [LogController::class, 'cleanup']);
    });

    Route::middleware(['permission:'.AdminPermissions::SCHEDULE_VIEW])->group(function (): void {
        Route::get('/schedules/overview', [ScheduleTaskController::class, 'overview']);
        Route::get('/schedule-runs', [ScheduleTaskController::class, 'index']);
        Route::get('/schedule-runs/{run}', [ScheduleTaskController::class, 'show']);
    });

    Route::middleware(['permission:'.AdminPermissions::SCHEDULE_TRIGGER])->group(function (): void {
        Route::post('/schedule-triggers', [ScheduleTaskController::class, 'trigger']);
    });

    Route::middleware(['permission:'.AdminPermissions::SCHEDULE_RETRY])->group(function (): void {
        Route::post('/schedule-runs/{run}/retry', [ScheduleTaskController::class, 'retry']);
    });

    // 队列任务治理：pending 只读，删除/清空仅作用于已失败任务
    Route::middleware(['permission:'.AdminPermissions::SCHEDULE_QUEUE_MANAGE])->group(function (): void {
        Route::get('/schedule-queue-jobs', [QueueJobController::class, 'index']);
        Route::delete('/schedule-queue-jobs/{queue}', [QueueJobController::class, 'clear']);
        Route::delete('/schedule-queue-jobs/{queue}/{job}', [QueueJobController::class, 'destroy']);
    });

    Route::middleware(['permission:'.AdminPermissions::CONTENT_MANAGE])->group(function (): void {
        Route::post('/site/home-hero', [HomeHeroController::class, 'update']);
        Route::post('/content/categories', [ContentCategoryController::class, 'store']);
        Route::put('/content/categories/{category}', [ContentCategoryController::class, 'update']);
        Route::delete('/content/categories/{category}', [ContentCategoryController::class, 'destroy']);
        Route::post('/content/articles', [ContentArticleController::class, 'store']);
        Route::put('/content/articles/{article}', [ContentArticleController::class, 'update']);
        Route::delete('/content/articles/{article}', [ContentArticleController::class, 'destroy']);
        Route::post('/media-files', [MediaFileController::class, 'store']);
        Route::delete('/media-files/{mediaFile}', [MediaFileController::class, 'destroy']);
        Route::post('/media-file-reindexes', [MediaFileController::class, 'reindex']);
    });

    Route::middleware(['permission:'.AdminPermissions::CONTENT_LIST])->group(function (): void {
        Route::get('/site/home-hero', [HomeHeroController::class, 'show']);
        Route::get('/content/summary', [ContentArticleController::class, 'summary']);
        Route::get('/content/categories', [ContentCategoryController::class, 'index']);
        Route::get('/content/articles', [ContentArticleController::class, 'index']);
        Route::get('/content/articles/{article}', [ContentArticleController::class, 'show']);
        Route::get('/media-files', [MediaFileController::class, 'index']);
        Route::get('/media-files/{mediaFile}/references', [MediaFileController::class, 'references']);
    });

    Route::middleware(['permission:'.AdminPermissions::MEMBER_LEVEL_LIST])->group(function (): void {
        Route::get('/member-levels', [MemberLevelController::class, 'index']);
    });

    Route::middleware(['permission:'.AdminPermissions::MEMBER_LEVEL_MANAGE])->group(function (): void {
        Route::post('/member-levels', [MemberLevelController::class, 'store']);
        Route::put('/member-levels/{memberLevel}', [MemberLevelController::class, 'update']);
        Route::delete('/member-levels/{memberLevel}', [MemberLevelController::class, 'destroy']);
    });

    Route::middleware(['permission:'.AdminPermissions::AGENT_DISCOUNT_LIST])->group(function (): void {
        Route::get('/agent-groups', [AgentGroupController::class, 'index']);
        Route::get('/customer-groups', [CustomerGroupController::class, 'index']);
        Route::get('/product-discount-groups', [ProductDiscountGroupController::class, 'index']);
        Route::get('/agent-group-discounts', [AgentGroupDiscountController::class, 'index']);
        Route::get('/customer-group-discounts', [CustomerGroupDiscountController::class, 'index']);
    });

    Route::middleware(['permission:'.AdminPermissions::AGENT_DISCOUNT_MANAGE])->group(function (): void {
        Route::post('/agent-groups', [AgentGroupController::class, 'store']);
        Route::put('/agent-groups/{agentGroup}', [AgentGroupController::class, 'update']);
        Route::delete('/agent-groups/{agentGroup}', [AgentGroupController::class, 'destroy']);
        Route::post('/customer-groups', [CustomerGroupController::class, 'store']);
        Route::put('/customer-groups/{customerGroup}', [CustomerGroupController::class, 'update']);
        Route::delete('/customer-groups/{customerGroup}', [CustomerGroupController::class, 'destroy']);
        Route::post('/product-discount-groups', [ProductDiscountGroupController::class, 'store']);
        Route::put('/product-discount-groups/{productDiscountGroup}', [ProductDiscountGroupController::class, 'update']);
        Route::delete('/product-discount-groups/{productDiscountGroup}', [ProductDiscountGroupController::class, 'destroy']);
        Route::put('/agent-group-discounts', [AgentGroupDiscountController::class, 'update']);
        Route::put('/customer-group-discounts', [CustomerGroupDiscountController::class, 'update']);
    });

    Route::middleware(['permission:'.AdminPermissions::INTEGRATION_PLUGIN_VIEW])->group(function (): void {
        Route::get('/integration-plugins', [IntegrationPluginController::class, 'index']);
        Route::get('/integration-plugins/{plugin}', [IntegrationPluginController::class, 'show']);

        // 第三方登录提供商列表：回显要包含客户端凭据的「是否存在」，与插件列表同读权限
        Route::get('/oauth-providers', [OAuthProviderController::class, 'index']);
        Route::get('/integration-plugins/{plugin}/schema', [IntegrationPluginController::class, 'schema']);
        // 渠道列表只读时不含密钥明文，与插件详情同权限即可
        Route::get('/integration-plugins/{plugin}/channels', [PaymentChannelController::class, 'index']);
        // 支付方式展示目录（用户端看到的「支付宝」「微信」）只读
        Route::get('/payment-methods', [PaymentMethodController::class, 'index']);
    });

    Route::middleware(['permission:'.AdminPermissions::INTEGRATION_PLUGIN_MANAGE])->group(function (): void {
        Route::post('/integration-plugins', [IntegrationPluginController::class, 'install']);
        Route::post('/integration-plugin-scans', [IntegrationPluginController::class, 'scan']);
        Route::put('/integration-plugins/{plugin}/config', [IntegrationPluginController::class, 'updateConfig']);
        Route::patch('/integration-plugins/{plugin}/status', [IntegrationPluginController::class, 'updateStatus']);
        Route::delete('/integration-plugins/{plugin}', [IntegrationPluginController::class, 'destroy']);

        // 支付渠道实例（同一插件多套上游配置）。写操作能改收款账户，必须 manage。
        Route::post('/integration-plugins/{plugin}/channels', [PaymentChannelController::class, 'store']);
        Route::post('/integration-plugins/{plugin}/channels/backfills', [PaymentChannelController::class, 'backfill']);
        Route::delete('/integration-plugins/{plugin}/channels/{channel}', [PaymentChannelController::class, 'destroy']);

        // 支付方式展示目录：改的是用户端收银台看到的文案与图标，属插件管理权限
        Route::post('/payment-methods', [PaymentMethodController::class, 'store']);
        Route::post('/payment-methods/defaults', [PaymentMethodController::class, 'initDefaults']);
        Route::put('/payment-methods/{paymentMethod}', [PaymentMethodController::class, 'update']);
        Route::delete('/payment-methods/{paymentMethod}', [PaymentMethodController::class, 'destroy']);

        // 第三方登录提供商配置：改的是用户端登录方式与客户端凭据，与插件同级
        Route::post('/oauth-providers', [OAuthProviderController::class, 'store']);
        Route::put('/oauth-providers/{provider}', [OAuthProviderController::class, 'update']);
        Route::delete('/oauth-providers/{provider}', [OAuthProviderController::class, 'destroy']);
    });

    Route::middleware(['permission:'.AdminPermissions::INTEGRATION_PLUGIN_TEST])->group(function (): void {
        // 测试发送会真实触发短信/邮件，需节流防止对任意收件人轰炸（与密钥 reveal 同级限流）。
        Route::post('/integration-plugins/{plugin}/tasks', [IntegrationPluginController::class, 'runTask'])->middleware('throttle:10,1');
    });

    Route::middleware(['permission:'.AdminPermissions::INTEGRATION_PLUGIN_SECRET_REVEAL])->group(function (): void {
        Route::get('/integration-plugins/{plugin}/secrets/{key}', [IntegrationPluginController::class, 'revealSecret'])->middleware('throttle:10,1');
    });

    Route::middleware(['permission:'.AdminPermissions::SUPPLIER_LIST])->group(function (): void {
        Route::get('/suppliers/summary', [SupplierController::class, 'summary']);
        Route::get('/suppliers/provider-types', [SupplierController::class, 'providerTypes']);
        Route::get('/suppliers', [SupplierController::class, 'index']);
    });

    Route::middleware(['permission:'.AdminPermissions::SUPPLIER_DETAIL])->group(function (): void {
        Route::get('/suppliers/{supplier}', [SupplierController::class, 'show']);
    });

    Route::middleware(['permission:'.AdminPermissions::SUPPLIER_MANAGE])->group(function (): void {
        Route::post('/suppliers', [SupplierController::class, 'store']);
        Route::put('/suppliers/{supplier}', [SupplierController::class, 'update']);
        Route::delete('/suppliers/{supplier}', [SupplierController::class, 'destroy']);
        Route::patch('/suppliers/{supplier}/status', [SupplierController::class, 'updateStatus']);
    });

    Route::middleware(['permission:'.AdminPermissions::SUPPLIER_SYNC])->group(function (): void {
        Route::get('/suppliers/{supplier}/balance', [SupplierController::class, 'balance']);
        Route::get('/suppliers/{supplier}/products', [SupplierController::class, 'products']);
        Route::get('/suppliers/{supplier}/products/{productId}/config-template', [SupplierController::class, 'productConfigTemplate']);
        Route::post('/suppliers/{supplier}/tasks', [SupplierController::class, 'runTask']);
    });

    Route::middleware(['permission:'.AdminPermissions::SUPPLIER_SECRET_REVEAL])->group(function (): void {
        Route::get('/suppliers/{supplier}/secrets/{key}', [SupplierController::class, 'revealSecret'])->middleware('throttle:10,1');
    });

    Route::middleware(['permission:'.AdminPermissions::SETTINGS_VIEW])->group(function (): void {
        Route::get('/frontend-templates', [SettingController::class, 'frontendTemplates']);
        Route::get('/notification-templates', [SettingController::class, 'notificationTemplates']);
        Route::get('/settings', [SettingController::class, 'index']);
    });

    Route::middleware(['permission:'.AdminPermissions::OPEN_API_VIEW])->group(function (): void {
        Route::get('/open-api/monitor', [OpenApiAdminController::class, 'monitor'])->middleware('throttle:30,1,admin-api-monitor');
        Route::get('/open-api/config', [OpenApiAdminController::class, 'config']);
        Route::get('/open-api/keys', [OpenApiAdminController::class, 'keys']);
        Route::get('/open-api/keys/{id}/usage-logs', [OpenApiAdminController::class, 'usageLogs']);
        // 魔方财务上游链路审计（channel=zjmf_upstream，api_key_id=0 哨兵，
        // 走上面的 usageLogs() 会被 findKey(0) 挡下）
        Route::get('/open-api/upstream-usage-logs', [OpenApiAdminController::class, 'upstreamUsageLogs']);
    });

    Route::prefix('open-api/docs')->controller(OpenApiDocsController::class)->group(function (): void {
        Route::middleware('permission:'.AdminPermissions::OPEN_API_DOCS_VIEW)->group(function (): void {
            Route::get('/', 'state');
            Route::get('/scan', 'scan');
            Route::get('/releases', 'releases');
            Route::get('/releases/{id}', 'release')->whereNumber('id');
        });
        Route::middleware('permission:'.AdminPermissions::OPEN_API_DOCS_EDIT)->group(function (): void {
            Route::post('/sync', 'sync');
            Route::put('/operations/{operation}', 'operation')->whereNumber('operation');
            Route::put('/categories/{code}', 'category')->where('code', '[a-z0-9_-]+');
        });
        Route::middleware('permission:'.AdminPermissions::OPEN_API_DOCS_PUBLISH)->group(function (): void {
            Route::post('/publish', 'publish');
            Route::post('/rollback', 'rollback');
            Route::post('/sdk', 'sdk')->middleware('throttle:10,1,admin-sdk');
        });
    });

    Route::middleware(['permission:'.AdminPermissions::SETTINGS_MANAGE])->group(function (): void {
        Route::post('/notification-templates/test-send', [SettingController::class, 'testNotificationTemplate']);
        Route::post('/settings', [SettingController::class, 'update']);
    });

    Route::middleware(['permission:'.AdminPermissions::OPEN_API_MANAGE])->group(function (): void {
        Route::put('/open-api/config', [OpenApiAdminController::class, 'saveConfig']);
        Route::patch('/open-api/keys/{id}/status', [OpenApiAdminController::class, 'setStatus']);
        Route::delete('/open-api/keys/{id}', [OpenApiAdminController::class, 'destroy']);
    });

    Route::middleware(['permission:'.AdminPermissions::SETTINGS_SECRET_REVEAL])->group(function (): void {
        Route::get('/settings/{group}/secrets/{key}', [SettingController::class, 'revealSecret'])->middleware('throttle:10,1');
    });

    Route::middleware(['permission:'.AdminPermissions::DATABASE_VIEW])->group(function (): void {
        Route::get('/database/status', [DatabaseStatusController::class, 'status']);
        Route::get('/redis/status', [RedisStatusController::class, 'status']);
    });

    Route::middleware(['permission:'.AdminPermissions::DATABASE_MANAGE])->group(function (): void {
        Route::post('/database/optimizations', [DatabaseStatusController::class, 'optimize']);
        Route::post('/database/backups', [DatabaseStatusController::class, 'exportBackup']);
        Route::post('/redis/cache/flush', [RedisStatusController::class, 'flushCache']);
    });

    Route::middleware(['permission:'.AdminPermissions::STAFF_LIST])->group(function (): void {
        Route::get('/staff', [StaffController::class, 'index']);
        Route::get('/staff/roles', [StaffController::class, 'roles']);
        Route::get('/staff/{staff}', [StaffController::class, 'show']);
    });

    Route::middleware(['permission:'.AdminPermissions::STAFF_MANAGE])->group(function (): void {
        Route::post('/staff', [StaffController::class, 'store']);
        Route::put('/staff/{staff}', [StaffController::class, 'update']);
        Route::delete('/staff/{staff}', [StaffController::class, 'destroy']);
        Route::patch('/staff/{staff}/status', [StaffController::class, 'updateStatus']);
        Route::post('/staff/{staff}/password-resets', [StaffController::class, 'resetPassword']);
        // 超管重置某个管理员的两步验证：手机丢失且恢复码也用完时的唯一自救通道。
        // 必须挂在 staff.manage 下（与改密同级），并且控制器里强制写审计日志。
        Route::delete('/staff/{staff}/2fa', [TwoFactorController::class, 'resetStaff']);
    });

    Route::middleware(['permission:'.AdminPermissions::PERMISSION_LIST])->group(function (): void {
        Route::get('/permissions', [RoleController::class, 'permissions']);
    });

    Route::middleware(['permission:'.AdminPermissions::ROLE_LIST])->group(function (): void {
        Route::get('/roles', [RoleController::class, 'index']);
        Route::get('/roles/{role}', [RoleController::class, 'show']);
    });

    Route::middleware(['permission:'.AdminPermissions::ROLE_MANAGE])->group(function (): void {
        Route::post('/roles', [RoleController::class, 'store']);
        Route::put('/roles/{role}', [RoleController::class, 'update']);
        Route::delete('/roles/{role}', [RoleController::class, 'destroy']);
        Route::post('/roles/{role}/copies', [RoleController::class, 'copy']);
    });

    Route::middleware(['permission:'.AdminPermissions::REFERRAL_LIST])->group(function (): void {
        Route::get('/referral/overview', [ReferralController::class, 'overview']);
        Route::get('/referral/rewards', [ReferralController::class, 'rewards']);
    });

    Route::middleware(['permission:'.AdminPermissions::REFERRAL_WITHDRAWAL_LIST])->group(function (): void {
        Route::get('/referral-withdrawals', [ReferralWithdrawalController::class, 'index']);
    });

    Route::middleware(['permission:'.AdminPermissions::FINANCE_WITHDRAW])->group(function (): void {
        Route::post('/referral-withdrawals/{withdrawal}/approvals', [ReferralWithdrawalController::class, 'approve']);
        Route::post('/referral-withdrawals/{withdrawal}/rejections', [ReferralWithdrawalController::class, 'reject']);
        Route::post('/referral-withdrawals/{withdrawal}/payment-confirmations', [ReferralWithdrawalController::class, 'confirmPayment']);
    });
});
