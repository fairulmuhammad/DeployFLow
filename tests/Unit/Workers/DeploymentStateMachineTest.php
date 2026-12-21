<?php

declare(strict_types=1);

use App\Domain\Deployments\Enums\DeploymentStatus;
use App\Domain\Deployments\Exceptions\IllegalDeploymentTransition;
use App\Domain\Deployments\Models\Deployment;
use App\Domain\Deployments\StateMachine\DeploymentStateMachine;
use App\Domain\Organizations\Models\Organization;
use App\Domain\Tenancy\BelongsToOrganizationScope;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/**
 * @return array<string, list<string>>
 */
function stateMachineTestAllowed(): array
{
    return [
        // DF-022: queued -> deploying is the rollback entry path.
        'queued' => ['cloning', 'deploying', 'failed', 'cancelled'],
        'cloning' => ['building', 'failed', 'cancelled'],
        'building' => ['pushing', 'failed', 'cancelled'],
        'pushing' => ['deploying', 'failed', 'cancelled'],
        'deploying' => ['health_checking', 'failed', 'cancelled'],
        'health_checking' => ['succeeded', 'failed', 'cancelled'],
    ];
}

it('exhaustively enforces the complete DF-021 transition table for every status pair', function (): void {
    $base = CarbonImmutable::parse('2026-12-18 12:00:00');
    $this->travelTo($base);

    $deployment = Deployment::factory()->create();
    $id = $deployment->id;
    $allowed = stateMachineTestAllowed();
    $machine = app(DeploymentStateMachine::class);
    $transitionAt = $base->addSeconds(5);
    $issues = [];

    foreach (DeploymentStatus::cases() as $from) {
        foreach (DeploymentStatus::cases() as $to) {
            DB::table('deployment_events')->where('deployment_id', $id)->delete();
            DB::table('deployments')->where('id', $id)->update([
                'status' => $from->value,
                'failure_code' => $to === DeploymentStatus::Failed ? 'BUILD_FAILED' : null,
                'failure_reason' => null,
                'image_digest' => in_array($to, [DeploymentStatus::Deploying, DeploymentStatus::Succeeded], true) ? 'sha256:'.str_repeat('a', 64) : null,
                'started_at' => null,
                'finished_at' => null,
            ]);

            $fresh = Deployment::query()
                ->withoutGlobalScope(BelongsToOrganizationScope::class)
                ->findOrFail($id);

            $expectedAllowed = $from === $to
                || in_array($to->value, $allowed[$from->value] ?? [], true);

            try {
                $result = $machine->transition($fresh, $to, $transitionAt);

                if (! $expectedAllowed) {
                    $issues[] = "{$from->value} -> {$to->value} should have been rejected";

                    continue;
                }

                if ($result->status !== $to) {
                    $issues[] = "{$from->value} -> {$to->value} returned {$result->status->value}";
                }

                $persisted = DB::table('deployments')->where('id', $id)->value('status');

                if ($persisted !== $to->value) {
                    $issues[] = "{$from->value} -> {$to->value} persisted {$persisted}";
                }
            } catch (IllegalDeploymentTransition $exception) {
                if ($expectedAllowed) {
                    $issues[] = "{$from->value} -> {$to->value} threw unexpectedly";

                    continue;
                }

                if ($exception->failureCode() !== 'STATE_CONFLICT'
                    || $exception->from !== $from->value
                    || $exception->to !== $to->value) {
                    $issues[] = "{$from->value} -> {$to->value} threw an unexpected exception shape";
                }

                $persisted = DB::table('deployments')->where('id', $id)->value('status');

                if ($persisted !== $from->value) {
                    $issues[] = "{$from->value} -> {$to->value} changed status despite rejection";
                }
            }
        }
    }

    expect($issues)->toBe([]);
});

it('treats same-state transitions as no-ops, including terminal states', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-18 12:00:00'));

    $deployment = Deployment::factory()->create(['status' => DeploymentStatus::Succeeded]);
    useTenant(Organization::query()->findOrFail($deployment->organization_id));

    $machine = app(DeploymentStateMachine::class);
    $result = $machine->transition($deployment, DeploymentStatus::Succeeded);

    expect($result->status)->toBe(DeploymentStatus::Succeeded)
        ->and($deployment->fresh()->status)->toBe(DeploymentStatus::Succeeded);
});

