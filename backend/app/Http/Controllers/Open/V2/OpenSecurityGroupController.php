<?php

declare(strict_types=1);

namespace App\Http\Controllers\Open\V2;

use App\Exceptions\BusinessException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Open\V2\OpenSecurityGroupRequest;
use App\Models\ApiKey;
use App\Models\User;
use App\Services\ClientServiceConsole\ServiceSecurityGroupService;
use App\Services\OpenApi\OpenServiceActionGuard;
use App\Services\OpenApi\OpenServiceRetryableException;
use Illuminate\Http\JsonResponse;
use Throwable;

/**
 * 开放接口安全组：只经主服务 ServiceSecurityGroupService，不直接调用主控/上游；
 * 响应只投影白名单 DTO（剥离 raw 等上游字段），错误固定文案，不返回上游原文。
 */
final class OpenSecurityGroupController extends Controller
{
    public function __construct(
        private readonly ServiceSecurityGroupService $groups,
        private readonly OpenServiceActionGuard $guard,
    ) {}

    public function groups(OpenSecurityGroupRequest $request, int $service): JsonResponse
    {
        $user = $this->user($request);
        $fresh = filter_var((string) ($request->validated()['fresh'] ?? '0'), FILTER_VALIDATE_BOOLEAN);
        try {
            $result = $this->groups->getSecurityGroupsForUser($user, $service, $fresh);
        } catch (BusinessException $exception) {
            throw $this->mapReadException($exception);
        } catch (Throwable) {
            throw new BusinessException('读取安全组失败，请稍后重试', 50200, 502);
        }
        if (trim((string) ($result['error'] ?? '')) !== '') {
            throw new BusinessException('读取安全组失败，请稍后重试', 50200, 502);
        }
        if (! (bool) ($result['supported'] ?? false)) {
            throw new BusinessException('当前实例暂不支持安全组管理', 40000, 400);
        }

        return $this->success($this->presentGroups($result));
    }

    public function rules(OpenSecurityGroupRequest $request, int $service, int $group): JsonResponse
    {
        $user = $this->user($request);
        try {
            $result = $this->groups->getSecurityGroupRulesForUser($user, $service, $group);
        } catch (BusinessException $exception) {
            throw $this->mapOperationException($exception);
        } catch (Throwable) {
            throw new BusinessException('读取安全组规则失败，请稍后重试', 50200, 502);
        }

        return $this->success([
            'group_id' => (int) ($result['group_id'] ?? $group),
            'host_type' => $this->text($result['host_type'] ?? ''),
            'list' => array_map(
                fn (mixed $row): array => $this->presentRule($row),
                is_array($result['list'] ?? null) ? $result['list'] : []
            ),
        ]);
    }

    public function createGroup(OpenSecurityGroupRequest $request, int $service): JsonResponse
    {
        $data = $request->validated();
        $this->guard->execute($request, $service, $data['idempotency_key'], 'security_group_create', function (User $user, ApiKey $key, array $context) use ($service, $data): void {
            try {
                $this->groups->createSecurityGroupForUser($user, $service, [
                    'name' => (string) $data['name'],
                    'description' => (string) ($data['description'] ?? ''),
                ], $context);
            } catch (BusinessException $exception) {
                throw $this->mapOperationException($exception);
            } catch (Throwable) {
                throw new BusinessException('创建安全组失败，请稍后重试', 50200, 502);
            }
        });

        return $this->success(['service_id' => $service, 'message' => '安全组创建成功'], '安全组创建成功');
    }

    public function applyGroup(OpenSecurityGroupRequest $request, int $service, int $group): JsonResponse
    {
        $data = $request->validated();
        $this->guard->execute($request, $service, $data['idempotency_key'], 'security_group_apply_'.$group, function (User $user, ApiKey $key, array $context) use ($service, $group): void {
            try {
                $this->groups->applySecurityGroupForUser($user, $service, $group, $context);
            } catch (BusinessException $exception) {
                throw $this->mapOperationException($exception);
            } catch (Throwable) {
                throw new BusinessException('应用安全组失败，请稍后重试', 50200, 502);
            }
        });

        return $this->success(['service_id' => $service, 'group_id' => $group, 'message' => '安全组已应用'], '应用成功');
    }

