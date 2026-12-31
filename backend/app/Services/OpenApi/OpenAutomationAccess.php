<?php

declare(strict_types=1);

namespace App\Services\OpenApi;

use App\Exceptions\BusinessException;
use App\Models\ApiKey;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * 自动化（批处理/Webhook）的归属查询、执行期重授权与请求幂等。
 *
 * 后台任务不沿用请求生命周期里的 ApiKey 对象：每次执行都重新读取密钥状态、
 * 过期时间、scope、IP 白名单、所属账号状态与 OpenAPI 总开关，撤权/过期/停用即时生效。
 */
final class OpenAutomationAccess
{
    public function __construct(
        private readonly ApiKeyService $keys,
        private readonly OpenApiConfig $config,
    ) {}

    /**
     * 所有业务查询必须同时限定 user_id 与 api_key_id：同一账号下不同 key 的
     * 任务和订阅互不可见，跨账号更不可见。
     */
    public static function owned(string $table, ApiKey $key): Builder
    {
        return DB::table($table)
            ->where('user_id', (int) $key->user_id)
            ->where('api_key_id', (int) $key->id);
    }

    public static function record(Builder $query, int $id): ?object
    {
        $row = $query->find($id);

        return $row === null ? null : (object) $row;
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public static function page(Builder $query, array $input, callable $format): array
    {
        $page = max((int) ($input['page'] ?? 1), 1);
        $size = min(max((int) ($input['page_size'] ?? 20), 1), 50);
        $total = (int) $query->count();
        $rows = $query->orderByDesc('id')->forPage($page, $size)->get();

        return [
            'list' => $rows->map(static fn ($row) => $format((object) $row))->values()->all(),
            'total' => $total,
            'page' => $page,
            'page_size' => $size,
        ];
    }

    /**
     * 执行/投递时重新校验当前凭据。撤销、过期、停用、IP 白名单或 scope 变更
     * 均即时拒绝；返回当前 ApiKey 供下游服务再用用户上下文执行。
     */
    public function current(object $row, string $scope, string $level = 'write', ?string $ip = null): ?ApiKey
    {
        if (! $this->config->enabled()) {
            return null;
        }
        $key = ApiKey::query()
            ->enabled()
            ->where('user_id', (int) $row->user_id)
            ->find((int) $row->api_key_id);
        if (! $key instanceof ApiKey || $key->isExpired()
            || ! User::query()->where('status', 1)->whereKey($key->user_id)->exists()) {
            return null;
        }
        try {
            $this->keys->assertScope($key, $scope, $level);
            if ($ip !== null) {
                $this->keys->assertIpAllowed($key, $ip);
            }
        } catch (BusinessException) {
            return null;
        }

        return $key;
    }

    public function allows(ApiKey $key, string $scope): bool
    {
        try {
            $this->keys->assertScope($key, $scope, 'read');

            return true;
        } catch (BusinessException) {
            return false;
        }
    }

    /**
     * 写请求的防重标识：鉴权后占用，24 小时内同一 key 不能复用。
     * 占用失败返回 409，调用方应查询原任务/订阅/投递结果，不自动重发危险操作。
     */
    public function reserveIdempotency(ApiKey $key, string $idempotencyKey, string $resource = ''): void
    {
        if (! Cache::add($this->idempotencyCacheKey($key, $idempotencyKey, $resource), true, 86400)) {
            throw new BusinessException('请求标识已使用，请先查询原操作结果', 40900, 409);
        }
    }

    /**
     * 仅用于已确定未执行/明确被拒且不会产生副作用的失败：释放本次幂等占用，
     * 允许调用方修正参数后用同一 key 安全重试。未知结果/超时不得调用。
     */
    public function releaseIdempotency(ApiKey $key, string $idempotencyKey, string $resource = ''): void
    {
        Cache::forget($this->idempotencyCacheKey($key, $idempotencyKey, $resource));
    }

    private function idempotencyCacheKey(ApiKey $key, string $idempotencyKey, string $resource): string
    {
        $nonce = hash('sha256', $idempotencyKey);
        $suffix = $resource !== '' ? ':'.hash('sha256', $resource) : '';

        return 'open:automation:request:'.$key->id.':'.$nonce.$suffix;
    }

    public static function missing(): never
    {
        throw new BusinessException('记录不存在或不可访问', 40400, 404);
    }
}
