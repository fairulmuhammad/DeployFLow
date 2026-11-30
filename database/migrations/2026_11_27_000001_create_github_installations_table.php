<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * GitHub App installations, scoped to an organization (DF-009).
 *
 * One organization may hold several installations (one per GitHub App
 * installation). Installations are soft-revoked / suspended / archived rather
 * than hard-deleted so history and audit stays intact.
 *
 * `unique (organization_id, id)` lets child tables reference the tenant and the
 * installation together (docs/DATA-MODEL.md §5).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('github_installations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->bigInteger('installation_id')->unique();
            $table->string('account_login', 120);
            $table->string('account_type', 16);
            $table->string('status', 16);
            $table->timestampTz('suspended_at')->nullable();
            $table->timestampTz('revoked_at')->nullable();
            $table->timestampTz('created_at')->nullable();
            $table->timestampTz('updated_at')->nullable();

            $table->unique(['organization_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('github_installations');
    }
};
