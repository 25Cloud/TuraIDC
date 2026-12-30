<?php

declare(strict_types=1);

use App\Http\Controllers\ZjmfUpstream\AuthController;
use App\Http\Controllers\ZjmfUpstream\CartController;
use App\Http\Controllers\ZjmfUpstream\CreditController;
use App\Http\Controllers\ZjmfUpstream\DcimController;
use App\Http\Controllers\ZjmfUpstream\HostController;
use App\Http\Controllers\ZjmfUpstream\LocalProxyController;
use App\Http\Controllers\ZjmfUpstream\ProductController;
use App\Http\Controllers\ZjmfUpstream\ProvisionController;
use App\Http\Controllers\ZjmfUpstream\PushController;
use App\Http\Controllers\ZjmfUpstream\TicketController;
use App\Http\Controllers\ZjmfUpstream\UpgradeController;
use App\Http\Controllers\ZjmfUpstream\V10UpstreamController;
use App\Http\Middleware\ThrottleLocalProxyLogin;
use Illuminate\Support\Facades\Route;

/**
 * 上游服务商 API（被魔方财务对接）。
 *
 * 魔方财务在「上游」里把 API 地址配成 {站点}/api/v2/zjmf，
 * 其 zjmfCurl 会把登录拼为 /api/v2/zjmf/zjmf_api_login，业务请求拼为
 * /api/v2/zjmf/{path}。所有接口固定返回 HTTP 200，业务状态放在 body.status：
 * 200 成功 / 400 业务失败 / 405 JWT 失效（触发魔方财务强制重登）。
 */

// 登录：换取 JWT（免鉴权，单独限流防爆破）
Route::post('/zjmf_api_login', [AuthController::class, 'login'])
    ->middleware('throttle:20,1');

// 财务 3.8 选择「智简魔方」并使用 mf_cloud 本地代理：目录/新购/续费、生命周期、电源与只读资源。
// VNC/重装/改密/救援、NAT、VPC 写均未注册。
Route::prefix('local')->group(function (): void {
    Route::post('/zjmf_api_login', [LocalProxyController::class, 'login'])->middleware(ThrottleLocalProxyLogin::class);

    Route::middleware(['zjmf.upstream:required,local', 'throttle:zjmf-upstream-api'])
        ->controller(LocalProxyController::class)->group(function (): void {
            Route::get('/console/v1/cart', 'probe');
            Route::get('/cart/all', 'listing');
            Route::get('/cart/credit', 'credit');
            Route::get('/cart/get_product_config', 'configuration');
            Route::get('/api/product/{id}', 'show')->whereNumber('id');
            Route::get('/local_proxy/product/{id}/mf_cloud/vpc_network/search', 'networks')->whereNumber('id');
            Route::post('/local_proxy/product/{id}/mf_cloud/vpc_network', 'createNetwork')->whereNumber('id')
                ->middleware('throttle:zjmf-upstream-write');
            Route::delete('/console/v1/cart', 'purchase')->defaults('action', 'clear');
            Route::post('/console/v1/cart', 'purchase')->defaults('action', 'add');
            Route::post('/console/v1/cart/settle', 'purchase')->defaults('action', 'settle')->middleware('throttle:zjmf-upstream-write');
            Route::post('/console/v1/pay', 'purchase')->defaults('action', 'pay')->middleware('throttle:zjmf-upstream-write');
            Route::get('/host/header', 'host')->defaults('action', 'header');
            Route::post('/host/renew', 'renew')->middleware('throttle:zjmf-upstream-write');
            Route::post('/host/cancel', 'lifecycle')->defaults('action', 'cancel')->middleware('throttle:zjmf-upstream-write');
            Route::get('/console/v1/mf_cloud/{id}', 'host')->defaults('action', 'detail')->whereNumber('id');
            foreach (['status', 'remote_info', 'ip', 'real_data'] as $action) {
                Route::get('/console/v1/mf_cloud/{id}/'.$action, 'host')->defaults('action', $action)->whereNumber('id');
            }
            Route::get('/console/v1/mf_cloud/{id}/disk', 'resource')->whereNumber('id');
            foreach (['chart', 'flow', 'flow_data'] as $action) {
                Route::get('/console/v1/mf_cloud/{id}/'.$action, 'resource')->defaults('action', $action)->whereNumber('id');
            }
            Route::get('/console/v1/mf_cloud/{id}/nat_acl', 'nat')->whereNumber('id');
            Route::post('/console/v1/mf_cloud/{id}/nat_acl', 'nat')->whereNumber('id')
                ->middleware('throttle:zjmf-upstream-write');
            Route::delete('/console/v1/mf_cloud/{id}/nat_acl', 'nat')->whereNumber('id')
                ->middleware('throttle:zjmf-upstream-write');
            foreach (['on', 'off', 'reboot', 'hard_off', 'hard_reboot'] as $action) {
                Route::post('/console/v1/mf_cloud/{id}/'.$action, 'power')->defaults('action', $action)->whereNumber('id')
                    ->middleware('throttle:zjmf-upstream-write');
            }
            foreach (['suspend', 'unsuspend'] as $action) {
                Route::post('/console/v1/mf_cloud/{id}/'.$action, 'lifecycle')->defaults('action', $action)->whereNumber('id')
                    ->middleware('throttle:zjmf-upstream-write');
            }
            foreach (['vnc', 'reset_password', 'reinstall', 'rescue', 'rescue_exit'] as $action) {
                Route::post('/console/v1/mf_cloud/{id}/'.$action, 'control')->defaults('action', $action)->whereNumber('id')
                    ->middleware('throttle:zjmf-upstream-write');
            }
        });
});

