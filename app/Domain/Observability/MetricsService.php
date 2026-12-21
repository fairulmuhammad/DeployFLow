<?php

declare(strict_types=1);

namespace App\Domain\Observability;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Prometheus text exposition computed AT SCRAPE TIME from Postgres
 * (DF-032). No in-memory registry to keep coherent across the
 * app/queue/horizon processes, and cumulative counts derived from
 * append-only tables stay monotonic so `rate()` works in PromQL.
 *
 * Platform-level aggregates only: queries go through DB::table (no
 * tenant scope, no tenant context required). Labels are bounded
 * enums (status, failure_code, queue, worker type/status) plus the
 * per-worker `worker` name (bounded by fleet size; charset is
 * constrained at registration and values are escaped) — never
 * organization, user, or deployment ids (cardinality + I-2).
 * `_total` series are declared counters: they are cumulative counts
 * over append-only tables (deployments are retained indefinitely),
 * so PromQL rate()/increase() are sound. The duration histogram is
 * a sliding-window snapshot, NOT a cumulative counter — consumers
 * must use instant-vector histogram_quantile, never rate().
 * Every section is best-effort: a failing source logs a class-only
 * warning and omits its series instead of failing the scrape.
 */
final class MetricsService
{
    /**
     * Registry failure codes (docs/ERROR-CODES.md §2): the subset of
     * deployment failure codes attributable to the registry leg.
     *
     * @var list<string>
     */
    private const REGISTRY_FAILURE_CODES = [
        'REGISTRY_AUTH_FAILED',
        'REGISTRY_UNAVAILABLE',
        'PUSH_FAILED',
        'DIGEST_MISMATCH',
    ];

    /** @var list<int> */
    private const DURATION_BUCKETS_SECONDS = [60, 300, 900, 1800, 3600, 7200];

    public function render(): string
    {
        $lines = [];

        $this->section($lines, fn (): array => $this->deploymentStatusLines());
        $this->section($lines, fn (): array => $this->deploymentFailureLines());
        $this->section($lines, fn (): array => $this->deploymentDurationLines());
        $this->section($lines, fn (): array => $this->workerHeartbeatLines());
        $this->section($lines, fn (): array => $this->outboxLines());
        $this->section($lines, fn (): array => $this->failedJobLines());
        $this->section($lines, fn (): array => $this->queueDepthLines());

        return $lines === [] ? '' : implode("\n", $lines)."\n";
    }

    /**
     * Run one metric section; on failure emit nothing for it.
     *
     * @param  list<string>  $lines
     * @param  callable(): list<string>  $section
     */
    private function section(array &$lines, callable $section): void
    {
        try {
            $lines = [...$lines, ...$section()];
        } catch (Throwable $exception) {
            Log::warning('metrics.section_failed', [
                'error_class' => $exception::class,
            ]);
        }
    }

    /**
     * @return list<string>
     */
    private function deploymentStatusLines(): array
    {
        $rows = DB::table('deployments')
            ->selectRaw('status, count(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        $lines = [
            '# HELP deployflow_deployments_total Deployments by current status.',
            '# TYPE deployflow_deployments_total counter',
        ];

        if ($rows->isEmpty()) {
            // Sentinel so absent(deployflow_deployments_total) means
            // "scrape failing", not "fresh install with zero rows".
            $lines[] = 'deployflow_deployments_total{status="none"} 0';
        }

        foreach ($rows as $status => $count) {
            $lines[] = 'deployflow_deployments_total{status="'.$this->escape((string) $status).'"} '.(int) $count;
        }

        return $lines;
    }

    /**
     * @return list<string>
     */
    private function deploymentFailureLines(): array
    {
        $rows = DB::table('deployments')
            ->selectRaw('failure_code, count(*) as aggregate')
            ->where('status', 'failed')
            ->whereNotNull('failure_code')
            ->groupBy('failure_code')
            ->pluck('aggregate', 'failure_code');

        $lines = [
            '# HELP deployflow_deployment_failures_total Failed deployments by failure code.',
            '# TYPE deployflow_deployment_failures_total counter',
            '# HELP deployflow_registry_failures_total Failed deployments with registry-leg failure codes.',
            '# TYPE deployflow_registry_failures_total counter',
        ];

        foreach ($rows as $code => $count) {
            $lines[] = 'deployflow_deployment_failures_total{failure_code="'.$this->escape((string) $code).'"} '.(int) $count;

            if (in_array((string) $code, self::REGISTRY_FAILURE_CODES, true)) {
                $lines[] = 'deployflow_registry_failures_total{code="'.$this->escape((string) $code).'"} '.(int) $count;
            }
        }

        return $lines;
    }

