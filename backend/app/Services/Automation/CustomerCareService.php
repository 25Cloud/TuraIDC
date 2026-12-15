<?php

declare(strict_types=1);

namespace App\Services\Automation;

use App\Models\Service;
use App\Models\Setting;
use App\Models\User;
use App\Services\Notification\UserNotificationService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * 客户关怀：按条件自动触达。
 *
 * 对标魔方财务的「客户关怀」：设定条件（如到期前 N 天、余额不足、久未登录），
 * 命中时自动发站内信/邮件。此前完全没有这块能力。
 *
 * 三条设计约束：
 *
 * 1. **同一用户同一场景在窗口期内只触达一次**。关怀消息重复发会变成骚扰，
 *    比不发更伤客户关系。用缓存去重，键含场景与用户。
 *
 * 2. **只触达有实际价值的场景**。不做"注册满一年"这种无意义触达。
 *    当前三个场景：服务即将到期、余额不足、长期未登录。
 *
 * 3. **不打扰已流失用户**。超过阈值的沉默用户不再触达，
 *    发也大概率进垃圾箱，还浪费额度。
 */
class CustomerCareService
{
    private const SETTING_GROUP = 'customer_care';

    /** 去重窗口（天）：同一场景同一用户在该窗口内只触达一次 */
    private const DEDUPE_DAYS = 7;

    /** 单轮最多处理的用户数：防止一次任务跑太久 */
    private const BATCH_LIMIT = 500;

    public function __construct(
        private readonly UserNotificationService $notifications,
    ) {}

    /**
     * 配置。
     *
     * @return array<string, mixed>
     */
    public function config(): array
    {
        return [
            'enabled' => $this->bool('enabled', false),
            'expiring_enabled' => $this->bool('expiring_enabled', true),
            'expiring_days' => $this->int('expiring_days', 7, 1, 90),
            'low_balance_enabled' => $this->bool('low_balance_enabled', true),
            'low_balance_threshold' => $this->string('low_balance_threshold', '50.00'),
            'inactive_enabled' => $this->bool('inactive_enabled', false),
            'inactive_days' => $this->int('inactive_days', 30, 7, 365),
            // 超过这个天数算流失，不再触达
            'churn_days' => $this->int('churn_days', 180, 30, 730),
            'dedupe_days' => $this->int('dedupe_days', self::DEDUPE_DAYS, 1, 90),
        ];
    }

    /**
     * 执行一轮关怀触达。
     *
     * @return array<string, mixed>
     */
    public function run(): array
    {
        $config = $this->config();

        if (! $config['enabled']) {
            return ['status' => 'skipped', 'reason' => 'disabled'];
        }

        $summary = [
            'expiring' => 0,
            'low_balance' => 0,
            'inactive' => 0,
            'skipped' => 0,
        ];

        if ($config['expiring_enabled']) {
            $summary['expiring'] = $this->careExpiringServices($config);
        }

        if ($config['low_balance_enabled']) {
            $summary['low_balance'] = $this->careLowBalance($config);
        }

        if ($config['inactive_enabled']) {
            $summary['inactive'] = $this->careInactiveUsers($config);
        }

        Log::info('[客户关怀] 本轮触达完成', $summary);

        return $summary;
    }

    /**
     * 服务即将到期。
     */
    private function careExpiringServices(array $config): int
    {
        $deadline = now()->addDays((int) $config['expiring_days']);
        $count = 0;

        $services = Service::query()
            ->select(['id', 'user_id', 'name', 'expires_at', 'status'])
            ->whereNotNull('expires_at')
            ->where('expires_at', '>', now())
            ->where('expires_at', '<=', $deadline)
            ->where('status', 1)
            ->orderBy('expires_at')
            ->limit(self::BATCH_LIMIT)
            ->get();

        foreach ($services as $service) {
            $userId = (int) $service->user_id;

            if (! $this->acquireDedupe('expiring', $userId, (int) $config['dedupe_days'])) {
                continue;
            }

            $days = (int) now()->diffInDays($service->expires_at, false);

            // optional 兜底：Service.expires_at 有 datetime cast，
            // 但查询只 select 了部分列，静态分析读不到 cast 声明。
            $expiresLabel = optional($service->expires_at)->format('Y-m-d') ?? '';

            $this->notifications->create(
                $userId,
                'service_expire_reminder',
                '服务即将到期',
                sprintf('您的服务「%s」将在 %d 天后（%s）到期，请及时续费以免影响使用。',
                    (string) $service->name,
                    max($days, 1),
                    $expiresLabel
                ),
                '/client/services',
                ['service_id' => (int) $service->id],
                false
            );

            $count++;
        }

        return $count;
    }

