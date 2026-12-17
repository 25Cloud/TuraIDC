<?php

declare(strict_types=1);

namespace App\Services\Automation;

use App\Models\Service;
use App\Models\Setting;
use App\Models\User;
use App\Services\Notification\UserNotificationService;
use App\Support\Money;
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

    /** 单轮最多发送的用户数：防止一次任务跑太久，也是触达配额 */
    private const BATCH_LIMIT = 500;

    /**
     * 单轮最多扫描的候选数。
     *
     * 必须显著大于 BATCH_LIMIT：去重命中的候选会被跳过，若扫描范围与发送配额
     * 相同，一旦前 500 条全在去重期内，这一轮就发出 0 条，第 501 个用户永远
     * 轮不到（下一轮又从头扫同一批）。
     *
     * 取 10 倍是折中：足够覆盖「大部分候选仍在去重期」的常见情况，
     * 又不会让单轮查询拉回过多行。
     */
    private const SCAN_LIMIT = 5000;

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
            // 用 disabled 而不是 skipped：调度器把 skipped 理解为「任务被跳过」
            // （通常是前置条件不满足、本次不执行），而这里的情况是
            // 「任务正常执行了，但业务开关关着，本轮无事可做」。
            // 混用会让定时任务面板长期显示"跳过"，掩盖真正的前置失败。
            return ['status' => 'disabled', 'reason' => 'config_disabled'];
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

        // 排除流失用户：超过 churn_days 未登录的人发也大概率不看。
        // 三个场景都要这道过滤——只在沉默场景做的话，
        // 「200 天没登录但服务即将到期」的用户仍会收到通知。
        $churnBefore = now()->subDays((int) $config['churn_days']);

        $services = Service::query()
            ->join('users', 'users.id', '=', 'services.user_id')
            ->select(['services.id', 'services.user_id', 'services.name', 'services.expires_at', 'services.status'])
            ->where('users.status', 1)
            // 从未登录过的（last_login_at 为 null）不排除：那是新注册用户
            ->where(function ($q) use ($churnBefore): void {
                $q->whereNull('users.last_login_at')->orWhere('users.last_login_at', '>', $churnBefore);
            })
            ->whereNotNull('services.expires_at')
            ->where('services.expires_at', '>', now())
            ->where('services.expires_at', '<=', $deadline)
            ->where('services.status', 1)
            ->orderBy('services.expires_at')
            ->limit(self::SCAN_LIMIT)
            ->get();

        foreach ($services as $service) {
            // 发够配额就停：扫描范围远大于配额，靠这里截断
            if ($count >= self::BATCH_LIMIT) {
                break;
            }

            $userId = (int) $service->user_id;

            // 去重命中时继续扫描后续候选，而不是 break——
            // 否则前 N 条都在去重期内就整轮发不出去。
            if (! $this->acquireDedupe('expiring', $userId, (int) $config['dedupe_days'])) {
                continue;
            }

            $days = (int) now()->diffInDays($service->expires_at, false);

            // optional 兜底：Service.expires_at 有 datetime cast，
            // 但查询只 select 了部分列，静态分析读不到 cast 声明。
            $expiresLabel = optional($service->expires_at)->format('Y-m-d') ?? '';

            $result = $this->notifications->deliver(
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

            // 只有真正写入才计数并占用去重窗口。
            // 写入失败时释放去重键：否则下一轮会被这条占位挡住，
            // 用户永远收不到提醒，而统计里还记了一次成功。
            if ($result['status'] !== UserNotificationService::DELIVERY_SENT) {
                $this->releaseDedupe('expiring', $userId);

                continue;
            }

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
        $churnBefore = now()->subDays((int) $config['churn_days']);
        $count = 0;

        $accounts = DB::table('user_accounts')
            ->join('users', 'users.id', '=', 'user_accounts.user_id')
            ->where('user_accounts.cash_balance', '>', 0)
            ->where('user_accounts.cash_balance', '<', $threshold)
            ->where('users.status', 1)
            // 同样排除流失用户：与到期场景保持一致的触达口径
            ->where(function ($q) use ($churnBefore): void {
                $q->whereNull('users.last_login_at')->orWhere('users.last_login_at', '>', $churnBefore);
            })
            ->select(['user_accounts.user_id', 'user_accounts.cash_balance'])
            ->limit(self::SCAN_LIMIT)
            ->get();

        foreach ($accounts as $account) {
            if ($count >= self::BATCH_LIMIT) {
                break;
            }

            $userId = (int) $account->user_id;

            if (! $this->acquireDedupe('low_balance', $userId, (int) $config['dedupe_days'])) {
                continue;
            }

            $result = $this->notifications->deliver(
                $userId,
                'balance_low_reminder',
                '账户余额不足提醒',
                sprintf('您的账户余额仅剩 ¥%s，建议及时充值以免影响自动续费与服务开通。',
                    // 走 Money::format 而不是 (float) 转换：余额是 decimal 字段，
                    // 转 float 会在极小金额（如 0.01）上出现表示误差
                    Money::format($account->cash_balance)
                ),
                '/client/recharge',
                [],
                false
            );

            // 同到期场景：失败不计数，并释放去重键让下一轮能重试
            if ($result['status'] !== UserNotificationService::DELIVERY_SENT) {
                $this->releaseDedupe('low_balance', $userId);

                continue;
            }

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
            ->limit(self::SCAN_LIMIT)
            ->get();

        foreach ($users as $user) {
            if ($count >= self::BATCH_LIMIT) {
                break;
            }

            $userId = (int) $user->id;

            if (! $this->acquireDedupe('inactive', $userId, (int) $config['dedupe_days'])) {
                continue;
            }

            // 取绝对值：Carbon 3 的 diffInDays 在「过去时间」上可能返回负数，
            // 直接格式化会输出「您已 -45 天未登录」。
            $days = (int) abs(now()->diffInDays($user->last_login_at, false));

            $result = $this->notifications->deliver(
                $userId,
                'inactive_recall',
                '好久不见',
                sprintf('您已 %d 天未登录，我们为您准备了最新的产品与优惠，欢迎回来看看。', $days),
                '/products',
                [],
                // 唤醒类属营销消息：尊重用户的通知偏好设置
                true
            );

            // 同前两个场景：失败不计数，并释放去重键
            if ($result['status'] !== UserNotificationService::DELIVERY_SENT) {
                $this->releaseDedupe('inactive', $userId);

                continue;
            }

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
     * 释放去重占位。
     *
     * 通知写入失败时调用：否则这一轮已经把去重键写进去，
     * 下一轮会被它挡住，用户永远收不到提醒，而统计里还记了一次成功。
     *
     * 只删除自己刚写的键，不做「先查后删」——中间没有并发窗口问题：
     * 同一用户同一场景在本轮是串行处理的。
     */
    private function releaseDedupe(string $scene, int $userId): void
    {
        try {
            Cache::forget('customer-care:'.$scene.':'.$userId);
        } catch (\Throwable) {
            // 释放失败不影响主流程：最坏结果是这一轮没发成、
            // 下一轮还要等去重窗口过期。比抛异常中断整批要好。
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
