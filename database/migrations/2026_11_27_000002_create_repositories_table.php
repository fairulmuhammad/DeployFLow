<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * GitHub repositories granted by an installation, scoped to an organization
 * (DF-009, docs/DATA-MODEL.md §5).
 *
 * `github_installation_id` references the `github_installations.id` UUID while
 * `external_id` is GitHub's numeric repository ID. The composite foreign key
 * `(organization_id, github_installation_id)` prevents a repository from
 * pointing at another tenant's installation.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('repositories', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->uuid('github_installation_id');
            $table->bigInteger('external_id');
            $table->string('full_name', 255);
            $table->string('default_branch', 255);
            $table->boolean('is_private')->default(true);
            $table->boolean('is_archived')->default(false);
            $table->timestampTz('created_at')->nullable();
            $table->timestampTz('updated_at')->nullable();

            $table->unique(['github_installation_id', 'external_id']);
            $table->index(['organization_id', 'full_name']);

            $table->foreign(['organization_id', 'github_installation_id'])
                ->references(['organization_id', 'id'])
                ->on('github_installations')
                ->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('repositories');
    }
};
