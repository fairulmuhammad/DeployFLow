<?php

declare(strict_types=1);

use App\Domain\Deployments\Enums\DeploymentStepName;
use App\Domain\Deployments\Enums\DeploymentStepStatus;
use App\Domain\Deployments\Models\Deployment;
use App\Domain\Deployments\Models\DeploymentLog;
use App\Domain\Deployments\Models\DeploymentStep;
use App\Domain\Identity\Models\User;
use App\Domain\Organizations\Models\Organization;
use App\Infrastructure\Storage\FakeLogStore;
use App\Infrastructure\Storage\LogStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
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

it('does not serve logs to unauthenticated requests', function (): void {
    [, $deployment] = logReadContext();

    $response = $this->getJson('/deployments/'.$deployment->id.'/logs');

    expect($response->getStatusCode())->not->toBe(200);
});
