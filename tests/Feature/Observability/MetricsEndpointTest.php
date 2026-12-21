<?php

declare(strict_types=1);

use App\Domain\Deployments\Enums\DeploymentStatus;
use App\Domain\Deployments\Models\Deployment;
use App\Domain\Workers\Models\Worker;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Horizon\Events\LongWaitDetected;

uses(RefreshDatabase::class);

/**
 * DF-032 metrics assertions: seeded rows -> exact series values,
 * gate behavior (disabled 404 / token 401 / no-token fail-closed),
 * and the Horizon long-wait structured log.
 */
function df032SeedMetrics(int $seed = 1): Worker
{
    $now = CarbonImmutable::now();

    $succeeded = Deployment::factory()->create(['status' => DeploymentStatus::Succeeded]);
    DB::table('deployments')->where('id', $succeeded->id)->update([
        'created_at' => $now->copy()->subDays(2)->subMinute(),
        'started_at' => $now->copy()->subDays(2),
        'finished_at' => $now->copy()->subDays(2)->addSeconds(120),
    ]);

    $failedBuild = Deployment::factory()->create([
        'status' => DeploymentStatus::Failed,
        'failure_code' => 'BUILD_FAILED',
    ]);
    DB::table('deployments')->where('id', $failedBuild->id)->update([
        'created_at' => $now->copy()->subDay()->subMinute(),
        'started_at' => $now->copy()->subDay(),
        'finished_at' => $now->copy()->subDay()->addSeconds(30),
    ]);

    Deployment::factory()->create([
        'status' => DeploymentStatus::Failed,
        'failure_code' => 'REGISTRY_UNAVAILABLE',
    ]);

    Deployment::factory()->create(['status' => DeploymentStatus::Queued]);

    $worker = Worker::factory()->create([
        'name' => 'metrics-worker-'.$seed,
        'last_heartbeat_at' => $now->copy()->subSeconds(45),
    ]);

    DB::table('outbox_messages')->insert([
        [
            'id' => (string) Str::uuid7(),
            'aggregate_type' => 'Deployment',
            'aggregate_id' => (string) Str::uuid7(),
            'event_type' => 'deployment.queued',
            'payload' => '{}',
            'status' => 'pending',
            'attempts' => 0,
            'available_at' => $now->copy()->subSeconds(90),
            'created_at' => $now->copy()->subSeconds(90),
            'updated_at' => $now->copy()->subSeconds(90),
        ],
        [
            'id' => (string) Str::uuid7(),
            'aggregate_type' => 'Deployment',
            'aggregate_id' => (string) Str::uuid7(),
            'event_type' => 'deployment.queued',
            'payload' => '{}',
            'status' => 'pending',
            'attempts' => 0,
            'available_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ],
    ]);

    DB::table('failed_jobs')->insert([
        'uuid' => (string) Str::uuid(),
        'connection' => 'redis',
        'queue' => 'default',
        'payload' => '{}',
        'exception' => 'simulated failure',
        'failed_at' => $now,
    ]);

    return $worker;
}

it('renders scrape-time series with exact seeded values (DF-032)', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-21 12:00:00'));
    $worker = df032SeedMetrics();

    config([
        'deployflow.metrics.enabled' => true,
        'deployflow.metrics.token' => 'test-token-123456',
    ]);

    $response = $this->withHeader('Authorization', 'Bearer test-token-123456')
        ->get('/metrics')
        ->assertOk()
        ->assertHeader('Content-Type', 'text/plain; version=0.0.4; charset=utf-8');

    expect($response->headers->get('Cache-Control'))->toContain('no-store');

    $body = $response->getContent();

    expect($body)
        ->toContain('deployflow_deployments_total{status="succeeded"} 1')
        ->toContain('deployflow_deployments_total{status="failed"} 2')
        ->toContain('deployflow_deployments_total{status="queued"} 1')
        ->toContain('deployflow_deployment_failures_total{failure_code="BUILD_FAILED"} 1')
        ->toContain('deployflow_deployment_failures_total{failure_code="REGISTRY_UNAVAILABLE"} 1')
        ->toContain('deployflow_registry_failures_total{code="REGISTRY_UNAVAILABLE"} 1')
        ->not->toContain('deployflow_registry_failures_total{code="BUILD_FAILED"}')
        ->toContain('deployflow_deployment_duration_seconds_bucket{le="60"} 1')
        ->toContain('deployflow_deployment_duration_seconds_bucket{le="300"} 2')
        ->toContain('deployflow_deployment_duration_seconds_bucket{le="+Inf"} 2')
        ->toContain('deployflow_deployment_duration_seconds_sum 150')
        ->toContain('deployflow_deployment_duration_seconds_count 2')
        ->toContain('deployflow_worker_heartbeat_age_seconds{worker="'.$worker->name.'",type="'.$worker->type->value.'",status="'.$worker->status->value.'"} 45')
        ->toContain('deployflow_outbox_pending 2')
        ->toContain('deployflow_outbox_oldest_pending_age_seconds 90')
        ->toContain('deployflow_failed_jobs_total 1')
        ->toContain('# TYPE deployflow_queue_depth gauge');

    // Queue depth carries a real value (redis service in CI/local).
    expect($body)->toMatch('/deployflow_queue_depth\{queue="default"\} \d+/');
});

