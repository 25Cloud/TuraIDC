<?php

declare(strict_types=1);

namespace TuraIDC\Plugins\Addons\Seo\Lib;

use Illuminate\Support\Facades\Http;

/**
 * IndexNow 提交客户端。
 *
 * 协议三件事：钥匙文件证明域名归属、POST 一段 JSON、按状态码判断结果。
 * 这里只管「怎么发」，「发什么」由 Logic\SeoManager 决定。
 */
final class IndexNowClient
{
    /**
     * 钥匙文件名固定为 indexnow-key.txt，通过 keyLocation 指过去。
     *
     * 协议允许自定义路径，不必把 key 塞进文件名——固定文件名才能让 Nginx 用一条
     * 精确 location 转发到后端，不用为「动态文件名」写正则。
     */
    public const KEY_FILE_NAME = 'indexnow-key.txt';

    public const DEFAULT_ENDPOINT = 'https://api.indexnow.org/indexnow';

    public const MAX_URLS_PER_REQUEST = 10000;

    /**
     * @param  array<string, mixed>  $config  插件配置（config.php 里声明的字段）
     */
    public function __construct(private readonly array $config) {}

    public function key(): string
    {
        return trim((string) ($this->config['key'] ?? ''));
    }

    public function endpoint(): string
    {
        $endpoint = trim((string) ($this->config['endpoint'] ?? ''));

        return $endpoint !== '' ? $endpoint : self::DEFAULT_ENDPOINT;
    }

    public function batchSize(): int
    {
        $size = (int) ($this->config['batch_size'] ?? 1000);

        return max(1, min($size, self::MAX_URLS_PER_REQUEST));
    }

    /** 站点公开地址（sitemap / canonical 用的同一个真源） */
    public function siteUrl(): string
    {
        return rtrim((string) config('idc.seo.site_url', ''), '/');
    }

    public function host(): string
    {
        return (string) (parse_url($this->siteUrl(), PHP_URL_HOST) ?? '');
    }

    /** 钥匙文件地址，必须与提交的 URL 同域 */
    public function keyLocation(): string
    {
        return $this->siteUrl().'/'.self::KEY_FILE_NAME;
    }

    public function enabled(): bool
    {
        return $this->key() !== '' && $this->host() !== '';
    }

    /**
     * 批量提交。
     *
     * 非本站地址会被丢弃：IndexNow 用 host 校验 URL 归属，混进别家地址会整批 422，
     * 一个手滑就把整次提交废掉。
     *
     * @param  array<int, string>  $urls
     * @return array<string, mixed>
     */
    public function submit(array $urls): array
    {
        if (! $this->enabled()) {
            return [
                'submitted' => 0,
                'ok' => false,
                'skipped' => '未配置密钥或站点地址（https://{域名}/indexnow-key.txt 也无法提供）',
                'batches' => [],
            ];
        }

        $host = $this->host();
        $accepted = [];

        foreach ($urls as $url) {
            $url = trim((string) $url);
            if ($url === '') {
                continue;
            }
            $urlHost = parse_url($url, PHP_URL_HOST);
            if (is_string($urlHost) && $urlHost !== '' && strcasecmp($urlHost, $host) !== 0) {
                continue;
            }
            $accepted[] = $url;
        }

        $accepted = array_values(array_unique($accepted));

        if ($accepted === []) {
            return [
                'submitted' => 0,
                'ok' => true,
                'skipped' => '没有属于本域名的地址',
                'batches' => [],
            ];
        }

        $batches = [];
        foreach (array_chunk($accepted, $this->batchSize()) as $chunk) {
            $batches[] = $this->send($chunk);
        }

        return [
            'submitted' => count($accepted),
            'ok' => collect($batches)->every(static fn (array $batch): bool => ($batch['ok'] ?? false) === true),
            'skipped' => '',
            'batches' => $batches,
        ];
    }

    /**
     * @param  array<int, string>  $urls
     * @return array<string, mixed>
     */
    private function send(array $urls): array
    {
        $payload = [
            'host' => $this->host(),
            'key' => $this->key(),
            'keyLocation' => $this->keyLocation(),
            'urlList' => array_values($urls),
        ];

        try {
            $response = Http::withHeaders(['Content-Type' => 'application/json; charset=utf-8'])
                ->timeout(20)
                ->post($this->endpoint(), $payload);
        } catch (\Throwable $exception) {
            return [
                'count' => count($urls),
                'ok' => false,
                'status' => 0,
                'message' => mb_substr($exception->getMessage(), 0, 200),
            ];
        }

        $status = $response->status();

        return [
            'count' => count($urls),
            'ok' => in_array($status, [200, 202], true),
            'status' => $status,
            'message' => $this->explain($status),
        ];
    }

    /**
     * 状态码含义（IndexNow 官方定义），写成人话方便在管理端直接看。
     */
    private function explain(int $status): string
    {
        return match ($status) {
            200 => '已接收',
            202 => '已接收，等待校验',
            400 => '请求格式错误（JSON 或字段不合法）',
            403 => '钥匙文件校验失败：检查密钥是否与 '.self::KEY_FILE_NAME.' 内容一致',
            422 => 'URL 不属于该 host，或列表为空',
            429 => '提交过于频繁，已触发限流',
            default => 'HTTP '.$status,
        };
    }
}
