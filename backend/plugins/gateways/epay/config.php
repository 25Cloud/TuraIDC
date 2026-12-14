<?php

declare(strict_types=1);

use TuraIDC\Plugins\Gateways\Epay\EpayPlugin;

return [
    'info' => [
        'domain' => 'payment',
        'slug' => 'epay',
        'key' => 'epay',
        'name' => '易支付',
        'version' => '1.4.0',
        'entry' => EpayPlugin::class,
        'capabilities' => ['precreate', 'query', 'refund', 'notify_verify'],
    ],
    'config' => [
        'epay_security' => [
            'title' => 'Epay 安全提醒',
            'type' => 'notice',
            'theme' => 'danger',
            'content' => 'Epay 是一种支付协议，不是某个固定官网。请自行核验服务提供方，不要轻信他人搭建的第三方 Epay 站点。',
        ],
        'epay_notice' => [
            'title' => '配置说明',
            'type' => 'notice',
            'theme' => 'warning',
            'content' => '填写服务商的接口地址与商户 ID 后选择签名方式：MD5 走 V1 接口（含退款），RSA 走 V2 接口（RSA-SHA256 双向签名 + 时间戳，退款带幂等键）。密钥保存后不会明文回显。要接入 GorixPay 请改用独立的「GorixPay」插件。',
        ],
        'enabled' => [
            'title' => '启用',
            'type' => 'switch',
            'value' => true,
            'required' => true,
            'description' => '关闭后该支付渠道不会作为可用支付方式。',
        ],
        'merchant_id' => [
            'title' => '商户 ID',
            'type' => 'text',
            'value' => '',
            'required' => true,
            'placeholder' => '请输入商户 ID（易支付 pid）',
        ],
        'api_endpoint' => [
            'title' => '接口地址',
            'type' => 'url',
            'value' => '',
            'required' => true,
            'placeholder' => '例如 https://zpayz.cn',
            'description' => '填服务商平台根地址。也可填 mapi.php 等具体接口地址，系统会按同目录解析；填了 api.php 时 V2 接口自动降级为 api.php?s=pay/refund 形式。',
        ],
        'sign_type' => [
            'title' => '签名方式',
            'type' => 'select',
            'value' => 'MD5',
            'required' => true,
            'options' => [
                ['label' => 'MD5 签名', 'value' => 'MD5'],
                ['label' => 'RSA 签名', 'value' => 'RSA'],
            ],
        ],
        'merchant_key' => [
            'title' => 'MD5 商户密钥',
            'type' => 'password',
            'value' => '',
            'required' => false,
            'secret' => true,
            'placeholder' => 'MD5 签名时请输入商户密钥 KEY',
            'description' => '签名方式为 MD5 时必填。V1 的查询/退款接口都需要这个 KEY。',
            'visible_when' => [
                'field' => 'sign_type',
                'operator' => 'eq',
                'value' => 'MD5',
            ],
        ],
        'merchant_private_key' => [
            'title' => 'RSA 商户私钥',
            'type' => 'textarea',
            'value' => '',
            'required' => false,
            'secret' => true,
            'placeholder' => 'RSA 签名时请输入商户私钥（服务商商户中心可下载）',
            'visible_when' => [
                'field' => 'sign_type',
                'operator' => 'eq',
                'value' => 'RSA',
            ],
        ],
        'platform_public_key' => [
            'title' => 'RSA 平台公钥',
            'type' => 'textarea',
            'value' => '',
            'required' => false,
            'secret' => true,
            'placeholder' => 'RSA 签名时请输入平台公钥，用于验签回调与 V2 响应验签',
            'visible_when' => [
                'field' => 'sign_type',
                'operator' => 'eq',
                'value' => 'RSA',
            ],
        ],
        'payment_types' => [
            'title' => '支付方式',
            'type' => 'checkbox',
            'value' => ['alipay'],
            'required' => true,
            'description' => '可同时启用支付宝和微信支付；未勾选时该渠道不会展示给用户。用户端展示名与图标在「支付方式展示」里配置，这里勾的只是上游支持的类型。',
            'options' => [
                ['label' => '支付宝', 'value' => 'alipay'],
                ['label' => '微信支付', 'value' => 'wxpay'],
            ],
        ],
    ],
];
