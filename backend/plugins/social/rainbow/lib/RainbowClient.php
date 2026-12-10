<?php

declare(strict_types=1);

namespace TuraIDC\Plugins\Social\Rainbow\Lib;

use App\Contracts\Integrations\Social\SocialLoginProvider;
use App\Exceptions\BusinessException;
use App\Services\Integrations\Plugins\PluginConfigRepository;
use App\Services\Integrations\Plugins\PluginDomain;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * 彩虹聚合登录客户端。
 *
 * 协议（<https://ju.zixiyun.cn/doc.php>）：
 *   1. 取跳转地址 connect.php?act=login&appid=&appkey=&type=&redirect_uri=
 *      → {code:0, type, url}（微信/支付宝另返回 qrcode 扫码地址）
 *   2. 用户授权后回跳 redirect_uri?type=xx&code=xxxx
 *   3. 换用户信息 connect.php?act=callback&appid=&appkey=&type=&code=
 *      → {code:0, social_uid, access_token, nickname, faceimg, gender, location, ip}
 *   4. 复查 connect.php?act=query&appid=&appkey=&type=&social_uid=
 *      → 同上结构
 *
 * 本类只负责协议与错误映射，不做任何账号绑定判断——那是 SocialLoginService 的职责。
 */
class RainbowClient implements SocialLoginProvider
{
    public const PROVIDER = 'rainbow';

    public const SLUG = 'rainbow';

    /**
     * 文档里明确写出的渠道。值即聚合服务的 type 参数。
     *
     * @var array<string, string>
     */
    public const CHANNEL_LABELS = [
        'qq' => 'QQ',
        'wx' => '微信',
        'alipay' => '支付宝',
        'sina' => '微博',
        'douyin' => '抖音',
        'huawei' => '华为',
        'google' => 'Google',
        'microsoft' => 'Microsoft',
        'dingtalk' => '钉钉',
        'gitee' => 'Gitee',
        'github' => 'GitHub',
    ];

    /**
     * 「未完成登录」。文档里 code=2 表示用户还没完成授权，既不是成功也不是失败。
     * 单独成常量是因为它需要被上层当成「可重试」而不是「配置错误」。
     */
    private const CODE_INCOMPLETE = 2;

    private const TIMEOUT_SECONDS = 10;

    public function key(): string
    {
        return self::PROVIDER;
    }

    public function label(): string
    {
        return '彩虹聚合登录';
    }

    /**
     * @return array<string, mixed>
     */
    public function config(): array
    {
        return app(PluginConfigRepository::class)
            ->resolvedConfigByDomainAndSlug(PluginDomain::SOCIAL, self::SLUG);
    }

    /**
     * 实际可用的渠道：插件勾选的 ∩ 文档支持的。
     *
     * 取交集而不是直接信任配置，是为了避免后台填了不存在的 type 导致
     * 用户点下去跳到一个必然失败的地址。
     *
     * @return array<int, string>
     */
    public function enabledChannels(): array
    {
        $config = $this->config();
        $configured = $config['channels'] ?? [];

        if (! is_array($configured)) {
            return [];
        }

        $channels = [];
        foreach ($configured as $channel) {
            $normalized = strtolower(trim((string) $channel));

            if (isset(self::CHANNEL_LABELS[$normalized])) {
                $channels[] = $normalized;
            }
        }

        return array_values(array_unique($channels));
    }

    public function isEnabled(): bool
    {
        $config = $this->config();

        return ($config['enabled'] ?? false) === true && $this->enabledChannels() !== [];
    }

    /**
     * 渠道值 -> 展示名。
     *
     * @return array<string, string>
     */
    public function channelLabels(): array
    {
        return self::CHANNEL_LABELS;
    }

    /**
     * 是否允许首次登录自动建号。
     */
    public function autoRegisterEnabled(): bool
    {
        return ($this->config()['auto_register'] ?? false) === true;
    }

    /**
     * 凭据是否齐全。密钥缺省即拒绝：appid 或 appkey 为空时不允许发起任何登录，
     * 也不能降级成「空密钥照常请求」——那样聚合服务会用一个空 appkey 去换用户信息。
     *
     * @return array{appid: string, appkey: string, base: string}
     *
     * @throws BusinessException
     */
    public function credentials(): array
    {
        $config = $this->config();

        $appid = trim((string) ($config['appid'] ?? ''));
        $appkey = trim((string) ($config['appkey'] ?? ''));
        $base = trim((string) ($config['api_base'] ?? ''));

        if ($appid === '' || $appkey === '') {
            throw new BusinessException('第三方登录未配置 AppID 或 AppKey，请联系管理员', 42200, 422);
        }

        if ($base === '') {
            throw new BusinessException('第三方登录未配置接口地址，请联系管理员', 42200, 422);
        }

        return [
            'appid' => $appid,
            'appkey' => $appkey,
            'base' => rtrim($base, '/'),
        ];
    }