it('stamps started_at once on cloning and finished_at on failure', function (): void {
    $base = CarbonImmutable::parse('2026-12-18 12:00:00');
    $this->travelTo($base);

    $deployment = Deployment::factory()->create();
    $machine = app(DeploymentStateMachine::class);

    $machine->transition($deployment, DeploymentStatus::Cloning, $base->addSeconds(2));

    expect($deployment->started_at?->toIso8601String())->toBe('2026-12-18T12:00:02+00:00')
        ->and($deployment->finished_at)->toBeNull();

    $this->travel(10)->seconds();
    $machine->transition($deployment, DeploymentStatus::Cloning, $base->addSeconds(12));

    expect($deployment->started_at?->toIso8601String())->toBe('2026-12-18T12:00:02+00:00');

    $this->travel(5)->seconds();
    $machine->fail($deployment, 'GIT_CLONE_FAILED', 'Clone failed.', $base->addSeconds(17));

    expect($deployment->status)->toBe(DeploymentStatus::Failed)
        ->and($deployment->failure_code)->toBe('GIT_CLONE_FAILED')
        ->and($deployment->failure_reason)->toBe('Clone failed.')
        ->and($deployment->finished_at?->toIso8601String())->toBe('2026-12-18T12:00:17+00:00')
        ->and($deployment->started_at?->toIso8601String())->toBe('2026-12-18T12:00:02+00:00');

    useTenant(Organization::query()->findOrFail($deployment->organization_id));
    $persisted = $deployment->fresh();

    expect($persisted->status)->toBe(DeploymentStatus::Failed)
        ->and($persisted->failure_code)->toBe('GIT_CLONE_FAILED')
        ->and($persisted->finished_at?->toIso8601String())->toBe('2026-12-18T12:00:17+00:00');
});

it('allows pushing to deploying when an image digest is present', function (): void {
    $deployment = Deployment::factory()->create(['status' => DeploymentStatus::Pushing]);
    $deployment->image_digest = 'sha256:'.str_repeat('a', 64);
    $deployment->save();

    $machine = app(DeploymentStateMachine::class);
    $result = $machine->transition($deployment, DeploymentStatus::Deploying);

    expect($result->status)->toBe(DeploymentStatus::Deploying);

    useTenant(Organization::query()->findOrFail($deployment->organization_id));

    expect($deployment->fresh()->status)->toBe(DeploymentStatus::Deploying)
        ->and($deployment->fresh()->image_digest)->toBe('sha256:'.str_repeat('a', 64));
});

it('rejects pushing to deploying without an image digest', function (): void {
    $deployment = Deployment::factory()->create(['status' => DeploymentStatus::Pushing]);
    $machine = app(DeploymentStateMachine::class);

    try {
        $machine->transition($deployment, DeploymentStatus::Deploying);
        $this->fail('Expected IllegalDeploymentTransition');
    } catch (IllegalDeploymentTransition $exception) {
        expect($exception->failureCode())->toBe('STATE_CONFLICT')
            ->and($exception->from)->toBe('pushing')
            ->and($exception->to)->toBe('deploying');
    }

    useTenant(Organization::query()->findOrFail($deployment->organization_id));

    expect($deployment->fresh()->status)->toBe(DeploymentStatus::Pushing)
        ->and($deployment->fresh()->image_digest)->toBeNull();
});

it('requires a failure code to transition to failed', function (): void {
    $deployment = Deployment::factory()->create(['status' => DeploymentStatus::Cloning]);
    $machine = app(DeploymentStateMachine::class);

    try {
        $machine->transition($deployment, DeploymentStatus::Failed);
        $this->fail('Expected IllegalDeploymentTransition');
    } catch (IllegalDeploymentTransition $exception) {
        expect($exception->failureCode())->toBe('STATE_CONFLICT')
            ->and($exception->from)->toBe('cloning')
            ->and($exception->to)->toBe('failed');
    }

    useTenant(Organization::query()->findOrFail($deployment->organization_id));

    expect($deployment->fresh()->status)->toBe(DeploymentStatus::Cloning)
        ->and($deployment->fresh()->failure_code)->toBeNull();
});

it('keeps terminal states immutable, including through fail()', function (DeploymentStatus $terminal): void {
    // One captured instant for both stamps: capturing finished_at
    // before the factory created_at crosses a second boundary and
    // violates deployments_finished_after_created_check (CI flake
    // found on DF-030 PR #36, fixed here deterministically).
    $now = now();

    $deployment = Deployment::factory()->create([
        'status' => $terminal,
        'failure_code' => $terminal === DeploymentStatus::Failed ? 'BUILD_FAILED' : null,
        'created_at' => $now,
        'finished_at' => $terminal === DeploymentStatus::Failed ? $now : null,
    ]);
    useTenant(Organization::query()->findOrFail($deployment->organization_id));

    $machine = app(DeploymentStateMachine::class);

    try {
        $machine->transition($deployment, DeploymentStatus::Cloning);
        $this->fail('Expected IllegalDeploymentTransition');
    } catch (IllegalDeploymentTransition $exception) {
        expect($exception->failureCode())->toBe('STATE_CONFLICT')
            ->and($exception->from)->toBe($terminal->value)
            ->and($exception->to)->toBe('cloning');
    }

    if ($terminal === DeploymentStatus::Failed) {
        $result = $machine->fail($deployment, 'BUILD_TIMEOUT', 'Should not overwrite.');
        expect($result->status)->toBe(DeploymentStatus::Failed);
    } else {
        expect(fn () => $machine->fail($deployment, 'BUILD_FAILED', 'Should not apply.'))
            ->toThrow(IllegalDeploymentTransition::class);
    }

    $persisted = $deployment->fresh();

    expect($persisted->status)->toBe($terminal)
        ->and($persisted->failure_code)->toBe($terminal === DeploymentStatus::Failed ? 'BUILD_FAILED' : null)
        ->and($persisted->failure_reason)->toBeNull();
})->with([
    'succeeded' => [DeploymentStatus::Succeeded],
    'failed' => [DeploymentStatus::Failed],
    'cancelled' => [DeploymentStatus::Cancelled],
]);

