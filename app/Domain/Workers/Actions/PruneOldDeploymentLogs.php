<?php

declare(strict_types=1);

namespace App\Domain\Workers\Actions;

use App\Domain\Deployments\Models\DeploymentLog;
use App\Infrastructure\Storage\LogStore;
use Carbon\CarbonImmutable;

/**
 * Retention sweep (DF-020): delete deployment log objects and index
 * rows older than `deployflow.logs.retention_days` (DATA-MODEL §7,
 * default 30 days). Chunked so a large backlog never loads unbounded
 * rows; objects are deleted before their rows so a failure mid-sweep
 * leaves a row pointing at a missing object (detectable) rather than
 * an orphan object with no index. Returns the number of rows deleted.
 *
 * Runs platform-wide (no tenant scope): scheduled via Schedule::call
 * as `logs:prune-retention`.
 */
final class PruneOldDeploymentLogs
{
    private const CHUNK_SIZE = 500;

    public function __construct(
        private readonly LogStore $logStore,
    ) {}

    public function execute(): int
    {
        $retentionDays = (int) config('deployflow.logs.retention_days', 30);
        $cutoff = CarbonImmutable::now()->subDays($retentionDays);

        $deleted = 0;

        while (true) {
            $logs = DeploymentLog::query()
                ->where('created_at', '<', $cutoff)
                ->orderBy('created_at')
                ->orderBy('id')
                ->limit(self::CHUNK_SIZE)
                ->get();

            if ($logs->isEmpty()) {
                break;
            }

            foreach ($logs as $log) {
                $this->logStore->delete($log->storage_key);
            }

            $deleted += DeploymentLog::query()
                ->whereIn('id', $logs->modelKeys())
                ->delete();
        }

        return $deleted;
    }
}
