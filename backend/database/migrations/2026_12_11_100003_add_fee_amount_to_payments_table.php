<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 支付记录补手续费与结算金额。
 *
 * 背景：此前 `payments` 只有 `amount`（订单应收），没有渠道实际扣的手续费，
 * 因此算不出净收入，也无法解释「应收 ≠ 渠道实际结算」的差额。
 *
 * 只新增列、不改既有列。解析不到手续费的记录留 NULL —— 不用费率反推，
 * 推算值会污染净利润口径。
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('payments', 'fee_amount')) {
            return;
        }

        Schema::table('payments', function (Blueprint $table): void {
            $table->decimal('fee_amount', 14, 2)->nullable()->after('amount')
                ->comment('渠道手续费，NULL=渠道未回传');
            $table->decimal('settled_amount', 14, 2)->nullable()->after('fee_amount')
                ->comment('渠道实际结算金额，NULL=渠道未回传');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('payments', 'fee_amount')) {
            return;
        }

        Schema::table('payments', function (Blueprint $table): void {
            $table->dropColumn(['fee_amount', 'settled_amount']);
        });
    }
};
