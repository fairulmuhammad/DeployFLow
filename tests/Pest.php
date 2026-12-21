<?php

declare(strict_types=1);

use App\Domain\Organizations\Models\Organization;
use App\Domain\Tenancy\TenantContext;
use App\Domain\Workers\Models\Worker;
use App\Domain\Workers\Models\WorkerCredential;
use Database\Factories\WorkerCredentialFactory;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

pest()->extend(TestCase::class)->in('Feature', 'Security', 'FailureInjection');

/**
 * DF-031: shared worker credential helper (moved from
 * WorkerHeartbeatTest so standalone test-file runs work; ~96 call sites).
 *
 * @param  array<string, mixed>  $workerState
 * @param  array<string, mixed>  $credentialState
 * @return array{0: Worker, 1: string}
 */
function workerWithCredential(array $workerState = [], array $credentialState = []): array
{
    $worker = Worker::factory()->create($workerState);
    WorkerCredential::factory()->create(array_merge(
        ['worker_id' => $worker->id],
        $credentialState,
    ));

    return [$worker, WorkerCredentialFactory::FAKE_SECRET];
}

/**
 * Start the tenant context for a test that queries tenant-owned models
 * directly (outside an HTTP request).
 */
function useTenant(Organization $organization): void
{
    app(TenantContext::class)->for($organization->getKey());
}

/**
 * Send a raw-body request signed per WORKER-CONTRACTS §3 (canonical string
 * METHOD\nPATH\nTIMESTAMP\nNONCE\nSHA256(raw body), PATH without leading
 * slash). No Accept/session headers are sent, mirroring real workers.
 */
function workerSignedCall(
    TestCase $test,
    string $method,
    string $path,
    string $rawBody,
    string $workerId,
    string $secret,
    ?string $timestamp = null,
    ?string $nonce = null,
    bool $leadingSlashInCanonical = false,
): TestResponse {
    $timestamp ??= (string) time();
    $nonce ??= (string) Str::uuid();

    $canonical = implode("\n", [
        strtoupper($method),
        $leadingSlashInCanonical ? $path : ltrim($path, '/'),
        $timestamp,
        $nonce,
        hash('sha256', $rawBody),
    ]);

    return $test->call($method, $path, [], [], [], [
        'HTTP_X_WORKER_ID' => $workerId,
        'HTTP_X_WORKER_TIMESTAMP' => $timestamp,
        'HTTP_X_WORKER_NONCE' => $nonce,
        'HTTP_X_WORKER_SIGNATURE' => hash_hmac('sha256', $canonical, $secret),
        'CONTENT_TYPE' => 'application/json',
    ], $rawBody);
}
