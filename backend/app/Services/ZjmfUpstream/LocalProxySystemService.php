<?php

declare(strict_types=1);

namespace App\Services\ZjmfUpstream;

use App\Exceptions\BusinessException;
use App\Jobs\ConfirmLocalProxyPasswordResetJob;
use App\Models\Product;
use App\Models\Service;
use App\Models\ServiceUpstreamBinding;
use App\Models\Supplier;
use App\Models\SupplierPluginBinding;
use App\Models\User;
use App\Models\ZjmfUpstreamBinding;
use App\Services\ClientServiceConsole\ServiceDetailService;
use App\Services\ClientServiceConsole\ServiceTransformService;
use App\Services\Integrations\Plugins\PluginBindingResolver;
use App\Services\Upstream\ProviderKey;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

final class LocalProxySystemService
{
    private const RESET_CHECK_WINDOW = 900;

    private const ENVELOPE = [
        'id', 'action', 'uid', 'contactid', 'uname', 'is_api', 'host_uid', 'product_uid', 'config_version',
        '_trace_id', '_idempotency_key', 'client_operate_methods', 'remember_operate_password',
    ];

    public function __construct(
        private readonly LocalProxyAccess $access,
        private readonly ServiceDetailService $console,
        private readonly ServiceTransformService $transform,
        private readonly V10ProductOptions $options,
        private readonly LocalProxySnapshot $snapshots,
        private readonly LocalProxyImageMap $imageMap,
        private readonly PluginBindingResolver $bindings,
    ) {}

