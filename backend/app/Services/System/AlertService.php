<?php

declare(strict_types=1);

namespace App\Services\System;

use App\Constants\AlertChannel;
use App\Constants\AlertLevel;
use App\Constants\AlertScene;
use App\Contracts\Alerting\AlertChannelDriver;
use App\Models\AlertLog;
use App\Models\Setting;
use App\Services\System\Alerting\Channels\DingTalkChannel;
use App\Services\System\Alerting\Channels\FeishuChannel;
use App\Services\System\Alerting\Channels\WecomChannel;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * 运维告警分发器。
 *
 * 职责边界：
 * - 本类只做「编排」：场景开关判断 → 去重 → 分发到各通道 → 记账。
 * - 通道实现只管「把消息 POST 出去」（见 App\Contracts\Alerting\AlertChannelDriver）。
 * - 触发方（SupplierBalanceService、PaymentService 等）只管「什么时候该告警」。
 *
 * 三条硬约束：
 *
 * 1. **绝不抛异常**。告警是旁路能力，它挂在上游同步、支付回调、开通流程上，
 *    外抛会让这些主流程失败——为了发一条通知而搞挂一笔支付，代价完全不成比例。
 *    所有异常在 send() 内部吞掉并记日志 + 台账。
 *
 * 2. **必须去重**。上游余额不足如果每轮同步都触发，会把群刷爆，最后没人看告警。
 *    按场景 + 业务标识做时间窗去重，窗口由设置项控制。
 *
 * 3. **必须记账**。通道失败（地址过期、被限流、对方服务挂了）是常态，
 *    如果只写文件日志，没人会发现「告警链路本身已经坏了」。
 *    落 alert_logs 后管理端能查失败记录，这是告警系统自身的可观测性。
 */
class AlertService
{
    private const SETTING_GROUP = 'alert';

    /** 默认去重窗口（分钟） */
    private const DEFAULT_THROTTLE_MINUTES = 5;

    /** webhook 请求默认超时（秒） */
    private const DEFAULT_TIMEOUT_SECONDS = 10;

    /**
     * 通道驱动缓存：同一次请求内可能连发多条告警，避免重复 new。
     *
     * @var array<string, AlertChannelDriver|null>
     */
    private array $driverCache = [];

    /**
     * 发送一条告警。
     *
     * @param  string  $scene  场景标识，取值见 AlertScene
     * @param  string  $level  级别，取值见 AlertLevel
     * @param  string  $title  告警标题（会展示在群里，需自解释）
     * @param  array<string, mixed>  $context  附加上下文，**不得包含凭据/密钥**
     * @param  string  $dedupeKey  业务去重标识（如 supplier:12、order:345）。
     *                             相同 scene + dedupeKey 在窗口内只发一次。
     * @return bool 是否实际发出了至少一条（被去重或全部通道失败都返回 false）
     */
    public function send(
        string $scene,
        string $level,
        string $title,
        array $context = [],
        string $dedupeKey = ''
    ): bool {
        try {
            return $this->dispatch($scene, $level, $title, $context, $dedupeKey);
        } catch (Throwable $exception) {
            // 兜底：连记账都失败时也不能让调用方挂掉。
            Log::error('[告警] 分发过程异常，告警已丢弃', [
                'scene' => $scene,
                'title' => $title,
                'message' => $exception->getMessage(),
                'exception' => $exception::class,
            ]);

            return false;
        }
    }

