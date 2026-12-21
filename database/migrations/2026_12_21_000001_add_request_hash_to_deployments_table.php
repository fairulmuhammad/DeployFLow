<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * DF-030 (ADR-016): store the sha256 of the canonical create-deployment
 * request identity alongside the idempotency key. Replay compares the
 * hash when present; pre-existing rows (null) fall back to the legacy
 * field-equality guard. Additive only (I-13 expand step).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('deployments', function (Blueprint $table): void {
            $table->string('request_hash', 64)->nullable()->after('idempotency_key');
        });
    }

    public function down(): void
    {
        Schema::table('deployments', function (Blueprint $table): void {
            $table->dropColumn('request_hash');
        });
    }
};