    public function execute(User $user, int $id, string $action, #[\SensitiveParameter] array $data): array
    {
        try {
            $this->access->assertControlEnabled();
            $reinstall = match ($action) {
                'reinstall' => true,
                'reset_password' => false,
                default => throw new BusinessException('不支持的系统操作'),
            };
            [$service, $binding] = $this->access->resolve($user, $id);
            $target = $this->access->controllerTarget($service);
            [$password, $imageId, $port] = $this->validateForm($reinstall, $data);
            $attempt = new LocalProxyControlAttempt(
                $service, $binding, $target, $action, $data['_idempotency_key'] ?? null,
                [$password, $imageId, $port, $data['host_uid'] ?? null, $data['product_uid'] ?? null, $this->positiveInt($data['config_version'] ?? null)],
            );
            if (($prior = $attempt->replay()) !== null) {
                return $prior;
            }
            $selection = $reinstall ? $this->checkedImages($user, $service, $binding, $data) : [];
            $canExecute = $reinstall ? $this->transform->canExecuteConsoleActions($service) : $this->transform->canResetPassword($service);
            if (! $canExecute) {
                return $this->failure('当前实例状态不支持该操作');
            }
        } catch (BusinessException $exception) {
            return $this->failure($exception->getMessage());
        }

        // 与站内电源和重装共用互斥锁。锁内只提交一次，不因回执缺失重发。
        $lock = Cache::lock("lock:service:console-action:{$id}", 120);
        if (! $lock->get()) {
            return $this->failure('该实例的上一个控制台操作还在处理中，请稍后再试');
        }

        $submitted = false;
        $requestId = null;
        $outcome = 'preflight_failed';
        try {
            $requestId = bin2hex(random_bytes(16));
            [$supplier, $hostId] = $this->controller($service, $target);
            $runtime = $this->console->resolveRuntimeCapabilityForSupplier($supplier);
            $method = $reinstall ? 'submitDownstreamReinstall' : 'submitDownstreamPasswordReset';
            if (! is_callable([$runtime, $method])) {
                return $this->failure('当前主控不支持该操作');
            }

            $osId = null;
            $requiresPassword = false;
            if ($reinstall) {
                $requiresPassword = $runtime->requiresReinstallPassword($supplier);
                if ($requiresPassword && $password === null) {
                    return $this->failure('请填写有效的重装密码');
                }
                try {
                    $image = $this->localImage($binding, $selection, $imageId, $data);
                } catch (BusinessException $exception) {
                    return $this->failure($exception->getMessage());
                }
                $options = $runtime->getReinstallOptions($supplier, $hostId);
                $matches = array_values(array_filter(
                    ($options['status'] ?? null) === 200 ? $options['data']['os'] : [],
                    fn (array $option): bool => strcasecmp(trim($option['name']), $image) === 0,
                ));
                $osId = count($matches) === 1 ? $this->positiveInt($matches[0]['os_id']) : null;
                if ($osId === null) {
                    return $this->failure('当前主控没有唯一可用的对应镜像，请刷新后重新选择');
                }
            }

            if ($reinstall && ! $runtime->canSubmitDownstreamReinstall($supplier, $hostId)) {
                return $this->failure('主控有任务正在执行或状态未确认，未提交重装');
            }

            $origin = $this->bindingIdentity($binding);
            $defer = ($password !== null || $reinstall) && ! $requiresPassword
                && in_array(config('queue.connections.'.config('queue.default').'.driver'), ['database', 'redis'], true);
            [$current, $previous, $priorCheck] = DB::transaction(function () use ($user, $id, $target, $origin, $binding, $reinstall, $selection, $data, $defer, $requestId, $attempt, $supplier, $hostId): array {
                [$current, $currentBinding] = $this->boundHost($user, $id, $target, $origin, lock: true);
                if ($reinstall && ($currentBinding->payload['snapshot'] !== $binding->payload['snapshot']
                    || $this->checkedImages($user, $current, $currentBinding, $data) !== $selection)) {
                    throw new BusinessException('商品镜像已变化，请刷新后重新选择');
                }

                $attempt->claim($supplier, $hostId);
                $previous = $defer ? $this->connectionRevision($current, $requestId) : null;
                // 出站前暂停旧任务。只有明确拒绝才可恢复，连接中断时仍禁止旧任务写入。
                $prior = Cache::get(self::operationKey($id));
                $priorCheck = isset($prior['expected']) ? $prior : null;
                $this->rememberOperation($id, ['id' => $requestId, 'replaces' => $priorCheck['id'] ?? null, 'started' => now()->timestamp]);

                return [$current, $previous, $priorCheck];
            });

            $submitted = true;
            $outcome = 'unconfirmed';
            // 改密与重装只走各自的接口，回执不明时不切换操作、不重发。
            $receipt = Context::scope(
                function () use ($reinstall, $runtime, $supplier, $hostId, $osId, $port, $password, $priorCheck, $id, $requestId) {
                    try {
                        return $reinstall
                            ? $runtime->submitDownstreamReinstall($supplier, $hostId, $osId, $port, $password)
                            : $runtime->submitDownstreamPasswordReset($supplier, $hostId, $password);
                    } catch (\Throwable $error) {
                        $flags = get_object_vars($error);
                        $httpCode = is_callable([$error, 'httpCode']) ? $error->httpCode() : null;
                        if ($priorCheck !== null && ((($flags['explicitRejection'] ?? false) === true) || in_array($httpCode, [400, 403, 422], true))
                            && (Cache::get(self::operationKey($id))['id'] ?? null) === $requestId) {
                            $this->rememberOperation($id, $priorCheck);
                        }
                        throw $error;
                    }
                },
                hidden: ['mofang_cloud.control_operation_id' => $requestId],
            );
            if (($receipt['status'] ?? null) !== 200) {
                return $this->failure('主控未确认受理，请查看实例状态，勿重复提交');
            }
            $receipt = $receipt['data'] ?? [];

            $accepted = $reinstall ? '重装系统指令已提交' : '重置密码指令已提交';
            try {
                $pending = $password !== null && ($receipt['password_pending'] ?? null) === true;
                if ($reinstall) {
                    LocalProxyRuntime::invalidate($id);
                } else {
                    LocalProxyRuntime::trackPasswordReset($current, $target, $pending && $defer ? $requestId : null);
                }
                $newPassword = $reinstall
                    ? ($this->receiptPassword($receipt) ?? ($requiresPassword ? $password : null))
                    : ($pending ? null : $password);
                $username = $reinstall && is_string($receipt['username'] ?? null) ? trim($receipt['username']) : '';
                $check = $pending && $defer ? [
                    'id' => $requestId, 'origin' => $origin, 'target' => $target, 'previous' => $previous,
                    'expected' => $this->passwordProof($requestId, $password),
                ] : null;
                if ($check !== null && $reinstall) {
                    $check['reinstall'] = ['os' => $osId, 'port' => $port];
                }
                if ($check === null && $reinstall && $newPassword === null && $defer) {
                    // 旧主控生成新密码但回执不可用：立即作废旧凭据，延迟只读回查同一实例的新密码。
                    $check = [
                        'id' => $requestId, 'origin' => $origin, 'target' => $target, 'previous' => $previous,
                        'reinstall' => ['os' => $osId, 'port' => $port], 'sync_password' => true,
                    ];
                }
                $this->cacheReceipt(
                    $user, $id, $target, $origin, $requestId, $check, $newPassword, $username, $port,
                    invalidatePassword: $reinstall && $newPassword === null,
                );
                if ($check !== null) {
                    ConfirmLocalProxyPasswordResetJob::dispatch((int) $user->id, $id, $requestId)->delay(now()->addSeconds(15));
                }
            } catch (\Throwable) {
                $outcome = 'accepted_connection_sync_failed';

                return $attempt->accepted($accepted.'，连接信息未能同步，请刷新核对，勿重复提交', status: 409);
            }

            $outcome = $pending ? 'accepted_password_pending' : 'accepted';
            if ($reinstall && ! $requiresPassword && $password === null && $newPassword === null) {
                $outcome = 'accepted_without_usable_password';
                $accepted .= '，主控未返回可同步的密码，请核对连接信息，勿重复提交';
            }

            return $attempt->accepted($accepted, ! $reinstall);
        } catch (\Throwable $exception) {
            // 主控异常和回执可能复述请求密码。不要传出原始异常、响应或请求。
            if (! $submitted) {
                return $this->failure('未能核实实例绑定或配置，未提交操作，请刷新后核对');
            }

            $flags = get_object_vars($exception);
            $hasPluginFlags = array_key_exists('explicitRejection', $flags) || array_key_exists('connectionFailed', $flags);
            $explicit = $hasPluginFlags
                ? (($flags['explicitRejection'] ?? false) === true && ($flags['connectionFailed'] ?? false) !== true)
                : $exception instanceof BusinessException;
            if ($explicit) {
                $message = $hasPluginFlags
                    ? '主控明确拒绝系统操作，未执行'
                    : (trim($exception->getMessage()) ?: '系统操作被拒绝，未执行');

                return $attempt->rejected($message);
            }

            return ['status' => 409, 'msg' => '未能确认主控受理，请查看实例状态，勿重复提交', 'data' => []];
        } finally {
            $lock->release();
            if ($requestId !== null) {
                try {
                    Log::info('财务本地代理系统操作结果', [
                        'operation_id' => $requestId, 'action' => $action, 'outcome' => $outcome,
                    ]);
                } catch (\Throwable) {
                    // 诊断失败不影响原操作结果。
                }
            }
        }
    }

    private function validateForm(bool $reinstall, #[\SensitiveParameter] array $data): array
    {
        $fields = ['password', 'code', 'client_operate_password'];
        if ($reinstall) {
            array_push($fields, 'image_id', 'port', 'format_data_disk', 'app_preset_id', 'ssh_key_id');
        }
        if (array_diff(array_keys($data), $fields, self::ENVELOPE) !== []) {
            throw new BusinessException('表单包含不支持的系统操作参数');
        }
        if (! in_array($data['code'] ?? null, [null, ''], true)
            || ! in_array($data['client_operate_password'] ?? null, [null, ''], true)) {
            throw new BusinessException('当前不支持转发操作验证');
        }
        $password = $data['password'] ?? null;
        if (! ($reinstall && ($password === null || $password === ''))
            && (! is_string($password) || ! mb_check_encoding($password, 'UTF-8') || trim($password) === '' || mb_strlen($password) < 8
                || mb_strlen($password) > 100 || preg_match('/[\x00-\x1F\x7F]/', $password))) {
            throw new BusinessException('请填写 8 至 100 字符且不含控制字符的有效密码');
        }
        if (! $reinstall) {
            return [$password, null, null];
        }
        if (array_key_exists('format_data_disk', $data) && ! in_array($data['format_data_disk'], [0, '0', false], true)) {
            throw new BusinessException('当前不支持格式化数据盘，请取消勾选后重试');
        }
        if (! in_array($data['app_preset_id'] ?? null, [null, '', 0, '0'], true)) {
            throw new BusinessException('当前不支持重装应用预设');
        }
        if (! in_array($data['ssh_key_id'] ?? null, [null, '', 0, '0'], true)) {
            throw new BusinessException('当前不支持使用 SSH 密钥重装');
        }
        $imageId = $this->positiveInt($data['image_id'] ?? null);
        if ($imageId === null) {
            throw new BusinessException('请选择有效的本地镜像');
        }
        $port = $this->positiveInt($data['port'] ?? null);
        if ($port === null || $port > 65535) {
            throw new BusinessException('请填写 1 至 65535 的远程端口');
        }

        return [$password === '' ? null : $password, $imageId, $port];
    }

    private function positiveInt(mixed $value): ?int
    {
        return (is_int($value) || is_string($value)) && (int) $value > 0 && (string) (int) $value === (string) $value
            ? (int) $value : null;
    }

    /** @return array{images: array, nat_update: ?array} */
    private function checkedImages(User $user, Service $service, ZjmfUpstreamBinding $binding, #[\SensitiveParameter] array $data): array
    {
        $product = $service->product;
        if (! $product instanceof Product) {
            throw new BusinessException('当前实例商品不可用');
        }
        $cloud = new V10CloudOptions($product, $this->options->definitions($product));
        [$payload] = $this->snapshots->build($cloud, $user);
        $declaration = LocalProxySnapshot::declaration($cloud, $payload);
        $original = $binding->payload;
        $natUpdate = null;
        // 旧订单没有导出固定 NAT 展示字段。只还原这三个字段，原商品、价格、镜像映射和版本仍须逐项匹配。
        if (($original['item']['export_hash'] ?? null) !== $declaration['config_hash']
            && ($payload['config']['default_nat_acl'] ?? 0) === 1) {
            $natUpdate = $declaration + ['limit' => $payload['config']['nat_acl_limit']];
            unset($payload['config']['nat_acl_limit'], $payload['config']['default_nat_acl']);
            $payload['config']['nat_acl_limit_enable'] = 0;
            $declaration = LocalProxySnapshot::declaration($cloud, $payload);
        }
        // 新购时记录的是上游宣告版本。重装请求携带的本地版本另与财务选配页核对。
        if (($original['item']['product_id'] ?? null) !== (int) $product->id
            || ($original['item']['export_hash'] ?? null) !== $declaration['config_hash']
            || ($original['snapshot']['config_version'] ?? null) !== $declaration['config_version']
            || ($original['snapshot']['product_uid'] ?? null) !== $declaration['product_uid']
            || ($data['product_uid'] ?? null) !== $declaration['product_uid']
            || $this->positiveInt($data['config_version'] ?? null) === null) {
            throw new BusinessException('商品镜像或配置版本不一致，已停止重装');
        }

        return ['images' => $payload['image'], 'nat_update' => $natUpdate];
    }

    private function localImage(ZjmfUpstreamBinding $binding, array $selection, int $id, #[\SensitiveParameter] array $data): string
    {
        $images = $selection['images'];
        $version = (int) $data['config_version'];
        $hostUid = is_string($data['host_uid'] ?? null) ? $data['host_uid'] : '';
        $upstream = $this->imageMap->resolve($binding, $images, $id, $version, $hostUid, $selection['nat_update']);
        if ($upstream === null) {
            // 未登记来源时沿用单镜像校验，绝不把恰巧重号的财务本地 ID 当作多镜像选择。
            if (count($images) !== 1) {
                throw new BusinessException('无法核对财务本地镜像与上游镜像的对应关系，已停止重装');
            }
            if ($version !== $binding->payload['snapshot']['config_version']) {
                throw new BusinessException('商品镜像或配置版本不一致，已停止重装');
            }
            $upstream = $id;
        }
        $names = array_column($images, 'name', 'id');
        $name = trim($names[$upstream] ?? '');
        if ($name === '' || count(array_filter($names, fn (string $item): bool => strcasecmp(trim($item), $name) === 0)) !== 1) {
            throw new BusinessException('当前商品没有唯一可用的对应镜像，请刷新后重新选择');
        }

        return $name;
    }

    private function receiptPassword(#[\SensitiveParameter] array $receipt): ?string
    {
        $password = $receipt['password'] ?? null;
        if (! is_string($password) || trim($password) === '' || preg_match('/^\*+$/D', trim($password))
            || in_array(strtolower(trim($password)), ['hidden', 'masked', 'secret'], true)) {
            return null;
        }

        return $password;
    }

    private function cacheReceipt(
        User $user,
        int $id,
        array $target,
        array $origin,
        string $requestId,
        ?array $check,
        #[\SensitiveParameter] ?string $password,
        string $username,
        ?int $port,
        bool $invalidatePassword = false,
    ): void {
        DB::transaction(function () use ($user, $id, $target, $origin, $requestId, $check, $password, $username, $port, $invalidatePassword): void {
            [$service] = $this->boundHost($user, $id, $target, $origin, lock: true);
            if ((Cache::get(self::operationKey($id))['id'] ?? null) !== $requestId) {
                throw new BusinessException('实例操作已变化');
            }
            if ($password !== null || $invalidatePassword || $username !== '' || $port !== null) {
                $this->transform->cacheSubmittedConnectionForService(
                    $service, $password, $username, $port, $invalidatePassword,
                );
                if (is_array($check) && ($check['sync_password'] ?? false) === true) {
                    // 旧密码已失效，后续只读回查以失效后的连接版本为基线。
                    $check['previous'] = $this->connectionRevision($service, $requestId);
                }
            }
            $this->console->forgetDetailCaches($service);
            if ($check !== null) {
                $this->rememberOperation($id, $check);
            } else {
                Cache::forget(self::operationKey($id));
            }
        });
    }

    /** 仅回查原主控。网络调用不占用行锁或控制台动作锁。 */
    public function recheckPassword(int $userId, int $id, string $requestId): bool
    {
        $check = Cache::get(self::operationKey($id));
        if (($check['replaces'] ?? null) === $requestId && ($check['started'] ?? 0) > now()->timestamp - 120) {
            return false;
        }
        if (($check['id'] ?? null) !== $requestId
            || (! isset($check['expected']) && ($check['sync_password'] ?? false) !== true)) {
            return true;
        }

        try {
            $this->access->assertControlEnabled();
            $user = User::query()->find($userId);
            if ($user === null) {
                return true;
            }
            [$service] = $this->boundHost($user, $id, $check['target'], $check['origin']);
            if ($this->connectionRevision($service, $requestId) !== $check['previous']) {
                return true;
            }
            [$supplier, $hostId] = $this->controller($service, $check['target']);
            $runtime = $this->console->resolveRuntimeCapabilityForSupplier($supplier);
        } catch (BusinessException) {
            return true;
        }

        $response = $runtime->getHostDetail($supplier, $hostId);
        $host = $response['data']['host'] ?? [];
        $raw = $host['raw'] ?? null;
        // 归一化详情会补齐缺失的主机号并裁剪密码，核验必须使用旧主控原始字段。
        if (($response['status'] ?? null) !== 200 || ! is_array($raw)
            || ! in_array($raw['id'] ?? null, [$hostId, (string) $hostId], true)
            || ! empty($raw['error']) || ! empty($raw['data']['error'])
            || ! empty($raw['second_verify']) || ! empty($raw['data']['second_verify'])
            || ! in_array($raw['code'] ?? '', ['', 200, '200'], true)
            || (($raw['status'] ?? '') !== '' && in_array($host['domainstatus'] ?? '', ['unknown', 'deleted'], true))) {
            return false;
        }
        $reinstall = $check['reinstall'] ?? null;
        if ($reinstall !== null && ($this->positiveInt($raw['system'] ?? null) !== $reinstall['os']
            || $this->positiveInt($raw['port'] ?? null) !== $reinstall['port']
            || ! in_array($raw['status'] ?? null, ['on', 'off'], true)
            || ! empty($raw['rescue']) || ! empty($raw['task']) || ! empty($raw['lock']))) {
            return false;
        }
        $password = $this->receiptPassword(['password' => $raw['rootpassword'] ?? null]);
        if ($password === null
            || (isset($check['expected']) && ! hash_equals($check['expected'], $this->passwordProof($requestId, $password)))
            || (! isset($check['expected']) && ($check['sync_password'] ?? false) !== true)) {
            return false;
        }

        $lock = Cache::lock("lock:service:console-action:{$id}", 120);
        if (! $lock->get()) {
            return false;
        }
        try {
            $username = $reinstall !== null && is_string($raw['osuser'] ?? null) ? trim($raw['osuser']) : '';
            $saved = DB::transaction(function () use ($user, $id, $requestId, $check, $password, $username): bool {
                $this->access->assertControlEnabled();
                [$service] = $this->boundHost($user, $id, $check['target'], $check['origin'], lock: true);
                if (Cache::get(self::operationKey($id)) !== $check
                    || $this->connectionRevision($service, $requestId) !== $check['previous']) {
                    return false;
                }
                $this->transform->cacheSubmittedPasswordForService($service, $password, $username, $check['reinstall']['port'] ?? null);
                $this->console->forgetDetailCaches($service);

                return true;
            });
            if ($saved && Cache::get(self::operationKey($id)) === $check) {
                Cache::forget(self::operationKey($id));
            }
        } catch (BusinessException) {
            return true;
        } finally {
            $lock->release();
        }

        return true;
    }

    private function boundHost(User $user, int $id, array $target, array $origin, bool $lock = false): array
    {
        [$service, $binding] = $this->access->resolve($user, $id, lock: $lock);
        if ($lock) {
            // 直接比对锁定读的值，避免同一事务中的快照读掩盖刚提交的改绑。
            $bound = ServiceUpstreamBinding::query()->where('service_id', $id)->lockForUpdate()->find($target['binding_id']);
            $account = SupplierPluginBinding::query()->lockForUpdate()->find($target['account']['id']);
            if ($bound === null || $account === null || $bound->provider_key !== ProviderKey::MOFANG_CLOUD_API
                || $bound->upstream_service_id !== $target['host_id'] || (int) $bound->supplier_plugin_binding_id !== $target['account']['id']
                || $account->provider_key !== ProviderKey::MOFANG_CLOUD_API || (int) $account->supplier_id !== $target['supplier_id']
                || trim((string) $account->base_url) !== ($target['account']['base_url'] ?? '')
                || trim((string) $account->account_name) !== ($target['account']['account_name'] ?? '')) {
                throw new BusinessException('实例的主控账号绑定不一致');
            }
        }
        $this->bindings->forgetService($id);
        if ($this->bindingIdentity($binding) !== $origin || $this->access->controllerTarget($service) !== $target) {
            throw new BusinessException('实例绑定已变化，请刷新后重新操作');
        }

        return [$service, $binding];
    }

    /** @return array{Supplier, int} */
    private function controller(Service $service, array $target): array
    {
        [$supplier, $hostId] = $this->console->resolveManagedSupplierAndHost($service);
        if ((int) $supplier->id !== $target['supplier_id'] || (string) $hostId !== $target['host_id']
            || (string) $supplier->api_url !== ($target['account']['base_url'] ?? '')
            || (string) $supplier->api_username !== ($target['account']['account_name'] ?? '')) {
            throw new BusinessException('实例的主控账号绑定不一致');
        }

        return [$supplier, (int) $hostId];
    }

    private function bindingIdentity(ZjmfUpstreamBinding $binding): array
    {
        return [$binding->id, $binding->invoice_id, $binding->payload['identity']];
    }

    public static function awaitingPassword(int $id, string $requestId): bool
    {
        $check = Cache::get(self::operationKey($id));

        return ($check['id'] ?? null) === $requestId && isset($check['expected']);
    }

    private static function operationKey(int $id): string
    {
        return "zjmf:local:system-operation:{$id}";
    }

    private function rememberOperation(int $id, array $operation): void
    {
        // 数据库 worker 异常退出后，要等 retry_after 才可重新领取已保留的任务。
        $retryAfter = (int) config('queue.connections.'.config('queue.default').'.retry_after', 0);
        if (! Cache::put(self::operationKey($id), $operation, self::RESET_CHECK_WINDOW + max(0, $retryAfter))) {
            throw new BusinessException('未能记录实例操作');
        }
    }

    private function connectionRevision(Service $service, string $requestId): array
    {
        $state = array_replace($service->provision_data, $this->bindings->serviceProvisionProjection($service, includeSecrets: true));

        return [
            $this->passwordProof($requestId, $this->transform->readCachedConnection($state)['password'] ?? ''),
            $state['last_password_reset_requested_at'] ?? null,
        ];
    }

    private function passwordProof(string $requestId, #[\SensitiveParameter] string $password): string
    {
        $key = Crypt::getKey();
        if ($key === '') {
            throw new BusinessException('未配置连接信息保护密钥');
        }

        return hash_hmac('sha256', "zjmf-local-password-reset:{$requestId}:".$password, $key);
    }

    private function failure(string $message): array
    {
        return ['status' => 400, 'msg' => $message, 'data' => []];
    }
}
