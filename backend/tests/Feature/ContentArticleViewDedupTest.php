<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\ContentArticle;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 内容阅读数去重。
 *
 * 背景：api.25y.cn 走腾讯 EdgeOne 加速，一次页面访问可能回源两次（边缘预热），
 * 后端直接 increment 会表现为「刷新一次阅读数 +2」。现在按「同 IP + UA」
 * 在 30 分钟内只计一次：刷新、CDN 双回源、浏览器预取都不再虚增，
 * 不同访客（不同 IP 或不同 UA）仍然各算一次。
 *
 * 不使用 RefreshDatabase（测试直连 idc，不可擦库），每个用例用唯一 slug 建行并在
 * tearDown 物理删除。
 */
class ContentArticleViewDedupTest extends TestCase
{
    private array $createdIds = [];

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
    }

    protected function tearDown(): void
    {
        if ($this->createdIds !== []) {
            DB::table('content_articles')->whereIn('id', $this->createdIds)->delete();
        }

        parent::tearDown();
    }

    public function test_same_visitor_refresh_does_not_inflate_view_count(): void
    {
        $article = $this->makePublishedArticle('view-dedup-same');

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])
            ->withHeaders(['User-Agent' => 'dedup-test-agent'])
            ->getJson('/api/v2/site/notices/'.$article->id)
            ->assertOk();

        // 同 IP + 同 UA 再刷一次：不应再次累加
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])
            ->withHeaders(['User-Agent' => 'dedup-test-agent'])
            ->getJson('/api/v2/site/notices/'.$article->id)
            ->assertOk();

        $this->assertSame(1, (int) $article->fresh()->view_count);
    }

    public function test_different_visitors_each_count_once(): void
    {
        $article = $this->makePublishedArticle('view-dedup-diff');

        $visitors = [
            ['203.0.113.11', 'agent-a'],
            ['203.0.113.12', 'agent-b'],
            // 同 IP 不同 UA 视为不同访客
            ['203.0.113.11', 'agent-c'],
        ];

        foreach ($visitors as [$ip, $agent]) {
            $this->withServerVariables(['REMOTE_ADDR' => $ip])
                ->withHeaders(['User-Agent' => $agent])
                ->getJson('/api/v2/site/notices/'.$article->id)
                ->assertOk();
        }

        $this->assertSame(3, (int) $article->fresh()->view_count);
    }

    public function test_help_article_shares_the_same_dedupe(): void
    {
        $article = $this->makePublishedArticle('view-dedup-help', ContentArticle::TYPE_HELP);

        foreach ([1, 2, 3] as $attempt) {
            $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.20'])
                ->withHeaders(['User-Agent' => 'dedup-help-agent'])
                ->getJson('/api/v2/site/help-articles/'.$article->id)
                ->assertOk();
        }

        $this->assertSame(1, (int) $article->fresh()->view_count);
    }

    private function makePublishedArticle(string $slug, string $type = ContentArticle::TYPE_NOTICE): ContentArticle
    {
        $article = ContentArticle::query()->forceCreate([
            'content_type' => $type,
            'category_id' => null,
            'title' => 'View dedup '.$slug,
            'slug' => $slug,
            'content' => 'content for '.$slug,
            'status' => ContentArticle::STATUS_PUBLISHED,
            'publish_at' => now()->subDay(),
            'is_pinned' => 0,
            'is_recommended' => 0,
            'sort_order' => 0,
            'view_count' => 0,
        ]);

        $this->createdIds[] = (int) $article->id;

        return $article;
    }
}
