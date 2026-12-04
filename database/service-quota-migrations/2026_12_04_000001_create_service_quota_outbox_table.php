<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $table = config('keloola-quota.outbox.table', 'service_quota_outbox');
        $schema = Schema::connection(config('keloola-quota.outbox.connection'));
        $schema->create($table, function (Blueprint $t) use ($table) {
            $suffix = substr(hash('sha256', $table), 0, 8);
            $t->uuid('id');
            // Register this command before the self-reference; fluent column indexes are appended later.
            $t->primary('id');
            $t->char('idempotency_key', 64)->unique('sq_outbox_key_'.$suffix);
            $t->char('fingerprint', 64);
            $t->json('report');
            $t->uuid('depends_on')->nullable();
            $t->string('state', 16)->default('pending');
            $t->unsignedInteger('attempts')->default(0);
            $t->timestamp('available_at');
            $t->uuid('claim_token')->nullable();
            $t->timestamp('claim_until')->nullable();
            $t->string('last_error', 64)->nullable();
            $t->timestamp('delivered_at')->nullable();
            $t->timestamps();
            $t->index(['state', 'available_at'], 'sq_outbox_due_'.$suffix);
            $t->index('claim_until', 'sq_outbox_claim_'.$suffix);
            $t->foreign('depends_on', 'sq_outbox_parent_'.$suffix)->references('id')->on($table)->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::connection(config('keloola-quota.outbox.connection'))
            ->dropIfExists(config('keloola-quota.outbox.table', 'service_quota_outbox'));
    }
};
