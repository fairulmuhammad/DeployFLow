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
        // Substrate pulled forward from DF-021 per DATA-MODEL §8: worker_jobs
        // (DF-017) has a composite FK to deployments and the reaper must be
        // able to fail deployments. No lifecycle logic lives here yet.
        Schema::create('deployments', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->uuid('application_id');
            $table->uuid('environment_id');
            $table->foreignUuid('triggered_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('trigger_type', 16);
            $table->foreignUuid('source_event_id')->nullable()->constrained('github_webhook_events')->nullOnDelete();
            $table->uuid('rollback_of_deployment_id')->nullable();
            $table->string('commit_sha', 40);
            $table->string('branch', 255);
            $table->string('image_uri', 512)->nullable();
            $table->string('image_digest', 71)->nullable();
            $table->string('status', 24);
            $table->string('failure_code', 48)->nullable();
            $table->text('failure_reason')->nullable();
            $table->string('idempotency_key', 128)->nullable();
            $table->timestampTz('cancellation_requested_at')->nullable();
            $table->timestampTz('started_at')->nullable();
            $table->timestampTz('finished_at')->nullable();
            $table->timestampTz('created_at')->nullable();
            $table->timestampTz('updated_at')->nullable();

            $table->unique(['environment_id', 'id']);
            $table->unique(['organization_id', 'id']);
            $table->index(['application_id', 'created_at']);
            $table->index(['environment_id', 'status']);
            $table->index(['status', 'created_at']);
            $table->index('rollback_of_deployment_id');

            $table->foreign(['organization_id', 'application_id'])
                ->references(['organization_id', 'id'])
                ->on('applications')
                ->cascadeOnDelete();

            $table->foreign(['organization_id', 'environment_id'])
                ->references(['organization_id', 'id'])
                ->on('environments')
                ->cascadeOnDelete();
        });

        // Self-FK added after creation: Laravel's grammar otherwise emits it
        // before the primary-key index exists on PostgreSQL. Composite form
        // keeps rollback pointers inside the same organization.
        Schema::table('deployments', function (Blueprint $table): void {
            $table->foreign(['organization_id', 'rollback_of_deployment_id'])
                ->references(['organization_id', 'id'])
                ->on('deployments')
                ->nullOnDelete();
        });

        DB::statement(
            'CREATE UNIQUE INDEX deployments_environment_idempotency_key_unique '
            .'ON deployments (environment_id, idempotency_key) WHERE idempotency_key IS NOT NULL'
        );

        DB::statement(
            'ALTER TABLE deployments ADD CONSTRAINT deployments_rollback_trigger_check '
            ."CHECK (rollback_of_deployment_id IS NULL OR trigger_type = 'rollback')"
        );

        DB::statement(
            'ALTER TABLE deployments ADD CONSTRAINT deployments_finished_after_created_check '
            .'CHECK (finished_at IS NULL OR created_at IS NULL OR finished_at >= created_at)'
        );

        DB::statement(
            'ALTER TABLE deployments ADD CONSTRAINT deployments_commit_sha_format_check '
            ."CHECK (commit_sha ~ '^[0-9a-f]{40}$')"
        );

        DB::statement(
            'ALTER TABLE deployments ADD CONSTRAINT deployments_image_digest_format_check '
            ."CHECK (image_digest IS NULL OR image_digest ~ '^sha256:[0-9a-f]{64}$')"
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('deployments');
    }
};
