<?php

use App\Domain\Workers\Actions\MarkOfflineWorkers;
use App\Domain\Workers\Actions\PruneOldDeploymentLogs;
use App\Domain\Workers\Actions\ReapExpiredLeases;
use App\Infrastructure\Queue\OutboxRelay;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::call(fn (OutboxRelay $relay): int => $relay->relayPending())
    ->name('outbox:relay-github-webhooks')
    ->everyMinute()
    ->withoutOverlapping();

Schedule::call(fn (MarkOfflineWorkers $sweep): int => $sweep->execute())
    ->name('workers:mark-offline')
    ->everyMinute()
    ->withoutOverlapping();

// Reaper cadence is config-driven (default 30s per STATE-MACHINES §8),
// clamped to a valid cron minute step.
$reaperInterval = min(59, max(1, (int) config('deployflow.workers.reaper_interval_seconds', 30)));

Schedule::call(fn (ReapExpiredLeases $reaper): int => $reaper->execute())
    ->name('workers:reap-expired-leases')
    ->cron('*/'.$reaperInterval.' * * * *')
    ->withoutOverlapping();

Schedule::call(fn (PruneOldDeploymentLogs $prune): int => $prune->execute())
    ->name('logs:prune-retention')
    ->daily()
    ->withoutOverlapping();

// DF-032: Horizon metrics snapshots (trend data for the Horizon UI;
// without this the snapshot store stays empty).
Schedule::command('horizon:snapshot')
    ->name('horizon:snapshot')
    ->everyFiveMinutes()
    ->withoutOverlapping();
