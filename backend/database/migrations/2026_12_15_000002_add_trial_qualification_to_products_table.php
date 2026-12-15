<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 试用资格与时长口径，对齐魔方财务 `pay_type` 里的试用四项：
 *
 *   pay_ontrial_status     -> trial_enabled（已有）
 *   pay_ontrial_cycle      -> trial_days（已有，配合下面的 cycle_type）
 *   pay_ontrial_cycle_type -> trial_cycle_type（day / hour）
 *   pay_ontrial_num        -> trial_max_per_user（每人最多可持试用台数，0=不允许试用）
 *   pay_ontrial_num_rule   -> trial_num_rule（1=只统计已开通状态的服务，0=统计全部）
 *   pay_ontrial_condition  -> trial_conditions（["email","phone","wechat","realname"] 子集）
 *
 * 试用价的语义（pricing.ontrial）由已有的 trial_price 承载。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table): void {
            $table->string('trial_cycle_type', 8)->default('day')->comment('试用时长单位：day / hour');
            $table->integer('trial_max_per_user')->default(1)->comment('每人最多试用台数，0=不允许试用，-1=不限');
            $table->tinyInteger('trial_num_rule')->default(0)->comment('试用台数统计口径 1=只统计已开通服务 0=统计全部');
            $table->json('trial_conditions')->nullable()->comment('试用资格：email/phone/wechat/realname 的数组子集');
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table): void {
            $table->dropColumn(['trial_cycle_type', 'trial_max_per_user', 'trial_num_rule', 'trial_conditions']);
        });
    }
};
