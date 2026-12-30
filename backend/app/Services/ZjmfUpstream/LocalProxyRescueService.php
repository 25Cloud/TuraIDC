<?php

declare(strict_types=1);

namespace App\Services\ZjmfUpstream;

use App\Exceptions\BusinessException;
use App\Models\User;
use App\Services\ClientServiceConsole\ServicePowerService;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Log;

final class LocalProxyRescueService
{
    public function __construct(
        private readonly LocalProxyAccess $access,
        private readonly ServicePowerService $power,
        private readonly LocalProxyRuntime $runtime,
    ) {}

    /** @return array{status: int, msg: string, data: array} */
    public function execute(User $user, int $id, string $action, #[\SensitiveParameter] array $data): array
    {
        try {
            $this->access->assertControlEnabled();
            if (! in_array($action, ['rescue', 'rescue_exit'], true)) {
                return $this->failure('不支持的救援动作');
            }
            [$service, $binding] = $this->access->resolve($user, $id);
            $target = $this->access->controllerTarget($service);
        } catch (BusinessException $exception) {
            return $this->failure($exception->getMessage());
        }

        $exit = $action === 'rescue_exit';
        $system = null;
        $password = null;
        if (! $exit) {
            // 财务原版直连主控的类型原样透传：1、2；不是业务字符串 other/system。
            $system = match ($data['type'] ?? null) {
                '1', 1 => 1,
                '2', 2 => 2,
                default => null,
            };
            if ($system === null) {
                return $this->failure('救援系统类型错误');
            }
            $password = $data['password'] ?? null;
            if (! is_string($password) || trim($password) === '') {
                return $this->failure('请输入临时密码');
            }
            if (! mb_check_encoding($password, 'UTF-8') || mb_strlen($password) > 256 || preg_match('/[\x00-\x1F\x7F]/', $password)) {
                return $this->failure('临时密码格式无效');
            }
        }

        $attempt = new LocalProxyControlAttempt($service, $binding, $target, $action, $data['_idempotency_key'] ?? null, [$system, $password]);
        if (($prior = $attempt->replay()) !== null) {
            return $prior;
        }

        $operationId = bin2hex(random_bytes(16));
        $outcome = 'preflight_failed';
        try {
            $this->runtime->reconcilePendingPower($service);
            $outcome = 'unconfirmed';
            Context::scope(
                function () use ($user, $service, $system, $password, $attempt): void {
                    $this->power->submitDownstreamRescue($user, (int) $service->id, $system, $password, $attempt->claim(...));
                },
                hidden: ['mofang_cloud.control_operation_id' => $operationId],
            );
            $outcome = 'accepted';
        } catch (\Throwable $exception) {
            LocalProxyRuntime::invalidate($id);
            $flags = get_object_vars($exception);
            $hasPluginFlags = array_key_exists('explicitRejection', $flags) || array_key_exists('connectionFailed', $flags);
            $explicit = $hasPluginFlags
                ? (($flags['explicitRejection'] ?? false) === true && ($flags['connectionFailed'] ?? false) !== true)
                : $exception instanceof BusinessException;
            if ($explicit) {
                return $attempt->rejected($exit
                    ? '退出救援指令被拒绝，未提交'
                    : '救援指令被拒绝，未提交');
            }

            // 主控错误可能回显提交的密码；仅返回固定文案，不回传上游响应。
            return $this->failure($exit
                ? '未能确认退出救援指令受理，请先核对救援状态，勿重复提交'
                : '未能确认救援指令受理，请查看实例状态');
        } finally {
            try {
                Log::info('财务本地代理救援操作结果', [
                    'operation_id' => $operationId, 'action' => $action, 'outcome' => $outcome,
                ]);
            } catch (\Throwable) {
                // 诊断失败不影响原操作结果。
            }
        }

        LocalProxyRuntime::trackRescue($service, $target, $exit);

        return $attempt->accepted($exit ? '退出救援系统发起成功' : '发起救援系统成功');
    }

    private function failure(string $message): array
    {
        return ['status' => 400, 'msg' => $message, 'data' => []];
    }
}
