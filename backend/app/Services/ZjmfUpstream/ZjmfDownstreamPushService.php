<?php

declare(strict_types=1);

namespace App\Services\ZjmfUpstream;

use App\Constants\ServiceStatus;
use App\Exceptions\BusinessException;
use App\Models\Service;
use App\Models\ZjmfUpstreamBinding;
use App\Support\PublicHttpUrl;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * 上游 → 下游（魔方财务）状态推送发送方：POST {downstream_url}/api/host/sync。
 *
 * 协议对齐魔方财务 app/zjmf.php 的 pushHostInfo + createSign：
 *   - 载荷：下游 host id（放在 id 字段）、本系统服务信息、可选 type；
 *   - 签名：strtoupper(md5(json_encode(ksort(['id','token','rand_str'], SORT_STRING))))，
 *     其中 token 是下游在结算/改绑时登记的回推凭据，rand_str 随请求回传供下游复算。
 *
 * 推送是旁路：任何失败都只记日志，绝不影响开通、暂停、续费等主流程——
 * 下游仍可通过 host/header 主动同步兜底。HTTP 失败按绑定持久化在 binding.payload，
 * 由队列退避重试与补偿命令继续投递。
 */
class ZjmfDownstreamPushService
{
    private const TIMEOUT_SECONDS = 15;

    private const CONNECT_TIMEOUT_SECONDS = 8;

    /** 下游 host/sync 的 type 取值（仅 create 会被下游记录去重） */
    public const TYPE_CREATE = 'create';

    public const TYPE_SUSPEND = 'suspend';

    public const TYPE_UNSUSPEND = 'unsuspend';

    public const TYPE_TERMINATE = 'terminate';

    public const TYPE_RENEW = 'renew';

    public function __construct(private readonly DownstreamDelivery $delivery) {}

