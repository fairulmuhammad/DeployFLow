<?php

declare(strict_types=1);

use App\Domain\Deployments\Enums\DeploymentStepName;
use App\Domain\Deployments\Enums\DeploymentStepStatus;
use App\Domain\Deployments\Models\Deployment;
use App\Domain\Deployments\Models\DeploymentLog;
use App\Domain\Deployments\Models\DeploymentStep;
use App\Domain\Identity\Models\User;
use App\Domain\Organizations\Enums\MemberRole;
use App\Domain\Organizations\Models\Organization;
use App\Infrastructure\Storage\FakeLogStore;
use App\Infrastructure\Storage\LogStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

uses(RefreshDatabase::class);

/**
 * Seed a deployment with clone/build steps and log chunks:
 * seq 1 (clone), seq 2-4 (build). Returns [owner, deployment, fake].
 *
 * @return array{0: User, 1: Deployment, 2: FakeLogStore}
 */
function logReadContext(): array
{
    $fake = new FakeLogStore;

    app()->instance(LogStore::class, $fake);

    $deployment = Deployment::factory()->create();
    $organization = Organization::query()->findOrFail($deployment->organization_id);

    /** @var User $owner */
    $owner = User::query()->findOrFail($organization->owner_id);

    $steps = [];

    foreach ([DeploymentStepName::Clone, DeploymentStepName::Build] as $name) {
        $steps[$name->value] = DeploymentStep::factory()->create([
            'deployment_id' => $deployment->id,
            'name' => $name,
            'attempt' => 1,
            'status' => DeploymentStepStatus::Succeeded,
        ]);
    }

    $chunks = [
        [1, 'clone'],
        [2, 'build'],
        [3, 'build'],
        [4, 'build'],
    ];

    foreach ($chunks as [$sequence, $stepName]) {
        $key = 'org/'.$organization->id.'/deployments/'.$deployment->id.'/'.$stepName.'/'.$sequence.'.log';
        $content = 'chunk '.$sequence;

        $fake->put($key, $content);

        DeploymentLog::factory()->create([
            'deployment_id' => $deployment->id,
            'step_id' => $steps[$stepName]->id,
            'sequence' => $sequence,
            'storage_key' => $key,
            'size_bytes' => strlen($content),
        ]);
    }

    return [$owner, $deployment, $fake];
}

function getDeploymentLogs(TestCase $test, User $user, Deployment $deployment, array $query = []): TestResponse
{
    $url = '/deployments/'.$deployment->id.'/logs';

    if ($query !== []) {
        $url .= '?'.http_build_query($query);
    }

    return $test->actingAs($user)->getJson($url);
}

it('returns signed chunk urls with cursor pagination', function (): void {
    [$owner, $deployment, $fake] = logReadContext();

    $pageOne = getDeploymentLogs($this, $owner, $deployment, ['limit' => 2])
        ->assertOk()
        ->assertJsonPath('data.chunks.0.sequence', 1)
        ->assertJsonPath('data.chunks.0.step', 'clone')
        ->assertJsonPath('data.chunks.1.sequence', 2)
        ->assertJsonPath('data.chunks.1.step', 'build')
        ->assertJsonPath('data.next_cursor', 3);

    $firstUrl = (string) $pageOne->json('data.chunks.0.url');

    $expectedKey = 'org/'.$deployment->organization_id.'/deployments/'.$deployment->id.'/clone/1.log';

    expect($firstUrl)->toContain($expectedKey)
        ->and($firstUrl)->toContain('expires=')
        ->and($pageOne->json('meta.next_cursor'))->toBe(3);

    // The fake URL expiry must be ~signed_url_ttl seconds out.
    parse_str((string) parse_url($firstUrl, PHP_URL_QUERY), $params);
    $expires = (int) ($params['expires'] ?? 0);

    expect($expires)->toBeGreaterThanOrEqual(now()->getTimestamp())
        ->and($expires)->toBeLessThanOrEqual(now()->getTimestamp() + (int) config('deployflow.logs.signed_url_ttl', 300) + 5);

    getDeploymentLogs($this, $owner, $deployment, [
        'limit' => 2,
        'cursor' => (string) $pageOne->json('data.next_cursor'),
    ])->assertOk()
        ->assertJsonPath('data.chunks.0.sequence', 3)
        ->assertJsonPath('data.chunks.1.sequence', 4)
        ->assertJsonPath('data.next_cursor', null);

    expect($fake->count())->toBe(4);
});

