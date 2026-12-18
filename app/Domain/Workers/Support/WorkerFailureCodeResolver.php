<?php

declare(strict_types=1);

namespace App\Domain\Workers\Support;

use App\Domain\Deployments\Enums\DeploymentStepName;
use App\Domain\Workers\Enums\WorkerFailureCode;
use Illuminate\Support\Facades\Log;

/**
 * Validates a worker-reported failure code against ERROR-CODES §2/§3.
 * Unknown codes and codes outside the reported step's stage are replaced
 * with INTERNAL_ERROR. Only the step and original code are logged — never
 * the human message or any payload metadata.
 */
final class WorkerFailureCodeResolver
{
    public function resolveForStep(?string $reportedCode, DeploymentStepName $step): WorkerFailureCode
    {
        $code = $reportedCode === null ? null : WorkerFailureCode::tryFrom($reportedCode);

        if ($code === null || ! $code->isAllowedForStep($step->value)) {
            Log::warning('Worker reported an unknown or out-of-stage failure code; using INTERNAL_ERROR.', [
                'step' => $step->value,
                'reported_code' => $reportedCode,
            ]);

            return WorkerFailureCode::InternalError;
        }

        return $code;
    }
}
