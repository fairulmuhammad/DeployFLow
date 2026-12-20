<?php

declare(strict_types=1);

namespace App\Domain\Deployments\StateMachine;

use App\Domain\Deployments\Enums\DeploymentStatus;
use App\Domain\Deployments\Exceptions\IllegalDeploymentTransition;
use App\Domain\Deployments\Models\Deployment;
use Carbon\CarbonImmutable;

/**
 * Partial DeploymentStateMachine for the DF-018/DF-019 build slice.
 *
 * Owns every deployment status change added in this task. The only allowed
 * transitions are:
 *   queued   -> cloning
 *   cloning  -> building | failed
 *   building -> pushing  | failed
 *   pushing  -> deploying | failed
 *
 * Guard (STATE-MACHINES §1): deploying requires a non-null image_digest
 * (persisted by CompleteJob before the transition, I-5).
 *
 * Same-state is a no-op; terminal states (succeeded, failed, cancelled) are
 * immutable and any attempt to change throws IllegalDeploymentTransition
 * (409 STATE_CONFLICT). DF-021 completes the remaining STATE-MACHINES §1
 * table (health_checking, cancelled, succeeded, events, outbox).
 *
 * `deploying` is deliberately not in BUILD_PHASE_ORDER: advanceTo() is a
 * build-phase-only helper, and adding deploying there would silently
 * swallow backwards moves from deploying instead of rejecting them.
 */
final class DeploymentStateMachine
{
    /** @var array<string, list<string>> */
    private const ALLOWED = [
        'queued' => ['cloning'],
        'cloning' => ['building', 'failed'],
        'building' => ['pushing', 'failed'],
        'pushing' => ['deploying', 'failed'],
    ];

    /**
     * Build-phase progression used by advanceTo() so reclaimed attempts
     * (attempt >= 2) never move a deployment backwards.
     *
     * @var array<string, int>
     */
    private const BUILD_PHASE_ORDER = [
        'queued' => 0,
        'cloning' => 1,
        'building' => 2,
        'pushing' => 3,
    ];

    public function transition(Deployment $deployment, DeploymentStatus $to, ?CarbonImmutable $now = null): Deployment
    {
        $now ??= CarbonImmutable::now();
        $from = $deployment->status;

        if ($from === $to) {
            return $deployment;
        }

        if ($from->isTerminal()) {
            throw new IllegalDeploymentTransition($from->value, $to->value);
        }

        if (! in_array($to->value, self::ALLOWED[$from->value] ?? [], true)) {
            throw new IllegalDeploymentTransition($from->value, $to->value);
        }

        // STATE-MACHINES §1 guard: deploying requires a non-null image_digest.
        if ($to === DeploymentStatus::Deploying
            && ($deployment->image_digest === null || $deployment->image_digest === '')) {
            throw new IllegalDeploymentTransition(
                $from->value,
                $to->value,
                'A deploying transition requires an image digest.',
            );
        }

        // STATE-MACHINES §1 guard: failed requires a non-null failure_code.
        if ($to === DeploymentStatus::Failed
            && ($deployment->failure_code === null || $deployment->failure_code === '')) {
            throw new IllegalDeploymentTransition(
                $from->value,
                $to->value,
                'A failed transition requires a failure code.',
            );
        }

        $deployment->status = $to;

        if ($to === DeploymentStatus::Cloning && $deployment->started_at === null) {
            $deployment->started_at = $now;
        }

        if ($to === DeploymentStatus::Failed) {
            $deployment->finished_at = $now;
        }

        $deployment->save();

        return $deployment;
    }

    /**
     * Resume-aware build-phase advancement for worker start/step reports.
     *
     * On a reclaimed attempt the deployment may already be at or ahead of the
     * reported build phase, so same-state and already-ahead targets are
     * no-ops. Terminal states remain immutable; everything else delegates to
     * transition() so the strict allowed-transition table still applies.
     */
    public function advanceTo(Deployment $deployment, DeploymentStatus $to, ?CarbonImmutable $now = null): Deployment
    {
        $now ??= CarbonImmutable::now();
        $from = $deployment->status;

        if ($from === $to) {
            return $deployment;
        }

        if ($from->isTerminal()) {
            throw new IllegalDeploymentTransition($from->value, $to->value);
        }

        $fromOrder = self::BUILD_PHASE_ORDER[$from->value] ?? null;
        $toOrder = self::BUILD_PHASE_ORDER[$to->value] ?? null;

        if ($fromOrder !== null && $toOrder !== null && $fromOrder > $toOrder) {
            return $deployment;
        }

        return $this->transition($deployment, $to, $now);
    }

    /**
     * Convenience transition for worker-reported failures: records the
     * failure facts then transitions to failed through the same guard.
     */
    public function fail(
        Deployment $deployment,
        string $failureCode,
        ?string $failureReason = null,
        ?CarbonImmutable $now = null,
    ): Deployment {
        if ($deployment->status === DeploymentStatus::Failed) {
            return $deployment;
        }

        $deployment->failure_code = $failureCode;

        if ($failureReason !== null) {
            $deployment->failure_reason = $failureReason;
        }

        return $this->transition($deployment, DeploymentStatus::Failed, $now);
    }
}