it('filters chunks by step name and clamps the limit', function (): void {
    [$owner, $deployment] = logReadContext();

    getDeploymentLogs($this, $owner, $deployment, ['step' => 'build'])
        ->assertOk()
        ->assertJsonPath('data.chunks.0.sequence', 2)
        ->assertJsonPath('data.chunks.1.sequence', 3)
        ->assertJsonPath('data.chunks.2.sequence', 4)
        ->assertJsonCount(3, 'data.chunks');

    getDeploymentLogs($this, $owner, $deployment, ['limit' => 9999])
        ->assertOk()
        ->assertJsonCount(4, 'data.chunks');

    // limit=0 clamps up to 1 rather than erroring or returning nothing.
    getDeploymentLogs($this, $owner, $deployment, ['limit' => 0])
        ->assertOk()
        ->assertJsonCount(1, 'data.chunks')
        ->assertJsonPath('data.chunks.0.sequence', 1);

    getDeploymentLogs($this, $owner, $deployment, ['step' => 'nope'])
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_FAILED');
});

it('returns 404 for a deployment in another tenant', function (): void {
    [$owner] = logReadContext();

    $otherDeployment = Deployment::factory()->create();

    getDeploymentLogs($this, $owner, $otherDeployment)->assertNotFound();
});

it('returns 404 when the deployment has no logs', function (): void {
    $deployment = Deployment::factory()->create();
    $organization = Organization::query()->findOrFail($deployment->organization_id);

    /** @var User $owner */
    $owner = User::query()->findOrFail($organization->owner_id);

    getDeploymentLogs($this, $owner, $deployment)->assertNotFound();
});

function getLogChunkContent(TestCase $test, User $user, Deployment $deployment, ?string $queryString = null, bool $json = false): TestResponse
{
    $url = '/deployments/'.$deployment->id.'/logs/content';

    if ($queryString !== null) {
        $url .= '?'.$queryString;
    }

    return $json
        ? $test->actingAs($user)->getJson($url)
        : $test->actingAs($user)->get($url);
}

/**
 * Seed an extra chunk row + object on the seq-2 (build) step.
 */
function seedLogChunk(FakeLogStore $fake, Deployment $deployment, int $sequence, string $content): void
{
    /** @var DeploymentLog $existing */
    $existing = DeploymentLog::query()
        ->where('deployment_id', $deployment->id)
        ->where('sequence', 2)
        ->firstOrFail();

    $key = 'org/'.$deployment->organization_id.'/deployments/'.$deployment->id.'/build/'.$sequence.'.log';

    $fake->put($key, $content);

    DeploymentLog::factory()->create([
        'deployment_id' => $deployment->id,
        'step_id' => $existing->step_id,
        'sequence' => $sequence,
        'storage_key' => $key,
        'size_bytes' => strlen($content),
    ]);
}

it('returns log chunk content verbatim with private no-store caching (DF-027)', function (): void {
    [$owner, $deployment] = logReadContext();

    $response = getLogChunkContent($this, $owner, $deployment, 'sequence=2')
        ->assertOk()
        ->assertHeader('Content-Type', 'text/plain; charset=utf-8')
        ->assertHeader('Content-Length', '7');

    expect($response->getContent())->toBe('chunk 2')
        ->and((string) $response->headers->get('Cache-Control'))->toContain('no-store');
});