// 魔方财务选择「V10」供应商时的原生协议（相对基址 /api/v2/zjmf/v10）。
// 自动新购与余额支付默认关闭（services.zjmf_upstream.v10_purchase_enabled），
// 目录默认留空关闭；仅显式配置商品范围、购买开关与出口 IP 白名单后才可交易。
Route::prefix('v10')->group(function (): void {
    Route::post('/api/v1/auth', [V10UpstreamController::class, 'auth'])->middleware('throttle:20,1');

    // 原版 V10 对公开商品允许匿名读标准价；带认证头时必须完整验签，不能回退匿名。
    Route::middleware(['throttle:60,1,zjmf-v10-catalog', 'zjmf.upstream:catalog,v10'])->group(function (): void {
        Route::get('/api/v1/product', [V10UpstreamController::class, 'products']);
        Route::get('/api/v1/group/product', [V10UpstreamController::class, 'groups']);
        Route::get('/api/v1/product/{id}', [V10UpstreamController::class, 'show'])->whereNumber('id');
    });

    Route::prefix('console/v1')->middleware(['zjmf.upstream:required,v10', 'throttle:zjmf-upstream-api'])
        ->controller(V10UpstreamController::class)->group(function (): void {
            Route::get('/account', 'account');
            Route::prefix('product/{id}')->whereNumber('id')->group(function (): void {
                Route::get('/mf_cloud/order_page', 'orderPage');
                Route::get('/mf_cloud/image', 'images');
                Route::get('/mf_cloud/line/{line_id}', 'line')->whereNumber('line_id');
                Route::get('/mf_cloud/data_center', 'centers');
                Route::get('/mf_cloud/vpc_network/search', 'networks');
                Route::get('/self_defined_field/order_page', 'fields');
                Route::post('/mf_cloud/duration', 'durations');
                Route::post('/config_option', 'quote');
            });
            Route::post('/cart', 'checkCart');
            Route::delete('/cart', 'clearCart');
            Route::post('/cart/settle', 'settle')->middleware('throttle:zjmf-upstream-write');
            Route::post('/pay', 'pay')->middleware('throttle:zjmf-upstream-write');
        });
});

// 其余业务接口统一走 zjmf.upstream 鉴权中间件。
// 限流放在鉴权之后：中间件顺序即数组顺序，先解析 JWT 得到对接账号（限流按账号+IP
// 计数），再执行限流；未认证请求在前一步已被拒，不会消耗配额。
//
// 读接口（商品/列表/详情/状态查询）挂全局阈值；写接口（下单、余额支付、电源操作、
// 续费、重装、扣费、工单投递等涉及真实扣费与不可逆操作的端点）单独收紧阈值，
// 与开放接口 open-api / open-api-write 的两级设计对齐。
Route::middleware(['zjmf.upstream', 'throttle:zjmf-upstream-api'])->group(function (): void {
    // P2 商品
    Route::get('/cart/all', [ProductController::class, 'all']);
    Route::get('/api/product/proinfo', [ProductController::class, 'proInfo']);
    Route::get('/api/product/prodetail', [ProductController::class, 'proDetail']);
    // 魔方财务 3.8.0 导入上游商品时探测单商品能力（inspectFinanceLocalProxyProducts）
    Route::get('/api/product/{id}', [ProductController::class, 'legacyDetail'])->where('id', '[0-9]+');
    Route::get('/cart/get_product_config', [ProductController::class, 'config']);
    Route::get('/cart/ontrialmax', [ProductController::class, 'trialLimit']);
    // 结算前库存检查（zjmf376 home/CartController::getQty）：魔方读 data.product.{qty,stock_control,hidden}，
    // 缺了它下游会放过已售罄/隐藏商品，用户付款后开通失败
    Route::get('/cart/stock_control', [ProductController::class, 'stockControl']);
    // 下游管理端面板（上游余额 / 上游信息 / 下游汇总）
    Route::get('/cart/credit', [CartController::class, 'credit']);
    Route::get('/cart/hostinfo', [CartController::class, 'hostInfo']);
    Route::get('/cart/summary', [CartController::class, 'summary']);
    Route::get('/user_info', [CartController::class, 'userInfo']);
    Route::get('/provision/chart/{id}', [PushController::class, 'chart']);
    Route::get('/host/header', [HostController::class, 'header']);
    Route::get('/dcim/traffic_usage', [DcimController::class, 'trafficUsage']);
    Route::get('/host/trafficusage', [DcimController::class, 'trafficUsage']);
    Route::get('/dcim/resintall_status', [DcimController::class, 'reinstallStatus']);
    Route::get('/dcim/detail', [DcimController::class, 'detail']);
    // 流量包履约状态（魔方 3.8.0 的 FlowPacketUpstreamOrderService 会轮询它）
    Route::get('/dcim/flow_packet_order_status', [DcimController::class, 'flowPacketOrderStatus']);
});

