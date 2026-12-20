<?php

declare(strict_types=1);

namespace App\Domain\Deployments\Actions;

use App\Domain\Deployments\Models\Deployment;
use App\Domain\Deployments\Models\DeploymentLog;
use App\Infrastructure\Storage\LogStore;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Same-origin deployment log chunk content read (DF-027).
 *
 * The signed-URL read ({@see ListDeploymentLogs}) stays the primary API;
 * this lookup exists so the log viewer UI can fetch chunk bytes from the
 * control-plane origin instead of cross-origin against object storage.
 * Content is returned verbatim and is never logged here.
 *
 * A missing index row and a missing stored object both surface as
 * ModelNotFoundException → 404, with no detail about which side failed.
 *
 * Tenant isolation is the caller's job: the deployment must already be
 * tenant-resolved (DeploymentRouteBinding), never taken from input.
 */
final class GetDeploymentLogContent
{
    public function __construct(
        private readonly LogStore $logStore,
    ) {}

    /**
     * @throws ModelNotFoundException When the chunk row or its stored
     *                                object does not exist.
     */
    public function execute(Deployment $deployment, int $sequence): string
    {
        /** @var DeploymentLog|null $log */
        $log = DeploymentLog::query()
            ->where('deployment_id', $deployment->id)
            ->where('sequence', $sequence)
            ->first();

        if ($log === null) {
            throw new ModelNotFoundException('No log chunk found for this deployment.');
        }

        $content = $this->logStore->get($log->storage_key);

        if ($content === null) {
            throw new ModelNotFoundException('No log chunk found for this deployment.');
        }

        return $content;
    }
}
