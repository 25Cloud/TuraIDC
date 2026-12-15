<?php

declare(strict_types=1);

namespace App\Services\System\Alerting\Channels;

use App\Constants\AlertChannel;
use App\Constants\AlertLevel;
use App\Contracts\Alerting\AlertChannelDriver;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 钉钉群机器人 webhook 通道。
 *
 * 协议要点：`https://oapi.dingtalk.com/robot/send?access_token=xxx`，
 * 请求体 `{"msgtype":"markdown","markdown":{"title":"...","text":"..."}}`。
 *
 * 两个钉钉特有约束必须处理：
 * 1. **安全设置**：机器人可配「自定义关键词」「加签」「IP 白名单」三种之一。
 *    加签模式下必须带 `timestamp` 与 `sign`，否则返回 errcode=310000。
 *    这里按配置决定是否加签，不能无条件加签（未开加签时带 sign 会被拒绝）。
 * 2. **限流**：每个机器人每分钟最多 20 条，超了返回 errcode=130101。
 *    去重逻辑在 AlertService，本类只负责如实上报失败。
 */
final class DingTalkChannel implements AlertChannelDriver
{
    public function __construct(
        private readonly string $webhookUrl,
        private readonly string $secret = '',
        private readonly int $timeoutSeconds = 10,
    ) {}

    public function key(): string
    {
        return AlertChannel::DINGTALK;
    }

    public function send(string $level, string $title, array $context): array
    {
        if (trim($this->webhookUrl) === '') {
            return ['success' => false, 'error' => '未配置钉钉 webhook 地址'];
        }

        try {
            $response = Http::timeout($this->timeoutSeconds)
                ->acceptJson()
                ->post($this->signedUrl(), [
                    'msgtype' => 'markdown',
                    'markdown' => [
                        'title' => $title,
                        'text' => $this->renderMarkdown($level, $title, $context),
                    ],
                ]);
        } catch (Throwable $exception) {
            Log::warning('[告警通道] 钉钉请求异常', [
                'title' => $title,
                'message' => $exception->getMessage(),
            ]);

            return ['success' => false, 'error' => '请求异常：'.$exception->getMessage()];
        }

        if (! $response->successful()) {
            return ['success' => false, 'error' => 'HTTP '.$response->status()];
        }

        // 钉钉同样 HTTP 200 + errcode 表达业务失败（关键词不匹配、签名错、限流）。
        $errcode = $response->json('errcode');
        if ($errcode !== null && (int) $errcode !== 0) {
            return [
                'success' => false,
                'error' => 'errcode='.$errcode.' '.mb_substr((string) $response->json('errmsg', ''), 0, 200),
            ];
        }

        return ['success' => true, 'error' => ''];
    }

    /**
     * 按需加签。
     *
     * 钉钉加签算法：`sign = base64(hmac_sha256(timestamp."\n".secret, secret))`，
     * 然后 urlencode 拼到查询串。未配置 secret 时原样返回，避免给
     * 「关键词模式」的机器人带上无意义的 sign 参数。
     */
    private function signedUrl(): string
    {
        if (trim($this->secret) === '') {
            return $this->webhookUrl;
        }

        $timestamp = (string) (int) (microtime(true) * 1000);
        $stringToSign = $timestamp."\n".$this->secret;
        $sign = base64_encode(hash_hmac('sha256', $stringToSign, $this->secret, true));

        $separator = str_contains($this->webhookUrl, '?') ? '&' : '?';

        return $this->webhookUrl.$separator.'timestamp='.$timestamp.'&sign='.urlencode($sign);
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function renderMarkdown(string $level, string $title, array $context): string
    {
        $lines = [
            '### ['.AlertLevel::label($level).'] '.$title,
            '',
            '- 时间：'.now()->format('Y-m-d H:i:s'),
        ];

        foreach ($context as $key => $value) {
            $lines[] = '- '.(string) $key.'：'.$this->stringify($value);
        }

        return implode("\n", $lines);
    }

    private function stringify(mixed $value): string
    {
        if (is_array($value)) {
            return (string) json_encode($value, JSON_UNESCAPED_UNICODE);
        }

        return (string) $value;
    }
}
