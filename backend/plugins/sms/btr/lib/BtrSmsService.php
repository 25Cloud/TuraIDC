<?php

declare(strict_types=1);

namespace TuraIDC\Plugins\Sms\Btr\Lib;

use App\Support\SmsTemplateCatalog;
use Illuminate\Cache\RateLimiter;
use Illuminate\Http\Request;

class BtrSmsService
{
    public function key(): string
    {
        return 'btr';
    }

    public function label(): string
    {
        return 'BTR(云信)短信';
    }

    /**
     * @param  array<string, mixed>  $request
     * @return array<string, mixed>
     */
    public function execute(array $request): array
    {
        $action = trim((string) ($request['action'] ?? ''));
        $payload = is_array($request['payload'] ?? null) ? $request['payload'] : [];
        $config = is_array($request['config'] ?? null) ? $request['config'] : [];

        return match ($action) {
            'sms.send_message' => $this->sendMessage($action, $payload, $config),
            'sms.send_verify_code' => $this->sendVerifyCode($action, $payload, $config, trim((string) ($payload['code'] ?? '')), true),
            'sms.test' => $this->sendVerifyCode($action, $payload, $config, $this->verificationCode($payload), false),
            default => [
                'success' => false,
                'action' => $action,
                'message' => 'Unsupported plugin action',
                'data' => [],
            ],
        };
    }

    /**
     * 系统通知：模板 ID 是通知模板里配置的服务商模板 ID，变量表由核心经 options.template_params 传入。
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    private function sendMessage(string $action, array $payload, array $config): array
    {
        $phone = trim((string) ($payload['phone'] ?? ''));
        if ($phone === '') {
            return $this->failed($action, '缺少必要参数：phone');
        }

        $options = is_array($payload['options'] ?? null) ? $payload['options'] : [];
        $templateId = trim((string) ($payload['template_code'] ?? ''));
        if ($templateId === '') {
            $templateId = trim((string) ($options['provider_template_id'] ?? ''));
        }

        // 核心在通知模板没配服务商模板 ID 时会回退成系统模板编号，BTR 必然不认，这里标出来方便排查
        $businessCode = trim((string) ($options['business_template_code'] ?? ''));
        $isFallback = $businessCode !== '' && $templateId === $businessCode;

        $params = is_array($options['template_params'] ?? null) ? $options['template_params'] : [];

        return $this->wrap($action, $this->client($config)->send($phone, $templateId, $params, $isFallback));
    }

    /**
     * 验证码 / 后台测试短信：模板 ID 取自选项或插件配置的「验证码模板 ID」。
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    private function sendVerifyCode(string $action, array $payload, array $config, string $code, bool $enforceRateLimit): array
    {
        $phone = trim((string) ($payload['phone'] ?? ''));
        if ($phone === '') {
            return $this->failed($action, '缺少必要参数：phone');
        }
        if ($code === '') {
            return $this->failed($action, '缺少必要参数：code');
        }

        $options = is_array($payload['options'] ?? null) ? $payload['options'] : [];
        $templateId = $this->verifyTemplateId($options, $config);
        if ($templateId === '') {
            return $this->failed($action, '未配置验证码模板 ID，请先在插件配置中填写「验证码模板 ID」');
        }

        if ($enforceRateLimit) {
            $rateLimitError = $this->checkRateLimit($phone, $config);
            if ($rateLimitError !== null) {
                return $this->failed($action, $rateLimitError);
            }
        }

        $minutes = trim((string) ($options['min'] ?? '')) !== '' ? trim((string) $options['min']) : '5';
        $params = [
            'code' => $code,
            'min' => $minutes,
            'expire_minutes' => $minutes,
        ];

        return $this->wrap($action, $this->client($config)->send($phone, $templateId, $params));
    }

    /**
     * 验证码发送限流：与阿里云短信插件同口径，仅限制 sms.send_verify_code，
     * 管理员测试短信（sms.test）和业务通知（sms.send_message）不计入、不受限。
     *
     * 同时按 IP 与手机号两个桶计数，配置的每分钟上限对两个桶分别生效；
     * 手机号桶用哈希作缓存键，避免把号码明文写进缓存键。若同时超限，不命中任何桶。
     *
     * @param  array<string, mixed>  $config
     */
    private function checkRateLimit(string $phone, array $config): ?string
    {
        $enabled = filter_var($config['rate_limit_enabled'] ?? true, FILTER_VALIDATE_BOOL);
        if (! $enabled) {
            return null;
        }

        $limit = (int) ($config['ip_minute_limit'] ?? 6);
        if ($limit <= 0) {
            return null;
        }

        /** @var Request|null $request */
        $request = app('request');
        $ip = $request instanceof Request ? trim((string) $request->ip()) : '';
        $ip = $ip !== '' ? $ip : '127.0.0.1';

        $digits = preg_replace('/[\s\-]+/', '', $phone) ?? $phone;
        $digits = preg_replace('/^(\+86|0086|86)(?=1\d{10}$)/', '', $digits) ?? $digits;

        /** @var RateLimiter $limiter */
        $limiter = app(RateLimiter::class);
        $ipKey = 'sms-btr:ip:'.$ip;
        $phoneKey = 'sms-btr:phone:'.sha1($digits);

        if ($limiter->tooManyAttempts($ipKey, $limit) || $limiter->tooManyAttempts($phoneKey, $limit)) {
            return '验证码发送过于频繁，请稍后再试';
        }

        $limiter->hit($ipKey, 60);
        $limiter->hit($phoneKey, 60);

        return null;
    }

    /**
     * @param  array<string, mixed>  $options
     * @param  array<string, mixed>  $config
     */
    private function verifyTemplateId(array $options, array $config): string
    {
        $fromOptions = trim((string) ($options['provider_template_id'] ?? ''));
        if ($fromOptions !== '') {
            return $fromOptions;
        }

        // 选项里的 template_code 可能只是系统验证码模板编号，不是 BTR 的模板 ID，需要排除
        $templateCode = trim((string) ($options['template_code'] ?? ''));
        if ($templateCode !== '' && $templateCode !== SmsTemplateCatalog::TEMPLATE_VERIFY_CODE) {
            return $templateCode;
        }

        return trim((string) ($config['verify_template_id'] ?? ''));
    }

    /**
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>
     */
    private function wrap(string $action, array $result): array
    {
        $success = (bool) ($result['success'] ?? false);

        return [
            'success' => $success,
            'action' => $action,
            'message' => (string) ($result['message'] ?? ($success ? '短信发送成功' : '短信发送失败，请稍后重试')),
            'data' => $result,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function failed(string $action, string $message): array
    {
        return [
            'success' => false,
            'action' => $action,
            'message' => $message,
            'data' => [
                'success' => false,
                'message' => $message,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function verificationCode(array $payload): string
    {
        $code = trim((string) ($payload['code'] ?? ''));

        return preg_match('/^\d{6}$/', $code) === 1 ? $code : (string) random_int(100000, 999999);
    }

    /**
     * 每次调用都按当次配置新建，不缓存：队列 worker 是长进程，缓存会让后台改过的 API Key 迟迟不生效。
     *
     * @param  array<string, mixed>  $config
     */
    private function client(array $config): BtrSmsClient
    {
        return new BtrSmsClient($config);
    }
}
