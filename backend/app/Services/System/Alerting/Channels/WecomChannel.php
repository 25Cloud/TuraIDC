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
 * 企业微信群机器人 webhook 通道。
 *
 * 协议要点：群机器人地址形如
 * `https://qyapi.weixin.qq.com/cgi-bin/webhook/send?key=xxx`，
 * 请求体是 `{"msgtype":"markdown","markdown":{"content":"..."}}`。
 *
 * 企业微信的 markdown 只支持有限的语法子集（不支持表格、不支持 `#` 以外的多级标题），
 * 且**颜色只有三种**：`info`（灰）、`comment`（灰）、`warning`（橙红）。
 * 因此级别到颜色的映射不能用通用色板，只能压到这三档。
 */
final class WecomChannel implements AlertChannelDriver
{
    public function __construct(
        private readonly string $webhookUrl,
        private readonly int $timeoutSeconds = 10,
    ) {}

    public function key(): string
    {
        return AlertChannel::WECOM;
    }

    public function send(string $level, string $title, array $context): array
    {
        if (trim($this->webhookUrl) === '') {
            return ['success' => false, 'error' => '未配置企业微信 webhook 地址'];
        }

        try {
            $response = Http::timeout($this->timeoutSeconds)
                ->acceptJson()
                ->post($this->webhookUrl, [
                    'msgtype' => 'markdown',
                    'markdown' => [
                        'content' => $this->renderMarkdown($level, $title, $context),
                    ],
                ]);
        } catch (Throwable $exception) {
            // 通道异常必须吞掉：告警失败不能反过来打断主业务。
            // 但要把原因回传给 AlertService 记账，否则「告警没发出去」无人知晓。
            Log::warning('[告警通道] 企业微信请求异常', [
                'title' => $title,
                'message' => $exception->getMessage(),
            ]);

            return ['success' => false, 'error' => '请求异常：'.$exception->getMessage()];
        }

        if (! $response->successful()) {
            return ['success' => false, 'error' => 'HTTP '.$response->status()];
        }

        // 企业微信即使 HTTP 200 也可能业务失败：errcode 非 0 表示 key 失效、被限流等。
        // 只看 HTTP 状态会把「地址过期」误判成发送成功，这是最常见的静默失效。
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
     * @param  array<string, mixed>  $context
     */
    private function renderMarkdown(string $level, string $title, array $context): string
    {
        $color = match ($level) {
            AlertLevel::CRITICAL => 'warning',
            AlertLevel::WARNING => 'warning',
            default => 'comment',
        };

        $lines = [
            '**<font color="'.$color.'">['.AlertLevel::label($level).']</font> '.$this->escape($title).'**',
            '> 时间：'.now()->format('Y-m-d H:i:s'),
        ];

        foreach ($context as $key => $value) {
            $lines[] = '> '.$this->escape((string) $key).'：'.$this->escape($this->stringify($value));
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

    /**
     * 转义 markdown 控制字符，避免供应商名里的 `*` `_` 打乱排版。
     */
    private function escape(string $value): string
    {
        return str_replace(['*', '_', '`'], ['\\*', '\\_', '\\`'], $value);
    }
}
