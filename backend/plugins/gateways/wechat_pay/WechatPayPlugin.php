<?php

declare(strict_types=1);

namespace TuraIDC\Plugins\Gateways\WechatPay;

use TuraIDC\Plugins\Gateways\WechatPay\Lib\WechatPayService;

/**
 * 微信支付插件入口。
 *
 * 平台按网关约定调 execute()，action 命名与 ali_pay / epay 一致。
 */
class WechatPayPlugin extends WechatPayService {}
