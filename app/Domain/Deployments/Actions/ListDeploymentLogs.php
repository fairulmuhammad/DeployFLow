<?php

declare(strict_types=1);

namespace App\Domain\Deployments\Actions;

use App\Domain\Deployments\Enums\DeploymentStepName;
use App\Domain\Deployments\Models\Deployment;
use App\Domain\Deployments\Models\DeploymentLog;
use App\Domain\Deployments\Models\DeploymentStep;
use App\Infrastructure\Storage\LogStore;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Cursor-paginated deployment log read (docs/API.md §5, DF-020).
 *
 * Shape pinned from §5: `{"data":{"chunks":[...],"next_cursor":...}}`
 * with chunks of {sequence, step, size_bytes, url}. deployment_logs has
 * no stream column, so no stream field is returned (the §9 upload
 * stream is validated at ingestion but not stored).
 *
 * Cursor semantics (pinned here; §5 shows `cursor=<sequence>`):
 * `cursor` is a plain sequence integer lower bound — rows with
 * `sequence >= cursor` are returned, ordered by sequence ascending.
 * `next_cursor` is (last returned sequence + 1) when a further page
 * exists, else null, so clients pass it back verbatim as the next
 * `cursor`. This is gap-safe: sequences are sparse-tolerant.
 *
 * A deployment (with the step filter applied) that has no logs at all
 * is ModelNotFoundException → 404 per §5; a cursor past the end of an
 * existing log stream is an empty 200 page.
 *
 * Tenant isolation is the caller's job: the deployment must already be
 * tenant-resolved (DeploymentRouteBinding), never taken from input.
 */
final class ListDeploymentLogs
{
    public const DEFAULT_LIMIT = 100;

    public const MAX_LIMIT = 500;

    public function __construct(
        private readonly LogStore $logStore,
    ) {}

    /**
     * @return array{chunks: list<array{sequence: int, step: string|null, size_bytes: int, url: string}>, next_cursor: int|null}
     */
    public function execute(Deployment $deployment, ?DeploymentStepName $step, ?int $cursor, int $limit): array
    {
        $limit = max(1, min(self::MAX_LIMIT, $limit));

        $base = DeploymentLog::query()
            ->where('deployment_id', $deployment->id);

        if ($step !== null) {
            $stepValue = $step->value;

            $base->whereHas(
                'step',
                static fn (Builder $stepQuery): Builder => $stepQuery->where('name', $stepValue),
            );
        }

        if (! $base->exists()) {
            throw new ModelNotFoundException('No logs found for this deployment.');
        }

        $rows = (clone $base)
            ->when($cursor !== null, static fn (Builder $query): Builder => $query->where('sequence', '>=', $cursor))
            ->orderBy('sequence')
            ->with('step')
            ->limit($limit + 1)
            ->get();

        $hasMore = $rows->count() > $limit;
        $page = $hasMore ? $rows->slice(0, $limit) : $rows;

        $expiresAt = CarbonImmutable::now()
            ->addSeconds((int) config('deployflow.logs.signed_url_ttl', 300));

        $chunks = [];

        foreach ($page as $log) {
            /** @var DeploymentStep|null $stepModel */
            $stepModel = $log->step;

            $chunks[] = [
                'sequence' => $log->sequence,
                'step' => $stepModel?->name->value,
                'size_bytes' => $log->size_bytes,
                'url' => $this->logStore->temporaryUrl($log->storage_key, $expiresAt),
            ];
        }

        $nextCursor = null;

        if ($hasMore && $page->isNotEmpty()) {
            $nextCursor = $page->last()->sequence + 1;
        }

        return [
            'chunks' => $chunks,
            'next_cursor' => $nextCursor,
        ];
    }
}
