<?php

declare(strict_types=1);

namespace Tests\Feature\OpenApi;

use App\Exceptions\BusinessException;
use App\Models\AdminUser;
use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use App\Services\Admin\Rbac\PermissionCatalogService;
use App\Services\OpenApi\Documentation\OpenApiDocumentationService;
use App\Support\AdminPermissions;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * 开发者平台文档快照 + 五语言 SDK：草稿隔离、发布/回滚、权限与路由安全字符。
 */
final class OpenApiDocumentationPlatformTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        Setting::setValues('open_api', ['enabled' => '1']);
    }

    public function test_sync_command_populates_draft_but_public_endpoints_stay_404_until_publish(): void
    {
        $this->artisan('openapi:sync-docs', ['--dry-run' => true])->assertSuccessful();
        $this->artisan('openapi:sync-docs')->assertSuccessful();

        $state = app(OpenApiDocumentationService::class)->state();
        $this->assertGreaterThan(30, count($state['operations']));
        $this->assertGreaterThanOrEqual(1, $state['revision']);
        $paths = array_column($state['operations'], 'path');
        $this->assertContains('/api/v2/open/products/{product}/quotes', $paths);
        $this->assertContains('/api/v2/open/batches/power', $paths);
        $this->assertNotContains('/api/v2/open/products/changes', $paths);
        $this->assertContains('/api/v2/open/services/{service}/snapshot-policies', $paths);
        $this->assertContains('/api/v2/open/services/{service}/security-groups', $paths);
        $this->assertContains('/api/v2/open/webhooks/events', $paths);

        $this->getJson('/api/v2/site/api-docs/openapi.json')->assertNotFound();
        $this->getJson('/api/v2/site/api-docs/catalog')->assertNotFound();
    }

    public function test_admin_permissions_publish_filtering_public_read_etag_and_rollback(): void
    {
        $viewAdmin = $this->createAdmin([AdminPermissions::OPEN_API_DOCS_VIEW]);
        $editAdmin = $this->createAdmin([AdminPermissions::OPEN_API_DOCS_EDIT]);
        $publishAdmin = $this->createAdmin([
            AdminPermissions::OPEN_API_DOCS_VIEW,
            AdminPermissions::OPEN_API_DOCS_EDIT,
            AdminPermissions::OPEN_API_DOCS_PUBLISH,
        ]);

        $this->getJson('/api/v2/admin/open-api/docs')->assertUnauthorized();
        Sanctum::actingAs($viewAdmin);
        $this->getJson('/api/v2/admin/open-api/docs')->assertOk()
            ->assertJsonPath('data.catalog', null)
            ->assertJsonPath('data.revision', 0);
        $this->postJson('/api/v2/admin/open-api/docs/sync')->assertForbidden();

        Sanctum::actingAs($editAdmin);
        $this->getJson('/api/v2/admin/open-api/docs')->assertOk();
        $scan = $this->getJson('/api/v2/admin/open-api/docs/scan')->assertOk();
        $this->assertSame($scan->json('data.routes'), $scan->json('data.counts.new'));
        $synced = $this->postJson('/api/v2/admin/open-api/docs/sync')->assertOk();
        $revision = (int) $synced->json('data.revision');
        $this->assertGreaterThan(0, (int) $synced->json('data.inserted'));
        $this->postJson('/api/v2/admin/open-api/docs/publish', [
            'revision' => $revision,
            'reason' => 'no publish permission',
        ])->assertForbidden();

        $state = $this->getJson('/api/v2/admin/open-api/docs')->assertOk()->json('data');
        $quotes = collect($state['operations'])->firstWhere('path', '/api/v2/open/products/{product}/quotes');
        $balance = collect($state['operations'])->firstWhere('path', '/api/v2/open/balance');
        $this->assertNotNull($quotes);
        $this->assertNotNull($balance);

        $edit = $this->putJson("/api/v2/admin/open-api/docs/operations/{$quotes['id']}", [
            'revision' => $revision,
            'summary' => '自定义单件报价',
            'description' => '仅用于发布测试的公开说明',
            'visibility' => 'visible',
        ])->assertOk();
        $revision = (int) $edit->json('data.revision');
        $hidden = $this->putJson("/api/v2/admin/open-api/docs/operations/{$balance['id']}", [
            'revision' => $revision,
            'summary' => '隐藏的余额接口',
            'description' => '不应公开',
            'visibility' => 'hidden',
        ])->assertOk();
        $revision = (int) $hidden->json('data.revision');
        $this->assertGreaterThan(0, $revision);

        // 草稿修改未发布：公开端仍是 404。
        $this->getJson('/api/v2/site/api-docs/openapi.json')->assertNotFound();

        Sanctum::actingAs($publishAdmin);
        $first = $this->postJson('/api/v2/admin/open-api/docs/publish', [
            'revision' => $revision,
            'reason' => '首次发布',
        ])->assertOk()
            ->assertJsonPath('data.release_no', 1);
        $release1 = (int) $first->json('data.release_id');

        $specResponse = $this->getJson('/api/v2/site/api-docs/openapi.json')->assertOk()
            ->assertHeader('X-API-Docs-Release', '1');
        $etag = (string) $specResponse->headers->get('ETag');
        $this->assertNotSame('', $etag);
        $spec = $specResponse->json();
        $this->assertSame('3.1.0', $spec['openapi']);
        $this->assertSame('自定义单件报价', $spec['paths']['/api/v2/open/products/{product}/quotes']['get']['summary']);
        $this->assertArrayNotHasKey('/api/v2/open/balance', $spec['paths']);
        $specText = (string) $specResponse->getContent();
        foreach (['source_hash', 'sync_state', 'draft_body', 'visibility', 'draft_revision', 'published_by'] as $internal) {
            $this->assertStringNotContainsString($internal, $specText);
        }
        $this->assertStringNotContainsString('/products/changes', $specText);

        $catalog = $this->getJson('/api/v2/site/api-docs/catalog')->assertOk();
        $this->assertStringContainsString('自定义单件报价', (string) $catalog->getContent());
        $this->assertStringNotContainsString('/api/v2/open/balance', (string) $catalog->getContent());
        $this->assertStringNotContainsString('draft_body', (string) $catalog->getContent());
        $en = $this->getJson('/api/v2/site/api-docs/en/catalog')->assertOk();
        $this->assertStringContainsString('Products', (string) $en->getContent());
        $this->getJson('/api/v2/site/api-docs/catalog?locale=fr')->assertUnprocessable();

        $this->withHeaders(['If-None-Match' => $etag])->getJson('/api/v2/site/api-docs/openapi.json')->assertStatus(304);
        $this->flushHeaders();

        $this->getJson('/api/v2/admin/open-api/docs/releases')->assertOk()
            ->assertJsonPath('data.list.0.is_current', true)
            ->assertJsonPath('data.list.0.release_no', 1);
        $this->getJson("/api/v2/admin/open-api/docs/releases/{$release1}")->assertOk()
            ->assertJsonPath('data.release_id', $release1);

        // v2 发布：改草稿并发布，公开端切到 v2。
        $draft = app(OpenApiDocumentationService::class)->state();
        $revision = (int) $draft['revision'];
        $edit2 = $this->putJson("/api/v2/admin/open-api/docs/operations/{$quotes['id']}", [
            'revision' => $revision,
            'summary' => '自定义单件报价 v2',
            'description' => '第二版说明',
            'visibility' => 'visible',
        ])->assertOk();
        $revision = (int) $edit2->json('data.revision');
        $second = $this->postJson('/api/v2/admin/open-api/docs/publish', [
            'revision' => $revision,
            'reason' => '第二版',
        ])->assertOk()->assertJsonPath('data.release_no', 2);
        $release2 = (int) $second->json('data.release_id');
        $this->getJson('/api/v2/site/api-docs/openapi.json')->assertOk()
            ->assertHeader('X-API-Docs-Release', '2')
            ->assertJsonPath('paths./api/v2/open/products/{product}/quotes.get.summary', '自定义单件报价 v2');

        $this->postJson('/api/v2/admin/open-api/docs/rollback', [
            'release_id' => $release1,
            'reason' => '回滚到首版',
        ])->assertOk()->assertJsonPath('data.release_no', 1);
        $this->getJson('/api/v2/site/api-docs/openapi.json')->assertOk()
            ->assertHeader('X-API-Docs-Release', '1')
            ->assertJsonPath('paths./api/v2/open/products/{product}/quotes.get.summary', '自定义单件报价');
        $this->postJson('/api/v2/admin/open-api/docs/rollback', ['release_id' => $release1])->assertStatus(409);
        $this->assertDatabaseHas('operation_logs', [
            'action' => 'openapi.docs.publish',
            'module' => 'open_api_docs',
            'subject_id' => $release2,
        ]);
        $this->assertDatabaseHas('operation_logs', [
            'action' => 'openapi.docs.rollback',
            'module' => 'open_api_docs',
            'subject_id' => $release1,
        ]);

        // 回滚后继续编辑草稿但不发布：公开仍是 release1。
        $draft = app(OpenApiDocumentationService::class)->state();
        $edit3 = $this->putJson("/api/v2/admin/open-api/docs/operations/{$quotes['id']}", [
            'revision' => (int) $draft['revision'],
            'summary' => '未发布的 v3 草稿',
            'description' => '永远不应公开',
            'visibility' => 'visible',
        ])->assertOk();
        $this->assertGreaterThan(0, (int) $edit3->json('data.revision'));
        $this->getJson('/api/v2/site/api-docs/openapi.json')->assertOk()
            ->assertHeader('X-API-Docs-Release', '1')
            ->assertJsonPath('paths./api/v2/open/products/{product}/quotes.get.summary', '自定义单件报价');

        // 权限依赖登记：edit/publish 隐含 view，且权限目录包含三个独立码。
        $this->assertContains(AdminPermissions::OPEN_API_DOCS_VIEW, AdminPermissions::impliedPermissions(AdminPermissions::OPEN_API_DOCS_EDIT));
        $this->assertContains(AdminPermissions::OPEN_API_DOCS_VIEW, AdminPermissions::impliedPermissions(AdminPermissions::OPEN_API_DOCS_PUBLISH));
        $keys = app(PermissionCatalogService::class)->validKeys();
        $this->assertContains(AdminPermissions::OPEN_API_DOCS_VIEW, $keys);
        $this->assertContains(AdminPermissions::OPEN_API_DOCS_EDIT, $keys);
        $this->assertContains(AdminPermissions::OPEN_API_DOCS_PUBLISH, $keys);
    }

    public function test_sdk_builds_five_languages_from_published_snapshot_only(): void
    {
        $docs = app(OpenApiDocumentationService::class);
        $sync = $docs->syncDraft();
        $state = $docs->state();
        $balance = collect($state['operations'])->firstWhere('path', '/api/v2/open/balance');
        $this->assertNotNull($balance);
        $edit = $docs->editOperation((int) $balance['id'], [
            'summary' => '隐藏余额',
            'description' => '不进入 SDK',
            'visibility' => 'hidden',
        ], (int) $sync['revision']);
        $release = $docs->publish((int) $edit['revision'], 'SDK 发布', null);

        $user = $this->createUser();
        Sanctum::actingAs($user);
        $this->getJson('/api/v2/client/developer/sdk/python')->assertOk()
            ->assertJsonPath('data.release', (int) $release['release_no']);

        foreach (['python', 'php', 'node', 'go', 'java'] as $language) {
            $response = $this->getJson('/api/v2/client/developer/sdk/'.$language)->assertOk();
            $source = (string) $response->json('data.source');
            $this->assertNotSame('', $source);
            $this->assertSame(hash('sha256', $source), $response->json('data.sha256'));
            $this->assertStringContainsString('http://api.example.test', $source);
            $this->assertStringContainsString('open-get-products-product-quotes', $source);
            $this->assertStringNotContainsString('open-get-balance', $source);
            $this->assertStringNotContainsString('/api/v2/client', $source);
            $this->assertStringNotContainsString('/api/v2/admin', $source);
            $this->assertStringNotContainsString('secret_hash', $source);
            $this->assertStringNotContainsString('风尚', $source);
            if ($language === 'php') {
                try {
                    token_get_all($source, TOKEN_PARSE);
                    $this->assertTrue(true);
                } catch (\ParseError $error) {
                    $this->fail('SDK PHP 语法无效：'.$error->getMessage());
                }
            }
        }
        $this->getJson('/api/v2/client/developer/sdk/ruby')->assertNotFound();
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v2/client/developer/sdk/python')->assertUnauthorized();

        // 草稿改动不影响已发布 SDK：缓存/版本 hash 仍绑定旧 release。
        $state = $docs->state();
        $quotes = collect($state['operations'])->firstWhere('path', '/api/v2/open/products/{product}/quotes');
        $docs->editOperation((int) $quotes['id'], [
            'summary' => 'SDK 草稿标题',
            'description' => '草稿不应进入 SDK',
            'visibility' => 'visible',
        ], (int) $state['revision']);
        Sanctum::actingAs($user);
        $unchanged = $this->getJson('/api/v2/client/developer/sdk/python')->assertOk();
        $this->assertStringNotContainsString('SDK 草稿标题', (string) $unchanged->getContent());
    }

    public function test_route_action_change_and_missing_recovery_bump_draft_revision(): void
    {
        $docs = app(OpenApiDocumentationService::class);
        $uri = '/api/v2/open/review-action';
        $routeUri = 'api/v2/open/review-action';

        Route::get($routeUri, [ScannerActionOne::class, 'handle'])->middleware('api.key:products,read');
        $first = $docs->syncDraft();
        $this->assertGreaterThanOrEqual(1, $first['inserted']);
        $row = DB::table('api_doc_operations')->where('path', $uri)->first();
        $this->assertNotNull($row);
        $meta = json_decode((string) $row->source_meta, true);
        $this->assertSame(ScannerActionOne::class.'@handle', $meta['action'] ?? null);
        $hashOne = (string) $row->source_hash;

        // 同路径/同 scope/同 method 仅替换 controller@method：必须 detected changed 并递增 revision。
        Route::get($routeUri, [ScannerActionTwo::class, 'handle'])->middleware('api.key:products,read');
        $second = $docs->syncDraft();
        $this->assertGreaterThanOrEqual(1, $second['changed']);
        $this->assertGreaterThan((int) $first['revision'], (int) $second['revision']);
        $row = DB::table('api_doc_operations')->where('path', $uri)->first();
        $this->assertNotSame($hashOne, (string) $row->source_hash);
        $meta = json_decode((string) $row->source_meta, true);
        $this->assertSame(ScannerActionTwo::class.'@handle', $meta['action'] ?? null);

        // 路由消失（console 模式不进入公开文档扫描）：标 missing。
        Route::get($routeUri, [ScannerActionTwo::class, 'handle'])->middleware('api.key:products,read,console');
        $third = $docs->syncDraft();
        $this->assertGreaterThanOrEqual(1, $third['missing']);
        $this->assertGreaterThan((int) $second['revision'], (int) $third['revision']);
        $this->assertSame('missing', (string) DB::table('api_doc_operations')->where('path', $uri)->value('sync_state'));

        // 路由恢复：即使 source_hash 与 missing 前一致，也要计入 changed/dirty 并递增 revision。
        Route::get($routeUri, [ScannerActionTwo::class, 'handle'])->middleware('api.key:products,read');
        $recoveryPreview = $docs->scanPreview();
        $this->assertContains('open-get-review-action', $recoveryPreview['groups']['changed']);
        $fourth = $docs->syncDraft();
        $this->assertGreaterThanOrEqual(1, $fourth['changed']);
        $this->assertGreaterThan((int) $third['revision'], (int) $fourth['revision']);
        $this->assertSame('changed', (string) DB::table('api_doc_operations')->where('path', $uri)->value('sync_state'));

        // 用 missing 时的旧 revision 发布必须 409，不能用旧快照漏掉恢复操作。
        try {
            $docs->publish((int) $third['revision'], 'stale revision', null);
            $this->fail('missing 状态旧 revision 不应允许发布');
        } catch (BusinessException $exception) {
            $this->assertSame(40900, $exception->getErrorCode());
        }
        $release = $docs->publish((int) $fourth['revision'], 'recovered revision', null);
        $this->assertGreaterThan(0, (int) $release['release_id']);
        $spec = json_decode($docs->publishedSpec(), true, 128, JSON_THROW_ON_ERROR);
        $this->assertArrayHasKey($uri, $spec['paths']);
        $this->assertSame('open-get-review-action', $spec['paths'][$uri]['get']['operationId']);
    }

    public function test_service_accepts_explicit_release_for_consistent_snapshots(): void
    {
        $docs = app(OpenApiDocumentationService::class);
        $sync = $docs->syncDraft();
        $revision = (int) $sync['revision'];
        $state = $docs->state();
        $quotes = collect($state['operations'])->firstWhere('path', '/api/v2/open/products/{product}/quotes');
        $this->assertNotNull($quotes);
        $edit1 = $docs->editOperation((int) $quotes['id'], [
            'summary' => '显式版本 v1',
            'description' => 'v1 说明',
            'visibility' => 'visible',
        ], $revision);
        $release1 = $docs->publish((int) $edit1['revision'], '显式 release v1', null);
        $explicitRelease = $docs->currentRelease();

        $edit2 = $docs->editOperation((int) $quotes['id'], [
            'summary' => '显式版本 v2',
            'description' => 'v2 说明',
            'visibility' => 'visible',
        ], (int) $edit1['revision']);
        $release2 = $docs->publish((int) $edit2['revision'], '显式 release v2', null);
        $this->assertGreaterThan((int) $release1['release_no'], (int) $release2['release_no']);
        $this->assertNotSame((int) $explicitRelease->release_id, (int) $docs->currentRelease()->release_id);

        // 固定显式 release 后，即使当前已切到 v2，spec/catalog/operation 仍返回同一 v1 快照。
        $spec1 = json_decode($docs->publishedSpec($explicitRelease), true, 128, JSON_THROW_ON_ERROR);
        $this->assertSame('显式版本 v1', $spec1['paths']['/api/v2/open/products/{product}/quotes']['get']['summary']);
        $catalog1 = $docs->publishedCatalog('zh-CN', $explicitRelease);
        $this->assertSame((int) $release1['release_no'], (int) $catalog1['release']);
        $this->assertSame((string) $explicitRelease->checksum, (string) $catalog1['checksum']);
        $operation1 = $docs->publishedOperation('GET', '/api/v2/open/products/{product}/quotes', $explicitRelease);
        $this->assertSame('显式版本 v1', $operation1['summary'] ?? null);

        $spec2 = json_decode($docs->publishedSpec(), true, 128, JSON_THROW_ON_ERROR);
        $this->assertSame('显式版本 v2', $spec2['paths']['/api/v2/open/products/{product}/quotes']['get']['summary']);
    }

    public function test_admin_can_edit_category_and_operation_sort_with_optimistic_revision_and_publish_snapshot_only(): void
    {
        $admin = $this->createAdmin([
            AdminPermissions::OPEN_API_DOCS_VIEW,
            AdminPermissions::OPEN_API_DOCS_EDIT,
            AdminPermissions::OPEN_API_DOCS_PUBLISH,
        ]);
        Sanctum::actingAs($admin);
        $synced = $this->postJson('/api/v2/admin/open-api/docs/sync')->assertOk();
        $revision = (int) $synced->json('data.revision');
        $state = $this->getJson('/api/v2/admin/open-api/docs')->assertOk()->json('data');
        $quotes = collect($state['operations'])->firstWhere('path', '/api/v2/open/products/{product}/quotes');
        $this->assertNotNull($quotes);
        $originalSummary = (string) $quotes['draft_body']['summary'];

        $category = $this->putJson('/api/v2/admin/open-api/docs/categories/products', [
            'revision' => $revision,
            'labels' => [
                'zh-CN' => '商品目录',
                'en' => 'Product Catalog',
                'zh-TW' => '商品目錄',
            ],
            'sort_order' => 50,
            'enabled' => true,
        ])->assertOk()
            ->assertJsonPath('data.code', 'products')
            ->assertJsonPath('data.labels.en', 'Product Catalog')
            ->assertJsonPath('data.sort_order', 50)
            ->assertJsonPath('data.enabled', true);
        $revision = (int) $category->json('data.revision');
        $categoryId = (int) $category->json('data.id');

        // 旧 revision 竞争必须 409，不能覆盖分类/排序。
        $this->putJson('/api/v2/admin/open-api/docs/categories/products', [
            'revision' => (int) $synced->json('data.revision'),
            'sort_order' => 1,
        ])->assertStatus(409);

        // operation 只更新 sort_order 也必须支持，并保留原标题/说明。
        $sorted = $this->putJson("/api/v2/admin/open-api/docs/operations/{$quotes['id']}", [
            'revision' => $revision,
            'sort_order' => 500,
        ])->assertOk()
            ->assertJsonPath('data.sort_order', 500)
            ->assertJsonPath('data.draft_body.summary', $originalSummary);
        $revision = (int) $sorted->json('data.revision');
        $first = $this->postJson('/api/v2/admin/open-api/docs/publish', [
            'revision' => $revision,
            'reason' => '分类与排序发布',
        ])->assertOk()->assertJsonPath('data.release_no', 1);
        $release1 = (int) $first->json('data.release_id');

        $en = $this->getJson('/api/v2/site/api-docs/en/catalog')->assertOk();
        $productsEn = collect($en->json('categories'))->firstWhere('code', 'products');
        $this->assertNotNull($productsEn);
        $this->assertSame('Product Catalog', $productsEn['name']);
        $this->getJson('/api/v2/site/api-docs/openapi.json')->assertOk()
            ->assertHeader('X-API-Docs-Release', '1');
        $this->assertDatabaseHas('operation_logs', [
            'action' => 'openapi.docs.category.update',
            'module' => 'open_api_docs',
            'subject_id' => $categoryId,
        ]);

        // 草稿禁用分类但不发布：公开仍是 release1 的商品目录；发布后公开端才排除。
        $disabled = $this->putJson('/api/v2/admin/open-api/docs/categories/products', [
            'revision' => $revision,
            'enabled' => false,
        ])->assertOk()->assertJsonPath('data.enabled', false);
        $revision = (int) $disabled->json('data.revision');
        $this->getJson('/api/v2/site/api-docs/en/catalog')->assertOk();
        $this->assertContains('products', array_column($this->getJson('/api/v2/site/api-docs/en/catalog')->json('categories'), 'code'));
        $second = $this->postJson('/api/v2/admin/open-api/docs/publish', [
            'revision' => $revision,
            'reason' => '禁用商品分类发布',
        ])->assertOk()->assertJsonPath('data.release_no', 2);
        $release2 = (int) $second->json('data.release_id');
        $spec2 = $this->getJson('/api/v2/site/api-docs/openapi.json')->assertOk()->json();
        $this->assertArrayNotHasKey('/api/v2/open/products/{product}/quotes', $spec2['paths']);
        $categories2 = array_column($this->getJson('/api/v2/site/api-docs/en/catalog')->assertOk()->json('categories'), 'code');
        $this->assertNotContains('products', $categories2);

        $this->postJson('/api/v2/admin/open-api/docs/rollback', ['release_id' => $release1])->assertOk();
        $spec1 = $this->getJson('/api/v2/site/api-docs/openapi.json')->assertOk()->assertHeader('X-API-Docs-Release', '1')->json();
        $this->assertArrayHasKey('/api/v2/open/products/{product}/quotes', $spec1['paths']);
        $this->assertGreaterThan($release1, $release2);

        // 未登记语言不能污染分类 labels。
        $this->putJson('/api/v2/admin/open-api/docs/categories/products', [
            'revision' => $revision,
            'labels' => ['fr' => 'Produits'],
        ])->assertUnprocessable();
    }

    public function test_prune_docs_retains_published_history_and_only_cleans_expired_missing_draft(): void
    {
        $docs = app(OpenApiDocumentationService::class);
        $uri = '/api/v2/open/prune-review-action';
        $routeUri = 'api/v2/open/prune-review-action';
        Route::get($routeUri, [ScannerActionOne::class, 'handle'])->middleware('api.key:products,read');
        $synced = $docs->syncDraft();
        $release = $docs->publish((int) $synced['revision'], 'prune 发布保留', null);
        $releaseId = (int) $release['release_id'];

        Route::get($routeUri, [ScannerActionOne::class, 'handle'])->middleware('api.key:products,read,console');
        $missing = $docs->syncDraft();
        $missingRevision = (int) $missing['revision'];
        $this->assertGreaterThan(0, $missing['missing']);
        $this->assertSame(1, (int) DB::table('api_doc_releases')->where('id', $releaseId)->count());

        // 默认不传 --days：保留全部草稿/发布，并留下结构化审计日志。
        Log::spy();
        $this->artisan('openapi:prune-docs')->assertSuccessful();
        Log::shouldHaveReceived('info', function (string $message, array $context) use ($missingRevision): bool {
            return $message === 'open_api_docs.prune'
                && array_keys($context) === [
                    'trace_id', 'command', 'days', 'deleted', 'revision',
                    'releases_kept', 'releases_deleted', 'retain_all',
                ]
                && is_string($context['trace_id']) && preg_match('/\A[0-9a-f-]{36}\z/', $context['trace_id']) === 1
                && $context['command'] === 'openapi:prune-docs'
                && $context['days'] === 0
                && $context['deleted'] === 0
                && $context['revision'] === $missingRevision
                && $context['releases_kept'] === 1
                && $context['releases_deleted'] === 0
                && $context['retain_all'] === true;
        })->once();
        $this->assertSame(1, (int) DB::table('api_doc_operations')->where('path', $uri)->count());
        $this->assertSame(1, (int) DB::table('api_doc_releases')->where('id', $releaseId)->count());

        $this->travel(31 * 24)->hours();
        Log::spy();
        $this->artisan('openapi:prune-docs', ['--days' => 30])->assertSuccessful();
        $afterRevision = (int) DB::table('api_doc_catalogs')->where('api_version', 'v2')->value('draft_revision');
        Log::shouldHaveReceived('info', function (string $message, array $context) use ($afterRevision): bool {
            return $message === 'open_api_docs.prune'
                && array_keys($context) === [
                    'trace_id', 'command', 'days', 'deleted', 'revision',
                    'releases_kept', 'releases_deleted', 'retain_all',
                ]
                && is_string($context['trace_id']) && preg_match('/\A[0-9a-f-]{36}\z/', $context['trace_id']) === 1
                && $context['command'] === 'openapi:prune-docs'
                && $context['days'] === 30
                && $context['deleted'] === 1
                && $context['revision'] === $afterRevision
                && $context['releases_kept'] === 1
                && $context['releases_deleted'] === 0
                && $context['retain_all'] === false;
        })->once();
        $this->assertSame(0, (int) DB::table('api_doc_operations')->where('path', $uri)->count());
        $this->assertSame(1, (int) DB::table('api_doc_releases')->where('id', $releaseId)->count());
        $this->assertGreaterThan($missingRevision, $afterRevision);
        $spec = json_decode($docs->publishedSpec(), true, 128, JSON_THROW_ON_ERROR);
        $this->assertArrayHasKey($uri, $spec['paths']);
        $this->artisan('openapi:prune-docs', ['--days' => 'invalid'])->assertFailed();
    }

    private function createUser(): User
    {
        $suffix = bin2hex(random_bytes(5));

        return User::query()->create([
            'email' => "docs-user-{$suffix}@example.test",
            'password' => 'Temp@123456',
            'phone' => '13'.str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT),
            'status' => 1,
            'nickname' => 'Docs SDK User',
            'real_name' => '',
            'id_card' => '',
            'verification_status' => 0,
            'verification_message' => '',
            'verification_certify_id' => null,
            'member_level_id' => null,
            'total_sales_amount' => '0.00',
            'referrer_user_id' => null,
            'verified_at' => null,
        ]);
    }

    /**
     * @param  list<string>  $permissions
     */
    private function createAdmin(array $permissions): AdminUser
    {
        $name = 'docs-admin-'.bin2hex(random_bytes(4));
        $role = Role::query()->create([
            'name' => $name,
            'label' => $name,
            'permissions' => $permissions,
        ]);
        $admin = AdminUser::query()->create([
            'username' => $name,
            'password' => bin2hex(random_bytes(16)),
            'role_id' => (int) $role->id,
            'email' => $name.'@example.test',
            'status' => 1,
        ]);

        return $admin;
    }
}

final class ScannerActionOne
{
    public function handle(): void {}
}

final class ScannerActionTwo
{
    public function handle(): void {}
}
