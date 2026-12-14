<?php

declare(strict_types=1);

use TuraIDC\Plugins\Gateways\Gorixpay\GorixPayPlugin;

return [
    'info' => [
        'domain' => 'payment',
        'slug' => 'gorixpay',
        'key' => 'gorixpay',
        'name' => 'GorixPay',
        'version' => '1.4.0',
        'entry' => GorixPayPlugin::class,
        'capabilities' => ['precreate', 'query', 'refund', 'notify_verify'],
    ],
    'config' => [
        'gorixpay_intro' => [
            'title' => '关于 GorixPay',
            'type' => 'notice',
            'theme' => 'info',
            'content' => 'GorixPay 是用 Go 重写的彩虹易支付，完整兼容易支付协议，并把 V2 接口补齐（RSA-SHA256 双向签名、时间戳、防重放）与复式账本。项目主页：https://github.com/Wu-jiyan/GorixPay/ 。本插件只对接 GorixPay 平台；需要接其它易支付服务商请用「易支付」插件。',
        ],
        'gorixpay_version_notice' => [
            'title' => '版本怎么选',
            'type' => 'notice',
            'theme' => 'warning',
            'content' => '默认 V2：请求用商户私钥签名、平台用商户公钥验签，响应与异步通知由平台私钥签名，并带时间戳与防重放，是更安全的一侧。只有平台还没提供 V2 密钥时才选 V1（MD5 单向签名）。另需注意：一旦在「密钥管理」生成或轮换 V2 RSA 密钥，平台的异步通知会自动切换成 sign_type=RSA，本插件按通知自带字段验签，不用改配置。',
        ],
        'enabled' => [
            'title' => '启用',
            'type' => 'switch',
            'value' => true,
            'required' => true,
            'description' => '关闭后该支付渠道不会作为可用支付方式。',
        ],
        'version' => [
            'title' => '协议版本',
            'type' => 'select',
            'value' => 'V2',
            'required' => true,
            'options' => [
                ['label' => 'V2（RSA-SHA256 双向签名，推荐）', 'value' => 'V2'],
                ['label' => 'V1（MD5，兼容尚未支持 V2 的平台）', 'value' => 'V1'],
            ],
            'description' => '默认 V2。选 V1 只需要填 MD5 商户密钥；选 V2 需要填商户私钥与平台公钥。',
        ],
        'merchant_id' => [
            'title' => '商户 ID',
            'type' => 'text',
            'value' => '',
            'required' => true,
            'placeholder' => '请输入 GorixPay 商户 ID（pid）',
        ],
        'api_endpoint' => [
            'title' => '接口地址',
            'type' => 'url',
            'value' => '',
            'required' => true,
            'placeholder' => '例如 https://gorix.example.com',
            'description' => '填 GorixPay 平台根地址。也可填到具体接口文件，系统会按同目录解析；V2 的多级路径会自动降级成 api.php?s=pay/xxx 形式，避免拼出 404 地址。',
        ],
        'merchant_key' => [
            'title' => 'MD5 商户密钥',
            'type' => 'password',
            'value' => '',
            'required' => false,
            'secret' => true,
            'placeholder' => 'V1 时请输入商户密钥 KEY',
            'description' => 'V1 必填：请求签名与通知验签都用它。密钥保存后不会明文回显。',
            'visible_when' => [
                'field' => 'version',
                'operator' => 'eq',
                'value' => 'V1',
            ],
        ],
        'merchant_private_key' => [
            'title' => 'RSA 商户私钥',
            'type' => 'textarea',
            'value' => '',
            'required' => false,
            'secret' => true,
            'placeholder' => 'V2 时请输入商户私钥（GorixPay 商户中心可下载）',
            'description' => 'V2 必填：用于给请求签名。密钥保存后不会明文回显。',
            'visible_when' => [
                'field' => 'version',
                'operator' => 'eq',
                'value' => 'V2',
            ],
        ],
        'platform_public_key' => [
            'title' => 'RSA 平台公钥',
            'type' => 'textarea',
            'value' => '',
            'required' => false,
            'secret' => true,
            'placeholder' => 'V2 时请输入平台公钥，用于验签响应与异步通知',
            'description' => 'V2 必填：GorixPay「商户中心 → 密钥管理」展示，也可通过 GET /api/v1/merchant/credentials/v2 获取。',
            'visible_when' => [
                'field' => 'version',
                'operator' => 'eq',
                'value' => 'V2',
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