    /**
     * @return list<string>
     */
    private function deploymentDurationLines(): array
    {
        // Durations computed in SQL (no per-row Carbon parsing);
        // the finished_at index (DF-032 migration) bounds the scan.
        $rows = DB::table('deployments')
            ->selectRaw('extract(epoch from (finished_at - started_at)) as secs')
            ->whereNotNull('started_at')
            ->whereNotNull('finished_at')
            ->where('finished_at', '>=', CarbonImmutable::now()->subDays(30))
            ->orderByDesc('finished_at')
            ->limit(5000)
            ->pluck('secs');

        $durations = [];

        foreach ($rows as $row) {
            $durations[] = max(0.0, (float) $row);
        }

        $counts = array_fill(0, count(self::DURATION_BUCKETS_SECONDS), 0);
        $sum = 0.0;

        foreach ($durations as $duration) {
            $sum += $duration;

            foreach (self::DURATION_BUCKETS_SECONDS as $index => $bucket) {
                if ($duration <= $bucket) {
                    $counts[$index]++;
                }
            }
        }

        $lines = [
            '# HELP deployflow_deployment_duration_seconds Deployment duration (started_at to finished_at), last 30d.',
            '# TYPE deployflow_deployment_duration_seconds histogram',
        ];

        // $counts[$index] already holds the cumulative count of
        // durations <= bucket (incremented per duration per bucket).
        foreach (self::DURATION_BUCKETS_SECONDS as $index => $bucket) {
            $lines[] = 'deployflow_deployment_duration_seconds_bucket{le="'.$bucket.'"} '.$counts[$index];
        }

        $lines[] = 'deployflow_deployment_duration_seconds_bucket{le="+Inf"} '.count($durations);
        $lines[] = 'deployflow_deployment_duration_seconds_sum '.$this->formatNumber($sum);
        $lines[] = 'deployflow_deployment_duration_seconds_count '.count($durations);

        return $lines;
    }

    /**
     * @return list<string>
     */
    private function workerHeartbeatLines(): array
    {
        $now = CarbonImmutable::now();
        $rows = DB::table('workers')
            ->select(['name', 'type', 'status', 'last_heartbeat_at', 'created_at'])
            ->get();

        $lines = [
            '# HELP deployflow_worker_heartbeat_age_seconds Seconds since each worker last heartbeat (or was created).',
            '# TYPE deployflow_worker_heartbeat_age_seconds gauge',
        ];

        foreach ($rows as $row) {
            $reference = $row->last_heartbeat_at ?? $row->created_at;
            $age = $reference === null
                ? 0
                : max(0, (int) CarbonImmutable::parse((string) $reference)->diffInSeconds($now, true));

            $lines[] = 'deployflow_worker_heartbeat_age_seconds{worker="'.$this->escape((string) $row->name)
                .'",type="'.$this->escape((string) $row->type)
                .'",status="'.$this->escape((string) $row->status).'"} '.$age;
        }

        return $lines;
    }

    /**
     * @return list<string>
     */
    private function outboxLines(): array
    {
        $pendingCount = (int) DB::table('outbox_messages')->where('status', 'pending')->count();
        $oldestCreatedAt = DB::table('outbox_messages')
            ->where('status', 'pending')
            ->min('created_at');

        $oldestAge = $oldestCreatedAt === null
            ? 0
            : max(0, (int) CarbonImmutable::parse((string) $oldestCreatedAt)->diffInSeconds(CarbonImmutable::now(), true));

        return [
            '# HELP deployflow_outbox_pending Pending outbox messages awaiting relay.',
            '# TYPE deployflow_outbox_pending gauge',
            'deployflow_outbox_pending '.$pendingCount,
            '# HELP deployflow_outbox_oldest_pending_age_seconds Age of the oldest pending outbox message.',
            '# TYPE deployflow_outbox_oldest_pending_age_seconds gauge',
            'deployflow_outbox_oldest_pending_age_seconds '.$oldestAge,
        ];
    }

    /**
     * @return list<string>
     */
    private function failedJobLines(): array
    {
        if (! Schema::hasTable('failed_jobs')) {
            return [];
        }

        $count = (int) DB::table('failed_jobs')->count();

        return [
            '# HELP deployflow_failed_jobs_total Rows in failed_jobs (Laravel queue failures).',
            '# TYPE deployflow_failed_jobs_total gauge',
            'deployflow_failed_jobs_total '.$count,
        ];
    }

    /**
     * @return list<string>
     */
    private function queueDepthLines(): array
    {
        $lines = [
            '# HELP deployflow_queue_depth Jobs waiting per queue (Redis lists).',
            '# TYPE deployflow_queue_depth gauge',
        ];

        /** @var Factory $queue */
        $queue = app('queue');

        foreach ($this->queueNames() as $name) {
            try {
                $depth = (int) $queue->connection('redis')->size($name);
            } catch (Throwable) {
                continue;
            }

            $lines[] = 'deployflow_queue_depth{queue="'.$this->escape($name).'"} '.$depth;
        }

        return $lines;
    }

    /**
     * Queue names from Horizon supervisor config (recursive scan for
     * `queue` arrays), falling back to the redis connection default.
     *
     * @return list<string>
     */
    private function queueNames(): array
    {
        $defaults = config('horizon.defaults');
        $names = [];

        $collect = static function (mixed $value) use (&$collect, &$names): void {
            if (! is_array($value)) {
                return;
            }

            foreach ($value as $key => $item) {
                if ($key === 'queue' && is_array($item)) {
                    foreach ($item as $queue) {
                        if (is_string($queue) && $queue !== '') {
                            $names[] = $queue;
                        }
                    }
                } elseif ($key === 'queue' && is_string($item) && $item !== '') {
                    $names[] = $item;
                }

                $collect($item);
            }
        };

        $collect($defaults);

        if ($names === []) {
            $names[] = (string) config('queue.connections.redis.queue', 'default');
        }

        return array_values(array_unique($names));
    }

    private function escape(string $value): string
    {
        return str_replace(
            ['\\', '"', "\n"],
            ['\\\\', '\\"', '\\n'],
            $value,
        );
    }

    private function formatNumber(float $value): string
    {
        $formatted = number_format($value, 3, '.', '');

        return str_contains($formatted, '.')
            ? rtrim(rtrim($formatted, '0'), '.')
            : $formatted;
    }
}
