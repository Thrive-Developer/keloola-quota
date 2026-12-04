<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::connection(config('keloola-quota.outbox.connection'))->create('service_quota_operations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->char('operation_key', 64)->unique();
            $table->char('fingerprint', 64);
            $table->uuid('request_id')->index();
            $table->string('actor_reference', 128);
            $table->uuid('organization_id');
            $table->unsignedBigInteger('app_id');
            $table->string('service_code', 64);
            $table->string('metric_code', 64);
            $table->unsignedBigInteger('amount');
            $table->string('state', 16)->default('created');
            $table->uuid('execution_token')->nullable();
            $table->timestamp('claim_until')->nullable();
            $table->timestamp('execution_started_at')->nullable();
            $table->boolean('billable')->default(false);
            $table->json('result')->nullable();
            $table->char('result_hash', 64)->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->timestamp('uncertain_at')->nullable();
            $table->string('failure_kind', 32)->nullable();
            $table->uuid('result_outbox_id')->nullable();
            $table->uuid('uncertain_outbox_id')->nullable();
            $table->timestamps();
            $table->index(['state', 'claim_until'], 'sq_operation_recovery');
            $table->index(['organization_id', 'app_id'], 'sq_operation_scope');
        });
    }

    public function down(): void
    {
        Schema::connection(config('keloola-quota.outbox.connection'))->dropIfExists('service_quota_operations');
    }
};
