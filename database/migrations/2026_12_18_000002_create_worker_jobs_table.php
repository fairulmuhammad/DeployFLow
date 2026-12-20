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
        Schema::create('worker_jobs', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->uuid('deployment_id');
            $table->foreignUuid('worker_id')->nullable()->constrained('workers')->nullOnDelete();
            $table->string('job_type', 16);
            $table->string('status', 16)->default('queued');
            $table->jsonb('payload');
            $table->smallInteger('attempts')->default(0);
            $table->smallInteger('max_attempts')->default(3);
            $table->timestampTz('available_at')->useCurrent();
            $table->timestampTz('lease_expires_at')->nullable();
            $table->uuid('lease_token')->nullable();
            $table->string('last_error_code', 48)->nullable();
            $table->timestampTz('created_at')->nullable();
            $table->timestampTz('updated_at')->nullable();

            $table->index(['status', 'available_at']);
            $table->index(['worker_id', 'status']);

            $table->foreign(['organization_id', 'deployment_id'])
                ->references(['organization_id', 'id'])
                ->on('deployments')
                ->cascadeOnDelete();
        });

        // Exactly one live lease per (deployment, job type): the backstop
        // behind the SKIP LOCKED claim (DATA-MODEL §8).
        DB::statement(
            'CREATE UNIQUE INDEX worker_jobs_one_live_lease_per_deployment_type '
            ."ON worker_jobs (deployment_id, job_type) WHERE status IN ('leased', 'running')"
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('worker_jobs');
    }
};