it('advanceTo transitions queued to cloning and no-ops once the deployment is ahead', function (): void {
    $base = CarbonImmutable::parse('2026-12-18 12:00:00');
    $this->travelTo($base);

    $deployment = Deployment::factory()->create();
    $machine = app(DeploymentStateMachine::class);

    $machine->advanceTo($deployment, DeploymentStatus::Cloning, $base);

    expect($deployment->status)->toBe(DeploymentStatus::Cloning)
        ->and($deployment->started_at?->toIso8601String())->toBe('2026-12-18T12:00:00+00:00');

    // Same-state is a no-op and preserves started_at.
    $machine->advanceTo($deployment, DeploymentStatus::Cloning, $base->addSeconds(5));

    expect($deployment->started_at?->toIso8601String())->toBe('2026-12-18T12:00:00+00:00');

    // Retried clone/build reports must not move a building/pushing deployment back.
    $machine->advanceTo($deployment, DeploymentStatus::Building, $base->addSeconds(10));

    expect($deployment->status)->toBe(DeploymentStatus::Building);

    $machine->advanceTo($deployment, DeploymentStatus::Cloning, $base->addSeconds(15));

    expect($deployment->status)->toBe(DeploymentStatus::Building);

    $machine->advanceTo($deployment, DeploymentStatus::Pushing, $base->addSeconds(20));
    $machine->advanceTo($deployment, DeploymentStatus::Building, $base->addSeconds(25));
    $machine->advanceTo($deployment, DeploymentStatus::Cloning, $base->addSeconds(30));

    expect($deployment->status)->toBe(DeploymentStatus::Pushing);

    useTenant(Organization::query()->findOrFail($deployment->organization_id));

    expect($deployment->fresh()->status)->toBe(DeploymentStatus::Pushing);
});

it('advanceTo keeps terminal states immutable and delegates non-build-phase targets to transition', function (): void {
    $deployment = Deployment::factory()->create(['status' => DeploymentStatus::Succeeded]);
    $machine = app(DeploymentStateMachine::class);

    expect($machine->advanceTo($deployment, DeploymentStatus::Succeeded)->status)->toBe(DeploymentStatus::Succeeded)
        ->and(fn () => $machine->advanceTo($deployment, DeploymentStatus::Cloning))
        ->toThrow(IllegalDeploymentTransition::class);

    expect($deployment->status)->toBe(DeploymentStatus::Succeeded);

    $queued = Deployment::factory()->create();
    $deploying = Deployment::factory()->create(['status' => DeploymentStatus::Deploying]);

    // queued -> failed is legal in the complete table, but the failed
    // guard (failure_code required) still rejects advanceTo without one.
    expect(fn () => $machine->advanceTo($queued, DeploymentStatus::Failed))
        ->toThrow(IllegalDeploymentTransition::class);

    // DF-021: deploying is in PHASE_ORDER now, so advancing backwards
    // is an ahead no-op rather than a rejection.
    expect($machine->advanceTo($deploying, DeploymentStatus::Cloning)->status)
        ->toBe(DeploymentStatus::Deploying);

    expect($queued->status)->toBe(DeploymentStatus::Queued)
        ->and($queued->failure_code)->toBeNull()
        ->and($deploying->status)->toBe(DeploymentStatus::Deploying);

    useTenant(Organization::query()->findOrFail($queued->organization_id));

    expect($queued->fresh()->status)->toBe(DeploymentStatus::Queued);

    useTenant(Organization::query()->findOrFail($deploying->organization_id));

    expect($deploying->fresh()->status)->toBe(DeploymentStatus::Deploying);

    useTenant(Organization::query()->findOrFail($deployment->organization_id));

    expect($deployment->fresh()->status)->toBe(DeploymentStatus::Succeeded);
});

