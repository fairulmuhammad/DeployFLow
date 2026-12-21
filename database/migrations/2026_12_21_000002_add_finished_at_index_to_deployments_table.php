<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * DF-032 review: the scrape-time duration histogram filters/sorts on
 * finished_at over an indefinitely retained table. Additive index
 * only (I-13); on very large production tables prefer running
 * CREATE INDEX CONCURRENTLY manually before this migration.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('deployments', function (Blueprint $table): void {
            $table->index('finished_at');
        });
    }

    public function down(): void
    {
        Schema::table('deployments', function (Blueprint $table): void {
            $table->dropIndex(['finished_at']);
        });
    }
};