    /**
     * 测试通道连通性。
     *
     * 与 send() 的区别：跳过总开关、场景开关与去重——用户点「发送测试」时
     * 就是想立刻验证通道是否可用，任何拦截都会让人误以为通道坏了。
     *
     * @param  string|null  $onlyChannel  只测指定通道；null 表示全部已配置通道
     * @return array<int, array{channel: string, channel_label: string, success: bool, error: string}>
     */
    public function testChannel(?string $onlyChannel = null): array
    {
        $results = [];
        $channels = $onlyChannel === null ? AlertChannel::all() : [$onlyChannel];

        foreach ($channels as $channel) {
            $driver = $this->resolveDriver($channel);
            if ($driver === null) {
                $results[] = [
                    'channel' => $channel,
                    'channel_label' => AlertChannel::label($channel),
                    'success' => false,
                    'error' => '未配置 webhook 地址',
                ];

                continue;
            }

            $outcome = $driver->send(
                AlertLevel::INFO,
                '告警通道连通性测试',
                [
                    '说明' => '如果你看到这条消息，说明该通道配置正确。',
                    '站点' => (string) config('app.name', 'TuraIDC'),
                ]
            );

            $results[] = [
                'channel' => $channel,
                'channel_label' => AlertChannel::label($channel),
                'success' => $outcome['success'],
                'error' => $outcome['error'],
            ];

            $this->recordLog(
                AlertScene::CHANNEL_TEST,
                AlertLevel::INFO,
                '告警通道连通性测试',
                $channel,
                $outcome['success'],
                $outcome['error'],
                Str::uuid()->toString()
            );
        }

        return $results;
    }