Route::middleware(['zjmf.upstream', 'throttle:zjmf-upstream-write'])->group(function (): void {
    // P3 购物车/下单/开通
    Route::post('/cart/clear', [CartController::class, 'clear']);
    Route::post('/cart/add_to_shop', [CartController::class, 'addToShop']);
    Route::post('/cart/settle', [CartController::class, 'settle']);
    Route::post('/provision/default', [ProvisionController::class, 'execute']);
    Route::post('/provision/custom/{id}', [PushController::class, 'provisionCustom']);
    Route::post('/provision/button', [ProvisionController::class, 'button']);

    // P4 host
    Route::post('/host/renew', [HostController::class, 'renew']);
    Route::post('/host/cancel', [HostController::class, 'cancel']);
    // 下游管理端手工改绑上游主机后重新登记回推目标
    Route::post('/host/setdownstream', [HostController::class, 'setDownstream']);
    // 自定义 tab 内容（下游按 host/header 下发的 module_client_area.key 取值）
    Route::post('/zjmf_api/provision/custom/content', [HostController::class, 'customContent']);

    // P5 dcim 控制
    Route::post('/dcim/on', [DcimController::class, 'on']);
    Route::post('/dcim/off', [DcimController::class, 'off']);
    Route::post('/dcim/reboot', [DcimController::class, 'reboot']);
    Route::post('/dcim/traffic', [DcimController::class, 'traffic']);
    Route::post('/dcim/kvm', [DcimController::class, 'kvm']);
    Route::post('/dcim/ikvm', [DcimController::class, 'ikvm']);
    Route::post('/dcim/bmc', [DcimController::class, 'bmc']);
    Route::post('/dcim/novnc', [DcimController::class, 'novnc']);
    Route::post('/dcim/rescue', [DcimController::class, 'rescue']);
    Route::post('/dcim/crack_pass', [DcimController::class, 'crackPass']);
    Route::post('/dcim/reinstall', [DcimController::class, 'reinstall']);
    Route::post('/dcim/cancel_task', [DcimController::class, 'cancelTask']);
    Route::post('/dcim/refresh_power_status', [DcimController::class, 'refreshPowerStatus']);
    Route::post('/dcim/refresh_all_power_status', [DcimController::class, 'refreshAllPowerStatus']);
    Route::post('/dcim/hide_result', [DcimController::class, 'hideResult']);
    Route::post('/dcim/check_reinstall', [DcimController::class, 'checkReinstall']);
    Route::post('/dcim/buy_reinstall_times', [DcimController::class, 'buyReinstallTimes']);
    Route::post('/dcim/buy_flow_packet', [DcimController::class, 'buyFlowPacket']);

    // P6 升级/余额/推送
    Route::post('/upgrade/upgrade_config_post', [UpgradeController::class, 'configPost']);
    Route::post('/upgrade/checkout_config_upgrade', [UpgradeController::class, 'checkoutConfig']);
    Route::post('/upgrade/upgrade_product_post', [UpgradeController::class, 'productPost']);
    Route::post('/upgrade/checkout_upgrade_product', [UpgradeController::class, 'checkoutProduct']);
    Route::post('/pay', [CreditController::class, 'pay']);
    Route::post('/check_order', [CreditController::class, 'checkOrder']);
    Route::post('/apply_credit', [CreditController::class, 'applyCredit']);
    Route::post('/apply_credit_limit', [CreditController::class, 'applyCreditLimit']);
    // 下游工单投递（ticketDeliver / ticketReplyDeliver）
    Route::post('/ticket/create', [TicketController::class, 'create']);
    Route::post('/ticket/reply', [TicketController::class, 'reply']);
    Route::post('/api/ticket_reply/sync', [PushController::class, 'ticketReplySync']);
});

// 魔方财务的 curlUpload（common.php）上传工单附件时【不带任何鉴权头】，
// 该端点不能挂 zjmf.upstream：Bearer 缺失会返回 405，附件被下游静默丢弃。
// 防护依赖 PushService 的 MIME 白名单/大小限制/随机文件名 + 独立限流。
Route::post('/upload_image', [PushController::class, 'uploadImage'])
    ->middleware('throttle:60,1');
