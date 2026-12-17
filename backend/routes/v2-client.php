<?php

use App\Http\Controllers\Client\V2\ActionController;
use App\Http\Controllers\Client\V2\ApiKeyController;
use App\Http\Controllers\Client\V2\AuthController;
use App\Http\Controllers\Client\V2\ContentController;
use App\Http\Controllers\Client\V2\CouponController;
use App\Http\Controllers\Client\V2\CreditController;
use App\Http\Controllers\Client\V2\EnterpriseVerificationController;
use App\Http\Controllers\Client\V2\FinanceController;
use App\Http\Controllers\Client\V2\FinanceLedgerController;
use App\Http\Controllers\Client\V2\InvoiceController;
use App\Http\Controllers\Client\V2\InvoiceWorkflowController;
use App\Http\Controllers\Client\V2\LedgerController;
use App\Http\Controllers\Client\V2\NotificationController;
use App\Http\Controllers\Client\V2\OAuthController;
use App\Http\Controllers\Client\V2\OrderController;
use App\Http\Controllers\Client\V2\PaymentCallbackController;
use App\Http\Controllers\Client\V2\PaymentController;
use App\Http\Controllers\Client\V2\RechargeController;
use App\Http\Controllers\Client\V2\ReferralController;
use App\Http\Controllers\Client\V2\ServiceConsoleAreaController;
use App\Http\Controllers\Client\V2\ServiceConsoleController;
use App\Http\Controllers\Client\V2\ServiceController;
use App\Http\Controllers\Client\V2\SocialAuthController;
use App\Http\Controllers\Client\V2\TaxInvoiceController;
use App\Http\Controllers\Client\V2\TeamController;
use App\Http\Controllers\Client\V2\TicketController;
use App\Http\Controllers\Client\V2\TicketUpstreamCallbackController;
use App\Http\Controllers\Client\V2\TicketWorkflowController;
use App\Http\Controllers\Client\V2\TwoFactorController;
use App\Http\Controllers\Client\V2\UpstreamApiController;
use App\Http\Controllers\Client\V2\VerificationController;
use Illuminate\Support\Facades\Route;

Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:5,1,client-auth-login');
Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:5,1,client-auth-register');
Route::get('/auth/captcha-config', [AuthController::class, 'captchaConfig']);
Route::get('/auth/captcha-script', [AuthController::class, 'captchaScript']);
Route::post('/auth/login-as/exchange', [AuthController::class, 'exchangeLoginAsCode'])->middleware('throttle:10,1,client-auth-login-as');
Route::post('/auth/phone-code', [AuthController::class, 'sendPhoneCode'])->middleware('throttle:3,1,client-auth-phone-code');
Route::post('/auth/email-code', [AuthController::class, 'sendEmailCode'])->middleware('throttle:3,1,client-auth-email-code');
Route::post('/auth/reset-password', [AuthController::class, 'resetPassword'])->middleware('throttle:5,1,client-auth-reset-password');
Route::post('/auth/login-by-code', [AuthController::class, 'loginByCode'])->middleware('throttle:5,1,client-auth-login-by-code');
// 两步验证登录第二步：密码/验证码/第三方登录通过后换正式 token 的最后一跳。
// 免鉴权（此时还没有正式 token），challenge_token 一次性 + 绑定 UA；
// 命名限流器 client-auth-2fa（5/分钟/IP）在 AppServiceProvider 注册。
Route::post('/login/2fa', [TwoFactorController::class, 'verifyLogin'])
    ->middleware('throttle:client-auth-2fa');

// 两步验证自助恢复（邮箱/手机验证码找回）：同样在未登录态。三道闸与登录
// 第二步同口径：挑战一次性 + UA 绑定 + 与账号绑定邮箱/手机比对。发码与
// 验证分开限流，防止对同一邮箱/手机的短信轰炸。
Route::post('/auth/2fa/recover/email', [TwoFactorController::class, 'sendEmailRecoveryCode'])
    ->middleware('throttle:3,1,client-2fa-recover');
