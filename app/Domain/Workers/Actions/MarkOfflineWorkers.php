<?php

declare(strict_types=1);

namespace App\Domain\Workers\Actions;

use App\Domain\Workers\Enums\WorkerStatus;
use App\Domain\Workers\Models\Worker;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Offline sweep (STATE-MACHINES worker lifecycle): `online` workers whose
 * last heartbeat is older than `offline_after_seconds` become `offline`.
 * Draining workers are untouched; DF-017 owns lease reaping on top of this.
 * Returns the number of workers transitioned.
 */
final class MarkOfflineWorkers
{
    public function execute(): int
    {
        $cutoff = CarbonImmutable::now()
            ->subSeconds((int) config('deployflow.workers.offline_after_seconds', 60));

        return Worker::query()
            ->where('status', WorkerStatus::Online->value)
            ->where(static fn (Builder $query): Builder => $query
                ->where('last_heartbeat_at', '<', $cutoff)
                ->orWhere(static fn (Builder $inner): Builder => $inner
                    ->whereNull('last_heartbeat_at')
                    ->where('created_at', '<', $cutoff)))
            ->update([
                'status' => WorkerStatus::Offline->value,
                'updated_at' => CarbonImmutable::now(),
            ]);
    }
}
