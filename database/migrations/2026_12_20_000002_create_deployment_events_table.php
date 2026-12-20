<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // DF-021 per docs/DATA-MODEL.md §7 (deployment_events): append-only
        // UI timeline. created_at only, no updated_at. Tenancy is inherited
        // through deployment_id (like deployment_steps/deployment_logs), so
        // no organization_id column and no composite tenant FK target.
        Schema::create('deployment_events', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('deployment_id')->constrained('deployments')->cascadeOnDelete();
            $table->unsignedBigInteger('sequence');
            $table->string('type', 48);
            $table->text('message');
            $table->jsonb('metadata')->nullable(false)->default('{}');
            $table->timestampTz('created_at')->nullable(false);

            $table->unique(['deployment_id', 'sequence']);
            $table->index(['deployment_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('deployment_events');
    }
};
