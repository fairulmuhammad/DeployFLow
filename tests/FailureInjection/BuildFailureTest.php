<?php

declare(strict_types=1);

use App\Domain\Deployments\Enums\DeploymentStatus;
use App\Domain\Deployments\Enums\DeploymentStepName;
use App\Domain\Deployments\Enums\DeploymentStepStatus;
use App\Domain\Deployments\Enums\DeploymentTrigger;
use App\Domain\Deployments\Enums\ReleaseSlot;
use App\Domain\Deployments\Enums\ReleaseStatus;
use App\Domain\Deployments\Models\Deployment;
use App\Domain\Deployments\Models\Release;
use App\Domain\Organizations\Models\Organization;
use App\Domain\Workers\Models\Worker;
use App\Domain\Workers\Models\WorkerJob;
use App\Infrastructure\Storage\FakeLogStore;
use App\Infrastructure\Storage\LogStore;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

uses(RefreshDatabase::class);

/**
 * DF-031 failure-injection closure for the build stage (FT-03, FT-04):
 * one integrated test per row asserting final deployment state,
 * previous-release state, and log preservation together.
 */
function fi031StartedJob(TestCase $test): array
{
    /** @var array{0: Worker, 1: string, 2: WorkerJob} $started */
    $started = (function () use ($test): array {
        [$worker, $secret] = workerWithCredential();
        $job = WorkerJob::factory()->leasedBy($worker)->create();

        workerSignedCall(
            $test,
            'POST',
            '/internal/jobs/'.$job->id.'/start',
            (string) json_encode(['lease_token' => $job->lease_token]),
            $worker->id,
            $secret,
            timestamp: (string) CarbonImmutable::now()->getTimestamp(),
        )->assertNoContent();

        return [$worker, $secret, $job];
    })();

    return $started;
}

/**
 * @param  array<string, mixed>  $payload
 */
function fi031Post(TestCase $test, Worker $worker, string $secret, string $path, array $payload): TestResponse
{
    return workerSignedCall(
        $test,
        'POST',
        $path,
        (string) json_encode($payload),
        $worker->id,
        $secret,
        timestamp: (string) CarbonImmutable::now()->getTimestamp(),
    );
}

function fi031Deployment(WorkerJob $job): Deployment
{
    useTenant(Organization::query()->findOrFail($job->organization_id));

    return Deployment::query()->findOrFail($job->deployment_id);
}

