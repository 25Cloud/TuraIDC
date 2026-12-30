<?php

declare(strict_types=1);

use TuraIDC\Plugins\Sms\Btr\BtrPlugin;

return [
    'info' => [
        'domain' => 'sms',
        'slug' => 'btr',
        'key' => 'btr',
        'name' => 'BTR(云信)短信',
        'version' => '1.0.0',
        'entry' => BtrPlugin::class,
        'capabilities' => ['verify_code', 'message'],
        'extra' => [
            'driver_binding' => [
                'binding_key' => 'sms_driver',
                'provider_key' => 'btr',
            ],
        ],
    ],
    'config' => [
        'credential_notice' => [
            'title' => '配置说明',
            'type' => 'notice',
            'theme' => 'warning',
            'content' => 'BTR 按「平台报备的模板 ID + 变量」发短信。请先在 BTR 平台报备模板，再到「通知模板」里为每个短信模板填写对应的服务商模板 ID（BTR 模板 ID）；未填写时发送会失败。仅支持国内手机号。',
        ],
        'api_key' => [
            'title' => 'API Key',
            'type' => 'password',
            'value' => '',
            'required' => true,
            'secret' => true,
            'placeholder' => '在 BTR 平台后台创建的 API Key',
        ],
        'verify_template_id' => [
            'title' => '验证码模板 ID',
            'type' => 'text',
            'value' => '',
            'required' => false,
            'placeholder' => '仅用于后台「测试短信」',
            'description' => '后台测试短信使用的 BTR 验证码模板 ID。系统真实发送验证码时使用的是「通知模板 100001」里填写的服务商模板 ID，不读取这里。',
        ],
        'param_map' => [
            'title' => '变量映射',
            'type' => 'json',
            'value' => [],
            'required' => false,
            'description' => '可选。键为系统模板变量名，值为 BTR 模板里的变量名，例如 {"code":"code","expire_minutes":"min"}。留空表示把系统变量原样全部传给 BTR；一旦填写，只会传送这里列出的变量并按映射改名，用于复用旧站已报备、变量名不同的模板，或 BTR 拒绝多余变量时。',
        ],
        'rate_limit_divider' => ['title' => '验证码限流', 'type' => 'divider'],
        'rate_limit_enabled' => [
            'title' => '启用短信验证码限流',
            'type' => 'switch',
            'value' => true,
            'required' => false,
            'description' => '限制使用此插件发送短信验证码的单 IP 频率。',
        ],
        'ip_minute_limit' => [
            'title' => '单 IP 每分钟上限',
            'type' => 'number',
            'value' => 6,
            'required' => false,
            'min' => 0,
            'step' => 1,
            'description' => '设为 0 表示不限制。',
        ],
    ],
];
