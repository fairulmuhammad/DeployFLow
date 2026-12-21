<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * DF-032: the on-disk monitoring artifacts transcribe
 * docs/OPERATIONS.md §1-§2. String-level assertions (no YAML parser
 * dependency); live validation happens in the staged drill
 * (promtool/prometheus --config.check when the profile runs).
 */
it('ships scrape config targeting the app /metrics endpoint', function (): void {
    $config = (string) file_get_contents(base_path('infrastructure/monitoring/prometheus.yml'));

    expect($config)
        ->toContain('job_name: deployflow')
        ->toContain('metrics_path: /metrics')
        ->toContain('app:8000')
        ->toContain('/etc/prometheus/rules.yml')
        ->toContain('bearer_token_file: /etc/prometheus/metrics-token');
});

it('transcribes every OPERATIONS §2 alert that has an exporter signal', function (): void {
    $rules = (string) file_get_contents(base_path('infrastructure/monitoring/rules.yml'));

    // Alert names from docs/OPERATIONS.md §2 with direct metric signals.
    foreach ([
        'DeployFlowApiUnavailable',
        'DeployFlowDatabaseUnavailable',
        'WorkerHeartbeatMissing',
        'BuildWorkerUnavailable',
        'QueueBacklogGrowing',
        'HealthCheckFailureSpike',
        'RegistryFailuresRepeated',
        'OutboxPendingAgeHigh',
        'FailedJobsIncreased',
    ] as $alert) {
        expect($rules)->toContain('alert: '.$alert);
    }

    // The two signal-less alerts are documented gaps, not fake rules.
    expect($rules)
        ->toContain('Secret exposure suspected')
        ->toContain('Disk > 85%')
        ->toContain('severity: critical')
        ->toContain('deployflow_queue_depth > 100')
        ->toContain('deployflow_outbox_oldest_pending_age_seconds > 300')
        ->toContain('deployflow_worker_heartbeat_age_seconds');
});

it('ships a Grafana dashboard wired to the exported series', function (): void {
    $dashboard = json_decode(
        (string) file_get_contents(base_path('infrastructure/monitoring/grafana/dashboards/deployflow-overview.json')),
        true,
        512,
        JSON_THROW_ON_ERROR,
    );

    $exprs = implode("\n", array_map(
        static fn (array $panel): string => implode("\n", array_column($panel['targets'] ?? [], 'expr')),
        $dashboard['panels'] ?? [],
    ));

    $provisioning = (string) file_get_contents(base_path('infrastructure/monitoring/grafana/provisioning/datasources/prometheus.yml'));

    expect($provisioning)->toContain('uid: prometheus');

    foreach ($dashboard['panels'] ?? [] as $panel) {
        expect($panel['datasource']['uid'] ?? null)->toBe('prometheus');
    }

    expect($dashboard['uid'] ?? null)->toBe('deployflow-overview')
        ->and($exprs)
        ->toContain('deployflow_queue_depth')
        ->toContain('deployflow_outbox_pending')
        ->toContain('deployflow_registry_failures_total')
        ->toContain('deployflow_worker_heartbeat_age_seconds')
        ->toContain('deployflow_deployment_duration_seconds_bucket');
});
