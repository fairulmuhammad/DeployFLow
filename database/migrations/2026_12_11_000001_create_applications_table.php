<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Required by docs/DATA-MODEL.md §6 composite tenant FK. `id` is already
        // unique, so adding `(organization_id, id)` cannot conflict with existing rows.
        Schema::table('repositories', function (Blueprint $table): void {
            $table->unique(['organization_id', 'id'], 'repositories_organization_id_id_unique');
        });

        Schema::create('applications', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->uuid('repository_id');
            $table->string('name', 120);
            $table->string('slug', 80);
            $table->text('description')->nullable();
            $table->string('framework', 40)->nullable();
            $table->jsonb('build_configuration')->default('{}');
            $table->string('health_check_path', 255)->default('/health');
            $table->unsignedInteger('health_check_port')->nullable();
            $table->foreignUuid('created_by')->constrained('users')->restrictOnDelete();
            $table->timestampTz('created_at')->nullable();
            $table->timestampTz('updated_at')->nullable();
            $table->timestampTz('archived_at')->nullable();

            $table->unique(['organization_id', 'slug']);
            $table->unique(['organization_id', 'id']);
            $table->index('repository_id');

            $table->foreign(['organization_id', 'repository_id'])
                ->references(['organization_id', 'id'])
                ->on('repositories')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('applications');

        Schema::table('repositories', function (Blueprint $table): void {
            $table->dropUnique('repositories_organization_id_id_unique');
        });
    }
};