it('FT-04: a failed build preserves logs and leaves the previous active release intact', function (): void {
    $fake = new FakeLogStore;
    app()->instance(LogStore::class, $fake);

    [$worker, $secret, $job] = fi031StartedJob($this);
    $deployment = fi031Deployment($job);

    // Previous succeeded deployment + its Active (blue) release in the
    // same environment — the release FT-04 says must survive intact.
    $previous = Deployment::query()->create([
        'organization_id' => $job->organization_id,
        'application_id' => $deployment->application_id,
        'environment_id' => $deployment->environment_id,
        'triggered_by' => null,
        'trigger_type' => DeploymentTrigger::Manual,
        'commit_sha' => str_repeat('e', 40),
        'branch' => 'main',
        'status' => DeploymentStatus::Succeeded,
    ]);
    $digest = 'sha256:'.str_repeat('a', 64);
    $release = Release::query()->create([
        'organization_id' => $job->organization_id,
        'deployment_id' => $previous->id,
        'environment_id' => $deployment->environment_id,
        'image_uri' => 'registry.local:5000/deployflow/app@'.$digest,
        'image_digest' => $digest,
        'slot' => ReleaseSlot::Blue,
        'status' => ReleaseStatus::Active,
        'activated_at' => CarbonImmutable::now()->subDay(),
    ]);

    fi031Post($this, $worker, $secret, '/internal/jobs/'.$job->id.'/step', [
        'lease_token' => $job->lease_token,
        'step' => 'clone',
        'status' => 'succeeded',
        'attempt' => $job->attempts,
    ])->assertNoContent();

    fi031Post($this, $worker, $secret, '/internal/jobs/'.$job->id.'/step', [
        'lease_token' => $job->lease_token,
        'step' => 'build',
        'status' => 'running',
        'attempt' => $job->attempts,
    ])->assertNoContent();

    fi031Post($this, $worker, $secret, '/internal/jobs/'.$job->id.'/logs', [
        'lease_token' => $job->lease_token,
        'sequence' => 1,
        'step' => 'build',
        'stream' => 'stderr',
        'content' => "compile exploded\n",
        'truncated' => false,
    ])->assertNoContent();

    fi031Post($this, $worker, $secret, '/internal/jobs/'.$job->id.'/fail', [
        'lease_token' => $job->lease_token,
        'code' => 'BUILD_FAILED',
        'message' => 'Build process exited with code 1.',
        'step' => 'build',
        'retriable' => false,
    ])->assertNoContent();

    $freshRelease = $release->fresh();
    $logKey = 'org/'.$job->organization_id.'/deployments/'.$job->deployment_id.'/build/1.log';

    expect($deployment->fresh()->status)->toBe(DeploymentStatus::Failed)
        ->and($deployment->fresh()->failure_code)->toBe('BUILD_FAILED')
        ->and($freshRelease->status)->toBe(ReleaseStatus::Active)
        ->and($freshRelease->slot)->toBe(ReleaseSlot::Blue)
        ->and($freshRelease->image_digest)->toBe($digest)
        ->and($freshRelease->image_uri)->toBe($release->image_uri)
        ->and($freshRelease->activated_at)->toEqual($release->activated_at)
        ->and($freshRelease->deactivated_at)->toBeNull()
        ->and($fake->get($logKey))->toContain('compile exploded')
        ->and(WorkerJob::query()->withoutGlobalScopes()->where('deployment_id', $job->deployment_id)->count())->toBe(1);
});

it('FT-03: a missing Dockerfile fails the build step with DOCKERFILE_MISSING end to end', function (): void {
    [$worker, $secret, $job] = fi031StartedJob($this);

    fi031Post($this, $worker, $secret, '/internal/jobs/'.$job->id.'/step', [
        'lease_token' => $job->lease_token,
        'step' => 'clone',
        'status' => 'succeeded',
        'attempt' => $job->attempts,
    ])->assertNoContent();

    fi031Post($this, $worker, $secret, '/internal/jobs/'.$job->id.'/step', [
        'lease_token' => $job->lease_token,
        'step' => 'build',
        'status' => 'running',
        'attempt' => $job->attempts,
    ])->assertNoContent();

    fi031Post($this, $worker, $secret, '/internal/jobs/'.$job->id.'/step', [
        'lease_token' => $job->lease_token,
        'step' => 'build',
        'status' => 'failed',
        'attempt' => $job->attempts,
        'error_code' => 'DOCKERFILE_MISSING',
    ])->assertNoContent();

    fi031Post($this, $worker, $secret, '/internal/jobs/'.$job->id.'/fail', [
        'lease_token' => $job->lease_token,
        'code' => 'DOCKERFILE_MISSING',
        'message' => 'Dockerfile not found in repository root.',
        'step' => 'build',
        'retriable' => false,
    ])->assertNoContent();

    $deployment = fi031Deployment($job);
    $buildStep = $deployment->steps()->where('name', DeploymentStepName::Build->value)->firstOrFail();
    $pushStep = $deployment->steps()->where('name', DeploymentStepName::Push->value)->firstOrFail();

    expect($deployment->fresh()->status)->toBe(DeploymentStatus::Failed)
        ->and($deployment->fresh()->failure_code)->toBe('DOCKERFILE_MISSING')
        ->and($buildStep->status)->toBe(DeploymentStepStatus::Failed)
        ->and($buildStep->error_code)->toBe('DOCKERFILE_MISSING')
        ->and($pushStep->status)->toBe(DeploymentStepStatus::Skipped);
});
