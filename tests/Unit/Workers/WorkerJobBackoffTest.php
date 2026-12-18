<?php

declare(strict_types=1);

use App\Domain\Workers\Enums\WorkerJobType;
use App\Domain\Workers\Enums\WorkerType;
use App\Domain\Workers\Models\WorkerJob;
use Tests\TestCase;

uses(TestCase::class);

it('computes requeue backoff as min(30 * 2^(attempts-1), 600)', function (int $attempts, int $expected): void {
    expect(WorkerJob::backoffSecondsFor($attempts))->toBe($expected);
})->with([
    'first expiry' => [1, 30],
    'second' => [2, 60],
    'third' => [3, 120],
    'fourth' => [4, 240],
    'fifth' => [5, 480],
    'cap reached' => [6, 600],
    'far beyond cap' => [9, 600],
    'zero clamps to first' => [0, 30],
]);

it('maps worker types to claimable job types', function (): void {
    expect(WorkerJobType::forWorkerType(WorkerType::Build))->toBe([WorkerJobType::Build])
        ->and(WorkerJobType::forWorkerType(WorkerType::Deploy))->toBe([WorkerJobType::Deploy, WorkerJobType::Rollback]);
});

it('defaults max attempts per job type', function (): void {
    expect(WorkerJobType::Build->defaultMaxAttempts())->toBe(3)
        ->and(WorkerJobType::Deploy->defaultMaxAttempts())->toBe(2)
        ->and(WorkerJobType::Rollback->defaultMaxAttempts())->toBe(2);
});