it('returns 422 when the sequence parameter is missing (DF-027)', function (): void {
    [$owner, $deployment] = logReadContext();

    getLogChunkContent($this, $owner, $deployment, null, json: true)
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_FAILED');
});

it('returns 422 when the sequence parameter is not an integer (DF-027)', function (): void {
    [$owner, $deployment] = logReadContext();

    foreach (['sequence=abc', 'sequence=1.5'] as $queryString) {
        getLogChunkContent($this, $owner, $deployment, $queryString, json: true)
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'VALIDATION_FAILED');
    }
});

it('returns 422 when the sequence parameter is negative (DF-027)', function (): void {
    [$owner, $deployment] = logReadContext();

    getLogChunkContent($this, $owner, $deployment, 'sequence=-1', json: true)
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'VALIDATION_FAILED');
});

it('returns 404 for an unknown sequence (DF-027)', function (): void {
    [$owner, $deployment] = logReadContext();

    getLogChunkContent($this, $owner, $deployment, 'sequence=999', json: true)
        ->assertNotFound();
});

it('returns 404 when the log row exists but the object is missing (DF-027)', function (): void {
    [$owner, $deployment] = logReadContext();

    /** @var DeploymentLog $existing */
    $existing = DeploymentLog::query()
        ->where('deployment_id', $deployment->id)
        ->where('sequence', 2)
        ->firstOrFail();

    DeploymentLog::factory()->create([
        'deployment_id' => $deployment->id,
        'step_id' => $existing->step_id,
        'sequence' => 99,
        'storage_key' => 'org/'.$deployment->organization_id.'/deployments/'.$deployment->id.'/build/99.log',
        'size_bytes' => 12,
    ]);

    getLogChunkContent($this, $owner, $deployment, 'sequence=99', json: true)
        ->assertNotFound();
});

it('returns 404 for log content in another tenant (DF-027)', function (): void {
    [$owner] = logReadContext();

    $otherDeployment = Deployment::factory()->create();

    getLogChunkContent($this, $owner, $otherDeployment, 'sequence=1')
        ->assertNotFound();
});

it('allows a viewer to read log content (DF-027)', function (): void {
    [$owner, $deployment] = logReadContext();

    $organization = Organization::query()->findOrFail($deployment->organization_id);

    /** @var User $viewer */
    $viewer = User::factory()->create();

    useTenant($organization);

    $organization->members()->create([
        'user_id' => $viewer->getKey(),
        'role' => MemberRole::Viewer->value,
    ]);

    $response = getLogChunkContent($this, $viewer, $deployment, 'sequence=1')
        ->assertOk();

    expect($response->getContent())->toBe('chunk 1');
});

it('does not serve log content to unauthenticated requests (DF-027)', function (): void {
    [, $deployment] = logReadContext();

    $response = $this->get('/deployments/'.$deployment->id.'/logs/content?sequence=1');

    expect($response->getStatusCode())->not->toBe(200);
});

it('never logs served log content (DF-027)', function (): void {
    [$owner, $deployment, $fake] = logReadContext();

    $secretContent = 'log-chunk-secret-never-logged-7f3a';

    /** @var DeploymentLog $existing */
    $existing = DeploymentLog::query()
        ->where('deployment_id', $deployment->id)
        ->where('sequence', 2)
        ->firstOrFail();

    $key = 'org/'.$deployment->organization_id.'/deployments/'.$deployment->id.'/build/50.log';

    $fake->put($key, $secretContent);

    DeploymentLog::factory()->create([
        'deployment_id' => $deployment->id,
        'step_id' => $existing->step_id,
        'sequence' => 50,
        'storage_key' => $key,
        'size_bytes' => strlen($secretContent),
    ]);

    $logged = [];

    Log::listen(function (MessageLogged $event) use (&$logged): void {
        $logged[] = $event->message.' '.(string) json_encode($event->context);
    });

    $response = getLogChunkContent($this, $owner, $deployment, 'sequence=50')
        ->assertOk();

    Log::info('log-content-sentinel');

    expect($response->getContent())->toBe($secretContent)
        ->and(implode("\n", $logged))->toContain('log-content-sentinel')
        ->and(implode("\n", $logged))->not->toContain($secretContent);
});