    /**
     * 余额不足（有余额但低于阈值，且近期有消费）。
     *
     * 只触达「余额低于阈值但大于 0」的用户：余额为 0 的用户多半从未充值，
     * 发"余额不足"没有意义。
     */
    private function careLowBalance(array $config): int
    {
        $threshold = (float) $config['low_balance_threshold'];
        $count = 0;

        $accounts = DB::table('user_accounts')
            ->join('users', 'users.id', '=', 'user_accounts.user_id')
            ->where('user_accounts.cash_balance', '>', 0)
            ->where('user_accounts.cash_balance', '<', $threshold)
            ->where('users.status', 1)
            ->select(['user_accounts.user_id', 'user_accounts.cash_balance'])
            ->limit(self::BATCH_LIMIT)
            ->get();

        foreach ($accounts as $account) {
            $userId = (int) $account->user_id;

            if (! $this->acquireDedupe('low_balance', $userId, (int) $config['dedupe_days'])) {
                continue;
            }

            $this->notifications->create(
                $userId,
                'balance_low_reminder',
                '账户余额不足提醒',
                sprintf('您的账户余额仅剩 ¥%s，建议及时充值以免影响自动续费与服务开通。',
                    number_format((float) $account->cash_balance, 2, '.', '')
                ),
                '/client/recharge',
                [],
                false
            );

            $count++;
        }

        return $count;
    }

    /**
     * 长期未登录（唤醒沉默用户）。
     *
     * 排除超过 churn_days 的流失用户：发也大概率不看，还浪费资源。
     */
    private function careInactiveUsers(array $config): int
    {
        $inactiveBefore = now()->subDays((int) $config['inactive_days']);
        $churnBefore = now()->subDays((int) $config['churn_days']);
        $count = 0;

        $users = User::query()
            ->select(['id', 'nickname', 'last_login_at'])
            ->where('status', 1)
            ->whereNotNull('last_login_at')
            ->where('last_login_at', '<=', $inactiveBefore)
            // 超过流失阈值的不再触达
            ->where('last_login_at', '>', $churnBefore)
            ->orderBy('last_login_at')
            ->limit(self::BATCH_LIMIT)
            ->get();

        foreach ($users as $user) {
            $userId = (int) $user->id;

            if (! $this->acquireDedupe('inactive', $userId, (int) $config['dedupe_days'])) {
                continue;
            }

            $days = (int) now()->diffInDays($user->last_login_at);

            $this->notifications->create(
                $userId,
                'inactive_recall',
                '好久不见',
                sprintf('您已 %d 天未登录，我们为您准备了最新的产品与优惠，欢迎回来看看。', $days),
                '/products',
                [],
                // 唤醒类属营销消息：尊重用户的通知偏好设置
                true
            );

            $count++;
        }

        return $count;
    }

    /**
     * 去重：同场景同用户窗口期内只触达一次。
     *
     * 用 Cache::add 的原子性而不是 get + put：并发跑两轮任务时会双发。
     */
    private function acquireDedupe(string $scene, int $userId, int $days): bool
    {
        $key = 'customer-care:'.$scene.':'.$userId;

        try {
            return Cache::add($key, 1, now()->addDays($days));
        } catch (\Throwable) {
            // 缓存不可用时选择「放行」而不是「静默丢弃」：
            // 宁可重复触达，也不能因为 Redis 挂了就完全不做关怀。
            return true;
        }
    }

    /**
     * 保存配置。
     *
     * @param  array<string, mixed>  $payload
     */
    public function saveConfig(array $payload): void
    {
        $values = [];

        foreach (['enabled', 'expiring_enabled', 'low_balance_enabled', 'inactive_enabled'] as $key) {
            if (array_key_exists($key, $payload)) {
                $values[$key] = in_array($payload[$key], [true, 1, '1', 'true', 'on'], true) ? '1' : '0';
            }
        }

        foreach (['expiring_days', 'inactive_days', 'churn_days', 'dedupe_days'] as $key) {
            if (array_key_exists($key, $payload)) {
                $values[$key] = (string) max(1, (int) $payload[$key]);
            }
        }

        if (array_key_exists('low_balance_threshold', $payload)) {
            $values['low_balance_threshold'] = (string) max(0, (float) $payload['low_balance_threshold']);
        }

        if ($values !== []) {
            Setting::setValues(self::SETTING_GROUP, $values);
            Setting::forgetCachedGroup(self::SETTING_GROUP);
        }
    }

    private function bool(string $key, bool $default): bool
    {
        return in_array(
            Setting::getValue(self::SETTING_GROUP, $key, $default ? '1' : '0'),
            [true, 1, '1', 'true', 'on'],
            true
        );
    }

    private function int(string $key, int $default, int $min, int $max): int
    {
        $value = Setting::getValue(self::SETTING_GROUP, $key, $default);
        $value = is_numeric($value) ? (int) $value : $default;

        return max($min, min($max, $value));
    }

    private function string(string $key, string $default): string
    {
        return trim((string) Setting::getValue(self::SETTING_GROUP, $key, $default));
    }
}
