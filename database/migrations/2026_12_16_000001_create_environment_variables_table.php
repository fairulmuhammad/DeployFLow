<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('environment_variables', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->uuid('environment_id');
            $table->string('key', 255);
            $table->text('encrypted_value');
            $table->boolean('is_secret')->default(true);
            $table->timestampTz('created_at')->nullable();
            $table->timestampTz('updated_at')->nullable();

            $table->unique(['environment_id', 'key']);
            $table->unique(['organization_id', 'id']);

            $table->foreign(['organization_id', 'environment_id'])
                ->references(['organization_id', 'id'])
                ->on('environments')
                ->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('environment_variables');
    }
};
