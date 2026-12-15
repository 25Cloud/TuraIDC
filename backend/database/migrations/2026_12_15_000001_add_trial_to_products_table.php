<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 商品试用能力。
 *
 * 四个列表达一件事：这个商品能不能先试用、试多久、试多少钱、每人限不限一次。
 * 试用期在服务上体现为 billing_cycle=ontrial + expires_at=now+trial_days，
 * 到期由既有的 ServiceLifecycleAutomationService 暂停/终止流程接管，
 * 不自动续费（Service::SUPPORTED_RENEW_BILLING_CYCLES 不含 ontrial）。
 *
 * 金额用 decimal(10,2) 与 pricing 口径一致；默认 0 表示免费试用，
 * 也可以填 1.00 这类象征性付费（走正常支付回调）。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table): void {
            $table->tinyInteger('trial_enabled')->default(0)->comment('是否提供试用 1=是');
            $table->integer('trial_days')->default(0)->comment('试用时长（天），<=0 视为不提供');
            $table->decimal('trial_price', 10, 2)->default(0)->comment('试用价，0=免费试用');
            $table->tinyInteger('trial_once_per_user')->default(1)->comment('每用户仅可试用一次 1=是');
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table): void {
            $table->dropColumn(['trial_enabled', 'trial_days', 'trial_price', 'trial_once_per_user']);
        });
    }
};
