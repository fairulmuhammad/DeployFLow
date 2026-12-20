<?php

declare(strict_types=1);

namespace App\Domain\Deployments\Actions;

use App\Domain\Applications\Models\Application;
use App\Domain\Deployments\Enums\DeploymentStepName;
use App\Domain\Deployments\Enums\ReleaseStatus;
use App\Domain\Deployments\Models\Deployment;
use App\Domain\Deployments\Models\DeploymentEvent;
use App\Domain\Deployments\Models\DeploymentStep;
use App\Domain\Deployments\Models\Release;
use App\Domain\Deployments\Policies\DeploymentPolicy;
use App\Domain\Environments\Models\Environment;
use App\Domain\Identity\Models\User;

/**
 * Deployment detail for the history UI (docs/API.md §5, UI-SPEC §5.6,
 * DF-026): summary, the steps of the LATEST attempt in DATA-MODEL §7
 * order, the ordered event timeline, and the deployment's active
 * release if any.
 *
 * Step metadata is deliberately excluded (it may contain host paths);
 * event metadata is part of the timeline contract. The deployment
 * must already be tenant-resolved by the caller (scoped binding).
 *
 * `can.cancel` is the policy cancel check (developer+) AND the
 * deployment not being terminal — succeeded/failed/cancelled cannot
 * be cancelled (CancelDeployment would throw or no-op).
 * `can.rollback` is the policy rollback check (developer+) AND the
 * deployment being terminal (succeeded/failed/cancelled, DF-028);
 * the `releases` prop lists every release in the deployment's
 * environment, most-recently-activated first, as rollback targets.
 */
final class GetDeployment
{
    public function __construct(
        private readonly DeploymentPolicy $policy,
    ) {}

