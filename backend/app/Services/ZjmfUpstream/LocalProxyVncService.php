<?php

declare(strict_types=1);

namespace App\Services\ZjmfUpstream;

use App\Exceptions\BusinessException;
use App\Models\User;
use App\Services\ClientServiceConsole\ServiceVncService;
use App\Support\PublicUrl;

final class LocalProxyVncService
{
    public function __construct(
        private readonly LocalProxyAccess $access,
        private readonly ServiceVncService $vnc,
        private readonly LocalProxyRuntime $runtime,
    ) {}

    public function execute(User $user, int $id, string $action, #[\SensitiveParameter] array $data): array
    {
        try {
            $this->access->assertControlEnabled();
            if ($action !== 'vnc') {
                throw new BusinessException('不支持的 VNC 动作');
            }
            $this->validateNativeForm($data);
            [$service, $binding] = $this->access->resolve($user, $id);
            $this->access->controllerTarget($service);
        } catch (BusinessException $exception) {
            return $this->failure($exception->getMessage());
        } catch (\Throwable) {
            return $this->failure('暂时无法校验 VNC 主机绑定，请稍后重试');
        }

        try {
            $site = (string) $binding->downstream_url;
            $origin = $this->financeOrigin($site);
            $relay = $this->relayPrefix($origin);
            if ($relay === null) {
                return $this->failure('本站 VNC 中转地址与财务站点不兼容');
            }
            $this->runtime->reconcilePendingPower($service);
            $launch = $this->vnc->getDownstreamVncForUser($user, (int) $service->id, $site, relayOnly: true);

            $url = $launch['url'] ?? null;
            if (isset($launch['launch_mode']) || ! is_string($url) || ! str_starts_with($url, $relay)) {
                return $this->failure('当前主控未提供可中转的 VNC 桌面');
            }
            $token = substr($url, strlen($relay));
            if (preg_match('/\A[0-9a-f]{48}\z/', $token) !== 1) {
                return $this->failure('本站 VNC 中转票据无效');
            }

            $credentials = $launch['vnc_credentials'] ?? null;
            $password = is_array($credentials) ? ($credentials['password'] ?? null) : null;
            if (! is_string($password) || preg_match('~\A[A-Za-z0-9._!@#$%^*+=:,?()/\~-]{0,256}\z~', $password) !== 1) {
                return $this->failure('当前 VNC 握手凭据与财务原生页面不兼容');
            }

            $ticket = $this->vnc->previewVncToken($token);
            if (($ticket['token_scope'] ?? null) !== 'relay' || ($ticket['service_id'] ?? null) !== $id
                || ($ticket['allowed_origin'] ?? null) !== $origin
                || empty($ticket['host']) || empty($ticket['path'])
                || isset($ticket['username']) || isset($ticket['target']) || isset($ticket['password'])) {
                return $this->failure('当前主控未提供可中转的 VNC 桌面');
            }

            return ['status' => 200, 'msg' => '获取 VNC 链接成功', 'data' => [
                'vnc_url' => $url,
                'vnc_pass' => $password,
            ]];
        } catch (\Throwable) {
            return $this->failure('获取 VNC 链接失败，当前主控可能未提供可中转的桌面');
        }
    }

    private function financeOrigin(string $site): string
    {
        $parts = parse_url($site);
        $scheme = strtolower($parts['scheme'] ?? '');
        $host = strtolower($parts['host'] ?? '');
        $port = $parts['port'] ?? null;
        if ($host === '' || ! in_array($scheme, ['http', 'https'], true)
            || array_intersect(['user', 'pass', 'query', 'fragment'], array_keys($parts))) {
            throw new BusinessException('原购买绑定缺少有效的财务站点');
        }

        return $scheme.'://'.$host.($port !== null && $port !== ($scheme === 'https' ? 443 : 80) ? ':'.$port : '');
    }

    private function relayPrefix(string $origin): ?string
    {
        $api = parse_url(PublicUrl::api());
        $secure = strtolower($api['scheme'] ?? '') === 'https';
        $host = $api['host'] ?? '';
        $port = $api['port'] ?? ($secure ? 443 : 80);
        $path = trim((string) config('idc.vnc_relay.path', '/ws/vnc'));
        $path = $path === '' ? '/ws/vnc' : (str_starts_with($path, '/') ? $path : '/'.$path);

        if ((! $secure && str_starts_with($origin, 'https://')) || $port < 1
            || preg_match('/\A(?:[a-z0-9.-]+|\[[a-f0-9:.]+\])\z/i', $host) !== 1
            || preg_match('~\A/(?:[A-Za-z0-9_/-]+)?\z~', $path) !== 1 || str_starts_with($path, '//')) {
            return null;
        }

        return ($secure ? 'wss://' : 'ws://').$host.':'.$port.$path.'?token=';
    }

    private function validateNativeForm(#[\SensitiveParameter] array $data): void
    {
        $formId = $data['id'] ?? null;
        $password = $data['client_operate_password'] ?? null;
        $method = $data['client_operate_methods'] ?? null;
        $remember = $data['remember_operate_password'] ?? null;
        $more = $data['more'] ?? null;
        if (($formId !== null && ! ((is_int($formId) || is_string($formId))
                && preg_match('/\A[1-9][0-9]{0,18}\z/', (string) $formId) === 1))
            || ($password !== null && (! is_string($password) || strlen($password) > 1024))
            || ($method !== null && $method !== 'doGetVncUrl')
            || ($remember !== null && ! in_array($remember, [0, 1, '0', '1'], true))
            || ($more !== null && ! in_array($more, [1, '1'], true))) {
            throw new BusinessException('VNC 表单参数无效');
        }
    }

    private function failure(string $message): array
    {
        return ['status' => 400, 'msg' => $message, 'data' => []];
    }
}
