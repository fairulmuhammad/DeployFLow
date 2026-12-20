<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // DF-020 per docs/DATA-MODEL.md §7 (deployment_logs): chunk index
        // only — content lives in object storage. Append-only: created_at
        // only, no updated_at. No organization_id column in the documented
        // table (tenant is reached via the deployment FK, like the
        // deployment_steps table), so no composite tenant FK target is
        // added here despite §1's denormalized-child convention.
        Schema::create('deployment_logs', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('deployment_id')->constrained('deployments')->cascadeOnDelete();
            $table->foreignUuid('step_id')->nullable()->constrained('deployment_steps')->nullOnDelete();
            $table->unsignedBigInteger('sequence');
            $table->string('storage_key', 512);
            $table->unsignedBigInteger('size_bytes');
            $table->timestampTz('created_at')->nullable(false);

            $table->unique('storage_key');
            $table->unique(['deployment_id', 'sequence']);
            $table->index(['deployment_id', 'step_id', 'sequence']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('deployment_logs');
    }
};