    /**
     * @return array{deployment: array<string, mixed>, steps: list<array<string, mixed>>, events: list<array<string, mixed>>, release: array<string, mixed>|null, releases: list<array<string, mixed>>, can: array{cancel: bool, rollback: bool}}
     */
    public function execute(Deployment $deployment, ?User $user): array
    {
        $deployment->load([
            'environment:id,name,public_host',
            'triggeredBy:id,name',
            'application:id,name,slug',
        ]);

        /** @var Release|null $release */
        $release = $deployment->release()
            ->where('status', ReleaseStatus::Active->value)
            ->first();

        return [
            'deployment' => $this->detail($deployment),
            'steps' => $this->steps($deployment),
            'events' => $this->events($deployment),
            'release' => $release !== null ? $this->releaseSummary($release) : null,
            'releases' => $this->releases($deployment),
            'can' => [
                'cancel' => $this->policy->cancel($user, $deployment) && ! $deployment->isTerminal(),
                'rollback' => $this->policy->rollback($user, $deployment) && $deployment->isTerminal(),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function detail(Deployment $deployment): array
    {
        /** @var Environment|null $environment */
        $environment = $deployment->getRelation('environment');
        /** @var User|null $actor */
        $actor = $deployment->getRelation('triggeredBy');
        /** @var Application|null $application */
        $application = $deployment->getRelation('application');

        $durationSeconds = null;

        if ($deployment->started_at !== null && $deployment->finished_at !== null) {
            $durationSeconds = (int) $deployment->started_at->diffInSeconds($deployment->finished_at);
        }

        return [
            'id' => (string) $deployment->getKey(),
            'status' => $deployment->status->value,
            'commit_sha' => $deployment->commit_sha,
            'branch' => $deployment->branch,
            'trigger_type' => $deployment->trigger_type->value,
            'image_digest' => $deployment->image_digest,
            'image_uri' => $deployment->image_uri,
            'actor' => $actor !== null ? [
                'id' => (string) $actor->getKey(),
                'name' => $actor->name,
            ] : null,
            'environment' => $environment !== null ? [
                'id' => (string) $environment->getKey(),
                'name' => $environment->name,
                'public_host' => $environment->public_host,
            ] : null,
            'application' => $application !== null ? [
                'id' => (string) $application->getKey(),
                'name' => $application->name,
                'slug' => $application->slug,
            ] : null,
            'failure_code' => $deployment->failure_code,
            'failure_reason' => $deployment->failure_reason,
            'cancellation_requested_at' => $deployment->cancellation_requested_at?->toIso8601String(),
            'created_at' => $deployment->created_at?->toIso8601String(),
            'started_at' => $deployment->started_at?->toIso8601String(),
            'finished_at' => $deployment->finished_at?->toIso8601String(),
            'duration_seconds' => $durationSeconds,
        ];
    }

    /**
     * Steps of the maximum attempt, ordered by the DATA-MODEL §7
     * sequence for this deployment's trigger.
     *
     * @return list<array<string, mixed>>
     */
    private function steps(Deployment $deployment): array
    {
        /** @var int|null $maxAttempt */
        $maxAttempt = DeploymentStep::query()
            ->where('deployment_id', $deployment->getKey())
            ->max('attempt');

        if ($maxAttempt === null) {
            return [];
        }

        $order = array_map(
            static fn (DeploymentStepName $name): string => $name->value,
            DeploymentStepName::forTrigger($deployment->trigger_type),
        );

        $steps = DeploymentStep::query()
            ->where('deployment_id', $deployment->getKey())
            ->where('attempt', $maxAttempt)
            ->get()
            ->sortBy(static function (DeploymentStep $step) use ($order): int {
                $position = array_search($step->name->value, $order, true);

                return $position === false ? PHP_INT_MAX : $position;
            })
            ->values();

        $rows = [];

        foreach ($steps as $step) {
            $rows[] = [
                'id' => (string) $step->getKey(),
                'name' => $step->name->value,
                'attempt' => $step->attempt,
                'status' => $step->status->value,
                'started_at' => $step->started_at?->toIso8601String(),
                'finished_at' => $step->finished_at?->toIso8601String(),
                'error_code' => $step->error_code,
            ];
        }

        return $rows;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function events(Deployment $deployment): array
    {
        $rows = [];

        /** @var iterable<DeploymentEvent> $events */
        $events = $deployment->events()->orderBy('sequence')->get();

        foreach ($events as $event) {
            $rows[] = [
                'sequence' => $event->sequence,
                'type' => $event->type,
                'message' => $event->message,
                'metadata' => $event->metadata,
                'created_at' => $event->created_at?->toIso8601String(),
            ];
        }

        return $rows;
    }

    /**
     * Releases in the deployment's environment, most recently
     * activated first (activated_at desc, nulls last; created_at desc
     * tiebreak), as rollback targets (DF-028), capped at the latest
     * 50 so a long-lived environment cannot bloat the detail page
     * payload — the rollback dialog only ever needs recent targets.
     *
     * @return list<array<string, mixed>>
     */
    private function releases(Deployment $deployment): array
    {
        $releases = Release::query()
            ->where('organization_id', $deployment->organization_id)
            ->where('environment_id', $deployment->environment_id)
            ->orderByRaw('activated_at DESC NULLS LAST')
            ->orderByDesc('created_at')
            ->limit(50)
            ->get();

        $rows = [];

        foreach ($releases as $release) {
            $rows[] = [
                'id' => (string) $release->getKey(),
                'slot' => $release->slot->value,
                'status' => $release->status->value,
                'image_digest' => $release->image_digest,
                'activated_at' => $release->activated_at?->toIso8601String(),
                'deployment_id' => $release->deployment_id,
                'is_current_source' => $release->deployment_id === $deployment->getKey(),
            ];
        }

        return $rows;
    }

    /**
     * @return array<string, mixed>
     */
    private function releaseSummary(Release $release): array
    {
        return [
            'id' => (string) $release->getKey(),
            'slot' => $release->slot->value,
            'status' => $release->status->value,
            'image_digest' => $release->image_digest,
            'activated_at' => $release->activated_at?->toIso8601String(),
        ];
    }
}
