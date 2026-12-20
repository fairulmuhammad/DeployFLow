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
        // DF-029 in-app notifications (DATA-MODEL §9): one row per
        // (user, type, data->>'deployment_id') for failure notifications;
        // deduplication is enforced by NotifyDeploymentFailed inside the
        // caller's transaction, backstopped by the expression unique
        // index below. `data` carries ids/codes only — never
        // failure_reason, messages, or secrets (I-4).
        Schema::create('notifications', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignUuid('user_id')->nullable()->constrained('users')->cascadeOnDelete();
            $table->string('type', 64);
            $table->jsonb('data')->nullable(false)->default('{}');
            $table->timestampTz('read_at')->nullable();
            $table->timestampTz('created_at')->nullable();
            $table->timestampTz('updated_at')->nullable();
        });

        DB::statement(
            'CREATE INDEX notifications_user_read_created ON notifications (user_id, read_at, created_at DESC)'
        );

        // Dedupe backstop (DF-029 review): at most one row per
        // (user, type, deployment) for user-targeted notifications.
        DB::statement(
            "CREATE UNIQUE INDEX notifications_dedupe_deployment ON notifications (user_id, type, (data->>'deployment_id')) WHERE user_id IS NOT NULL"
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('notifications');
    }
};