    /**
     * Step 1：取跳转地址。
     *
     * @throws BusinessException
     */
    public function authorizeUrl(string $channel, string $redirectUri, string $state): string
    {
        $channel = $this->assertChannel($channel);
        $credentials = $this->credentials();

        // state 交给聚合服务原样带回：它是本站自己的防伪串，不能丢。
        // 聚合服务只保证「回跳时带上 code」，因此把 state 一并拼进 redirect_uri。
        $payload = $this->request($credentials, [
            'act' => 'login',
            'type' => $channel,
            'redirect_uri' => $this->appendState($redirectUri, $state),
        ]);

        $url = trim((string) ($payload['url'] ?? ''));

        if ($url === '') {
            throw new BusinessException('第三方登录未返回跳转地址，请检查聚合登录配置', 42200, 422);
        }

        return $url;
    }

    /**
     * Step 3：用 authorization code 换用户信息。
     *
     * @return array{social_uid: string, nickname: string, avatar: string, gender: string, location: string, ip: string, raw: array<string, mixed>}
     *
     * @throws BusinessException
     */
    public function fetchUser(string $channel, string $code): array
    {
        $channel = $this->assertChannel($channel);
        $credentials = $this->credentials();

        $payload = $this->request($credentials, [
            'act' => 'callback',
            'type' => $channel,
            'code' => $code,
        ]);

        $socialUid = trim((string) ($payload['social_uid'] ?? ''));

        if ($socialUid === '') {
            throw new BusinessException('第三方登录未返回用户标识，请重试', 42200, 422);
        }

        return [
            'social_uid' => $socialUid,
            'nickname' => trim((string) ($payload['nickname'] ?? '')),
            'avatar' => trim((string) ($payload['faceimg'] ?? '')),
            'gender' => trim((string) ($payload['gender'] ?? '')),
            'location' => trim((string) ($payload['location'] ?? '')),
            'ip' => trim((string) ($payload['ip'] ?? '')),
            'raw' => $payload,
        ];
    }

    /**
     * Step 4：复查用户信息（用于绑定后校验 social_uid 仍然有效）。
     *
     * @return array{social_uid: string, nickname: string, avatar: string, gender: string, location: string, ip: string, raw: array<string, mixed>}
     *
     * @throws BusinessException
     */
    public function queryUser(string $channel, string $socialUid): array
    {
        $channel = $this->assertChannel($channel);
        $credentials = $this->credentials();

        $payload = $this->request($credentials, [
            'act' => 'query',
            'type' => $channel,
            'social_uid' => $socialUid,
        ]);

        return [
            'social_uid' => trim((string) ($payload['social_uid'] ?? '')),
            'nickname' => trim((string) ($payload['nickname'] ?? '')),
            'avatar' => trim((string) ($payload['faceimg'] ?? '')),
            'gender' => trim((string) ($payload['gender'] ?? '')),
            'location' => trim((string) ($payload['location'] ?? '')),
            'ip' => trim((string) ($payload['ip'] ?? '')),
            'raw' => $payload,
        ];
    }

    /**
     * 该类支持的渠道列表（供前端渲染按文档顺序）。
     *
     * @return array<int, array{value: string, label: string}>
     */
    public function channelOptions(): array
    {
        $options = [];
        foreach (self::CHANNEL_LABELS as $value => $label) {
            $options[] = ['value' => $value, 'label' => $label];
        }

        return $options;
    }

    /**
     * 插件统一执行入口。
     *
     * 插件框架要求入口类必须实现 execute()：manifest 里声明的 capabilities
     * 通过这里的 action 分发。登录流程本身走控制器 + SocialLoginService，
     * 这里只暴露可以脱离 HTTP 上下文调用的只读动作（列渠道、探活）。
     *
     * @param  array<string, mixed>  $request
     * @return array<string, mixed>
     */
    public function execute(array $request): array
    {
        $action = trim((string) ($request['action'] ?? ''));
        $payload = is_array($request['payload'] ?? null) ? $request['payload'] : [];

        return match ($action) {
            'social.channels' => [
                'success' => true,
                'action' => $action,
                'message' => 'ok',
                'data' => [
                    'channels' => $this->channelOptions(),
                    'enabled' => $this->enabledChannels(),
                ],
            ],
            'social.health' => $this->healthCheck(),
            default => [
                'success' => false,
                'action' => $action,
                'message' => '不支持的第三方登录动作',
                'data' => [],
            ],
        };
    }