    /**
     * 当前告警配置快照，供管理端展示。
     *
     * 只回「是否已配置」，不回 webhook 原文——地址里带 key/access_token，
     * 等价于凭据。这与项目既有密钥展示纪律一致（插件配置、供应商 api_key 同理）。
     *
     * @return array<string, mixed>
     */
    public function configSnapshot(): array
    {
        $channels = [];
        foreach (AlertChannel::all() as $channel) {
            $channels[] = [
                'key' => $channel,
                'label' => AlertChannel::label($channel),
                'configured' => $this->webhookUrl($channel) !== '',
            ];
        }

        $scenes = [];
        foreach (AlertScene::SCENE_SWITCH_KEYS as $scene => $switchKey) {
            $scenes[] = [
                'key' => $scene,
                'label' => AlertScene::label($scene),
                'enabled' => $this->boolSetting($switchKey, false),
            ];
        }

        return [
            'enabled' => $this->boolSetting('enabled', false),
            'channels' => $channels,
            'scenes' => $scenes,
            'throttle_minutes' => $this->intSetting('throttle_minutes', self::DEFAULT_THROTTLE_MINUTES, 1, 1440),
        ];
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function dispatch(
        string $scene,
        string $level,
        string $title,
        array $context,
        string $dedupeKey
    ): bool {
        // 1. 总开关
        if (! $this->boolSetting('enabled', false)) {
            return false;
        }

        // 2. 场景开关（CHANNEL_TEST 不受约束）
        if (! $this->sceneEnabled($scene)) {
            return false;
        }

        // 3. 去重：同场景 + 同业务标识在窗口内只发一次
        if (! $this->acquireThrottle($scene, $dedupeKey)) {
            return false;
        }

        $groupKey = Str::uuid()->toString();
        $sentAny = false;

        // 4. 分发到所有已配置通道
        foreach (AlertChannel::all() as $channel) {
            $driver = $this->resolveDriver($channel);
            if ($driver === null) {
                continue;
            }

            $outcome = $driver->send($level, $title, $context);

            $this->recordLog(
                $scene,
                $level,
                $title,
                $channel,
                $outcome['success'],
                $outcome['error'],
                $groupKey,
                $context
            );

            $sentAny = $sentAny || $outcome['success'];
        }

        if (! $sentAny) {
            Log::warning('[告警] 所有通道均未发出', [
                'scene' => $scene,
                'title' => $title,
                'group_key' => $groupKey,
            ]);
        }

        return $sentAny;
    }

    /**
     * 时间窗去重。
     *
     * 用 Cache::add 的原子性而不是 get + put：并发场景下两个进程同时判断
     * 「窗口内没发过」会双发。add 只在键不存在时写入成功，天然互斥。
     *
     * 注意：去重键必须带 dedupeKey，否则同一场景下不同供应商/不同订单的告警
     * 会互相吞掉——「A 供应商余额不足」把「B 供应商余额不足」压掉是严重误导。
     */
    private function acquireThrottle(string $scene, string $dedupeKey): bool
    {
        $minutes = $this->intSetting('throttle_minutes', self::DEFAULT_THROTTLE_MINUTES, 1, 1440);
        $key = 'alert:throttle:'.$scene.':'.($dedupeKey === '' ? 'global' : $dedupeKey);

        try {
            return Cache::add($key, 1, now()->addMinutes($minutes));
        } catch (Throwable $exception) {
            // 缓存不可用时选择「放行」而不是「静默丢弃」：
            // 宁可重复告警，也不能因为 Redis 挂了就彻底收不到告警。
            Log::warning('[告警] 去重缓存不可用，本次直接放行', [
                'scene' => $scene,
                'message' => $exception->getMessage(),
            ]);

            return true;
        }
    }

    private function sceneEnabled(string $scene): bool
    {
        $switchKey = AlertScene::SCENE_SWITCH_KEYS[$scene] ?? null;
        if ($switchKey === null) {
            // 未登记开关的场景（如 CHANNEL_TEST）默认放行。
            return true;
        }

        return $this->boolSetting($switchKey, false);
    }

    private function resolveDriver(string $channel): ?AlertChannelDriver
    {
        if (array_key_exists($channel, $this->driverCache)) {
            return $this->driverCache[$channel];
        }

        $url = $this->webhookUrl($channel);
        if ($url === '') {
            $this->driverCache[$channel] = null;

            return null;
        }

        $timeout = $this->intSetting('timeout_seconds', self::DEFAULT_TIMEOUT_SECONDS, 3, 60);

        $driver = match ($channel) {
            AlertChannel::WECOM => new WecomChannel($url, $timeout),
            AlertChannel::DINGTALK => new DingTalkChannel(
                $url,
                $this->stringSetting('secret_dingtalk', ''),
                $timeout
            ),
            AlertChannel::FEISHU => new FeishuChannel(
                $url,
                $this->stringSetting('secret_feishu', ''),
                $timeout
            ),
            default => null,
        };

        $this->driverCache[$channel] = $driver;

        return $driver;
    }

    /**
     * 读取通道 webhook 地址。
     *
     * webhook URL 里带 key/access_token，属于凭据，走 Setting 的敏感键加密存储。
     * 见 App\Models\Setting::SENSITIVE_KEYS 登记。
     */
    private function webhookUrl(string $channel): string
    {
        $key = AlertChannel::URL_KEYS[$channel] ?? null;
        if ($key === null) {
            return '';
        }

        return $this->stringSetting($key, '');
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function recordLog(
        string $scene,
        string $level,
        string $title,
        string $channel,
        bool $success,
        string $error,
        string $groupKey,
        array $context = []
    ): void {
        try {
            AlertLog::query()->create([
                'scene' => $scene,
                'level' => $level,
                'title' => mb_substr($title, 0, 200),
                'context' => $context === [] ? null : $context,
                'channel' => $channel,
                'success' => $success,
                'error_message' => mb_substr($error, 0, 500),
                'group_key' => $groupKey,
            ]);
        } catch (Throwable $exception) {
            // 记账失败不能影响发送结果，只降级为文件日志。
            Log::warning('[告警] 台账写入失败', [
                'scene' => $scene,
                'channel' => $channel,
                'message' => $exception->getMessage(),
            ]);
        }
    }

    private function boolSetting(string $key, bool $default): bool
    {
        $value = Setting::getValue(self::SETTING_GROUP, $key, $default ? '1' : '0');

        return in_array($value, [true, 1, '1', 'true', 'on'], true);
    }

    private function intSetting(string $key, int $default, int $min, int $max): int
    {
        $value = Setting::getValue(self::SETTING_GROUP, $key, $default);
        $value = is_numeric($value) ? (int) $value : $default;

        return max($min, min($max, $value));
    }

    private function stringSetting(string $key, string $default): string
    {
        return trim((string) Setting::getValue(self::SETTING_GROUP, $key, $default));
    }
}
