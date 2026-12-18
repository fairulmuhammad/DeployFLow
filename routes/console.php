<?php

use App\Domain\Workers\Actions\MarkOfflineWorkers;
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