it('returns 200 with an empty body for an empty-string chunk (DF-027)', function (): void {
    [$owner, $deployment, $fake] = logReadContext();

    seedLogChunk($fake, $deployment, 60, '');

    $response = getLogChunkContent($this, $owner, $deployment, 'sequence=60')
        ->assertOk()
        ->assertHeader('Content-Length', '0');

    expect($response->getContent())->toBe('');
});

it('reports the byte length for multibyte content (DF-027)', function (): void {
    [$owner, $deployment, $fake] = logReadContext();

    $content = "h\u{00e9}llo \u{20ac}";

    seedLogChunk($fake, $deployment, 61, $content);

    $response = getLogChunkContent($this, $owner, $deployment, 'sequence=61')
        ->assertOk()
        ->assertHeader('Content-Length', (string) strlen($content));

    expect($response->getContent())->toBe($content)
        ->and(strlen($content))->toBeGreaterThan(mb_strlen($content));
});

it('serves every listed sequence via content, honoring the step filter (DF-027)', function (): void {
    [$owner, $deployment] = logReadContext();

    // Cursor-walk the unfiltered list (limit 2 forces two pages), then
    // fetch each listed sequence through the content endpoint.
    $sequences = [];
    $cursor = null;

    do {
        $query = ['limit' => 2];

        if ($cursor !== null) {
            $query['cursor'] = $cursor;
        }

        $page = getDeploymentLogs($this, $owner, $deployment, $query)->assertOk();

        foreach ($page->json('data.chunks') as $chunk) {
            $sequences[] = (int) $chunk['sequence'];
        }

        $cursor = $page->json('data.next_cursor');
    } while ($cursor !== null);

    expect($sequences)->toBe([1, 2, 3, 4]);

    $concatenated = '';

    foreach ($sequences as $sequence) {
        $concatenated .= (string) getLogChunkContent($this, $owner, $deployment, 'sequence='.$sequence)
            ->assertOk()
            ->getContent();
    }

    expect($concatenated)->toBe('chunk 1chunk 2chunk 3chunk 4');

    // The step filter restricts the list — and therefore the sequences the
    // viewer would fetch — to that step only.
    $buildSequences = [];

    foreach (getDeploymentLogs($this, $owner, $deployment, ['step' => 'build'])->assertOk()->json('data.chunks') as $chunk) {
        $buildSequences[] = (int) $chunk['sequence'];
    }

    expect($buildSequences)->toBe([2, 3, 4]);

    $buildConcatenated = '';

    foreach ($buildSequences as $sequence) {
        $buildConcatenated .= (string) getLogChunkContent($this, $owner, $deployment, 'sequence='.$sequence)
            ->assertOk()
            ->getContent();
    }

    expect($buildConcatenated)->toBe('chunk 2chunk 3chunk 4');
});

it('throttles content on its own log-content limiter, list unchanged (DF-027 H1)', function (): void {
    $contentRoute = Route::getRoutes()->getByName('deployments.logs.content');

    expect($contentRoute)->not->toBeNull()
        ->and($contentRoute->gatherMiddleware())->toContain('throttle:log-content')
        ->and($contentRoute->gatherMiddleware())->not->toContain('throttle:log-reads');

    $listRoute = Route::getRoutes()->getByName('deployments.logs');

    expect($listRoute)->not->toBeNull()
        ->and($listRoute->gatherMiddleware())->toContain('throttle:log-reads')
        ->and($listRoute->gatherMiddleware())->not->toContain('throttle:log-content');
});

it('does not serve logs to unauthenticated requests', function (): void {
    [, $deployment] = logReadContext();

    $response = $this->getJson('/deployments/'.$deployment->id.'/logs');

    expect($response->getStatusCode())->not->toBe(200);
});