    /**
     * 「检测」按钮的落点：确认凭据齐全且聚合服务可达。
     *
     * 只验证到「配置完整 + 服务返回了合法 JSON」为止：没有真实用户授权时
     * 无法验证 appid/appkey 是否被服务端认可，这一点如实写进结果，不假装验过。
     *
     * @return array<string, mixed>
     */
    public function healthCheck(): array
    {
        try {
            $credentials = $this->credentials();
        } catch (BusinessException $exception) {
            return [
                'success' => false,
                'action' => 'social.health',
                'message' => $exception->getMessage(),
                'data' => [],
            ];
        }

        if ($this->enabledChannels() === []) {
            return [
                'success' => false,
                'action' => 'social.health',
                'message' => '未勾选任何登录方式',
                'data' => [],
            ];
        }

        try {
            // 用一个不存在的平台类型探测：服务端会回业务错误，但只要能解析出
            // JSON 就说明地址可达、返回格式符合预期。
            $response = Http::timeout(self::TIMEOUT_SECONDS)->acceptJson()->get(
                $credentials['base'].'/connect.php',
                [
                    'act' => 'login',
                    'appid' => $credentials['appid'],
                    'appkey' => $credentials['appkey'],
                    'type' => '__turaidc_probe__',
                    'redirect_uri' => 'https://example.com/',
                ]
            );
        } catch (\Throwable $exception) {
            return [
                'success' => false,
                'action' => 'social.health',
                'message' => '无法连接聚合登录服务：'.$exception->getMessage(),
                'data' => [],
            ];
        }

        if (! $response->successful()) {
            return [
                'success' => false,
                'action' => 'social.health',
                'message' => '聚合登录服务返回 HTTP '.$response->status(),
                'data' => [],
            ];
        }

        return [
            'success' => true,
            'action' => 'social.health',
            'message' => '接口可达、配置齐全；AppID 与 AppKey 是否被服务端认可需真实授权一次才能确认',
            'data' => [
                'base' => $credentials['base'],
                'channels' => $this->enabledChannels(),
            ],
        ];
    }

    /**
     * 发一次聚合服务请求，统一处理网络错误与 code 语义。
     *
     * @param  array{appid: string, appkey: string, base: string}  $credentials
     * @param  array<string, string>  $params
     * @return array<string, mixed>
     *
     * @throws BusinessException
     */
    private function request(array $credentials, array $params): array
    {
        $url = $credentials['base'].'/connect.php';
        $query = array_merge([
            'appid' => $credentials['appid'],
            'appkey' => $credentials['appkey'],
        ], $params);

        try {
            $response = Http::timeout(self::TIMEOUT_SECONDS)
                ->acceptJson()
                ->get($url, $query);
        } catch (\Throwable $exception) {
            Log::warning('[social.rainbow] 聚合登录请求失败', [
                'act' => $params['act'] ?? '',
                'type' => $params['type'] ?? '',
                'message' => $exception->getMessage(),
            ]);

            throw new BusinessException('第三方登录服务暂时不可用，请稍后重试', 42200, 422);
        }

        if (! $response->successful()) {
            Log::warning('[social.rainbow] 聚合登录返回非 2xx', [
                'act' => $params['act'] ?? '',
                'status' => $response->status(),
            ]);

            throw new BusinessException('第三方登录服务返回异常，请稍后重试', 42200, 422);
        }

        $payload = $response->json();

        if (! is_array($payload)) {
            throw new BusinessException('第三方登录服务返回格式异常，请稍后重试', 42200, 422);
        }

        $code = $payload['code'] ?? null;

        // 注意整数与字符串 "0" 都可能出现，统一按字符串比较。
        if ((string) $code === '0') {
            return $payload;
        }

        if ((int) $code === self::CODE_INCOMPLETE) {
            // 用户中途放弃授权会走到这里，不是配置错误，文案要能引导重试。
            throw new BusinessException('你还没有完成第三方授权，请重试', 42200, 422);
        }

        $message = trim((string) ($payload['msg'] ?? ''));

        Log::warning('[social.rainbow] 聚合登录业务失败', [
            'act' => $params['act'] ?? '',
            'type' => $params['type'] ?? '',
            'code' => $code,
            'msg' => $message,
        ]);

        throw new BusinessException(
            $message !== '' ? '第三方登录失败：'.$message : '第三方登录失败，请重试',
            42200,
            422
        );
    }

    /**
     * 把 state 拼进回调地址。
     *
     * 聚合服务回跳时只保证带 type 与 code，所以 state 必须放在 redirect_uri 自己的
     * query 里。回调地址可能已有 query，这里正确合并而不是硬拼 '?'。
     */
    private function appendState(string $redirectUri, string $state): string
    {
        $separator = str_contains($redirectUri, '?') ? '&' : '?';

        return $redirectUri.$separator.'state='.rawurlencode($state);
    }

    /**
     * @throws BusinessException
     */
    private function assertChannel(string $channel): string
    {
        $normalized = strtolower(trim($channel));

        if (! isset(self::CHANNEL_LABELS[$normalized])) {
            throw new BusinessException('不支持的第三方登录方式', 42200, 422);
        }

        if (! in_array($normalized, $this->enabledChannels(), true)) {
            throw new BusinessException('该第三方登录方式未启用', 42200, 422);
        }

        return $normalized;
    }
}
