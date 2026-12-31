<?php

declare(strict_types=1);

namespace App\Http\Controllers\Open\V2;

use App\Exceptions\BusinessException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Open\V2\OpenSnapshotPolicyRequest;
use App\Models\ApiKey;
use App\Models\User;
use App\Services\ClientServiceConsole\ServiceSnapshotService;
use App\Services\OpenApi\OpenServiceActionGuard;
use App\Services\OpenApi\OpenServiceRetryableException;
use Illuminate\Http\JsonResponse;
use Throwable;

/**
 * 开放接口快照策略：通用透传主服务 ServiceSnapshotService；只有运行时会话
 * 实际实现 ProvidesSnapshotPolicies 才可用，其它服务返回 400 不支持。
 * DTO 只投影 disks/policies 已知字段，不返回上游原始结构/异常原文。
 */
final class OpenSnapshotPolicyController extends Controller
{
    public function __construct(
        private readonly ServiceSnapshotService $snapshots,
        private readonly OpenServiceActionGuard $guard,
    ) {}

    public function policies(OpenSnapshotPolicyRequest $request, int $service): JsonResponse
    {
        $user = $this->user($request);
        try {
            $result = $this->snapshots->getSnapshotPoliciesForUser($user, $service);
        } catch (BusinessException $exception) {
            if ($exception->getErrorCode() === 40400) {
                throw new BusinessException('服务不存在或不可访问', 40400, 404);
            }
            throw new BusinessException('读取快照策略失败，请稍后重试', 50200, 502);
        } catch (Throwable) {
            throw new BusinessException('读取快照策略失败，请稍后重试', 50200, 502);
        }
        if (trim((string) ($result['error'] ?? '')) !== '') {
            throw new BusinessException('读取快照策略失败，请稍后重试', 50200, 502);
        }
        if (! (bool) ($result['supported'] ?? false)) {
            throw new BusinessException('当前实例或上游暂不支持自动快照策略', 40000, 400);
        }

        $disks = [];
        foreach ((array) ($result['disks'] ?? []) as $disk) {
            if (! is_array($disk)) {
                continue;
            }
            $disks[] = [
                'key' => $this->text($disk['key'] ?? ''),
                'name' => $this->text($disk['name'] ?? ''),
                'is_system' => (bool) ($disk['is_system'] ?? false),
            ];
        }
        $policies = [];
        foreach ((array) ($result['policies'] ?? []) as $policy) {
            if (! is_array($policy)) {
                continue;
            }
            $policies[] = [
                'id' => $this->text($policy['id'] ?? ''),
                'name' => $this->text($policy['name'] ?? ''),
                'disks' => array_values(array_filter(
                    is_array($policy['disks'] ?? null) ? $policy['disks'] : [],
                    static fn (mixed $value): bool => is_string($value)
                )),
                'hours' => array_values(array_map('intval', is_array($policy['hours'] ?? null) ? $policy['hours'] : [])),
                'weekdays' => array_values(array_map('intval', is_array($policy['weekdays'] ?? null) ? $policy['weekdays'] : [])),
                'keep_days' => (int) ($policy['keep_days'] ?? 0),
                'overwrite' => (bool) ($policy['overwrite'] ?? false),
            ];
        }

        return $this->success([
            'supported' => true,
            'disks' => $disks,
            'policies' => $policies,
        ]);
    }

    public function create(OpenSnapshotPolicyRequest $request, int $service): JsonResponse
    {
        return $this->mutate($request, $service, 'create');
    }

    public function update(OpenSnapshotPolicyRequest $request, int $service, string $policy): JsonResponse
    {
        return $this->mutate($request, $service, 'update');
    }

    public function attach(OpenSnapshotPolicyRequest $request, int $service, string $policy): JsonResponse
    {
        return $this->mutate($request, $service, 'attach');
    }

    public function detach(OpenSnapshotPolicyRequest $request, int $service, string $policy): JsonResponse
    {
        return $this->mutate($request, $service, 'detach');
    }

    public function delete(OpenSnapshotPolicyRequest $request, int $service, string $policy): JsonResponse
    {
        return $this->mutate($request, $service, 'delete');
    }

    private function mutate(OpenSnapshotPolicyRequest $request, int $service, string $action): JsonResponse
    {
        $data = $request->validated();
        $policy = $request->route('policy');
        $policyId = is_string($policy) ? $policy : '';
        $this->guard->execute($request, $service, $data['idempotency_key'], 'snapshot_policy_'.$action.($policyId !== '' ? '_'.$policyId : ''), function (User $user, ApiKey $key, array $context) use ($service, $action, $policyId, $data): void {
            $payload = ['action' => $action];
            if ($policyId !== '') {
                $payload['policy_id'] = $policyId;
            }
            foreach (['name', 'weekdays', 'hours', 'keep_days', 'overwrite', 'disk_key'] as $field) {
                if (array_key_exists($field, $data)) {
                    $payload[$field] = $field === 'overwrite'
                        ? filter_var($data[$field], FILTER_VALIDATE_BOOLEAN)
                        : $data[$field];
                }
            }
            try {
                $this->snapshots->changeSnapshotPolicyForUser($user, $service, $payload, $context);
            } catch (BusinessException $exception) {
                if ($exception->getErrorCode() === 40400) {
                    throw new OpenServiceRetryableException('服务或策略不存在、不可访问', 40400, 404);
                }
                if (! $this->isSafeRetryMessage($exception->getMessage())) {
                    // 网络/响应异常、未确认操作成功等结果未知：保留幂等占用，固定 502。
                    throw new BusinessException('快照策略操作结果未知或上游失败，请先查询当前状态后再试', 50200, 502);
                }
                if (str_contains($exception->getMessage(), '不支持')) {
                    throw new OpenServiceRetryableException('当前实例或上游暂不支持自动快照策略', 40000, 400);
                }
                throw new OpenServiceRetryableException('快照策略操作被拒绝，请检查策略归属、磁盘绑定或当前实例状态', 42200, 422);
            } catch (Throwable) {
                throw new BusinessException('快照策略操作失败，请稍后重试', 50200, 502);
            }
        });

        return $this->success([
            'service_id' => $service,
            'action' => $action,
            'policy_id' => $policyId !== '' ? $policyId : null,
            'message' => '快照策略操作成功',
        ], '操作成功');
    }

    private function user(OpenSnapshotPolicyRequest $request): User
    {
        $user = $request->attributes->get('api_key_user');
        if (! $user instanceof User) {
            throw new BusinessException('请先完成 API 密钥认证', 40100, 401);
        }

        return $user;
    }

    private function text(mixed $value): string
    {
        return is_scalar($value) ? trim((string) $value) : '';
    }

    /**
     * 仅明确未执行/明确业务拒绝的白名单允许释放幂等；网络/未确认/归属未确认等保持占用。
     */
    private function isSafeRetryMessage(string $message): bool
    {
        foreach ([
            '当前上游不支持自动快照策略',
            '当前服务未接入可控的上游主机',
            '当前服务不可操作快照',
            '无权管理此策略',
            '策略归属不明确，已停止操作',
            '请先取消策略与所有磁盘的关联',
            '请选择当前实例的磁盘',
            '请选择要创建快照的磁盘',
            '无效的策略操作',
            '策略数据异常',
            '快快拒绝了请求参数，请核对套餐配置或签名',
            '快快代理账号无此接口权限，请联系商务确认',
        ] as $pattern) {
            if (str_contains($message, $pattern)) {
                return true;
            }
        }

        return false;
    }
}