    public function deleteGroup(OpenSecurityGroupRequest $request, int $service, int $group): JsonResponse
    {
        $data = $request->validated();
        $this->guard->execute($request, $service, $data['idempotency_key'], 'security_group_delete_'.$group, function (User $user, ApiKey $key, array $context) use ($service, $group): void {
            try {
                $this->groups->deleteSecurityGroupForUser($user, $service, $group, $context);
            } catch (BusinessException $exception) {
                throw $this->mapOperationException($exception);
            } catch (Throwable) {
                throw new BusinessException('删除安全组失败，请稍后重试', 50200, 502);
            }
        });

        return $this->success(['service_id' => $service, 'group_id' => $group, 'message' => '安全组已删除'], '删除成功');
    }

    public function createRule(OpenSecurityGroupRequest $request, int $service, int $group): JsonResponse
    {
        $data = $request->validated();
        $this->guard->execute($request, $service, $data['idempotency_key'], 'security_rule_create_'.$group, function (User $user, ApiKey $key, array $context) use ($service, $group, $data): void {
            try {
                $this->groups->createSecurityRuleForUser($user, $service, $group, [
                    'direction' => (string) $data['direction'],
                    'protocol' => (string) $data['protocol'],
                    'port' => (string) $data['port'],
                    'ip' => (string) $data['ip'],
                    'description' => (string) ($data['description'] ?? ''),
                ], $context);
            } catch (BusinessException $exception) {
                throw $this->mapOperationException($exception);
            } catch (Throwable) {
                throw new BusinessException('创建安全组规则失败，请稍后重试', 50200, 502);
            }
        });

        return $this->success(['service_id' => $service, 'group_id' => $group, 'message' => '规则创建成功'], '创建成功');
    }

    public function deleteRule(OpenSecurityGroupRequest $request, int $service, int $group, int $rule): JsonResponse
    {
        $data = $request->validated();
        $this->guard->execute($request, $service, $data['idempotency_key'], 'security_rule_delete_'.$group.'_'.$rule, function (User $user, ApiKey $key, array $context) use ($service, $group, $rule): void {
            try {
                $this->groups->deleteSecurityRuleForUser($user, $service, $group, $rule, $context);
            } catch (BusinessException $exception) {
                throw $this->mapOperationException($exception);
            } catch (Throwable) {
                throw new BusinessException('删除安全组规则失败，请稍后重试', 50200, 502);
            }
        });

        return $this->success([
            'service_id' => $service,
            'group_id' => $group,
            'rule_id' => $rule,
            'message' => '规则已删除',
        ], '删除成功');
    }