    /**
     * 按服务推送状态；无绑定或下游地址为空时静默跳过。
     *
     * @return bool 是否成功投递（失败与跳过都返回 false，仅用于测试与观测）
     */
    public function pushForService(
        Service $service,
        string $type = '',
        ?string $event = null,
        ?int $bindingId = null,
        bool $manual = false,
    ): bool {
        $event ??= DownstreamDelivery::eventId();

        try {
            if ($bindingId === null && $type === self::TYPE_CREATE && (int) $service->invoice_id > 0) {
                // 同步开通或队列先于支付响应执行时，结算绑定还只有账单 ID。
                ZjmfUpstreamBinding::query()
                    ->where('user_id', (int) $service->user_id)
                    ->where('invoice_id', (int) $service->invoice_id)
                    ->whereNull('service_id')
                    ->update(['service_id' => (int) $service->id]);
            }

            $ids = ZjmfUpstreamBinding::query()
                ->where('service_id', (int) $service->id)
                ->where('user_id', (int) $service->user_id)
                ->where('downstream_url', '!=', '')
                ->when($bindingId !== null, fn ($query) => $query->whereKey($bindingId))
                ->orderBy('id')
                ->pluck('id');

            if ($ids->isEmpty()) {
                return false;
            }

            $delivered = false;
            foreach ($ids as $id) {
                $id = (int) $id;
                try {
                    $this->delivery->register($service, $id, $type, $event);
                    $result = $this->delivery->attempt(
                        $service,
                        $id,
                        $type,
                        $event,
                        $manual,
                        $this->pushToBinding(...)
                    );
                    $delivered = (bool) $result['delivered'] || $delivered;
                } catch (\Throwable $exception) {
                    Log::warning('[zjmf-upstream] 下游状态投递异常', [
                        'service_id' => (int) $service->id,
                        'binding_id' => $id,
                        'type' => $type,
                        'event' => $event,
                        'error' => $exception->getMessage(),
                    ]);
                }
            }

            return $delivered;
        } catch (\Throwable $exception) {
            Log::warning('[zjmf-upstream] 下游状态推送异常', [
                'service_id' => (int) $service->id,
                'type' => $type,
                'error' => $exception->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * 该事件仍待重试的绑定需要等待的秒数；没有待重试绑定返回 null。
     */
    public function retryDelaySeconds(Service $service, string $event, ?int $bindingId = null): ?int
    {
        try {
            return $this->delivery->pendingRetryDelay($service, $event, $bindingId);
        } catch (\Throwable $exception) {
            Log::warning('[zjmf-upstream] 计算下游状态重试时间失败', [
                'service_id' => (int) $service->id,
                'binding_id' => $bindingId,
                'event' => $event,
                'error' => $exception->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * @return array{ok: bool, http_status: int, body: array<string, mixed>, retryable?: bool}
     */
    private function pushToBinding(Service $service, ZjmfUpstreamBinding $binding, string $type): array
    {
        $url = rtrim(trim((string) $binding->downstream_url), '/');
        $token = trim((string) $binding->downstream_token);
        $downstreamId = (int) $binding->downstream_id;
        $financeV10 = $binding->isFinanceUsingV10();

        if ($url === '' || $downstreamId <= 0) {
            return ['ok' => false, 'http_status' => 0, 'body' => [], 'retryable' => false];
        }
        if ($financeV10) {
            $url = DownstreamOrderIdentity::normalizeSite($url) ?? '';
            if ($url === '') {
                return ['ok' => false, 'http_status' => 0, 'body' => ['msg' => '财务 V10 回推地址格式无效'], 'retryable' => false];
            }
        }

        $provisionData = is_array($service->provision_data ?? null) ? $service->provision_data : [];
        $connection = $this->readConnection($provisionData);

        // 下游以 id 认自己的 host，因此 id 用 downstream_id；本系统服务 id 放 host_id
        $payload = [
            'id' => $downstreamId,
            'host_id' => (int) $service->id,
            'domain' => (string) ($service->domain ?? ''),
            'username' => (string) ($connection['username'] ?? ''),
            'password' => (string) ($connection['password'] ?? ''),
            'dedicatedip' => (string) ($provisionData['dedicated_ip'] ?? ''),
            'assignedips' => is_array($provisionData['assigned_ips'] ?? null)
                ? implode(',', array_map('strval', $provisionData['assigned_ips']))
                : '',
            'port' => (int) (($connection['port'] ?? 0) ?: 0),
            'os' => (string) ($provisionData['os'] ?? ''),
            'os_url' => '',
            'domainstatus' => $this->domainStatus((int) $service->status),
            'suspendreason' => (string) ($service->suspended_reason ?? ''),
        ];

        if ($service->expires_at !== null) {
            // 财务选择 V10 的回推时间使用 Unix 秒；旧协议保持日期字符串。
            $expiresAt = $service->getAttribute('expires_at');
            $payload['nextduedate'] = $financeV10
                ? ($expiresAt instanceof \DateTimeInterface ? $expiresAt->getTimestamp() : (int) strtotime((string) $expiresAt))
                : ($expiresAt instanceof \DateTimeInterface ? $expiresAt->format('Y-m-d') : (string) $expiresAt);
        }

        if ($type !== '') {
            $payload['type'] = $type;
        }

        // 先按 3.8.0 的 v2 签名发（HMAC-SHA256 + timestamp + nonce）；
        // 下游明确回「签名验证失败」时再回退 legacy（3.7.6 及更早只认 md5）。
        // 顺序不能反：3.8.0 下游默认拒绝 legacy（除非它自己开了 ALLOW_LEGACY_SYNC_SIGNATURES）。
        try {
            $signed = ZjmfSyncSignature::signV2($payload, $token);
        } catch (BusinessException $exception) {
            Log::warning('[zjmf-upstream] 下游推送签名失败', [
                'service_id' => (int) $service->id,
                'binding_id' => (int) $binding->id,
                'error' => $exception->getMessage(),
            ]);

            return [
                'ok' => false,
                'http_status' => 0,
                'body' => ['msg' => $exception->getMessage()],
                'retryable' => false,
            ];
        }

        $result = $this->send($url.'/api/host/sync', array_merge($payload, $signed), $token);

        if (! $result['ok'] && ZjmfSyncSignature::isSignatureRejected($result['body'])) {
            Log::info('[zjmf-upstream] 下游拒绝 v2 签名，回退 legacy 重发', [
                'service_id' => (int) $service->id,
                'binding_id' => (int) $binding->id,
                'type' => $type,
            ]);

            $legacy = ZjmfSyncSignature::signLegacy($payload, $token);
            $legacyPayload = $financeV10
                ? array_merge($payload, $legacy)
                : array_merge($payload, $legacy, ['token' => $token]);
            $result = $this->send(
                $url.'/api/host/sync',
                $legacyPayload,
                $token
            );
        }

        if (! $result['ok']) {
            Log::warning('[zjmf-upstream] 下游状态推送未受理', [
                'service_id' => (int) $service->id,
                'binding_id' => (int) $binding->id,
                'type' => $type,
                'http_status' => $result['http_status'],
                'body_status' => (int) ($result['body']['status'] ?? 0),
                'msg' => $this->maskToken((string) ($result['body']['msg'] ?? ''), $token),
            ]);
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{ok: bool, http_status: int, body: array<string, mixed>, retryable?: bool}
     */
    private function send(string $url, array $payload, ?string $redactToken = null): array
    {
        // 出口再校验一次：库里可能躺着历史脏数据（改防线之前登记的私网地址），
        // 写入口的校验只约束新登记。失败按本方法既有约定记日志并返回失败，
        // 绝不抛给 Job，否则一条脏绑定就会把整个推送任务炸掉、影响其它绑定。
        try {
            PublicHttpUrl::assertPublicTarget($url);
        } catch (BusinessException $exception) {
            Log::warning('[zjmf-upstream] 下游状态推送地址被拒绝', [
                'url' => $this->maskToken($url, $redactToken),
                'error' => $this->maskToken($exception->getMessage(), $redactToken),
            ]);

            // SSRF 校验失败属于配置问题，不是可重试的网络故障。
            return ['ok' => false, 'http_status' => 0, 'body' => [], 'retryable' => false];
        }

        try {
            $response = Http::asForm()
                // 关掉 302→GET：默认最多跟 5 次重定向，等于允许下游用 302
                // 把这次 POST 变成对任意内网 URL 的 GET，SSRF 防线会被绕过。
                ->withOptions(['allow_redirects' => false])
                ->connectTimeout(self::CONNECT_TIMEOUT_SECONDS)
                ->timeout(self::TIMEOUT_SECONDS)
                ->post($url, $payload);
        } catch (\Throwable $exception) {
            Log::warning('[zjmf-upstream] 下游状态推送失败', [
                'url' => $this->maskToken($url, $redactToken),
                'error' => $this->maskToken($exception->getMessage(), $redactToken),
            ]);

            return ['ok' => false, 'http_status' => 0, 'body' => [], 'retryable' => true];
        }

        $body = $response->json();
        $body = is_array($body) ? $body : [];

        return [
            'ok' => $response->status() === 200 && (int) ($body['status'] ?? 0) === 200,
            'http_status' => $response->status(),
            'body' => $body,
        ];
    }

    private function maskToken(string $message, ?string $token): string
    {
        $token = trim((string) $token);
        if ($token === '') {
            return $message;
        }

        return str_replace($token, '[redacted]', $message);
    }

    /**
     * @param  array<string, mixed>  $provisionData
     * @return array<string, mixed>
     */
    private function readConnection(array $provisionData): array
    {
        $payload = trim((string) ($provisionData['connection_secret'] ?? ''));
        if ($payload === '') {
            return [];
        }

        try {
            $decoded = json_decode((string) Crypt::decryptString($payload), true);
        } catch (\Throwable) {
            return [];
        }

        return is_array($decoded) ? $decoded : [];
    }

    private function domainStatus(int $status): string
    {
        return match ($status) {
            ServiceStatus::PENDING => 'Pending',
            ServiceStatus::ACTIVE => 'Active',
            ServiceStatus::SUSPENDED => 'Suspended',
            ServiceStatus::EXPIRED => 'Suspended',
            ServiceStatus::CANCELLED => 'Deleted',
            default => 'Pending',
        };
    }
}
