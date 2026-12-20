<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\Deployments\Actions\ListDeploymentLogs;
use App\Domain\Deployments\Enums\DeploymentStepName;
use App\Domain\Deployments\Models\Deployment;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * GET /deployments/{deployment}/logs (docs/API.md §5, DF-020).
 *
 * The {deployment} binding is tenant-scoped (DeploymentRouteBinding):
 * other-tenant, malformed, and missing ids are 404 before this runs —
 * there is no deployment policy yet, so membership via the binding is
 * the authorization boundary (viewer+ members can read, per §5).
 * Success envelope is §5's: data.{chunks,next_cursor} + meta.request_id.
 */
final class DeploymentLogController extends Controller
{
    public function __construct(
        private readonly ListDeploymentLogs $listDeploymentLogs,
    ) {}

    public function index(Request $request, Deployment $deployment): JsonResponse
    {
        $step = $this->parseStep($request);
        $cursor = $this->parseCursor($request);
        $limit = $this->parseLimit($request);

        $result = $this->listDeploymentLogs->execute($deployment, $step, $cursor, $limit);

        return response()->json([
            'data' => [
                'chunks' => $result['chunks'],
                'next_cursor' => $result['next_cursor'],
            ],
            'meta' => [
                'request_id' => $request->headers->get('X-Request-Id'),
                'next_cursor' => $result['next_cursor'],
            ],
        ]);
    }

    private function parseStep(Request $request): ?DeploymentStepName
    {
        $step = $request->query('step');

        if ($step === null) {
            return null;
        }

        if (! is_string($step)) {
            throw ValidationException::withMessages(['step' => 'The step must be a step name.']);
        }

        $name = DeploymentStepName::tryFrom($step);

        if ($name === null) {
            throw ValidationException::withMessages(['step' => 'The selected step is invalid.']);
        }

        return $name;
    }

    private function parseCursor(Request $request): ?int
    {
        $cursor = $request->query('cursor');

        if ($cursor === null) {
            return null;
        }

        if (! is_string($cursor) || preg_match('/^\d+$/', $cursor) !== 1) {
            throw ValidationException::withMessages(['cursor' => 'The cursor must be a sequence number.']);
        }

        return (int) $cursor;
    }

    private function parseLimit(Request $request): int
    {
        $limit = $request->query('limit');

        if ($limit === null) {
            return ListDeploymentLogs::DEFAULT_LIMIT;
        }

        if (! is_string($limit) || preg_match('/^-?\d+$/', $limit) !== 1) {
            throw ValidationException::withMessages(['limit' => 'The limit must be an integer.']);
        }

        // Clamped in ListDeploymentLogs (default 100, max 500).
        return (int) $limit;
    }
}
