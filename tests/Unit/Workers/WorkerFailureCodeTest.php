<?php

declare(strict_types=1);

use App\Domain\Workers\Enums\WorkerFailureCode;
use Tests\TestCase;

uses(TestCase::class);

it('resolves known codes and reports unknown ones as null', function (): void {
    expect(WorkerFailureCode::tryFrom('BUILD_FAILED'))->toBe(WorkerFailureCode::BuildFailed)
        ->and(WorkerFailureCode::tryFrom('NOPE_FAILED'))->toBeNull()
        ->and(WorkerFailureCode::tryFrom('build_failed'))->toBeNull();
});

it('falls back to INTERNAL_ERROR for unknown worker-reported codes', function (): void {
    expect(WorkerFailureCode::fromWorkerReport('HEALTH_CHECK_FAILED'))->toBe(WorkerFailureCode::HealthCheckFailed)
        ->and(WorkerFailureCode::fromWorkerReport('WHATEVER'))->toBe(WorkerFailureCode::InternalError);
});

it('maps codes to their stage', function (): void {
    expect(WorkerFailureCode::GitCloneFailed->stage())->toBe('clone')
        ->and(WorkerFailureCode::BuildTimeout->stage())->toBe('build')
        ->and(WorkerFailureCode::DigestMismatch->stage())->toBe('push')
        ->and(WorkerFailureCode::HealthCheckFailed->stage())->toBe('health_check')
        ->and(WorkerFailureCode::RollbackFailed->stage())->toBe('rollback')
        ->and(WorkerFailureCode::WorkerLost->stage())->toBe('any');
});

it('encodes retryability from ERROR-CODES', function (): void {
    expect(WorkerFailureCode::BuildTimeout->isRetryable())->toBeTrue()
        ->and(WorkerFailureCode::PushFailed->isRetryable())->toBeTrue()
        ->and(WorkerFailureCode::InternalError->isRetryable())->toBeTrue()
        ->and(WorkerFailureCode::BuildFailed->isRetryable())->toBeFalse()
        ->and(WorkerFailureCode::DigestMismatch->isRetryable())->toBeFalse()
        ->and(WorkerFailureCode::Cancelled->isRetryable())->toBeNull();
});

it('allows codes only for their stage or any', function (): void {
    expect(WorkerFailureCode::BuildFailed->isAllowedForStep('build'))->toBeTrue()
        ->and(WorkerFailureCode::BuildFailed->isAllowedForStep('push'))->toBeFalse()
        ->and(WorkerFailureCode::WorkerLost->isAllowedForStep('deploy'))->toBeTrue()
        ->and(WorkerFailureCode::WorkerLost->isAllowedForStep('health_check'))->toBeTrue()
        ->and(WorkerFailureCode::RollbackFailed->isAllowedForStep('pull'))->toBeFalse()
        ->and(WorkerFailureCode::RollbackFailed->isAllowedForStep('rollback'))->toBeTrue();
});

it('lists codes per step including the any-stage codes', function (): void {
    $forBuild = WorkerFailureCode::forStep('build');

    expect($forBuild)->toContain(WorkerFailureCode::BuildFailed)
        ->and($forBuild)->toContain(WorkerFailureCode::WorkerLost)
        ->and($forBuild)->not->toContain(WorkerFailureCode::PushFailed)
        ->and($forBuild)->toHaveCount(10);

    expect(WorkerFailureCode::forStep('any'))->toHaveCount(5);
});
