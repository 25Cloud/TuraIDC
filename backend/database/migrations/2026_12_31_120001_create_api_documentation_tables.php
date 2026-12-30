<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 开放接口文档目录的草稿/分类/操作/发布版本表。
 *
 * 只新增表，不修改既有业务/审计表；MySQL 5.7 兼容（JSON + 普通索引，
 * 无窗口函数、无 CTE、无外键级联）。内容由真实 /api/v2/open 路由扫描维护，
 * 不导入 fork 私有 API 全集。
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('api_doc_catalogs')) {
            Schema::create('api_doc_catalogs', function (Blueprint $table): void {
                $table->id();
                $table->string('api_version', 32)->unique();
                $table->unsignedBigInteger('draft_revision')->default(1);
                $table->json('draft_meta');
                $table->json('draft_guides');
                $table->unsignedBigInteger('published_release_id')->nullable()->index();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('api_doc_categories')) {
            Schema::create('api_doc_categories', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('catalog_id');
                $table->string('code', 64)->charset('ascii')->collation('ascii_bin');
                $table->json('labels');
                $table->string('icon_key', 64)->nullable();
                $table->unsignedInteger('sort_order')->default(0);
                $table->boolean('enabled')->default(true);
                $table->timestamps();
                $table->unique(['catalog_id', 'code'], 'api_doc_categories_catalog_code_unique');
            });
        }

        if (! Schema::hasTable('api_doc_operations')) {
            Schema::create('api_doc_operations', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('catalog_id');
                $table->unsignedBigInteger('category_id')->nullable()->index();
                $table->string('operation_id', 191)->charset('ascii')->collation('ascii_bin');
                $table->string('method', 12)->charset('ascii')->collation('ascii_bin');
                $table->string('path', 512)->charset('ascii')->collation('ascii_bin');
                $table->string('scope', 100)->nullable();
                $table->char('source_hash', 64);
                $table->json('source_meta');
                $table->string('sync_state', 24);
                $table->json('draft_body');
                $table->string('visibility', 16)->default('visible');
                $table->unsignedInteger('sort_order')->default(0);
                $table->unsignedBigInteger('revision')->default(1);
                $table->timestamps();
                $table->unique(['catalog_id', 'operation_id'], 'api_doc_operations_catalog_operation_unique');
                $table->unique(['catalog_id', 'method', 'path'], 'api_doc_operations_catalog_method_path_unique');
                $table->index(['catalog_id', 'category_id', 'sort_order'], 'api_doc_operations_catalog_category_sort_idx');
            });
        }

        if (! Schema::hasTable('api_doc_releases')) {
            Schema::create('api_doc_releases', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('catalog_id');
                $table->unsignedBigInteger('release_no');
                $table->unsignedBigInteger('base_release_id')->nullable()->index();
                $table->json('snapshot');
                $table->char('checksum', 64);
                $table->unsignedBigInteger('published_by')->nullable();
                $table->timestamp('published_at')->useCurrent();
                $table->string('reason', 500);
                $table->unique(['catalog_id', 'release_no'], 'api_doc_releases_catalog_release_unique');
                $table->index(['catalog_id', 'id'], 'api_doc_releases_catalog_id_idx');
            });
        }
    }

    public function down(): void
    {
        // 迁移只新增不回滚：删除文档表会丢失草稿、发布快照和回滚历史。
    }
};
