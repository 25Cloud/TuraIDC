<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\Auth\MessageRateLimitService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * 未绑定短信/邮件插件时的频控回落。
 *
 * 背景（并发/防刷审计 R7）：插件配置缺失时 getConfig() 曾整体返回 enabled=false，
 * 多维频控（同一目标 1 分钟 1 次 / 1 小时 5 次 / 1 天 10 次）全部短路，
 * 只剩路由级 3/min/IP——插件没配成为刷短信/刷邮件的空门。
 * 这里验证「插件缺位时回落到代码内置默认阈值」。
 */
class MessageRateLimitFallbackTest extends TestCase
{
    public function test_rate_limit_still_applies_when_channel_plugin_is_missing(): void
    {
        $existingBindings = $this->removeAllBindings('sms');
        Cache::flush();

        try {
            $target = '13900002222';
            $service = app(MessageRateLimitService::class);

            $this->assertTrue(
                $service->check('sms', $target, '198.51.100.10')['ok'],
                '首次发送不应被拦',
            );
            $service->hit('sms', $target, '198.51.100.10');

            $blocked = $service->check('sms', $target, '198.51.100.11');
            $this->assertFalse($blocked['ok'], '插件未绑定时同一目标仍应被内置默认阈值拦下');
        } finally {
            foreach ($existingBindings as $binding) {
                DB::table('integration_plugin_bindings')->insert($binding);
            }
            Cache::flush();
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function removeAllBindings(string $domain): array
    {
        if (! Schema::hasTable('integration_plugin_bindings') || ! Schema::hasTable('integration_plugins')) {
            return [];
        }

        $pluginIds = DB::table('integration_plugins')->where('domain', $domain)->pluck('id')->all();
        if ($pluginIds === []) {
            return [];
        }

        $rows = DB::table('integration_plugin_bindings')
            ->whereIn('plugin_id', $pluginIds)
            ->get()
            ->map(fn ($row) => (array) $row)
            ->all();

        DB::table('integration_plugin_bindings')->whereIn('plugin_id', $pluginIds)->delete();

        return $rows;
    }
}
