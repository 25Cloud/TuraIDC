<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('zjmf_local_vpc_networks', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            // 财务将上游编号保存为 unsigned int，并在失败重试时沿用。
            $table->unsignedInteger('id')->primary();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('data_center_id');
            $table->unsignedInteger('config_version');
            $table->string('name', 64);
            $table->char('identity', 64)->nullable();
            $table->timestamps();
            $table->index(['user_id', 'product_id']);
        });
    }

    public function down(): void
    {
        // 原版财务会保留网络编号，回滚代码时保留绑定。
    }
};
