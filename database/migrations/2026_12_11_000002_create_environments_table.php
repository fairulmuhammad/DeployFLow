<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('environments', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->uuid('application_id');
            $table->string('name', 40);
            $table->string('branch', 255);
            $table->boolean('is_auto_deploy')->default(false);
            $table->string('status', 16)->default('active');
            $table->string('deployment_strategy', 16)->default('blue_green');
            $table->string('health_check_path', 255)->nullable();
            $table->unsignedInteger('health_check_port')->nullable();
            $table->string('public_host', 255)->nullable();
            $table->timestampTz('created_at')->nullable();
            $table->timestampTz('updated_at')->nullable();

            $table->unique(['application_id', 'name']);
            $table->unique(['organization_id', 'id']);
            $table->unique('public_host');
            $table->index('application_id');

            $table->foreign(['organization_id', 'application_id'])
                ->references(['organization_id', 'id'])
                ->on('applications')
                ->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('environments');
    }
};
