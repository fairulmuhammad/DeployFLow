<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\Deployments\Actions\GetDeploymentLogContent;
use App\Domain\Deployments\Actions\ListDeploymentLogs;
use App\Domain\Deployments\Enums\DeploymentStepName;
use App\Domain\Deployments\Models\Deployment;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

/**
 * GET /deployments/{deployment}/logs (docs/API.md §5, DF-020) and
 * GET /deployments/{deployment}/logs/content?sequence=N (DF-027).
 *
 * The {deployment} binding is tenant-scoped (DeploymentRouteBinding):
 * other-tenant, malformed, and missing ids are 404 before this runs.
 * Both endpoints additionally re-check DeploymentPolicy::view
 * (viewer+, mirroring DeploymentController).
 * Index success envelope is §5's: data.{chunks,next_cursor} +
 * meta.request_id. The content endpoint returns the stored chunk bytes
 * verbatim, same-origin, so the log viewer never needs a cross-origin
 * object-storage fetch; the signed-URL API is unchanged.
 */
final class DeploymentLogController extends Controller
{
    public function __construct(
        private readonly ListDeploymentLogs $listDeploymentLogs,
        private readonly GetDeploymentLogContent $getDeploymentLogContent,
    ) {}

    public function index(Request $request, Deployment $deployment): JsonResponse
    {
        $this->authorize('view', $deployment);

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

    /**
     * Same-origin chunk content (DF-027): bytes verbatim, never logged.
     * Missing row/object are 404 via the action; an absent, non-integer,
     * or negative `sequence` is 422.
     */
    public function content(Request $request, Deployment $deployment): Response
    {
        $this->authorize('view', $deployment);

        $sequence = $this->parseSequence($request);

        $body = $this->getDeploymentLogContent->execute($deployment, $sequence);

        return response($body, 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
            'Content-Length' => (string) strlen($body),
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private function parseSequence(Request $request): int
    {
        $sequence = $request->query('sequence');

        if ($sequence === null) {
            throw ValidationException::withMessages(['sequence' => 'The sequence field is required.']);
        }

        if (! is_string($sequence) || preg_match('/^-?\d+$/', $sequence) !== 1) {
            throw ValidationException::withMessages(['sequence' => 'The sequence must be an integer.']);
        }

        $value = (int) $sequence;

        if ($value < 0) {
            throw ValidationException::withMessages(['sequence' => 'The sequence must be at least 0.']);
        }

        return $value;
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
