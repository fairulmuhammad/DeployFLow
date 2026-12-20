<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('workers', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name', 120)->unique();
            $table->string('type', 8);
            $table->string('status', 16)->default('online');
            $table->string('version', 32);
            $table->jsonb('capabilities')->default('{}');
            $table->jsonb('labels')->default('{}');
            $table->smallInteger('max_concurrency')->default(1);
            $table->timestampTz('last_heartbeat_at')->nullable();
            $table->timestampTz('created_at')->nullable();
            $table->timestampTz('updated_at')->nullable();

            $table->index(['type', 'status']);
        });

        Schema::create('worker_credentials', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('worker_id')->constrained('workers')->cascadeOnDelete();
            $table->string('prefix', 12)->unique();
            $table->text('secret_encrypted');
            $table->timestampTz('expires_at')->nullable();
            $table->timestampTz('revoked_at')->nullable();
            $table->timestampTz('last_used_at')->nullable();
            $table->timestampTz('created_at')->nullable();
            $table->timestampTz('updated_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('worker_credentials');
        Schema::dropIfExists('workers');
    }
};
