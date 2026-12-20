<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Pulled forward for DF-018 per docs/DATA-MODEL.md §7. No
        // created_at/updated_at columns in the documented schema: lifecycle
        // timestamps are started_at/finished_at.
        Schema::create('deployment_steps', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('deployment_id')->constrained('deployments')->cascadeOnDelete();
            $table->string('name', 24);
            $table->smallInteger('attempt')->default(1);
            $table->string('status', 16);
            $table->timestampTz('started_at')->nullable();
            $table->timestampTz('finished_at')->nullable();
            $table->string('error_code', 48)->nullable();
            $table->jsonb('metadata')->default('{}');

            $table->unique(['deployment_id', 'name', 'attempt']);
            $table->index(['deployment_id', 'status']);
        });

        DB::statement(
            'ALTER TABLE deployment_steps ADD CONSTRAINT deployment_steps_name_check '
            ."CHECK (name IN ('clone','build','push','pull','deploy','health_check','activate','rollback'))"
        );

        DB::statement(
            'ALTER TABLE deployment_steps ADD CONSTRAINT deployment_steps_status_check '
            ."CHECK (status IN ('queued','running','succeeded','failed','skipped'))"
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('deployment_steps');
    }
};