it('allows deploying to failed only with a failure code (DF-021)', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-18 12:00:00'));
    $deployment = Deployment::factory()->create(['status' => DeploymentStatus::Deploying]);
    $machine = app(DeploymentStateMachine::class);

    expect(fn () => $machine->transition($deployment, DeploymentStatus::Failed))
        ->toThrow(IllegalDeploymentTransition::class);

    expect($deployment->status)->toBe(DeploymentStatus::Deploying);

    $machine->fail($deployment, 'CONTAINER_START_FAILED', 'Container failed.', CarbonImmutable::now());

    expect($deployment->status)->toBe(DeploymentStatus::Failed)
        ->and($deployment->failure_code)->toBe('CONTAINER_START_FAILED')
        ->and($deployment->finished_at)->not->toBeNull();
});

it('requires an image digest for succeeded and stamps finished_at', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-18 12:00:00'));
    $deployment = Deployment::factory()->create(['status' => DeploymentStatus::HealthChecking]);
    $machine = app(DeploymentStateMachine::class);
    $now = CarbonImmutable::parse('2026-12-18 12:00:00');

    expect(fn () => $machine->transition($deployment, DeploymentStatus::Succeeded, $now))
        ->toThrow(IllegalDeploymentTransition::class);

    $deployment->image_digest = 'sha256:'.str_repeat('a', 64);
    $deployment->save();

    $machine->transition($deployment, DeploymentStatus::Succeeded, $now);

    expect($deployment->status)->toBe(DeploymentStatus::Succeeded)
        ->and($deployment->finished_at?->toIso8601String())->toBe('2026-12-18T12:00:00+00:00');
});

it('writes a deployment_events row per successful transition with increasing sequences', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-18 12:00:00'));
    $deployment = Deployment::factory()->create();
    $machine = app(DeploymentStateMachine::class);
    $base = CarbonImmutable::parse('2026-12-18 12:00:00');

    $machine->transition($deployment, DeploymentStatus::Cloning, $base->addSeconds(1));
    $machine->transition($deployment, DeploymentStatus::Building, $base->addSeconds(2));
    $deployment->failure_code = 'BUILD_FAILED';
    $machine->transition($deployment, DeploymentStatus::Failed, $base->addSeconds(3));

    $events = DB::table('deployment_events')->where('deployment_id', $deployment->id)
        ->orderBy('sequence')->get();

    expect($events)->toHaveCount(3)
        ->and($events[0]->sequence)->toBe(1)
        ->and($events[0]->type)->toBe('status_changed')
        ->and($events[0]->message)->toBe('queued → cloning')
        ->and($events[1]->sequence)->toBe(2)
        ->and($events[1]->message)->toBe('cloning → building')
        ->and($events[2]->sequence)->toBe(3)
        ->and($events[2]->message)->toBe('building → failed');

    $meta2 = json_decode((string) $events[2]->metadata, true);
    $meta0 = json_decode((string) $events[0]->metadata, true);

    expect($meta0)->toMatchArray(['from' => 'queued', 'to' => 'cloning'])
        ->and($meta2)->toMatchArray(['from' => 'building', 'to' => 'failed', 'failure_code' => 'BUILD_FAILED']);
});

it('writes no event on same-state no-op or rejected transitions', function (): void {
    $deployment = Deployment::factory()->create(['status' => DeploymentStatus::Cloning]);
    $machine = app(DeploymentStateMachine::class);

    $machine->transition($deployment, DeploymentStatus::Cloning);

    try {
        $machine->transition($deployment, DeploymentStatus::Succeeded);
        $this->fail('Expected IllegalDeploymentTransition');
    } catch (IllegalDeploymentTransition) {
        // expected
    }

    expect(DB::table('deployment_events')->where('deployment_id', $deployment->id)->count())->toBe(0);
});

it('cancel() transitions to cancelled, stamps finished_at, and is idempotent', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-18 12:00:00'));
    $deployment = Deployment::factory()->create(['status' => DeploymentStatus::Building]);
    $machine = app(DeploymentStateMachine::class);
    $now = CarbonImmutable::parse('2026-12-18 12:00:00');

    $machine->cancel($deployment, 'CANCELLED', 'Cancelled by user.', $now);

    expect($deployment->status)->toBe(DeploymentStatus::Cancelled)
        ->and($deployment->failure_code)->toBe('CANCELLED')
        ->and($deployment->finished_at?->toIso8601String())->toBe('2026-12-18T12:00:00+00:00');

    $count = DB::table('deployment_events')->where('deployment_id', $deployment->id)->count();

    $machine->cancel($deployment, 'CANCELLED', 'Again.', $now->addSeconds(30));

    expect(DB::table('deployment_events')->where('deployment_id', $deployment->id)->count())->toBe($count)
        ->and($deployment->failure_reason)->toBe('Cancelled by user.');
});
