<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Application\DTOs\Secrets\UpsertEnvironmentVariableData;
use App\Domain\Environments\Models\Environment;
use App\Domain\Identity\Models\User;
use App\Domain\Secrets\Actions\DeleteEnvironmentVariable;
use App\Domain\Secrets\Actions\ListEnvironmentVariables;
use App\Domain\Secrets\Actions\UpsertEnvironmentVariables;
use App\Domain\Secrets\Models\EnvironmentVariable;
use App\Http\Requests\Secrets\UpsertEnvironmentVariablesRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Write-only environment variable API (docs/API.md §5).
 *
 * No response path returns a value (SEC-13). JSON responses carry key names and
 * flags only; Inertia visits redirect back to the environment page.
 */
final class EnvironmentVariableController extends Controller
{
    public function __construct(
        private readonly ListEnvironmentVariables $listVariables,
        private readonly UpsertEnvironmentVariables $upsertVariables,
        private readonly DeleteEnvironmentVariable $deleteVariable,
    ) {}

    public function index(Request $request, Environment $environment): JsonResponse
    {
        $this->authorize('viewAny', [EnvironmentVariable::class, $environment]);

        return response()->json([
            'data' => $this->listVariables->execute($environment),
            'meta' => ['request_id' => $request->headers->get('X-Request-Id')],
        ]);
    }

    public function upsert(UpsertEnvironmentVariablesRequest $request, Environment $environment): JsonResponse|RedirectResponse
    {
        $this->authorize('upsert', [EnvironmentVariable::class, $environment]);

        /** @var User $user */
        $user = $request->user();

        /** @var array<int, array<string, mixed>> $rows */
        $rows = $request->validated('variables');

        $variables = array_map(
            static fn (array $row): UpsertEnvironmentVariableData => new UpsertEnvironmentVariableData(
                key: (string) $row['key'],
                value: (string) $row['value'],
                isSecret: filter_var($row['is_secret'] ?? true, FILTER_VALIDATE_BOOLEAN),
            ),
            $rows,
        );

        $this->upsertVariables->execute($environment, $variables, $user, $request);

        if ($this->wantsJson($request)) {
            return response()->json([
                'data' => $this->listVariables->execute($environment),
                'meta' => ['request_id' => $request->headers->get('X-Request-Id')],
            ]);
        }

        return back()->with('status', 'Environment variables saved.');
    }

    public function destroy(Request $request, Environment $environment, string $key): JsonResponse|RedirectResponse
    {
        $this->authorize('destroy', [EnvironmentVariable::class, $environment]);

        /** @var User $user */
        $user = $request->user();

        $this->deleteVariable->execute($environment, $key, $user, $request);

        if ($this->wantsJson($request)) {
            return response()->json([
                'data' => $this->listVariables->execute($environment),
                'meta' => ['request_id' => $request->headers->get('X-Request-Id')],
            ]);
        }

        return back()->with('status', 'Environment variable deleted.');
    }

    /**
     * Inertia visits are XHR and some Inertia clients send a JSON-ish
     * `Accept` header, so `expectsJson()` alone is not enough. `X-Inertia` is
     * always present on Inertia visits: they must receive the redirect so the
     * page reloads and flashed errors arrive as `page.props.errors`. Only a
     * plain JSON API request receives JSON or the validation envelope.
     */
    private function wantsJson(Request $request): bool
    {
        if ($request->header('X-Inertia') !== null) {
            return false;
        }

        return $request->expectsJson();
    }
}
