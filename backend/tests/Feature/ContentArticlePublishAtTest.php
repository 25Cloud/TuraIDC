<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\ContentArticle;
use App\Models\ContentCategory;
use App\Models\Role;
use App\Support\AdminPermissions;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * 内容发布时间的保留语义（站长反馈「配置的发布时间被改写」）。
 *
 * 钉住三条契约：
 * 1. 选「已发布」且填了发布时间 → 原样保留，早于当前时间也不改写
 *    （此前详情页展示层把 updated_at 排在最前，编辑一次正文发布时间就漂移；
 *    后端这一侧本就正确，这里用测试钉住，防止将来回归）；
 * 2. 选「已发布」但留空发布时间 → 落当前时间（resolvePublishAt 的兜底）；
 * 3. 展示层取 publish_at 而不是 updated_at 由 www 端
 *    content-and-catalog-experience.spec.ts 覆盖，此处不再重复。
 *
 * 不使用 RefreshDatabase（测试直连 idc，不可擦库），tearDown 物理清理。
 */
class ContentArticlePublishAtTest extends TestCase
{
    /** @var list<int> */
    private array $articleIds = [];

    /** @var list<int> */
    private array $categoryIds = [];

    protected function tearDown(): void
    {
        if ($this->articleIds !== []) {
            DB::table('content_articles')->whereIn('id', $this->articleIds)->delete();
        }

        if ($this->categoryIds !== []) {
            DB::table('content_categories')->whereIn('id', $this->categoryIds)->delete();
        }

        parent::tearDown();
    }

    public function test_configured_publish_at_is_kept_even_when_in_the_past(): void
    {
        // 早于当前时间两天的配置值：若后端把它改写成 now()，站长填的时间就白填了
        $configured = now()->subDays(2)->format('Y-m-d H:i:s');

        $this->actingAsContentManager();
        $response = $this->postJson('/api/v2/admin/content/articles', [
            ...$this->basePayload('publish-keep-past'),
            'status' => ContentArticle::STATUS_PUBLISHED,
            'publish_at' => $configured,
        ])->assertOk();

        $id = (int) $response->json('data.id');
        $this->articleIds[] = $id;

        $article = ContentArticle::query()->findOrFail($id);
        $this->assertSame(
            $configured,
            $article->publish_at?->format('Y-m-d H:i:s'),
            '已发布状态下配置的发布时间应原样保留，即使早于当前时间',
        );
    }

    public function test_blank_publish_at_falls_back_to_now_when_published(): void
    {
        $before = now()->subSecond();

        $this->actingAsContentManager();
        $response = $this->postJson('/api/v2/admin/content/articles', [
            ...$this->basePayload('publish-blank-now'),
            'status' => ContentArticle::STATUS_PUBLISHED,
            'publish_at' => null,
        ])->assertOk();

        $id = (int) $response->json('data.id');
        $this->articleIds[] = $id;

        $article = ContentArticle::query()->findOrFail($id);
        $this->assertNotNull($article->publish_at);
        $this->assertTrue(
            $article->publish_at->greaterThanOrEqualTo($before),
            '已发布但留空发布时间时应落当前时间',
        );
        $this->assertTrue($article->publish_at->lessThanOrEqualTo(now()->addSeconds(5)));
    }

    public function test_draft_keeps_configured_time_without_fallback(): void
    {
        $configured = now()->addDays(3)->format('Y-m-d H:i:s');

        $this->actingAsContentManager();
        $response = $this->postJson('/api/v2/admin/content/articles', [
            ...$this->basePayload('publish-draft-keep'),
            'status' => ContentArticle::STATUS_DRAFT,
            'publish_at' => $configured,
        ])->assertOk();

        $id = (int) $response->json('data.id');
        $this->articleIds[] = $id;

        $article = ContentArticle::query()->findOrFail($id);
        $this->assertSame(
            $configured,
            $article->publish_at?->format('Y-m-d H:i:s'),
            '草稿状态不应触碰发布时间（定时发布的语义）',
        );
    }

    private function actingAsContentManager(): void
    {
        $admin = AdminUser::query()->create([
            'username' => 'publish-at-'.bin2hex(random_bytes(4)),
            'password' => 'Temp@123456',
            'role_id' => Role::query()->create([
                'name' => 'publish-at-'.bin2hex(random_bytes(4)),
                'label' => 'Publish At',
                'permissions' => [AdminPermissions::CONTENT_MANAGE],
            ])->id,
            'nickname' => 'Publish At',
            'email' => 'publish-at-'.bin2hex(random_bytes(4)).'@example.com',
            'status' => 1,
        ]);

        Sanctum::actingAs($admin);
    }

    /**
     * @return array<string, mixed>
     */
    private function basePayload(string $slug): array
    {
        $categoryId = ContentCategory::query()->create([
            'content_type' => ContentArticle::TYPE_NOTICE,
            'name' => '发布时间测试分类 '.$slug,
            'slug' => 'publish-at-'.$slug,
            'sort_order' => 0,
        ])->id;
        $this->categoryIds[] = (int) $categoryId;

        return [
            'content_type' => ContentArticle::TYPE_NOTICE,
            'category_id' => $categoryId,
            'title' => '发布时间保留 '.$slug,
            'slug' => 'publish-at-'.$slug,
            'content' => '发布时间保留语义测试正文',
            'is_pinned' => 0,
            'is_recommended' => 0,
            'sort_order' => 0,
        ];
    }
}
