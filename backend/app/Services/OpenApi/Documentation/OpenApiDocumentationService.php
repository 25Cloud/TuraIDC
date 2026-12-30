<?php

declare(strict_types=1);

namespace App\Services\OpenApi\Documentation;

use App\Exceptions\BusinessException;
use App\Support\PublicUrl;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * OpenAPI 文档草稿、发布版本与公开读取。
 *
 * 只维护由真实 /api/v2/open 路由扫描得到的操作；草稿仅管理端可见，公开端
 * 永远只读取 published_release_id 指向的不可变 release 快照，不回退草稿。
 */
final class OpenApiDocumentationService
{
    public const API_VERSION = 'v2';

    public const LOCALES = ['zh-CN', 'en', 'zh-TW', 'zh-HK'];

    public function __construct(private readonly OpenApiRouteScanner $scanner) {}

    public function state(): array
    {
        $catalog = $this->catalogRow();
        if (! $catalog) {
            return [
                'catalog' => null,
                'revision' => 0,
                'categories' => [],
                'operations' => [],
                'published_release' => null,
            ];
        }
        $categoryRows = DB::table('api_doc_categories')
            ->where('catalog_id', (int) $catalog->id)
            ->orderBy('sort_order')->orderBy('id')->get();
        $categoryCodes = [];
        foreach ($categoryRows as $row) {
            $categoryCodes[(int) $row->id] = (string) $row->code;
        }
        $categories = $categoryRows->map(
            fn ($row): array => $this->presentCategory((object) $row) + ['id' => (int) $row->id]
        )->all();
        $operations = DB::table('api_doc_operations')
            ->where('catalog_id', (int) $catalog->id)
            ->orderBy('sort_order')->orderBy('id')->get()
            ->map(fn ($row): array => $this->presentOperation((object) $row, $categoryCodes))->all();

        return [
            'catalog' => [
                'api_version' => (string) $catalog->api_version,
                'meta' => $this->decode((string) $catalog->draft_meta),
            ],
            'revision' => (int) $catalog->draft_revision,
            'categories' => $categories,
            'operations' => $operations,
            'published_release' => $catalog->published_release_id
                ? $this->releaseSummaryById((int) $catalog->published_release_id)
                : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function scanPreview(): array
    {
        $scanned = $this->scanner->scan();
        $catalog = $this->catalogRow();
        $existing = [];
        if ($catalog) {
            foreach (DB::table('api_doc_operations')->where('catalog_id', (int) $catalog->id)->get() as $row) {
                $existing[(string) $row->operation_id] = (object) $row;
            }
        }
        $groups = ['new' => [], 'changed' => [], 'missing' => [], 'unchanged' => []];
        $seen = [];
        foreach ($scanned as $route) {
            $id = (string) $route['operation_id'];
            $seen[$id] = true;
            $row = $existing[$id] ?? null;
            if (! $row) {
                $groups['new'][] = $id;
            } elseif ((string) $row->source_hash !== (string) $route['source_hash']
                || (string) $row->sync_state === 'missing') {
                $groups['changed'][] = $id;
            } else {
                $groups['unchanged'][] = $id;
            }
        }
        foreach (array_keys($existing) as $id) {
            if (! isset($seen[$id])) {
                $groups['missing'][] = $id;
            }
        }
        foreach ($groups as &$ids) {
            sort($ids);
        }
        unset($ids);

        return [
            'revision' => $catalog ? (int) $catalog->draft_revision : 0,
            'routes' => count($scanned),
            'groups' => $groups,
            'counts' => array_map('count', $groups),
        ];
    }

    /**
     * 把当前路由扫描结果同步到草稿：新增/变更路由更新 source 字段，保留管理员
     * 已编辑的摘要、说明、可见性与分类；消失路由标 missing 并从后续发布排除。
     *
     * @return array<string, mixed>
     */
    public function syncDraft(): array
    {
        return DB::transaction(function (): array {
            $catalog = $this->lockOrCreateCatalog();
            $revision = (int) $catalog->draft_revision;
            $categoryIds = $this->ensureScanCategories((int) $catalog->id);
            $existing = [];
            foreach (DB::table('api_doc_operations')->where('catalog_id', (int) $catalog->id)->get() as $row) {
                $existing[(string) $row->operation_id] = (object) $row;
            }
            $inserted = $changed = $missingMarked = 0;
            $seen = [];
            foreach ($this->scanner->scan() as $route) {
                $id = (string) $route['operation_id'];
                $seen[$id] = true;
                $row = $existing[$id] ?? null;
                $categoryId = $categoryIds[(string) $route['category_code']] ?? null;
                if (! $row) {
                    DB::table('api_doc_operations')->insert([
                        'catalog_id' => (int) $catalog->id,
                        'category_id' => $categoryId,
                        'operation_id' => $id,
                        'method' => (string) $route['method'],
                        'path' => (string) $route['path'],
                        'scope' => $route['scope'],
                        'source_hash' => (string) $route['source_hash'],
                        'source_meta' => json_encode((array) $route['source_meta'], JSON_THROW_ON_ERROR),
                        'sync_state' => 'new',
                        'draft_body' => json_encode([
                            'summary' => (string) $route['summary'],
                            'description' => (string) $route['description'],
                        ], JSON_THROW_ON_ERROR),
                        // 路由本身已是公开 /api/v2/open；默认可见，管理员可按需隐藏。
                        'visibility' => 'visible',
                        'sort_order' => (int) $route['sort_order'],
                        'revision' => 1,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                    $inserted++;

                    continue;
                }
                if ((string) $row->source_hash !== (string) $route['source_hash']) {
                    DB::table('api_doc_operations')->where('id', (int) $row->id)->update([
                        'category_id' => $row->category_id ?: $categoryId,
                        'method' => (string) $route['method'],
                        'path' => (string) $route['path'],
                        'scope' => $route['scope'],
                        'source_hash' => (string) $route['source_hash'],
                        'source_meta' => json_encode((array) $route['source_meta'], JSON_THROW_ON_ERROR),
                        'sync_state' => 'changed',
                        'sort_order' => (int) $route['sort_order'],
                        'updated_at' => now(),
                    ]);
                    $changed++;
                } elseif ((string) $row->sync_state === 'missing') {
                    // 路由重新出现：即使 source_hash 未变，也必须视为草稿变更，
                    // 递增 revision 防止旧 revision 快照继续发布而遗漏恢复操作。
                    DB::table('api_doc_operations')->where('id', (int) $row->id)->update([
                        'category_id' => $row->category_id ?: $categoryId,
                        'sync_state' => 'changed',
                        'sort_order' => (int) $route['sort_order'],
                        'updated_at' => now(),
                    ]);
                    $changed++;
                } elseif ((string) $row->sync_state !== 'unchanged') {
                    DB::table('api_doc_operations')->where('id', (int) $row->id)->update([
                        'sync_state' => 'unchanged',
                        'updated_at' => now(),
                    ]);
                }
            }
            foreach ($existing as $id => $row) {
                if (! isset($seen[$id]) && (string) $row->sync_state !== 'missing') {
                    DB::table('api_doc_operations')->where('id', (int) $row->id)->update([
                        'sync_state' => 'missing',
                        'updated_at' => now(),
                    ]);
                    $missingMarked++;
                }
            }
            $dirty = $inserted + $changed + $missingMarked > 0;
            $newRevision = $dirty ? $revision + 1 : $revision;
            if ($dirty) {
                DB::table('api_doc_catalogs')->where('id', (int) $catalog->id)->update([
                    'draft_revision' => $newRevision,
                    'updated_at' => now(),
                ]);
            }

            return [
                'revision' => $newRevision,
                'inserted' => $inserted,
                'changed' => $changed,
                'missing' => $missingMarked,
                'total' => count($seen),
            ];
        });
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function editOperation(int $operationId, array $input, int $expectedRevision): array
    {
        return DB::transaction(function () use ($operationId, $input, $expectedRevision): array {
            $catalog = $this->lockCatalogOrFail();
            if ((int) $catalog->draft_revision !== $expectedRevision) {
                throw new BusinessException('文档草稿已被更新，请刷新后重试', 40900, 409);
            }
            $row = DB::table('api_doc_operations')
                ->where('id', $operationId)->where('catalog_id', (int) $catalog->id)->lockForUpdate()->first();
            if (! $row) {
                throw new BusinessException('文档操作不存在', 40400, 404);
            }
            $body = $this->decode((string) $row->draft_body);
            if (array_key_exists('summary', $input)) {
                $body['summary'] = trim((string) $input['summary']);
                if ($body['summary'] === '') {
                    throw new BusinessException('公开标题不能为空');
                }
            }
            if (trim((string) ($body['summary'] ?? '')) === '') {
                $body['summary'] = (string) $row->operation_id;
            }
            if (array_key_exists('description', $input)) {
                $body['description'] = trim((string) ($input['description'] ?? ''));
            }
            $visibility = (string) ($input['visibility'] ?? $row->visibility);
            if ($visibility === 'visible' && trim((string) ($body['description'] ?? '')) === '') {
                $body['description'] = (string) ($body['summary'] ?? $row->operation_id);
            }
            $update = [
                'draft_body' => json_encode($body, JSON_THROW_ON_ERROR),
                'visibility' => $visibility,
                'revision' => (int) $row->revision + 1,
                'updated_at' => now(),
            ];
            if (array_key_exists('sort_order', $input)) {
                $update['sort_order'] = (int) $input['sort_order'];
            }
            DB::table('api_doc_operations')->where('id', $operationId)->update($update);
            $newRevision = (int) $catalog->draft_revision + 1;
            DB::table('api_doc_catalogs')->where('id', (int) $catalog->id)->update([
                'draft_revision' => $newRevision,
                'updated_at' => now(),
            ]);

            $presented = $this->presentOperation(
                (object) DB::table('api_doc_operations')->where('id', $operationId)->first(),
                []
            );
            $presented['revision'] = $newRevision;

            return $presented;
        });
    }

    /**
     * 分类草稿编辑：多语 labels/enabled/sort_order，乐观 revision + 审计由控制器记录。
     * 只改草稿分类表，不触碰已发布 release 快照。
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function editCategory(string $code, array $input, int $expectedRevision): array
    {
        return DB::transaction(function () use ($code, $input, $expectedRevision): array {
            $catalog = $this->lockCatalogOrFail();
            if ((int) $catalog->draft_revision !== $expectedRevision) {
                throw new BusinessException('文档草稿已被更新，请刷新后重试', 40900, 409);
            }
            $row = DB::table('api_doc_categories')
                ->where('catalog_id', (int) $catalog->id)->where('code', $code)->lockForUpdate()->first();
            if (! $row) {
                throw new BusinessException('文档分类不存在', 40400, 404);
            }
            $labels = $this->decode((string) $row->labels);
            if (array_key_exists('labels', $input)) {
                if (! is_array($input['labels'])) {
                    throw new BusinessException('分类标签格式无效', 42200, 422);
                }
                foreach ($input['labels'] as $locale => $label) {
                    if (! in_array((string) $locale, self::LOCALES, true)) {
                        throw new BusinessException('不支持的分类语言', 42200, 422);
                    }
                    $value = trim((string) $label);
                    if ($value === '') {
                        throw new BusinessException('分类标签不能为空');
                    }
                    $labels[(string) $locale] = mb_substr($value, 0, 200);
                }
            }
            $enabled = array_key_exists('enabled', $input) ? (bool) $input['enabled'] : (bool) $row->enabled;
            $sortOrder = array_key_exists('sort_order', $input) ? (int) $input['sort_order'] : (int) $row->sort_order;
            DB::table('api_doc_categories')->where('id', (int) $row->id)->update([
                'labels' => json_encode($labels, JSON_THROW_ON_ERROR),
                'enabled' => $enabled ? 1 : 0,
                'sort_order' => $sortOrder,
                'updated_at' => now(),
            ]);
            $newRevision = (int) $catalog->draft_revision + 1;
            DB::table('api_doc_catalogs')->where('id', (int) $catalog->id)->update([
                'draft_revision' => $newRevision,
                'updated_at' => now(),
            ]);
            $presented = $this->presentCategory(
                (object) DB::table('api_doc_categories')->where('id', (int) $row->id)->first()
            );
            $presented['id'] = (int) $row->id;
            $presented['revision'] = $newRevision;

            return $presented;
        });
    }

    /**
     * 只清理超过保留期的 missing 草稿操作；发布版本/发布历史/快照永不删除。
     * days<=0 表示默认保留全部，不做任何写操作。
     *
     * @return array<string, mixed>
     */
    public function pruneMissingDrafts(int $days): array
    {
        $catalog = $this->catalogRow();
        $revision = $catalog ? (int) $catalog->draft_revision : 0;
        $releasesRetained = $catalog
            ? (int) DB::table('api_doc_releases')->where('catalog_id', (int) $catalog->id)->count()
            : 0;
        if ($days <= 0 || ! $catalog) {
            return [
                'days' => max($days, 0),
                'deleted' => 0,
                'revision' => $revision,
                'retain_all' => true,
                'releases_retained' => $releasesRetained,
            ];
        }

        return DB::transaction(function () use ($days): array {
            $catalog = $this->lockCatalogOrFail();
            $cutoff = now()->subDays($days);
            $deleted = (int) DB::table('api_doc_operations')
                ->where('catalog_id', (int) $catalog->id)
                ->where('sync_state', 'missing')
                ->where('updated_at', '<', $cutoff)
                ->delete();
            $revision = (int) $catalog->draft_revision;
            if ($deleted > 0) {
                $revision++;
                DB::table('api_doc_catalogs')->where('id', (int) $catalog->id)->update([
                    'draft_revision' => $revision,
                    'updated_at' => now(),
                ]);
            }
            $releasesRetained = (int) DB::table('api_doc_releases')
                ->where('catalog_id', (int) $catalog->id)->count();

            return [
                'days' => $days,
                'deleted' => $deleted,
                'revision' => $revision,
                'retain_all' => false,
                'cutoff' => $cutoff->toDateTimeString(),
                'releases_retained' => $releasesRetained,
                'releases_deleted' => 0,
            ];
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function publish(int $expectedRevision, string $reason, ?int $adminId = null): array
    {
        return DB::transaction(function () use ($expectedRevision, $reason, $adminId): array {
            $catalog = $this->lockCatalogOrFail();
            if ((int) $catalog->draft_revision !== $expectedRevision) {
                throw new BusinessException('文档草稿已被更新，请刷新后重试', 40900, 409);
            }
            $snapshot = $this->buildSnapshot($catalog);
            $json = json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $checksum = hash('sha256', $json);
            $releaseNo = (int) DB::table('api_doc_releases')->where('catalog_id', (int) $catalog->id)->max('release_no') + 1;
            $now = now();
            $releaseId = (int) DB::table('api_doc_releases')->insertGetId([
                'catalog_id' => (int) $catalog->id,
                'release_no' => $releaseNo,
                'base_release_id' => $catalog->published_release_id,
                'snapshot' => $json,
                'checksum' => $checksum,
                'published_by' => $adminId,
                'published_at' => $now,
                'reason' => trim($reason) !== '' ? mb_substr(trim($reason), 0, 500) : '发布 API 文档',
            ]);
            DB::table('api_doc_catalogs')->where('id', (int) $catalog->id)->update([
                'published_release_id' => $releaseId,
                'updated_at' => $now,
            ]);

            return $this->releaseSummaryById($releaseId) + ['snapshot_operations' => count($snapshot['operations'])];
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function rollback(int $releaseId, string $reason, ?int $adminId = null): array
    {
        return DB::transaction(function () use ($releaseId, $reason, $adminId): array {
            $catalog = $this->lockCatalogOrFail();
            $release = DB::table('api_doc_releases')
                ->where('id', $releaseId)->where('catalog_id', (int) $catalog->id)->first();
            if (! $release) {
                throw new BusinessException('文档发布版本不存在', 40400, 404);
            }
            if ((int) $catalog->published_release_id === $releaseId) {
                throw new BusinessException('目标版本已是当前发布版本', 40900, 409);
            }
            DB::table('api_doc_catalogs')->where('id', (int) $catalog->id)->update([
                'published_release_id' => $releaseId,
                'updated_at' => now(),
            ]);

            return $this->releaseSummaryById($releaseId) + [
                'rollback_reason' => mb_substr(trim($reason), 0, 500),
                'rolled_back_by' => $adminId,
            ];
        });
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function releases(): array
    {
        $catalog = $this->catalogRow();
        if (! $catalog) {
            return [];
        }

        return DB::table('api_doc_releases')
            ->where('catalog_id', (int) $catalog->id)
            ->orderByDesc('release_no')
            ->get(['id', 'catalog_id', 'release_no', 'base_release_id', 'checksum', 'published_by', 'published_at', 'reason'])
            ->map(fn ($row): array => $this->presentRelease((object) $row, $catalog))->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function releaseDetail(int $releaseId): array
    {
        $catalog = $this->catalogRow();
        $release = $catalog ? DB::table('api_doc_releases')
            ->where('id', $releaseId)->where('catalog_id', (int) $catalog->id)->first() : null;
        if (! $catalog || ! $release) {
            throw new BusinessException('文档发布版本不存在', 40400, 404);
        }

        return $this->presentRelease((object) $release, $catalog) + [
            'snapshot' => $this->snapshotForRelease((int) $release->id, (string) $release->checksum),
        ];
    }

    /**
     * 当前发布版本元数据；没有发布版本时抛出 404，草稿永远不公开。
     */
    public function currentRelease(): object
    {
        $release = DB::table('api_doc_catalogs as c')
            ->join('api_doc_releases as r', 'r.id', '=', 'c.published_release_id')
            ->where('c.api_version', self::API_VERSION)
            ->first([
                'c.id as catalog_id', 'r.id as release_id', 'r.release_no',
                'r.checksum', 'r.published_at', 'r.base_release_id', 'r.reason',
            ]);
        if (! $release) {
            throw new BusinessException('开放接口文档尚未发布', 40400, 404);
        }

        return $release;
    }

    /**
     * 已发布 OpenAPI 规范正文（仅公开 release 快照，不读取草稿）。
     */
    public function publishedSpec(?object $release = null): string
    {
        $release ??= $this->currentRelease();
        $snapshot = $this->snapshotOfRelease($release);
        $spec = $snapshot['spec'] ?? null;
        if (! is_array($spec)) {
            throw new BusinessException('文档发布版本不可用', 50300, 503);
        }
        $spec['info']['title'] = (string) ($snapshot['meta']['title'] ?? config('app.name').' 开放 API');

        return (string) json_encode($spec, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)."\n";
    }

    /**
     * 公开目录：仅 release 快照中已发布且可见的分类/操作，不含草稿/管理字段。
     *
     * @return array<string, mixed>
     */
    public function publishedCatalog(string $locale = 'zh-CN', ?object $release = null): array
    {
        if (! in_array($locale, self::LOCALES, true)) {
            throw new BusinessException('不支持的文档语言');
        }
        $release ??= $this->currentRelease();
        $snapshot = $this->snapshotOfRelease($release);
        $categories = [];
        foreach ((array) ($snapshot['categories'] ?? []) as $category) {
            $labels = is_array($category['labels'] ?? null) ? $category['labels'] : [];
            $categories[(string) $category['code']] = [
                'code' => (string) $category['code'],
                'name' => (string) ($labels[$locale] ?? $labels['en'] ?? $labels['zh-CN'] ?? $category['code']),
                'icon_key' => is_string($category['icon_key'] ?? null) ? $category['icon_key'] : null,
                'sort_order' => (int) ($category['sort_order'] ?? 0),
            ];
        }
        $grouped = [];
        foreach ((array) ($snapshot['operations'] ?? []) as $operation) {
            $code = (string) ($operation['category_code'] ?? 'general');
            if (! isset($categories[$code])) {
                continue;
            }
            $grouped[$code][] = [
                'operation_id' => (string) $operation['operation_id'],
                'method' => (string) $operation['method'],
                'path' => (string) $operation['path'],
                'scope' => $operation['scope'] ?? null,
                'summary' => (string) ($operation['summary'] ?? ''),
                'description' => (string) ($operation['description'] ?? ''),
            ];
        }
        $list = [];
        foreach ($categories as $code => $category) {
            if (! isset($grouped[$code])) {
                continue;
            }
            $list[] = $category + ['operations' => $grouped[$code]];
        }
        usort($list, static fn (array $a, array $b): int => $a['sort_order'] <=> $b['sort_order'] ?: strcmp($a['code'], $b['code']));

        return [
            'release' => (int) $release->release_no,
            'release_id' => (int) $release->release_id,
            'checksum' => (string) $release->checksum,
            'published_at' => (string) $release->published_at,
            'locale' => $locale,
            'categories' => $list,
            'operations_count' => array_sum(array_map(static fn (array $c): int => count($c['operations']), $list)),
        ];
    }

    /**
     * @return array<string, mixed>|null 公开 release 中的某个操作（供 DebugTicket 校验）
     */
    public function publishedOperation(string $method, string $path, ?object $release = null): ?array
    {
        $release ??= $this->currentRelease();
        $snapshot = $this->snapshotOfRelease($release);
        foreach ((array) ($snapshot['operations'] ?? []) as $operation) {
            if (strtoupper((string) ($operation['method'] ?? '')) === strtoupper($method)
                && (string) ($operation['path'] ?? '') === $path) {
                return $operation;
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    public function snapshotOfRelease(object $release): array
    {
        return $this->snapshotForRelease((int) $release->release_id, (string) $release->checksum);
    }

    /**
     * @return array<string, mixed>
     */
    private function buildSnapshot(object $catalog): array
    {
        $categoryRows = DB::table('api_doc_categories')
            ->where('catalog_id', (int) $catalog->id)->where('enabled', 1)
            ->orderBy('sort_order')->orderBy('id')->get();
        $categoryMap = [];
        foreach ($categoryRows as $row) {
            $categoryMap[(int) $row->id] = (object) $row;
        }
        $operations = [];
        $paths = [];
        $usedCategories = [];
        $visibleRows = DB::table('api_doc_operations')
            ->where('catalog_id', (int) $catalog->id)
            ->where('visibility', 'visible')
            ->where('sync_state', '!=', 'missing')
            ->orderBy('sort_order')->orderBy('id')->get();
        foreach ($visibleRows as $row) {
            $category = $categoryMap[(int) $row->category_id] ?? null;
            if (! $category) {
                continue;
            }
            $body = $this->decode((string) $row->draft_body);
            $summary = trim((string) ($body['summary'] ?? ''));
            $description = trim((string) ($body['description'] ?? ''));
            if ($summary === '') {
                $summary = (string) $row->operation_id;
            }
            $operation = [
                'operation_id' => (string) $row->operation_id,
                'method' => strtoupper((string) $row->method),
                'path' => (string) $row->path,
                'scope' => $row->scope,
                'category_code' => (string) $category->code,
                'summary' => $summary,
                'description' => $description,
                'sort_order' => (int) $row->sort_order,
            ];
            $operations[] = $operation;
            $usedCategories[(string) $category->code] = (object) $category;
            $method = strtolower((string) $row->method);
            $parameters = [];
            preg_match_all('/\{([A-Za-z0-9_]+)\}/', (string) $row->path, $matches);
            foreach (array_values(array_unique((array) $matches[1])) as $name) {
                $parameters[] = [
                    'name' => (string) $name,
                    'in' => 'path',
                    'required' => true,
                    'schema' => ['type' => 'string'],
                ];
            }
            $operationSpec = [
                'operationId' => (string) $row->operation_id,
                'summary' => $summary,
                'description' => $description,
                'tags' => [(string) $category->code],
                'x-scope' => $row->scope,
                'responses' => [
                    '200' => ['description' => '成功'],
                    '401' => ['description' => 'API 密钥缺失或无效'],
                    '403' => ['description' => '密钥 scope/归属或权限不足'],
                    '422' => ['description' => '请求参数校验失败'],
                    '429' => ['description' => '请求过于频繁'],
                ],
            ];
            if ($parameters !== []) {
                $operationSpec['parameters'] = $parameters;
            }
            $paths[(string) $row->path][$method] = $operationSpec;
        }
        if ($operations === []) {
            throw new BusinessException('至少需要一个可见的公开操作才能发布');
        }
        $categories = [];
        foreach ($usedCategories as $category) {
            $categories[] = $this->presentCategory($category);
        }
        usort($categories, static fn (array $a, array $b): int => $a['sort_order'] <=> $b['sort_order'] ?: strcmp($a['code'], $b['code']));
        $meta = $this->decode((string) $catalog->draft_meta);
        $title = trim((string) ($meta['title'] ?? '')) ?: config('app.name').' 开放 API';
        $meta['title'] = $title;
        $spec = [
            'openapi' => '3.1.0',
            'info' => [
                'title' => $title,
                'version' => '2.0.0',
                'description' => (string) ($meta['description'] ?? 'TuraIDC 开放接口 v2'),
            ],
            'servers' => [['url' => rtrim(PublicUrl::api(), '/')]],
            'tags' => array_map(static fn (array $category): array => [
                'name' => $category['code'],
                'description' => (string) ($category['labels']['zh-CN'] ?? $category['code']),
            ], $categories),
            'paths' => $paths,
            'components' => [
                'securitySchemes' => [
                    'OpenApiKey' => [
                        'type' => 'http',
                        'scheme' => 'bearer',
                        'bearerFormat' => 'API Key',
                        'description' => '在 Authorization 头提交 Bearer API 密钥；scope 见各操作的 x-scope。',
                    ],
                ],
            ],
            'security' => [['OpenApiKey' => []]],
        ];

        return [
            'meta' => ['title' => $title, 'description' => $spec['info']['description']],
            'categories' => $categories,
            'operations' => $operations,
            'spec' => $spec,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshotForRelease(int $releaseId, string $checksum): array
    {
        return $this->cached('api-docs:v2:snapshot:'.$releaseId.':'.$checksum, function () use ($releaseId): array {
            $snapshot = DB::table('api_doc_releases')->where('id', $releaseId)->value('snapshot');
            if (! is_string($snapshot) || $snapshot === '') {
                throw new BusinessException('文档发布版本不可用', 50300, 503);
            }
            $decoded = json_decode($snapshot, true, 128, JSON_THROW_ON_ERROR);
            if (! is_array($decoded)) {
                throw new BusinessException('文档发布版本不可用', 50300, 503);
            }

            return $decoded;
        });
    }

    /**
     * @template T
     *
     * @param  callable(): T  $loader
     * @return T
     */
    private function cached(string $key, callable $loader): mixed
    {
        try {
            $value = Cache::get($key);
            if ($value !== null) {
                return $value;
            }
        } catch (Throwable) {
            return $loader();
        }
        $value = $loader();
        try {
            Cache::put($key, $value, now()->addMinutes(10));
        } catch (Throwable) {
            // 缓存异常时直接使用已校验的 release 快照。
        }

        return $value;
    }

    /**
     * @return array<string, mixed>
     */
    private function presentOperation(object $row, array $categoryCodes): array
    {
        $categoryId = (int) ($row->category_id ?? 0);

        return [
            'id' => (int) $row->id,
            'operation_id' => (string) $row->operation_id,
            'method' => (string) $row->method,
            'path' => (string) $row->path,
            'scope' => $row->scope,
            'category_code' => $categoryCodes[$categoryId] ?? null,
            'sync_state' => (string) $row->sync_state,
            'visibility' => (string) $row->visibility,
            'draft_body' => $this->decode((string) $row->draft_body),
            'revision' => (int) $row->revision,
            'sort_order' => (int) $row->sort_order,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function presentCategory(object $row): array
    {
        return [
            'code' => (string) $row->code,
            'labels' => $this->decode((string) $row->labels),
            'icon_key' => $row->icon_key,
            'sort_order' => (int) $row->sort_order,
            'enabled' => (bool) $row->enabled,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function presentRelease(object $row, object $catalog): array
    {
        return [
            'release_id' => (int) $row->id,
            'release_no' => (int) $row->release_no,
            'base_release_id' => $row->base_release_id === null ? null : (int) $row->base_release_id,
            'checksum' => (string) $row->checksum,
            'published_by' => $row->published_by === null ? null : (int) $row->published_by,
            'published_at' => (string) $row->published_at,
            'reason' => (string) $row->reason,
            'is_current' => (int) ($catalog->published_release_id ?? 0) === (int) $row->id,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function releaseSummaryById(int $releaseId): array
    {
        $catalog = $this->catalogRow();
        if (! $catalog) {
            throw new BusinessException('文档发布版本不存在', 40400, 404);
        }
        $row = DB::table('api_doc_releases')
            ->where('id', $releaseId)->where('catalog_id', (int) $catalog->id)->first();
        if (! $row) {
            throw new BusinessException('文档发布版本不存在', 40400, 404);
        }

        return $this->presentRelease((object) $row, $catalog);
    }

    private function catalogRow(): ?object
    {
        $row = DB::table('api_doc_catalogs')->where('api_version', self::API_VERSION)->first();

        return $row ? (object) $row : null;
    }

    private function lockCatalogOrFail(): object
    {
        $row = DB::table('api_doc_catalogs')->where('api_version', self::API_VERSION)->lockForUpdate()->first();
        if (! $row) {
            throw new BusinessException('文档草稿尚未初始化，请先扫描同步');
        }

        return (object) $row;
    }

    private function lockOrCreateCatalog(): object
    {
        $row = DB::table('api_doc_catalogs')->where('api_version', self::API_VERSION)->lockForUpdate()->first();
        if (! $row) {
            $id = (int) DB::table('api_doc_catalogs')->insertGetId([
                'api_version' => self::API_VERSION,
                'draft_revision' => 1,
                'draft_meta' => json_encode([
                    'title' => config('app.name').' 开放 API',
                    'description' => 'TuraIDC 开放接口 v2',
                ], JSON_THROW_ON_ERROR),
                'draft_guides' => '{}',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $row = DB::table('api_doc_catalogs')->where('id', $id)->lockForUpdate()->first();
        }
        if (! $row) {
            throw new BusinessException('无法初始化文档草稿', 50300, 503);
        }

        return (object) $row;
    }

    /**
     * @return array<string, int> category code => id
     */
    private function ensureScanCategories(int $catalogId): array
    {
        $existing = [];
        foreach (DB::table('api_doc_categories')->where('catalog_id', $catalogId)->get() as $row) {
            $existing[(string) $row->code] = (int) $row->id;
        }
        foreach ($this->scanner->categoryLabels() as $code => $labels) {
            if (! isset($existing[$code])) {
                $existing[$code] = (int) DB::table('api_doc_categories')->insertGetId([
                    'catalog_id' => $catalogId,
                    'code' => $code,
                    'labels' => json_encode($labels, JSON_THROW_ON_ERROR),
                    'icon_key' => null,
                    'sort_order' => count($existing) + 1,
                    'enabled' => 1,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }

        return $existing;
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(string $json): array
    {
        try {
            $decoded = json_decode($json, true, 128, JSON_THROW_ON_ERROR);

            return is_array($decoded) ? $decoded : [];
        } catch (Throwable) {
            return [];
        }
    }
}
