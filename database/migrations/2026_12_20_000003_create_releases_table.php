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
        // DF-025 blue-green releases (DATA-MODEL §releases, ADR-009):
        // exactly one active release per environment, activated in the
        // same transaction that deactivates the previous release.
        Schema::create('releases', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->uuid('deployment_id');
            $table->uuid('environment_id');
            $table->string('image_uri', 512);
            $table->string('image_digest', 71);
            $table->string('slot', 8);
            $table->string('status', 16);
            $table->timestampTz('activated_at')->nullable();
            $table->timestampTz('deactivated_at')->nullable();
            $table->timestampTz('created_at')->nullable();
            $table->timestampTz('updated_at')->nullable();

            $table->unique('deployment_id');

            $table->foreign(['organization_id', 'deployment_id'])
                ->references(['organization_id', 'id'])
                ->on('deployments')
                ->restrictOnDelete();

            $table->foreign(['organization_id', 'environment_id'])
                ->references(['organization_id', 'id'])
                ->on('environments')
                ->cascadeOnDelete();
        });

        DB::statement(
            'CREATE INDEX releases_environment_id_created_at_desc '
            .'ON releases (environment_id, created_at DESC)'
        );

        DB::statement(
            'CREATE UNIQUE INDEX releases_one_active_per_environment '
            ."ON releases (environment_id) WHERE status = 'active'"
        );

        DB::statement(
            'ALTER TABLE releases ADD CONSTRAINT releases_image_digest_format_check '
            ."CHECK (image_digest ~ '^sha256:[0-9a-f]{64}$')"
        );

        DB::statement(
            'ALTER TABLE releases ADD CONSTRAINT releases_slot_check '
            ."CHECK (slot IN ('blue', 'green'))"
        );

        DB::statement(
            'ALTER TABLE releases ADD CONSTRAINT releases_status_check '
            ."CHECK (status IN ('active', 'inactive'))"
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('releases');
    }
};
