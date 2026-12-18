<?php

declare(strict_types=1);

use App\Domain\Deployments\Enums\DeploymentStepName;
use App\Domain\Deployments\Enums\DeploymentStepStatus;
use App\Domain\Deployments\Models\Deployment;
use App\Domain\Deployments\Models\DeploymentStep;
use App\Domain\Organizations\Models\Organization;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

it('casts deployment step enums, timestamps, and metadata', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-18 12:00:00'));

    $deployment = Deployment::factory()->create();

    $step = DeploymentStep::factory()->create([
        'deployment_id' => $deployment->id,
        'name' => DeploymentStepName::Clone,
        'attempt' => 2,
        'status' => DeploymentStepStatus::Running,
        'started_at' => now(),
        'finished_at' => null,
        'error_code' => null,
        'metadata' => ['digest_progress' => 0.4, 'context' => 'app/api'],
    ]);

    $fresh = $step->fresh();

    expect($fresh)->toBeInstanceOf(DeploymentStep::class)
        ->and($fresh->name)->toBe(DeploymentStepName::Clone)
        ->and($fresh->attempt)->toBe(2)
        ->and($fresh->status)->toBe(DeploymentStepStatus::Running)
        ->and($fresh->started_at)->toBeInstanceOf(CarbonImmutable::class)
        ->and($fresh->started_at?->toIso8601String())->toBe('2026-12-18T12:00:00+00:00')
        ->and($fresh->finished_at)->toBeNull()
        ->and($fresh->error_code)->toBeNull()
        ->and($fresh->metadata)->toEqual(['digest_progress' => 0.4, 'context' => 'app/api']);
});

it('uses the documented defaults and has no created_at/updated_at columns', function (): void {
    $deployment = Deployment::factory()->create();
    $step = DeploymentStep::factory()->create(['deployment_id' => $deployment->id]);

    $fresh = $step->fresh();

    expect($fresh->name)->toBe(DeploymentStepName::Clone)
        ->and($fresh->attempt)->toBe(1)
        ->and($fresh->status)->toBe(DeploymentStepStatus::Queued)
        ->and($fresh->started_at)->toBeNull()
        ->and($fresh->finished_at)->toBeNull()
        ->and($fresh->error_code)->toBeNull()
        ->and($fresh->metadata)->toBe([])
        ->and($fresh->usesTimestamps())->toBeFalse();
});

it('relates steps to deployments and deploys steps back', function (): void {
    $deployment = Deployment::factory()->create();

    $clone = DeploymentStep::factory()->create([
        'deployment_id' => $deployment->id,
        'name' => DeploymentStepName::Clone,
    ]);
    $build = DeploymentStep::factory()->create([
        'deployment_id' => $deployment->id,
        'name' => DeploymentStepName::Build,
    ]);

    useTenant(Organization::query()->findOrFail($deployment->organization_id));

    expect($clone->deployment->is($deployment))->toBeTrue()
        ->and($deployment->steps()->count())->toBe(2)
        ->and($deployment->steps->pluck('id')->all())->toContain($clone->id, $build->id);
});

it('maps the build job step sequence in order', function (): void {
    expect(DeploymentStepName::buildSequence())->toBe([
        DeploymentStepName::Clone,
        DeploymentStepName::Build,
        DeploymentStepName::Push,
    ])
        ->and(DeploymentStepName::Clone->isBuildStep())->toBeTrue()
        ->and(DeploymentStepName::Push->isBuildStep())->toBeTrue()
        ->and(DeploymentStepName::Deploy->isBuildStep())->toBeFalse()
        ->and(DeploymentStepStatus::Succeeded->isTerminal())->toBeTrue()
        ->and(DeploymentStepStatus::Failed->isTerminal())->toBeTrue()
        ->and(DeploymentStepStatus::Skipped->isTerminal())->toBeTrue()
        ->and(DeploymentStepStatus::Running->isTerminal())->toBeFalse()
        ->and(DeploymentStepStatus::Queued->isTerminal())->toBeFalse();
});
