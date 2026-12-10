<?php

declare(strict_types=1);

use TuraIDC\Plugins\Social\Rainbow\RainbowPlugin;

return [
    'info' => [
        'domain' => 'social',
        'slug' => 'rainbow',
        'key' => 'rainbow',
        'name' => '彩虹聚合登录',
        'version' => '1.0.0',
        'entry' => RainbowPlugin::class,
        'capabilities' => ['login', 'callback', 'query'],
    ],
    'config' => [
        'rainbow_notice' => [
            'title' => '配置说明',
            'type' => 'notice',
            'theme' => 'info',
            'content' => '彩虹聚合登录是一个 OAuth2.0 中转服务：本站不直连 QQ / 微信等平台，而是把授权交给聚合服务完成，再拿回用户标识。请在聚合登录服务商处创建应用，得到 AppID 与 AppKey 后填在这里。回调地址填本站控制台的登录回调页（形如 https://你的域名/client/login），需与聚合服务商后台登记的一致。AppKey 保存后不会明文回显。',
        ],
        'enabled' => [
            'title' => '启用',
            'type' => 'switch',
            'value' => false,
            'required' => true,
            'description' => '关闭后登录页不显示第三方登录入口。',
        ],
        'api_base' => [
            'title' => '接口地址',
            'type' => 'url',
            'value' => 'https://ju.zixiyun.cn',
            'required' => true,
            'placeholder' => 'https://ju.zixiyun.cn',
            'description' => '聚合登录服务的根地址，系统会拼上 /connect.php。自建或换服务商时改这里。',
        ],
        'appid' => [
            'title' => 'AppID',
            'type' => 'text',
            'value' => '',
            'required' => true,
            'placeholder' => '在聚合登录服务商处创建应用后获得',
        ],
        'appkey' => [
            'title' => 'AppKey',
            'type' => 'password',
            'value' => '',
            'required' => true,
            'secret' => true,
            'placeholder' => '在聚合登录服务商处创建应用后获得',
            'description' => '与 AppID 配对使用。留空或填错时第三方登录会直接拒绝，不会降级放行。',
        ],
        'channels' => [
            'title' => '启用的登录方式',
            'type' => 'checkbox',
            'value' => ['qq', 'wx'],
            'required' => true,
            'description' => '勾选哪些渠道就展示哪些按钮。各渠道还需在聚合服务商后台开通，否则跳转后会报错。',
            'options' => [
                ['label' => 'QQ', 'value' => 'qq'],
                ['label' => '微信', 'value' => 'wx'],
                ['label' => '支付宝', 'value' => 'alipay'],
                ['label' => '微博', 'value' => 'sina'],
                ['label' => '抖音', 'value' => 'douyin'],
                ['label' => '华为', 'value' => 'huawei'],
                ['label' => 'Google', 'value' => 'google'],
                ['label' => 'Microsoft', 'value' => 'microsoft'],
                ['label' => '钉钉', 'value' => 'dingtalk'],
                ['label' => 'Gitee', 'value' => 'gitee'],
                ['label' => 'GitHub', 'value' => 'github'],
            ],
        ],
        'auto_register' => [
            'title' => '首次登录自动创建账号',
            'type' => 'switch',
            'value' => false,
            'required' => false,
            'description' => '开启后，未绑定过本站账号的第三方用户会先补填邮箱或手机号并验证，再创建账号。关闭时只允许已登录用户绑定，登录页按钮点进去会提示先注册。',
        ],
    ],
];
