<?php

declare(strict_types=1);

namespace App\Services\OpenApi;

use App\Exceptions\BusinessException;
use App\Support\PublicHttpUrl;

/**
 * Webhook 出站传输与 SSRF 防线。
 *
 * - 只接受规范公网 HTTPS 域名：禁 http、凭据、查询、片段、非 443 端口、IP 字面量；
 * - 先解析、再用 main PublicHttpUrl::assertPublicTarget 逐 IP 校验，私网/回环/
 *   保留段/云元数据/映射 IPv6 全部拒绝；operator 显式 allowed hosts 逃生口沿用 main；
 * - 把通过校验的解析结果通过 CURLOPT_RESOLVE 钉死到该次连接，防 DNS rebinding；
 * - 禁重定向、限制连接/总超时、只允许 TLS 验证、响应体与响应头上限。
 */
class OpenWebhookTransport
{
    /** 明确 2xx 且 proof/签名校验通过。 */
    public const OUTCOME_DELIVERED = 'delivered';

    /** 明确 HTTP 非 2xx（可进入业务事件自动退避策略）。 */
    public const OUTCOME_HTTP_ERROR = 'http_error';

    /** 超时、连接失败、TLS/curl 错误或未知异常（终态，不自动重排）。 */
    public const OUTCOME_UNKNOWN = 'unknown';

    /** 明确 2xx 但验证响应 proof 不通过（确定性失败，不自动重试）。 */
    public const OUTCOME_FAILED = 'failed';

    private const MAX_ENDPOINT_LENGTH = 512;

    private const MAX_HOST_LENGTH = 253;

    private const MAX_RESPONSE_BYTES = 4096;

    private const MAX_HEADER_BYTES = 16384;

    public function validateEndpoint(string $url): void
    {
        $this->validatedTarget($url);
    }

