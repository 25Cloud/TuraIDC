<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('zjmf_local_control_requests', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->id();
            $table->unsignedBigInteger('service_id');
            $table->string('action', 24);
            $table->char('request_hash', 64)->unique();
            $table->char('intent_hash', 64);
            // 空回执包括提交中、断线以及进程退出。不能据此重发指令。
            $table->json('receipt')->nullable();
            $table->dateTime('created_at');
            $table->index(['service_id', 'id'], 'zjmf_control_service_latest');
        });
    }

    public function down(): void
    {
        // 已发送的控制请求不能随代码回退而丢失。
    }
};