it('is fail-closed: disabled serves 404 even with a valid token (DF-032)', function (): void {
    config(['deployflow.metrics.enabled' => false, 'deployflow.metrics.token' => 'test-token-123456']);

    $this->withHeader('Authorization', 'Bearer test-token-123456')->get('/metrics')->assertNotFound();
});

it('is fail-closed: missing bearer token serves 401 (DF-032)', function (): void {
    config(['deployflow.metrics.enabled' => true, 'deployflow.metrics.token' => 'test-token-123456']);

    $this->get('/metrics')->assertStatus(401);
});

it('is fail-closed: wrong bearer token serves 401 (DF-032)', function (): void {
    config(['deployflow.metrics.enabled' => true, 'deployflow.metrics.token' => 'test-token-123456']);

    $this->withHeader('Authorization', 'Bearer wrong-token-value')->get('/metrics')->assertStatus(401);
});

it('is fail-closed: no token configured serves 404 in every environment (DF-032 review)', function (): void {
    config(['deployflow.metrics.enabled' => true, 'deployflow.metrics.token' => null]);

    $this->get('/metrics')->assertNotFound();
});

it('is fail-closed: a short token is a misconfiguration and serves 404 (DF-032 review)', function (): void {
    config(['deployflow.metrics.enabled' => true, 'deployflow.metrics.token' => 'short']);

    $this->withHeader('Authorization', 'Bearer short')->get('/metrics')->assertNotFound();
});

it('emits a sentinel zero series on an empty database (absent() semantics)', function (): void {
    config(['deployflow.metrics.enabled' => true, 'deployflow.metrics.token' => 'test-token-123456']);

    $this->withHeader('Authorization', 'Bearer test-token-123456')
        ->get('/metrics')
        ->assertOk()
        ->assertSee('deployflow_deployments_total{status="none"} 0', false);
});

it('isolates a failing section instead of failing the scrape (DF-032 review)', function (): void {
    Deployment::factory()->create(['status' => DeploymentStatus::Queued]);
    config(['deployflow.metrics.enabled' => true, 'deployflow.metrics.token' => 'test-token-123456']);

    // Savepoint: the scrape's failing outbox query aborts the PG
    // transaction; rolling back to the savepoint restores both the
    // table name and a healthy transaction for the assertions.
    DB::beginTransaction();
    Schema::rename('outbox_messages', 'outbox_messages_df032_hidden');

    try {
        $body = $this->withHeader('Authorization', 'Bearer test-token-123456')
            ->get('/metrics')
            ->assertOk()
            ->getContent();
    } finally {
        DB::rollBack();
    }

    expect($body)
        ->toContain('deployflow_deployments_total{status="queued"} 1')
        ->not->toContain('deployflow_outbox_pending');
});

it('logs a structured warning when Horizon detects a long wait (DF-032)', function (): void {
    $captured = [];

    Log::listen(function (MessageLogged $event) use (&$captured): void {
        $captured[] = $event;
    });

    event(new LongWaitDetected('redis', 'default', 120));

    $record = null;

    foreach ($captured as $candidate) {
        if ($candidate->message === 'horizon.long_wait_detected') {
            $record = $candidate;
        }
    }

    expect($record)->not->toBeNull()
        ->and($record->level)->toBe('warning')
        ->and($record->context['queue'] ?? null)->toBe('default')
        ->and($record->context['wait_seconds'] ?? null)->toBe(120)
        ->and($record->context['connection'] ?? null)->toBe('redis');
});