Route::post('/auth/2fa/recover/email/verify', [TwoFactorController::class, 'verifyEmailRecovery'])
    ->middleware('throttle:10,1,client-2fa-recover');
Route::post('/auth/2fa/recover/phone', [TwoFactorController::class, 'sendPhoneRecoveryCode'])
    ->middleware('throttle:3,1,client-2fa-recover');
Route::post('/auth/2fa/recover/phone/verify', [TwoFactorController::class, 'verifyPhoneRecovery'])
    ->middleware('throttle:10,1,client-2fa-recover');
Route::match(['GET', 'POST'], '/verification/callback', [VerificationController::class, 'callback'])->middleware('verify.callback');
Route::get('/verification/scan', [VerificationController::class, 'scan']);
// 支付回调为未认证入口：限流放在验签之前，避免高频请求打穿验签与 DB 写入。
// 60/分钟按 IP 计数，足以覆盖网关正常重试（支付宝异步通知最多 8 次递增退避），
// 又能挡住脚本化高频刷回调造成的写放大。
Route::post('/payment/alipay/notify', [PaymentCallbackController::class, 'alipayNotify'])
    ->middleware(['throttle:60,1,client-payment-alipay-notify', 'verify.alipay.callback']);
Route::match(['GET', 'POST'], '/payment/notify/{gateway}', [PaymentCallbackController::class, 'notify'])
    ->middleware(['throttle:60,1,client-payment-notify', 'verify.payment.callback']);
Route::get('/vnc-tokens/{token}', [ServiceConsoleController::class, 'vncToken'])->middleware('throttle:30,1,client-vnc-token');
// 服务自定义功能面板（iframe 隔离渲染）：不能携带 Authorization 头，凭短时效票据访问
Route::get('/services/{service}/console-area/content', [ServiceConsoleAreaController::class, 'content'])->middleware('throttle:120,1,client-service-area-content');
// 面板内引用的上游静态资源：反代 + 缓存，避免把上游域名暴露给终端用户
Route::get('/services/{service}/console-area/asset', [ServiceConsoleAreaController::class, 'asset'])->middleware('throttle:600,1,client-service-area-asset');
Route::post('/services/{service}/console-area/actions', [ServiceConsoleAreaController::class, 'actions'])->middleware('throttle:30,1,client-service-area-action');
Route::post('/tickets/upstream/replies', [TicketUpstreamCallbackController::class, 'reply'])
    ->middleware(['throttle:60,1,ticket-upstream-callback', 'verify.ticket.upstream.callback']);

// 第三方登录（彩虹聚合登录）：未认证入口。
// providers 供登录页渲染按钮，redirect 取跳转地址，callback 换用户信息并签发会话。
// 三者都必须限流：redirect 与 callback 会向聚合服务发请求，无限流可被脚本刷成放大攻击，
// 也可能被用来批量试探 state 有效性。
Route::get('/auth/social/providers', [SocialAuthController::class, 'providers'])
    ->middleware('throttle:60,1,client-social-providers');
Route::post('/auth/social/{channel}/redirect', [SocialAuthController::class, 'redirect'])
    ->middleware('throttle:20,1,client-social-redirect');
Route::post('/auth/social/{channel}/callback', [SocialAuthController::class, 'callback'])
    ->middleware('throttle:20,1,client-social-callback');

// 配置驱动的第三方登录（oauth_providers 表）。providers 公开给登录页；
// start/callback/exchange 三段式：授权跳转由服务商整页重定向，回调只发
// 一次性 exchange code，正式 token 由前端用 XHR 换，避免 token 进 URL。
Route::get('/auth/social/oauth/providers', [OAuthController::class, 'providers'])
    ->middleware('throttle:60,1,client-social-providers');
Route::post('/auth/social/oauth/{provider}/start', [OAuthController::class, 'start'])
    ->middleware('throttle:20,1,client-social-redirect');
Route::get('/auth/social/oauth/callback', [OAuthController::class, 'callback'])
    ->middleware('throttle:20,1,client-social-callback');
