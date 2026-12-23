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
 * 飞书（Lark）群机器人 webhook 通道。
 *
 * 协议要点：`https://open.feishu.cn/open-apis/bot/v2/hook/xxx`，
 * 请求体 `{"msg_type":"interactive","card":{...}}` 或简单的 `{"msg_type":"text","content":{...}}`。
 *
 * 这里用 **interactive 卡片**而不是纯文本：飞书纯文本会丢失换行后的层次，
 * 而卡片能按级别给标题上色（blue/orange/red），运维一眼能分出严重程度。
 *
 * 飞书的失败语义与企微/钉钉不同：HTTP 200 时用 `code`（或旧版 `StatusCode`）表达结果，
 * 成功是 `code=0`。只判 HTTP 状态会把「签名校验失败」当成发送成功。
 */
final class FeishuChannel implements AlertChannelDriver
{
    public function __construct(
        private readonly string $webhookUrl,
        private readonly string $secret = '',
        private readonly int $timeoutSeconds = 10,
    ) {}

    public function key(): string
    {
        return AlertChannel::FEISHU;
    }

    public function send(string $level, string $title, array $context): array
    {
        if (trim($this->webhookUrl) === '') {
            return ['success' => false, 'error' => '未配置飞书 webhook 地址'];
        }

        try {
            $response = Http::timeout($this->timeoutSeconds)
                ->acceptJson()
                ->post($this->webhookUrl, $this->buildPayload($level, $title, $context));
        } catch (Throwable $exception) {
            Log::warning('[告警通道] 飞书请求异常', [
                'title' => $title,
                'message' => $exception->getMessage(),
            ]);

            return ['success' => false, 'error' => '请求异常：'.$exception->getMessage()];
        }

        if (! $response->successful()) {
            return ['success' => false, 'error' => 'HTTP '.$response->status()];
        }

        // 飞书新版返回 code，旧版返回 StatusCode；两者都判，避免漏判。
        $code = $response->json('code') ?? $response->json('StatusCode');
        if ($code !== null && (int) $code !== 0) {
            $message = (string) ($response->json('msg') ?? $response->json('StatusMessage') ?? '');

            return [
                'success' => false,
                'error' => 'code='.$code.' '.mb_substr($message, 0, 200),
            ];
        }

        return ['success' => true, 'error' => ''];
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    private function buildPayload(string $level, string $title, array $context): array
    {
        $fields = [];
        foreach ($context as $key => $value) {
            $fields[] = [
                'is_short' => false,
                'text' => [
                    'tag' => 'lark_md',
                    'content' => '**'.(string) $key.'**：'.$this->stringify($value),
                ],
            ];
        }

        $payload = [
            'msg_type' => 'interactive',
            'card' => [
                'config' => ['wide_screen_mode' => true],
                'header' => [
                    'title' => [
                        'tag' => 'plain_text',
                        'content' => '['.AlertLevel::label($level).'] '.$title,
                    ],
                    'template' => $this->templateColor($level),
                ],
                'elements' => [
                    [
                        'tag' => 'div',
                        'fields' => $fields,
                    ],
                    [
                        'tag' => 'note',
                        'elements' => [
                            [
                                'tag' => 'plain_text',
                                'content' => '发送时间：'.now()->format('Y-m-d H:i:s'),
                            ],
                        ],
                    ],
                ],
            ],
        ];

        // 飞书加签：payload 里带 timestamp + sign，且 timestamp 必须是秒级字符串。
        // 与钉钉不同，飞书的 sign 是 hmac_sha256(key=timestamp+"\n"+secret, data="") 的 base64，
        // 注意这里的 key 与 data 位置和钉钉相反，写错会导致一直验签失败。
        if (trim($this->secret) !== '') {
            $timestamp = (string) time();
            $payload['timestamp'] = $timestamp;
            $payload['sign'] = base64_encode(
                hash_hmac('sha256', '', $timestamp."\n".$this->secret, true)
            );
        }

        return $payload;
    }

    private function templateColor(string $level): string
    {
        return match ($level) {
            AlertLevel::CRITICAL => 'red',
            AlertLevel::WARNING => 'orange',
            default => 'blue',
        };
    }

    private function stringify(mixed $value): string
    {
        if (is_array($value)) {
            return (string) json_encode($value, JSON_UNESCAPED_UNICODE);
        }

        return (string) $value;
    }
}
