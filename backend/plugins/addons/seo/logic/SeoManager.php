<?php

declare(strict_types=1);

namespace TuraIDC\Plugins\Addons\Seo\Logic;

use App\Services\Site\SeoRenderService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use TuraIDC\Plugins\Addons\Seo\Lib\IndexNowClient;

/**
 * SEO 插件的运行时逻辑：IndexNow 提交、状态查询、钥匙文件取值。
 *
 * 「提交哪些地址」始终由核心的 SeoRenderService 决定（sitemap 与主动提交共用一份
 * 真源），插件只负责挑时机、控配额、发请求。这样插件停用后 sitemap 依旧自洽，
 * 也不会出现「插件里另算一套地址、和 sitemap 对不上」。
 */
final class SeoManager
{
    public const ACTION_STATUS = 'seo.indexnow.status';

    public const ACTION_KEY = 'seo.indexnow.key';

    public const ACTION_SUBMIT = 'seo.indexnow.submit';

    /** 上次提交时间/结果，插件自己的运行状态 */
    public const CACHE_LAST_RUN = 'addons_seo_indexnow_last_run';

    /**
     * @param  array<string, mixed>  $request
     * @return array<string, mixed>
     */
    public function execute(array $request): array
    {
        $action = trim((string) ($request['action'] ?? ''));
        $config = is_array($request['config'] ?? null) ? $request['config'] : [];
        $payload = is_array($request['payload'] ?? null) ? $request['payload'] : [];

        return match ($action) {
            self::ACTION_KEY => $this->keyPayload($config),
            self::ACTION_STATUS => $this->statusPayload($config),
            self::ACTION_SUBMIT => $this->submit($config, $payload),
            'addon.metadata' => $this->metadata($config),
            default => [
                'success' => false,
                'action' => $action,
                'message' => '不支持的 SEO 动作',
                'data' => [],
            ],
        };
    }

    /**
     * 插件健康检查：配了密钥但钥匙文件取不到，是这里最能提前暴露的故障。
     *
     * @return array<string, mixed>
     */
    public function healthCheck(): array
    {
        return [
            'healthy' => true,
            // 健康检查只代表「插件本身能加载」；是否真的就绪取决于配置里的密钥与
            // 站点根 /indexnow-key.txt 是否返回同一串内容——那两件事在插件配置页与
            // 提交结果里看，不要在这里假装验证过。
            'message' => 'SEO 插件加载正常；就绪状态看配置页，钥匙文件地址 /indexnow-key.txt',
        ];
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    private function keyPayload(array $config): array
    {
        $client = new IndexNowClient($config);

        return [
            'success' => true,
            'action' => self::ACTION_KEY,
            'message' => '',
            'data' => [
                'key' => $client->key(),
                'key_location' => $client->keyLocation(),
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    private function statusPayload(array $config): array
    {
        $client = new IndexNowClient($config);
        $lastRun = Cache::get(self::CACHE_LAST_RUN);

        return [
            'success' => true,
            'action' => self::ACTION_STATUS,
            'message' => '',
            'data' => [
                'enabled' => $client->enabled(),
                'endpoint' => $client->endpoint(),
                'key_location' => $client->keyLocation(),
                'batch_size' => $client->batchSize(),
                'last_run' => is_array($lastRun) ? $lastRun : null,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $config
     * @param  array<string, mixed>  $payload  mode=all|recent；urls[] 可直接指定；since 可指定起点
     * @return array<string, mixed>
     */
    private function submit(array $config, array $payload): array
    {
        if (($config['enabled'] ?? true) === false) {
            return [
                'success' => false,
                'action' => self::ACTION_SUBMIT,
                'message' => '插件配置里已关闭主动提交',
                'data' => [],
            ];
        }

        $client = new IndexNowClient($config);
        if (! $client->enabled()) {
            return [
                'success' => false,
                'action' => self::ACTION_SUBMIT,
                'message' => '未配置密钥，无法提交（请在插件配置里填写 IndexNow 密钥）',
                'data' => [],
            ];
        }

        /** @var SeoRenderService $seo */
        $seo = app(SeoRenderService::class);
        $mode = trim((string) ($payload['mode'] ?? 'recent'));
        $explicit = is_array($payload['urls'] ?? null) ? array_values($payload['urls']) : [];

        if ($explicit !== []) {
            $urls = $explicit;
            $mode = 'explicit';
        } elseif ($mode === 'all') {
            $urls = $seo->indexableUrls();
        } else {
            $mode = 'recent';
            $since = $this->resolveSince($payload['since'] ?? null);
            $urls = $seo->recentlyChangedUrls($since);
            // 单次上限：增量模式按配置截断，避免商品批量改价时一次推几千条
            $max = max(1, (int) ($config['max_urls_per_run'] ?? 500));
            $urls = array_slice($urls, 0, $max);
        }

        if ($urls === []) {
            $summary = [
                'time' => now()->toDateTimeString(),
                'mode' => $mode,
                'submitted' => 0,
                'ok' => true,
                'message' => '没有需要提交的地址',
            ];
            Cache::forever(self::CACHE_LAST_RUN, $summary);

            return [
                'success' => true,
                'action' => self::ACTION_SUBMIT,
                'message' => '没有需要提交的地址',
                'data' => $summary,
            ];
        }

        $result = $client->submit($urls);

        $summary = [
            'time' => now()->toDateTimeString(),
            'mode' => $mode,
            'submitted' => (int) ($result['submitted'] ?? 0),
            'ok' => (bool) ($result['ok'] ?? false),
            'message' => (string) ($result['skipped'] ?? ''),
            'batches' => $result['batches'] ?? [],
        ];
        // 只有成功才推进增量水位线：失败（403 钥匙文件、429 限流）时若也推进，
        // 这批地址下次就再也不会被算进"最近变更"，等于永久丢掉。
        if ($summary['ok']) {
            Cache::forever(self::CACHE_LAST_RUN, $summary);
        }

        return [
            'success' => $summary['ok'],
            'action' => self::ACTION_SUBMIT,
            'message' => $summary['ok']
                ? '已提交 '.$summary['submitted'].' 条地址'
                : '提交失败：'.($summary['message'] !== '' ? $summary['message'] : '见批次状态'),
            'data' => $summary,
        ];
    }

    /**
     * 上次成功提交的时间作为增量起点；没有记录时回退 24 小时。
     */
    private function resolveSince(mixed $since): Carbon
    {
        if (is_string($since) && trim($since) !== '') {
            try {
                return Carbon::parse($since);
            } catch (\Throwable) {
                // 解析失败按默认窗口处理，不让一个坏参数打断整次提交
            }
        }

        $lastRun = Cache::get(self::CACHE_LAST_RUN);
        $lastTime = is_array($lastRun) ? (string) ($lastRun['time'] ?? '') : '';
        if ($lastTime !== '') {
            try {
                return Carbon::parse($lastTime);
            } catch (\Throwable) {
                // 同上
            }
        }

        return now()->subDay();
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    private function metadata(array $config): array
    {
        $client = new IndexNowClient($config);

        return [
            'success' => true,
            'action' => 'addon.metadata',
            'message' => '',
            'data' => [
                'name' => 'SEO 收录加速（IndexNow）',
                'actions' => [self::ACTION_SUBMIT, self::ACTION_STATUS, self::ACTION_KEY],
                'key_location' => $client->keyLocation(),
            ],
        ];
    }
}
