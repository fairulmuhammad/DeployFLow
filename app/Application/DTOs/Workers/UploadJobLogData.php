<?php

declare(strict_types=1);

namespace App\Application\DTOs\Workers;

use App\Domain\Deployments\Enums\DeploymentStepName;

/**
 * One log chunk upload (WORKER-CONTRACTS §9, log-chunk.schema.json).
 * `stream` and `truncated` are validated at the edge but not persisted:
 * deployment_logs has no stream/truncated columns (DATA-MODEL §7).
 */
final readonly class UploadJobLogData
{
    public function __construct(
        public string $leaseToken,
        public int $sequence,
        public DeploymentStepName $step,
        public string $stream,
        public string $content,
        public bool $truncated,
    ) {}
}
