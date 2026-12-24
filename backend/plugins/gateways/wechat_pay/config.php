<?php

declare(strict_types=1);

use TuraIDC\Plugins\Gateways\WechatPay\WechatPayPlugin;

/**
 * 微信支付插件清单（插件标准 v2）。
 *
 * 采用微信支付 APIv3（SHA256-RSA2048 签名 + AES-256-GCM 回调加密）。
 * 不实现 V2：V2 用 MD5 签名与 XML 报文，官方已停止新增商户，
 * 新商户只能拿到 V3 凭证。
 *
 * 支付方式为 Native（扫码）：PC 端最通用，不需要 openid 或特定浏览器环境。
 * JSAPI（公众号内支付）与 H5 需要额外的前端环境与 openid 获取流程，
 * 留作后续按需扩展。
 */
return [
    'info' => [
        'domain' => 'payment',
        'slug' => 'wechat_pay',
        'key' => 'wechat',
        'name' => '微信支付',
        'version' => '1.0.0',
        'entry' => WechatPayPlugin::class,
        'capabilities' => ['native', 'query', 'refund', 'notify_verify'],

        'manifest_version' => 2,
        'min_platform_version' => '1.0.0',
        'description' => '微信支付 APIv3 直连：Native 扫码下单、订单查询、退款、回调验签与解密',
        'author' => '25Cloud',
        'homepage' => 'https://github.com/25Cloud/TuraIDC',
        'license' => 'AGPL-3.0-or-later',
        'extra' => [
            'protocol' => '微信支付 APIv3（SHA256-RSA2048 + AES-256-GCM）',
            'pay_mode' => 'native',
            'notify_path' => '/api/v2/client/payment/wechat/notify',
        ],
    ],
    'config' => [
        'wechat_pay_notice' => [
            'title' => '配置说明',
            'type' => 'notice',
            'theme' => 'warning',
            'content' => '请填写微信支付商户平台（pay.weixin.qq.com）的 APIv3 参数。'
                .'商户私钥、APIv3 密钥保存后不会明文回显。'
                .'回调地址需在商户平台「产品中心 → 开发配置」中登记为：'
                .'你的后端域名 + /api/v2/client/payment/wechat/notify',
        ],
        'wechat_pay_enabled' => [
            'title' => '启用',
            'type' => 'switch',
            'value' => true,
            'required' => true,
            'description' => '关闭后该支付渠道不会作为可用支付方式。',
        ],
        'app_id' => [
            'title' => 'AppID',
            'type' => 'text',
            'value' => '',
            'required' => true,
            'placeholder' => '公众号或小程序 AppID（wx 开头）',
            'description' => '必须是已与商户号完成绑定的 AppID，否则下单会被微信拒绝。',
        ],
        'mch_id' => [
            'title' => '商户号',
            'type' => 'text',
            'value' => '',
            'required' => true,
            'placeholder' => '例如 1900000109',
            'description' => '商户平台「账户中心 → 商户信息」中的商户号。',
        ],
        'serial_no' => [
            'title' => '商户证书序列号',
            'type' => 'text',
            'value' => '',
            'required' => true,
            'placeholder' => '例如 5157F09EFDC096DE15EBE81A47057A72',
            'description' => '商户平台「账户中心 → API 安全 → 申请证书」后下载的 apiclient_cert 证书序列号。',
        ],
        'key_divider' => [
            'title' => '密钥配置',
            'type' => 'divider',
        ],
        'private_key' => [
            'title' => '商户 API 私钥',
            'type' => 'textarea',
            'value' => '',
            'required' => true,
            'secret' => true,
            'rows' => 6,
            'placeholder' => '-----BEGIN PRIVATE KEY----- 开头的完整内容',
            'description' => 'apiclient_key.pem 的完整内容（含 BEGIN/END 行）。粘贴时换行丢失会自动补全。',
        ],
        'api_v3_key' => [
            'title' => 'APIv3 密钥',
            'type' => 'password',
            'value' => '',
            'required' => true,
            'secret' => true,
            'placeholder' => '32 位字符',
            'description' => '商户平台「账户中心 → API 安全 → 设置 APIv3 密钥」。用于解密回调报文，长度必须 32 位。',
        ],
        'platform_cert' => [
            'title' => '微信支付平台证书',
            'type' => 'textarea',
            'value' => '',
            'required' => false,
            'secret' => true,
            'rows' => 6,
            'placeholder' => '-----BEGIN CERTIFICATE----- 开头的完整内容',
            'description' => '用于验证回调签名。可从商户平台下载，或用官方工具获取。'
                .'留空时无法验签，回调会被拒绝（安全优先，不会跳过验签）。',
        ],
        'notify_url' => [
            'title' => '回调地址（可选）',
            'type' => 'url',
            'value' => '',
            'required' => false,
            'placeholder' => '留空则自动使用 APP_URL + /api/v2/client/payment/wechat/notify',
            'description' => '必须是公网可访问的后端地址，不能填前端域名。',
        ],
    ],
];
