<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Durable, size-capped GitHub webhook event log (DF-010).
 *
 * `delivery_id` is GitHub `X-GitHub-Delivery`, globally unique. `organization_id`
 * is nullable because a signed event can concern an installation/repository we
 * cannot map to a tenant; nothing tenant-owned is written in that case.
 * `payload` is validated JSON; raw request bodies and signature headers are
 * never logged. Events for a tenant carry explicit `organization_id` (I-2).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('github_webhook_events', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('delivery_id', 64)->unique();
            $table->string('event_type', 64);
            $table->string('action', 64)->nullable();
            $table->foreignUuid('organization_id')->nullable()->constrained('organizations')->nullOnDelete();
            $table->bigInteger('installation_external_id')->nullable();
            $table->bigInteger('repository_external_id')->nullable();
            $table->jsonb('payload');
            $table->char('payload_sha256', 64);
            $table->string('status', 16);
            $table->text('error')->nullable();
            $table->timestampTz('received_at');
            $table->timestampTz('processed_at')->nullable();

            $table->index(['status', 'received_at']);
            $table->rawIndex(
                'organization_id, received_at DESC',
                'github_webhook_events_org_received_at_idx',
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('github_webhook_events');
    }
};