Route::post('/auth/social/oauth/exchange', [OAuthController::class, 'exchange'])
    ->middleware('throttle:20,1,client-social-callback');

Route::middleware(['auth:sanctum', 'ensure.client'])->group(function (): void {
    Route::get('/auth/info', [AuthController::class, 'info']);
    Route::post('/auth/logout', [AuthController::class, 'logout']);
    Route::put('/password', [AuthController::class, 'updatePassword']);
    Route::put('/auth/profile', [AuthController::class, 'updateProfile']);
    Route::get('/auth/alipay-account', [AuthController::class, 'alipayAccount']);
    Route::put('/auth/alipay-account', [AuthController::class, 'updateAlipayAccount']);
    Route::get('/auth/notification-preferences', [AuthController::class, 'notificationPreferences']);
    Route::put('/auth/notification-preferences', [AuthController::class, 'updateNotificationPreferences']);
    Route::put('/auth/phone', [AuthController::class, 'updatePhone']);
    Route::put('/auth/email', [AuthController::class, 'updateEmail']);

    // 两步验证自助管理（登录态内）：state 之外全部要 step-up（密码 + 验证码/恢复码）
    Route::prefix('auth/2fa')->group(function (): void {
        Route::get('/status', [TwoFactorController::class, 'status']);
        Route::post('/setup', [TwoFactorController::class, 'setup']);
        Route::post('/enable', [TwoFactorController::class, 'enable']);
        Route::post('/disable', [TwoFactorController::class, 'disable']);
        Route::post('/recovery-codes', [TwoFactorController::class, 'regenerate']);
    });

    // 第三方账号绑定：必须已登录，绑定意图写进一次性 state（含 user_id），
    // 回调时核对 intent 与 user_id，避免把别人的第三方身份绑到自己账上。
    Route::get('/auth/social/bindings', [SocialAuthController::class, 'bindings']);
    Route::post('/auth/social/{channel}/bind', [SocialAuthController::class, 'bind'])
        ->middleware('throttle:20,1,client-social-bind');
    Route::delete('/auth/social/{channel}/binding', [SocialAuthController::class, 'unbind'])
        ->middleware('throttle:20,1,client-social-unbind');

    Route::get('/api-keys', [ApiKeyController::class, 'index']);
    Route::post('/api-keys', [ApiKeyController::class, 'store'])->middleware('throttle:10,1,client-api-key-store');
    Route::put('/api-keys/{id}', [ApiKeyController::class, 'update']);
    Route::put('/api-keys/{id}/status', [ApiKeyController::class, 'setStatus']);
    Route::delete('/api-keys/{id}', [ApiKeyController::class, 'destroy']);
    Route::get('/api-keys/{id}/usage-logs', [ApiKeyController::class, 'usageLogs']);

    // 魔方财务上游 API 凭据（与上面的开放接口密钥是两条独立鉴权链路）
    Route::get('/upstream-api', [UpstreamApiController::class, 'status']);
    Route::post('/upstream-api/enable', [UpstreamApiController::class, 'enable'])->middleware('throttle:10,1,client-upstream-api-enable');
    Route::post('/upstream-api/disable', [UpstreamApiController::class, 'disable']);
    Route::post('/upstream-api/reset-password', [UpstreamApiController::class, 'resetPassword'])->middleware('throttle:10,1,client-upstream-api-reset');
    Route::put('/upstream-api/policy', [UpstreamApiController::class, 'updatePolicy']);
    Route::get('/upstream-api/usage-logs', [UpstreamApiController::class, 'usageLogs']);

    Route::get('/verification/fee-config', [VerificationController::class, 'feeConfig']);
    Route::post('/verification/init', [VerificationController::class, 'init']);
    Route::post('/verification/qrcode', [VerificationController::class, 'qrcode']);
    Route::post('/verification/close', [VerificationController::class, 'close']);
    Route::get('/verification/status', [VerificationController::class, 'status']);
    Route::post('/verification/restart', [VerificationController::class, 'restart']);

    // 企业实名认证（与个人认证分开：提交资料 + 人工审核）
    Route::get('/enterprise-verification', [EnterpriseVerificationController::class, 'current']);
    Route::post('/enterprise-verification', [EnterpriseVerificationController::class, 'submit'])
        ->middleware('throttle:5,1,client-enterprise-verification');

    // 子账户（团队协作）：主账号管理成员，成员接受邀请
    Route::get('/team/members', [TeamController::class, 'members']);
    Route::get('/team/owners', [TeamController::class, 'owners']);
    Route::post('/team/members/invites', [TeamController::class, 'invite'])
        ->middleware('throttle:10,1,client-team-invite');
    Route::post('/team/invites/accept', [TeamController::class, 'accept'])
        ->middleware('throttle:10,1,client-team-accept');
    Route::put('/team/members/{member}', [TeamController::class, 'update'])->whereNumber('member');
    Route::delete('/team/members/{member}', [TeamController::class, 'destroy'])->whereNumber('member');

    // 信用额度（企业账期）：只读查看额度与流水，授信由管理员授予
    Route::get('/credit/status', [CreditController::class, 'status']);
    Route::get('/credit/records', [CreditController::class, 'records']);

    Route::get('/balance-logs', [FinanceController::class, 'balanceLogs']);
    Route::get('/balance-logs/summary', [FinanceController::class, 'balanceLogsSummary']);
    Route::get('/invoices', [InvoiceController::class, 'index']);
    Route::get('/invoices/summary', [InvoiceWorkflowController::class, 'summary']);
    Route::post('/invoices', [InvoiceWorkflowController::class, 'store'])->middleware('throttle:8,1,client-invoices-store');
    Route::get('/invoices/{invoice}', [InvoiceController::class, 'show']);
    Route::post('/invoices/{invoice}/cancellations', [ActionController::class, 'cancelInvoice'])
        ->middleware('throttle:10,1,client-invoices-cancel');
    Route::post('/invoices/{id}/pay/balance', [InvoiceWorkflowController::class, 'payByBalance'])->middleware('throttle:10,1,client-invoices-pay-balance');
    // 信用额度支付（企业账期）：与余额支付同节流档位
    Route::post('/invoices/{id}/pay/credit', [InvoiceWorkflowController::class, 'payByCredit'])->middleware('throttle:10,1,client-invoices-pay-credit');
    Route::post('/invoices/{id}/pay/mix', [InvoiceWorkflowController::class, 'payByBalanceAndAlipay'])->middleware('throttle:10,1,client-invoices-pay-mix');
    Route::post('/invoices/{id}/pay/alipay', [InvoiceWorkflowController::class, 'payByAlipay'])->middleware('throttle:12,1,client-invoices-pay-alipay');
    Route::get('/invoices/{id}/pay/alipay/status', [InvoiceWorkflowController::class, 'queryAlipayStatus'])->middleware('throttle:30,1,client-invoices-pay-alipay-status');

    // 开票中心（税务发票，与上面的账单是两件事）。
    // 申请提交加节流：每次提交都会锁账单并写申请单，防止脚本刷单占用。
    Route::get('/tax-invoices/available-invoices', [TaxInvoiceController::class, 'availableInvoices']);
    Route::get('/tax-invoices/titles', [TaxInvoiceController::class, 'titles']);
    Route::post('/tax-invoices/titles', [TaxInvoiceController::class, 'storeTitle'])->middleware('throttle:20,1,client-tax-invoice-title');
    Route::put('/tax-invoices/titles/{title}', [TaxInvoiceController::class, 'updateTitle'])->middleware('throttle:20,1,client-tax-invoice-title');
    Route::delete('/tax-invoices/titles/{title}', [TaxInvoiceController::class, 'destroyTitle'])->middleware('throttle:20,1,client-tax-invoice-title');
    Route::post('/tax-invoices/applications', [TaxInvoiceController::class, 'apply'])->middleware('throttle:6,1,client-tax-invoice-apply');
    Route::get('/tax-invoices/applications', [TaxInvoiceController::class, 'applications']);
    Route::get('/tax-invoices/applications/{application}', [TaxInvoiceController::class, 'applicationDetail']);
    Route::post('/tax-invoices/applications/{application}/cancel', [TaxInvoiceController::class, 'cancel'])->middleware('throttle:10,1,client-tax-invoice-cancel');

    Route::get('/ledger', [LedgerController::class, 'index']);
    Route::get('/finance/ledger', [FinanceLedgerController::class, 'index']);
    Route::get('/finance/ledger/summary', [FinanceLedgerController::class, 'summary']);
    Route::get('/finance/ledger/{id}', [FinanceLedgerController::class, 'show']);

    Route::get('/coupons', [CouponController::class, 'index']);
    Route::get('/coupons/summary', [CouponController::class, 'summary']);
    Route::get('/coupons/public', [CouponController::class, 'publicIndex']);
    Route::get('/coupons/public/summary', [CouponController::class, 'publicSummary']);
    Route::post('/coupons/{couponId}/claim', [CouponController::class, 'claim'])->middleware('throttle:6,1,client-coupons-claim');

    Route::get('/recharge/gateways', [RechargeController::class, 'gateways']);
    Route::post('/recharge', [RechargeController::class, 'store'])->middleware('throttle:6,1,client-recharge-store');
    Route::get('/recharge/{paymentNo}/status', [RechargeController::class, 'status'])->middleware('throttle:30,1,client-recharge-status');

    Route::get('/payments', [PaymentController::class, 'index']);
    Route::get('/payments/summary', [PaymentController::class, 'summary']);
    Route::get('/payments/{id}', [PaymentController::class, 'show']);

    Route::get('/orders', [OrderController::class, 'index']);
    Route::get('/orders/summary', [OrderController::class, 'summary']);
    Route::get('/orders/{id}', [OrderController::class, 'show']);
    Route::post('/orders/{order}/cancellations', [ActionController::class, 'cancelOrder'])
        ->middleware('throttle:10,1,client-orders-cancel');

    Route::get('/content/overview', [ContentController::class, 'overview']);
    Route::get('/notices', [ContentController::class, 'notices']);
    Route::get('/notices/unread-count', [ContentController::class, 'noticeUnreadCount']);
    Route::post('/notices/mark-all-read', [ContentController::class, 'markAllNoticesRead']);
    Route::get('/notices/{article}', [ContentController::class, 'noticeDetail']);
    Route::put('/notices/{article}/read-state', [ActionController::class, 'markNoticeRead']);
    Route::get('/help-articles', [ContentController::class, 'helpArticles']);
    Route::get('/help-articles/{article}', [ContentController::class, 'helpDetail']);
    Route::get('/notifications/unread-count', [NotificationController::class, 'unreadCount']);
    Route::get('/notifications/feed', [NotificationController::class, 'feed']);
    Route::get('/notifications', [NotificationController::class, 'index']);
    Route::post('/notifications/mark-all-read', [NotificationController::class, 'markAllRead']);
    Route::put('/notifications/{notification}/read-state', [ActionController::class, 'markNotificationRead']);

    Route::get('/referral/overview', [ReferralController::class, 'overview']);
    Route::get('/referral/rewards', [ReferralController::class, 'rewards']);
    Route::get('/referral/account-logs', [ReferralController::class, 'accountLogs']);
    Route::get('/referral/withdrawals', [ReferralController::class, 'withdrawals']);
    Route::get('/referral/direct-referrals', [ReferralController::class, 'directReferrals']);
    Route::post('/referral/withdrawals', [ReferralController::class, 'applyWithdrawal'])->middleware('throttle:3,1,client-referral-withdraw');

    Route::get('/services', [ServiceConsoleController::class, 'index']);
    Route::get('/services/grouped-overview', [ServiceConsoleController::class, 'groupedOverview']);
    Route::get('/services/{id}/console/capabilities', [ServiceConsoleAreaController::class, 'capabilities']);
    Route::post('/services/{id}/console/tickets', [ServiceConsoleAreaController::class, 'createTicket'])->middleware('throttle:20,1,client-service-area-ticket');
    Route::get('/services/{id}/config', [ServiceConsoleController::class, 'config']);
    Route::put('/services/{id}/name', [ServiceConsoleController::class, 'updateName']);
    Route::put('/services/{id}/remark', [ServiceConsoleController::class, 'updateRemark']);
    Route::get('/services/{id}/traffic-packages', [ServiceConsoleController::class, 'trafficPackages']);
    Route::post('/services/{id}/traffic-packages/quote', [ServiceConsoleController::class, 'quoteTrafficPackage'])->middleware('throttle:12,1,client-service-traffic-package-quote');
    Route::post('/services/{id}/traffic-packages/orders', [ServiceConsoleController::class, 'createTrafficPackageOrder'])->middleware('throttle:6,1,client-service-traffic-package-order');
    Route::get('/services/{id}/upgrades', [ServiceConsoleController::class, 'hostUpgradePreview']);
    Route::post('/services/{id}/upgrades/quotes', [ServiceConsoleController::class, 'quoteHostUpgrade'])->middleware('throttle:12,1,client-service-host-upgrade-quote');
    Route::post('/services/{id}/upgrades/orders', [ServiceConsoleController::class, 'createHostUpgradeOrder'])->middleware('throttle:6,1,client-service-host-upgrade-order');
    Route::get('/services/{id}/renewals', [ServiceConsoleController::class, 'renewPreview']);
    Route::post('/services/{id}/renewals', [ServiceConsoleController::class, 'createRenewOrder'])->middleware('throttle:6,1,client-service-renew');
    Route::put('/services/{id}/renewals/auto', [ServiceConsoleController::class, 'updateAutoRenew'])->middleware('throttle:6,1,client-service-renew-auto');
    Route::get('/services/{id}/module-status', [ServiceConsoleController::class, 'moduleStatus']);
    Route::get('/services/{id}/reinstallations/options', [ServiceConsoleController::class, 'reinstallOptions']);
    Route::get('/services/{id}/operation-logs', [ServiceConsoleController::class, 'operationLogs']);
    Route::get('/services/{id}/monitor', [ServiceConsoleController::class, 'monitor']);
    Route::get('/services/{id}/monitor/batch', [ServiceConsoleController::class, 'monitorBatch']);
    Route::get('/services/{id}/nat-forwardings', [ServiceConsoleController::class, 'natForwardings']);
    Route::post('/services/{id}/nat-forwardings', [ServiceConsoleController::class, 'createNatForwarding'])->middleware('throttle:10,1,client-service-nat-create');
    Route::delete('/services/{id}/nat-forwardings/{forwardingId}', [ServiceConsoleController::class, 'deleteNatForwarding'])->middleware('throttle:10,1,client-service-nat-delete');
    Route::get('/services/{id}/security-groups', [ServiceConsoleController::class, 'securityGroups']);
    Route::post('/services/{id}/security-groups', [ServiceConsoleController::class, 'createSecurityGroup'])->middleware('throttle:10,1,client-service-security-group-create');
    Route::get('/services/{id}/security-groups/{groupId}/rules', [ServiceConsoleController::class, 'securityGroupRules']);
    Route::post('/services/{id}/security-groups/{groupId}/apply', [ServiceConsoleController::class, 'applySecurityGroup'])->middleware('throttle:10,1,client-service-security-group-apply');
    Route::delete('/services/{id}/security-groups/{groupId}', [ServiceConsoleController::class, 'deleteSecurityGroup'])->middleware('throttle:10,1,client-service-security-group-delete');
    Route::post('/services/{id}/security-groups/{groupId}/rules', [ServiceConsoleController::class, 'createSecurityRule'])->middleware('throttle:10,1,client-service-security-rule-create');
    Route::delete('/services/{id}/security-groups/{groupId}/rules/{ruleId}', [ServiceConsoleController::class, 'deleteSecurityRule'])->middleware('throttle:10,1,client-service-security-rule-delete');
    Route::get('/services/{id}/snapshots', [ServiceConsoleController::class, 'snapshots']);
    Route::post('/services/{id}/snapshots', [ServiceConsoleController::class, 'createSnapshot'])->middleware('throttle:10,1,client-service-snapshot-create');
    Route::delete('/services/{id}/snapshots/{snapshotId}', [ServiceConsoleController::class, 'deleteSnapshot'])->middleware('throttle:10,1,client-service-snapshot-delete');
    Route::post('/services/{id}/snapshots/{snapshotId}/restore', [ServiceConsoleController::class, 'restoreSnapshot'])->middleware('throttle:10,1,client-service-snapshot-restore');
    Route::get('/services/{id}/iso', [ServiceConsoleController::class, 'isoPanel']);
    Route::post('/services/{id}/iso', [ServiceConsoleController::class, 'mountIso'])->middleware('throttle:10,1,client-service-iso-mount');
    Route::delete('/services/{id}/iso', [ServiceConsoleController::class, 'unmountIso'])->middleware('throttle:10,1,client-service-iso-unmount');
    Route::put('/services/{id}/iso/bootorder', [ServiceConsoleController::class, 'setBootOrder'])->middleware('throttle:10,1,client-service-iso-bootorder');
    Route::get('/services/{id}/vnc', [ServiceConsoleController::class, 'vnc']);
    Route::get('/services/{service}/connection', [ServiceController::class, 'connection']);
    Route::get('/services/{service}/runtime', [ServiceController::class, 'runtime']);
    Route::get('/services/{service}', [ServiceController::class, 'show']);
    Route::post('/services/{service}/power-actions', [ActionController::class, 'power'])
        ->middleware('throttle:10,1,client-service-power');
    Route::post('/services/{service}/password-resets', [ActionController::class, 'resetPassword'])
        ->middleware('throttle:6,1,client-service-password-reset');
    Route::post('/services/{service}/reinstallations', [ActionController::class, 'reinstall'])
        ->middleware('throttle:6,1,client-service-reinstall');
    Route::post('/services/{service}/rescues', [ActionController::class, 'rescue'])
        ->middleware('throttle:6,1,client-service-rescue');
    Route::post('/services/{service}/rescues/exit', [ActionController::class, 'exitRescue'])
        ->middleware('throttle:6,1,client-service-rescue');
    Route::post('/services/{service}/task-cancellations', [ActionController::class, 'cancelTask'])
        ->middleware('throttle:6,1,client-service-reinstall');

    Route::get('/tickets', [TicketWorkflowController::class, 'index']);
    Route::get('/tickets/service-options', [TicketWorkflowController::class, 'serviceOptions']);
    Route::post('/tickets', [TicketWorkflowController::class, 'store'])->middleware('throttle:10,1,client-ticket-store');
    Route::post('/tickets/upload-images', [TicketWorkflowController::class, 'uploadImage'])->middleware('throttle:12,1,client-ticket-upload-image');
    Route::get('/tickets/{ticket}/replies', [TicketController::class, 'replies']);
    Route::get('/tickets/{ticket}', [TicketController::class, 'show']);
    Route::post('/tickets/{id}/replies', [TicketWorkflowController::class, 'reply'])->middleware('throttle:10,1,client-ticket-reply');
    Route::post('/tickets/{ticket}/replies/{reply}/recalls', [ActionController::class, 'recallTicketReply'])
        ->middleware('throttle:10,1,client-ticket-recall');
    Route::post('/tickets/{id}/closures', [TicketWorkflowController::class, 'close'])->middleware('throttle:10,1,client-ticket-close');
    Route::post('/tickets/{id}/reopen', [TicketWorkflowController::class, 'reopen'])->middleware('throttle:10,1,client-ticket-reopen');
});
