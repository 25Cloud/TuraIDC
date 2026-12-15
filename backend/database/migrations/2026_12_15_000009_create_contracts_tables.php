<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 合同模板与合同实例。
 *
 * 背景：企业客户采购必须签合同（盖章的书面文件），此前系统完全没有这块能力，
 * 企业客户只能线下用 Word 处理，合同与账单/服务在系统里毫无关联。
 *
 * 两张表的分工：
 * - `contract_templates`：可复用的合同正文模板，用占位符（{{user_name}} 等）渲染；
 * - `contracts`：具体一份合同，存渲染后的**正文快照**。
 *
 * 为什么合同存正文快照而不是只存模板 ID + 变量：
 * 模板后续被改动或删除，已签合同的正文必须保持原样——否则签过的合同内容会"变"，
 * 法律上完全不可接受。这与发票存抬头快照是同一个道理。
 *
 * 只新增表，不动既有结构（MySQL 5.7.44 / 8.x 双兼容）。
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('contract_templates')) {
            Schema::create('contract_templates', function (Blueprint $table): void {
                $table->id();

                $table->string('name', 150)->comment('模板名称');
                // 正文用 longText：合同动辄数千字，text（64KB）可能不够
                $table->longText('content')->comment('合同正文模板，支持 {{占位符}}');
                $table->string('description', 255)->default('')->comment('模板说明');

                $table->boolean('enabled')->default(true)->comment('是否启用');

                $table->timestamps();
                $table->softDeletes();

                $table->index(['enabled', 'id'], 'contract_templates_enabled_idx');
            });
        }

        if (! Schema::hasTable('contracts')) {
            Schema::create('contracts', function (Blueprint $table): void {
                $table->id();

                $table->string('contract_no', 32)->comment('合同编号，对外展示');
                $table->unsignedBigInteger('user_id')->comment('签约用户ID');
                $table->unsignedBigInteger('template_id')->nullable()->comment('来源模板ID（模板可能被删，仅追溯用）');

                $table->string('title', 200)->comment('合同标题');
                // 正文快照：模板后续变更不影响已签合同，法律上必须
                $table->longText('content')->comment('渲染后的合同正文快照');

                $table->decimal('amount', 12, 2)->default(0)->comment('合同金额（可为 0，表示框架协议）');
                $table->string('currency', 3)->default('CNY');

                $table->string('status', 20)->default('draft')
                    ->comment('状态：draft（草稿）/ pending（待签署）/ signed（已签署）/ archived（已归档）/ voided（已作废）');

                // 签署信息：线上签署与线下盖章都要留痕
                $table->string('sign_method', 20)->default('offline')->comment('签署方式：offline（线下盖章）/ online（线上确认）');
                $table->string('signed_file_path', 255)->default('')->comment('已签合同扫描件路径');
                $table->timestamp('signed_at')->nullable()->comment('签署时间');
                $table->string('signed_by', 100)->default('')->comment('签署人姓名（对方）');
                $table->unsignedBigInteger('admin_signed_by')->nullable()->comment('本方确认的管理员ID');

                $table->timestamp('effective_at')->nullable()->comment('生效日期');
                $table->timestamp('expires_at')->nullable()->comment('到期日期');

                $table->string('remark', 255)->default('')->comment('备注');
                $table->string('void_reason', 255)->default('')->comment('作废原因');
                $table->timestamp('voided_at')->nullable()->comment('作废时间');

                $table->timestamps();
                $table->softDeletes();

                $table->unique('contract_no', 'contracts_no_unique');
                $table->index(['user_id', 'status'], 'contracts_user_status_idx');
                $table->index(['status', 'created_at'], 'contracts_status_created_idx');
            });
        }
    }

    /**
     * 回滚只删表：本功能尚未上线，无存量数据需保护。
     */
    public function down(): void
    {
        Schema::dropIfExists('contracts');
        Schema::dropIfExists('contract_templates');
    }
};
