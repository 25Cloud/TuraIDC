<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('service_upstream_deletion_evidence', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->bigIncrements('id');
            $table->unsignedBigInteger('service_id');
            $table->unsignedBigInteger('service_upstream_binding_id');
            $table->string('provider_key', 120);
            $table->unsignedBigInteger('supplier_id');
            $table->string('upstream_host_id', 120);
            $table->string('upstream_status', 40);
            $table->string('source', 40);
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamp('invalidated_at')->nullable();
            $table->string('invalidated_reason', 120)->nullable();
            $table->string('trace_id', 64)->nullable();
            $table->timestamps();

            $table->unique(
                ['service_upstream_binding_id', 'upstream_host_id'],
                'sud_evidence_binding_host_uniq'
            );
            $table->index(['service_id', 'invalidated_at'], 'sud_evidence_service_invalid_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('service_upstream_deletion_evidence');
    }
};