    /**
     * @return array<string, mixed>
     */
    private function presentGroups(array $result): array
    {
        $groups = [];
        foreach ((array) ($result['groups'] ?? []) as $row) {
            if (! is_array($row)) {
                continue;
            }
            $groups[] = [
                'id' => (int) ($row['id'] ?? 0),
                'name' => $this->text($row['name'] ?? ''),
                'description' => $this->text($row['description'] ?? ''),
                'is_applied' => (bool) ($row['is_applied'] ?? false),
                'can_view' => (bool) ($row['can_view'] ?? false),
                'can_add_rule' => (bool) ($row['can_add_rule'] ?? false),
                'can_apply' => (bool) ($row['can_apply'] ?? false),
                'can_delete' => (bool) ($row['can_delete'] ?? false),
                'apply_disabled' => (bool) ($row['apply_disabled'] ?? false),
                'delete_disabled' => (bool) ($row['delete_disabled'] ?? false),
            ];
        }

        return [
            'supported' => true,
            'message' => $groups === [] ? '当前暂无安全组' : '',
            'module_key' => $this->text($result['module_key'] ?? ''),
            'module_name' => $this->text($result['module_name'] ?? ''),
            'host_type' => $this->text($result['host_type'] ?? ''),
            'directions' => $this->presentOptions($result['directions'] ?? []),
            'protocols' => $this->presentOptions($result['protocols'] ?? []),
            'groups' => $groups,
            'can_create' => (bool) ($result['can_create'] ?? false),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function presentRule(mixed $row): array
    {
        $item = is_array($row) ? $row : [];

        return [
            'id' => (int) ($item['id'] ?? 0),
            'description' => $this->text($item['description'] ?? ''),
            'direction' => $this->text($item['direction'] ?? ''),
            'direction_label' => $this->text($item['direction_label'] ?? ''),
            'protocol' => $this->text($item['protocol'] ?? ''),
            'port' => $this->text($item['port'] ?? ''),
            'ip' => $this->text($item['ip'] ?? ''),
            'action' => $this->text($item['action'] ?? ''),
            'action_label' => $this->text($item['action_label'] ?? ''),
            'priority' => isset($item['priority']) && is_numeric($item['priority']) ? (int) $item['priority'] : null,
            'lock' => (int) ($item['lock'] ?? 0),
            'create_time' => $this->text($item['create_time'] ?? ''),
            'host_type' => $this->text($item['host_type'] ?? ''),
        ];
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    private function presentOptions(mixed $options): array
    {
        if (! is_array($options)) {
            return [];
        }
        $result = [];
        foreach ($options as $option) {
            if (! is_array($option)) {
                continue;
            }
            $result[] = [
                'value' => $this->text($option['value'] ?? ''),
                'label' => $this->text($option['label'] ?? ''),
            ];
        }

        return $result;
    }

    private function user(OpenSecurityGroupRequest $request): User
    {
        $user = $request->attributes->get('api_key_user');
        if (! $user instanceof User) {
            throw new BusinessException('请先完成 API 密钥认证', 40100, 401);
        }

        return $user;
    }

    private function mapReadException(BusinessException $exception): BusinessException
    {
        if ($exception->getErrorCode() === 40400) {
            return new BusinessException('服务不存在或不可访问', 40400, 404);
        }
        if ($exception->getErrorCode() === 42201) {
            return new BusinessException('当前实例暂不支持安全组管理', 40000, 400);
        }

        return new BusinessException('读取安全组失败，请稍后重试', 50200, 502);
    }

    private function mapOperationException(BusinessException $exception): BusinessException
    {
        $message = $exception->getMessage();
        $notFound = $exception->getErrorCode() === 40400;
        $unsupported = $exception->getErrorCode() === 42201
            || str_contains($message, '不支持')
            || $message === '当前上游仅支持安全组列表和应用操作';
        $retryable = $notFound || $unsupported || $this->isSafeRetryMessage($message);
        if (! $retryable) {
            // 网络/响应异常、未确认操作成功、上游数据异常等可能已产生副作用：
            // 不释放幂等占用，按未知结果固定 502。
            return new BusinessException('安全组操作结果未知或上游失败，请先查询当前状态后再试', 50200, 502);
        }
        if ($notFound) {
            return new OpenServiceRetryableException('安全组或规则不存在、不可访问', 40400, 404);
        }
        if ($unsupported) {
            return new OpenServiceRetryableException('当前实例或上游暂不支持该安全组操作', 40000, 400);
        }

        return new OpenServiceRetryableException('安全组操作被拒绝，请检查参数、归属、默认组限制或当前实例状态', 42200, 422);
    }

    /**
     * 明确白名单：本地参数/归属/前置状态/共享默认组/明确上游业务拒绝，确定未执行副作用。
     * 未列明的网络超时、未确认结果等保持幂等占用，避免重复危险动作。
     */
    private function isSafeRetryMessage(string $message): bool
    {
        foreach ([
            '当前服务暂不支持安全组管理',
            '当前服务未接入可控的上游主机',
            '当前主机未开放安全组模块',
            '当前上游仅支持安全组列表和应用操作',
            '实例不支持安全组',
            '安全组名称已存在',
            '安全组不存在',
            '安全组未绑定',
            '当前实例无权查看此安全组',
            '安全组不存在或不允许当前服务操作',
            '安全组规则不存在或不属于当前安全组',
            '安全组规则不属于此组',
            '不在当前上游允许范围内',
            '请填写安全组规则',
            '请填写组名',
            '描述最多 128',
            '端口必须在',
            '端口范围必须在',
            '端口格式不正确',
            '授权地址必须',
            'IPv4 CIDR 前缀',
            'IPv6 CIDR 前缀',
            '安全组归属未确认或为共享默认组',
            '无权管理此安全组',
            '安全组正在使用',
            '请先关闭实例再更换安全组',
            '安全组方向或协议无效',
            '不支持此安全组操作',
            '快快拒绝了请求参数，请核对套餐配置或签名',
            '快快代理账号无此接口权限，请联系商务确认',
        ] as $pattern) {
            if (str_contains($message, $pattern)) {
                return true;
            }
        }

        return false;
    }

    private function text(mixed $value): string
    {
        return is_scalar($value) ? trim((string) $value) : '';
    }
}
