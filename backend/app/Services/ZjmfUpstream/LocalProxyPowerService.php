<?php

declare(strict_types=1);

namespace App\Services\ZjmfUpstream;

use App\Exceptions\BusinessException;
use App\Models\User;
use App\Services\ClientServiceConsole\ClientServiceConsoleService;
use App\Services\ClientServiceConsole\ServicePowerService;
use Illuminate\Support\Facades\Log;

final class LocalProxyPowerService
{
    public function __construct(
        private readonly LocalProxyAccess $access,
        private readonly ServicePowerService $power,
    ) {}

    /** 提交财务原生电源指令；最终电源状态由财务另行查询，不返回上游原始回执。 */
    public function execute(User $user, int $id, string $action, mixed $key = null): array
    {
        $this->access->assertControlEnabled();
        if (! isset(ClientServiceConsoleService::POWER_ACTIONS[$action])) {
            throw new BusinessException('不支持的电源动作');
        }

        [$service, $binding] = $this->access->resolve($user, $id);
        $attempt = new LocalProxyControlAttempt($service, $binding, $this->access->controllerTarget($service), $action, $key);
        if (($prior = $attempt->replay()) !== null) {
            return $prior;
        }

        // 两版原生电源动作无业务参数。表单可能带财务侧编号和操作密码，均不传给主控或日志。
        try {
            $this->power->powerActionForUser($user, (int) $service->id, $action, beforeWrite: $attempt->claim(...));
        } catch (\Throwable $exception) {
            $flags = get_object_vars($exception);
            $hasPluginFlags = array_key_exists('explicitRejection', $flags) || array_key_exists('connectionFailed', $flags);
            $explicitRejection = $hasPluginFlags
                ? (($flags['explicitRejection'] ?? false) === true && ($flags['connectionFailed'] ?? false) !== true)
                : $exception instanceof BusinessException;
            if ($explicitRejection) {
                $message = $hasPluginFlags
                    ? '主控明确拒绝电源指令，未执行'
                    : (trim($exception->getMessage()) ?: '电源指令被拒绝，未执行');

                return $attempt->rejected($message);
            }
            Log::warning('财务本地代理未能确认电源指令受理', [
                'service_id' => $id,
                'action' => $action,
                'exception' => $exception::class,
            ]);

            return ['status' => 409, 'msg' => '未能确认电源指令受理，请查看实例状态，勿重复提交', 'data' => []];
        } finally {
            // 请求超时也可能已在主控生效，下一次查询须重新读取该实例。
            LocalProxyRuntime::invalidate($id);
        }

        // 原版 persistActionState 据此清掉旧的稳定态，否则它会把后续 operating 覆盖成上一次的 on/off。
        return $attempt->accepted(ClientServiceConsoleService::POWER_ACTIONS[$action].'指令已提交', operating: true);
    }
}