    /**
     * @return array{host: string, ip: string, url: string}
     */
    protected function validatedTarget(string $url): array
    {
        [$host, $url] = $this->assertEndpointSyntax($url);
        $ips = $this->resolveCallbackAddresses($host);
        if ($ips === []) {
            throw new BusinessException('Webhook 目标地址暂时无法解析，请稍后重试', 42200, 422);
        }
        try {
            PublicHttpUrl::assertPublicTarget($url, static fn (string $ignored): array => $ips);
        } catch (BusinessException) {
            throw new BusinessException('Webhook 目标地址不可用：仅允许公网 HTTPS 域名', 42200, 422);
        }

        // 优先 IPv4，避免部分 cURL 构建对 IPv6 CURLOPT_RESOLVE 格式差异；
        // 没有 IPv4 时按 cURL 约定对 IPv6 加方括号。
        $ip = null;
        foreach ($ips as $candidate) {
            $candidate = trim((string) $candidate, '[]');
            if (filter_var($candidate, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
                $ip = $candidate;
                break;
            }
            if ($ip === null && filter_var($candidate, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
                $ip = '['.$candidate.']';
            }
        }
        if ($ip === null) {
            throw new BusinessException('Webhook 目标地址不可用：仅允许公网 HTTPS 域名', 42200, 422);
        }

        return ['host' => $host, 'ip' => $ip, 'url' => $url];
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function assertEndpointSyntax(string $url): array
    {
        $url = trim($url);
        if ($url === '' || strlen($url) > self::MAX_ENDPOINT_LENGTH
            || preg_match('/[\x00-\x20\x7f\\\\]/', $url) === 1) {
            $this->rejectEndpoint();
        }

        $parts = parse_url($url);
        if (! is_array($parts)) {
            $this->rejectEndpoint();
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower(rtrim((string) ($parts['host'] ?? ''), '.'));
        $port = $parts['port'] ?? null;
        $path = (string) ($parts['path'] ?? '');
        if ($scheme !== 'https' || $host === '' || strlen($host) > self::MAX_HOST_LENGTH
            || isset($parts['user']) || isset($parts['pass'])
            || array_key_exists('query', $parts) || array_key_exists('fragment', $parts)
            || ($port !== null && (int) $port !== 443)
            || $host === 'localhost' || str_ends_with($host, '.localhost')
            || preg_match('/\A(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,61}[a-z0-9]?\z/iD', $host) !== 1) {
            $this->rejectEndpoint();
        }
        if ($path !== ''
            && (preg_match('~\A/[A-Za-z0-9._/-]*\z~D', $path) !== 1
                || str_contains($path, '/../') || str_contains($path, '/./') || str_contains($path, '//'))) {
            $this->rejectEndpoint();
        }

        return [$host, $url];
    }

    /**
     * 默认 DNS 解析：A + AAAA，失败回落 gethostbyname；测试可覆写为固定地址。
     *
     * @return list<string>
     */
    protected function resolveCallbackAddresses(string $host): array
    {
        $ips = [];
        foreach ([DNS_A, DNS_AAAA] as $type) {
            $records = @dns_get_record($host, $type);
            if (! is_array($records)) {
                continue;
            }
            foreach ($records as $record) {
                $value = $type === DNS_A ? ($record['ip'] ?? null) : ($record['ipv6'] ?? null);
                if (is_string($value) && trim($value) !== '') {
                    $ips[] = trim($value);
                }
            }
        }
        if ($ips === []) {
            $resolved = gethostbyname($host);
            if ($resolved !== $host && filter_var($resolved, FILTER_VALIDATE_IP) !== false) {
                $ips[] = $resolved;
            }
        }

        return array_values(array_unique($ips));
    }

    /**
     * @return array{0: int|null, 1: bool, 2: string} [HTTP 状态, 是否确认送达, 结果类别]
     */
    public function send(
        string $url,
        string $body,
        string $eventId,
        #[\SensitiveParameter] string $secret,
        bool $verify
    ): array {
        $target = $this->validatedTarget($url);
        $stamp = (string) time();
        $signature = 'sha256='.hash_hmac('sha256', $stamp.'.'.$body, $secret);
        $options = $this->curlOptions($target);
        [$status, $proof] = $this->post($url, $body, [
            'Content-Type: application/json',
            'X-Webhook-Id: '.$eventId,
            'X-Webhook-Timestamp: '.$stamp,
            'X-Webhook-Signature: '.$signature,
        ], $options);
        if ($status === null) {
            return [null, false, self::OUTCOME_UNKNOWN];
        }
        $httpOk = $status >= 200 && $status < 300;
        $proofOk = ! $verify || hash_equals(hash_hmac('sha256', $eventId, $secret), $proof);
        if ($httpOk && $proofOk) {
            return [$status, true, self::OUTCOME_DELIVERED];
        }
        if ($httpOk) {
            // 明确 2xx 但验证 proof 不匹配：接收端没有完成证明，确定性失败。
            return [$status, false, self::OUTCOME_FAILED];
        }

        // 只有明确 HTTP 非 2xx 才允许按业务事件策略自动退避重试。
        return [$status, false, self::OUTCOME_HTTP_ERROR];
    }

    /**
     * @param  array{host: string, ip: string, url: string}  $target
     * @return array<int, mixed>
     */
    protected function curlOptions(array $target): array
    {
        return [
            CURLOPT_URL => $target['url'],
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_MAXREDIRS => 0,
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_TIMEOUT => 5,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_NOSIGNAL => true,
            CURLOPT_USERAGENT => 'TuraIDC-Webhook/1.0',
            CURLOPT_RESOLVE => [$target['host'].':443:'.$target['ip']],
        ];
    }

    /**
     * @param  list<string>  $headers
     * @param  array<int, mixed>  $options
     * @return array{0: int|null, 1: string} [HTTP 状态, X-Webhook-Verify 响应头原文]
     */
    protected function post(string $url, string $body, array $headers, array $options): array
    {
        $proof = '';
        $received = 0;
        $headerBytes = 0;
        $curl = curl_init($url);
        if (! $curl) {
            return [null, ''];
        }
        $ok = curl_setopt_array($curl, $options + [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => array_merge($headers, ['Expect:']),
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$received): int {
                $received += strlen($chunk);

                return $received > self::MAX_RESPONSE_BYTES ? 0 : strlen($chunk);
            },
            CURLOPT_HEADERFUNCTION => static function ($handle, string $header) use (&$proof, &$headerBytes): int {
                $headerBytes += strlen($header);
                if ($headerBytes > self::MAX_HEADER_BYTES) {
                    return 0;
                }
                if (str_starts_with(strtolower($header), 'x-webhook-verify:')) {
                    $proof = trim(substr($header, strlen('X-Webhook-Verify:')));
                }

                return strlen($header);
            },
        ]);
        if (! $ok || curl_exec($curl) === false) {
            return [null, ''];
        }
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);

        return [$status, $proof];
    }

    private function rejectEndpoint(): never
    {
        throw new BusinessException('请输入公网 HTTPS 域名和路径，不可包含端口、凭据、查询、片段或内网地址', 42200, 422);
    }
}
