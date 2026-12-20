<?php

declare(strict_types=1);

namespace App\Domain\Deployments\StateMachine;

use App\Domain\Deployments\Enums\DeploymentStatus;
use App\Domain\Deployments\Exceptions\IllegalDeploymentTransition;
use App\Domain\Deployments\Models\Deployment;
use App\Domain\Deployments\Models\DeploymentEvent;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * DeploymentStateMachine (STATE-MACHINES §1, completed in DF-021).
 *
 * The only writer of deployments.status. Allowed transitions:
 *   queued         -> cloning | deploying | failed | cancelled
 *   cloning        -> building | failed | cancelled
 *   building       -> pushing | failed | cancelled
 *   pushing        -> deploying | failed | cancelled
 *   deploying      -> health_checking | failed | cancelled
 *   health_checking-> succeeded | failed | cancelled
 *
 * `queued -> failed` formalizes the DF-017 reaper-exhausted path (a job
 * that exhausts its attempts before ever starting a step).
 * `queued -> deploying` is the rollback entry path (DF-022): a rollback
 * deployment never clones/builds, so its agent starts it straight into
 * deploying. The deploying guard still requires a non-empty image_digest
 * (rollback deployments carry the target release digest; normal deploy
 * jobs start from an already-deploying deployment whose digest was
 * persisted by build completion).
 *
 * Guards (STATE-MACHINES §1):
 *  - failed requires a non-empty failure_code;
 *  - deploying and succeeded require a non-empty image_digest;
 *  - succeeded, failed, and cancelled stamp finished_at.
 *
 * Same-state is a no-op (no event row). Terminal states are immutable.
 *
 * CONTRACT: callers MUST invoke transition()/advanceTo()/fail()/cancel()/
 * recordEvent() inside a DB::transaction AND must hold the deployment
 * row locked FOR UPDATE within that transaction before calling (the
 * lock is what makes the max(sequence)+1 event allocation race-free;
 * the unique(deployment_id, sequence) index remains the backstop).
 * Every successful status change writes its deployment_events row
 * inside transition() in that same transaction (I-7), so a rollback
 * discards both the change and the event. All current callers are
 * compliant: StartJob/ReportJobStep/FailJob/CompleteJob lock the
 * deployment via LeaseGuard::lockDeployment inside DB::transaction;
 * CancelDeployment and HandleDeploymentCancelRequested lock the row
 * themselves; ReapExpiredLeases locks it in propagateExhaustion;
 * CreateDeployment writes the seq-1 event for a row it has just
 * inserted inside its own transaction (no concurrent writer can hold
 * that row). New callers must do the same.
 *
 * Event message format is pinned: "{from} → {to}" using the status
 * values, with "none" as the from value for the creation event
 * (e.g. "none → queued"). Metadata is {from, to} with from=null on
 * creation, plus failure_code when the target is failed.
 */
final class DeploymentStateMachine
{
    /** @var array<string, list<string>> */
    private const ALLOWED = [
        'queued' => ['cloning', 'deploying', 'failed', 'cancelled'],
        'cloning' => ['building', 'failed', 'cancelled'],
        'building' => ['pushing', 'failed', 'cancelled'],
        'pushing' => ['deploying', 'failed', 'cancelled'],
        'deploying' => ['health_checking', 'failed', 'cancelled'],
        'health_checking' => ['succeeded', 'failed', 'cancelled'],
    ];

    /**
     * Forward progression used by advanceTo() so reclaimed attempts
     * (attempt >= 2) never move a deployment backwards. Terminal and
     * failed/cancelled targets are deliberately absent: advanceTo()
     * delegates those to transition(), which applies the strict table.
     *
     * @var array<string, int>
     */
    private const PHASE_ORDER = [
        'queued' => 0,
        'cloning' => 1,
        'building' => 2,
        'pushing' => 3,
        'deploying' => 4,
        'health_checking' => 5,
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

        // STATE-MACHINES §1 guard: deploying and succeeded require a
        // non-null image_digest (persisted by CompleteJob before the
        // deploying transition, I-5).
        if (($to === DeploymentStatus::Deploying || $to === DeploymentStatus::Succeeded)
            && ($deployment->image_digest === null || $deployment->image_digest === '')) {
            throw new IllegalDeploymentTransition(
                $from->value,
                $to->value,
                'A '.$to->value.' transition requires an image digest.',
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

        if (($to === DeploymentStatus::Cloning || $to === DeploymentStatus::Deploying)
            && $deployment->started_at === null) {
            $deployment->started_at = $now;
        }

        if ($to === DeploymentStatus::Succeeded
            || $to === DeploymentStatus::Failed
            || $to === DeploymentStatus::Cancelled) {
            $deployment->finished_at = $now;
        }

        $deployment->save();

        $metadata = ['from' => $from->value, 'to' => $to->value];

        if ($to === DeploymentStatus::Failed) {
            $metadata['failure_code'] = $deployment->failure_code;
        }

        $this->recordEvent(
            $deployment,
            'status_changed',
            $from->value.' → '.$to->value,
            $metadata,
            $now,
        );

        return $deployment;
    }

    /**
     * Resume-aware forward advancement for worker start/step reports.
     *
     * On a reclaimed attempt the deployment may already be at or ahead of
     * the reported phase, so same-state and already-ahead targets are
     * no-ops. Terminal states remain immutable; everything else delegates
     * to transition() so the strict allowed-transition table still applies.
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

        $fromOrder = self::PHASE_ORDER[$from->value] ?? null;
        $toOrder = self::PHASE_ORDER[$to->value] ?? null;

        if ($fromOrder !== null && $toOrder !== null && $fromOrder > $toOrder) {
            return $deployment;
        }

        return $this->transition($deployment, $to, $now);
    }

    /**
     * Convenience transition for worker-reported (or control-plane
     * derived) failures: records the failure facts then transitions to
     * failed through the same guard.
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

    /**
     * Convenience transition to cancelled. Cancelled needs no failure
     * code by guard, but callers that terminate for a user cancellation
     * may record failure_code='CANCELLED' (and a reason) for continuity
     * before the transition; those facts persist with the transition.
     */
    public function cancel(
        Deployment $deployment,
        ?string $failureCode = null,
        ?string $failureReason = null,
        ?CarbonImmutable $now = null,
    ): Deployment {
        if ($deployment->status === DeploymentStatus::Cancelled) {
            return $deployment;
        }

        if ($failureCode !== null && $failureCode !== '') {
            $deployment->failure_code = $failureCode;
        }

        if ($failureReason !== null) {
            $deployment->failure_reason = $failureReason;
        }

        return $this->transition($deployment, DeploymentStatus::Cancelled, $now);
    }

    /**
     * Append a deployment_events row with the next sequence for the
     * deployment. MUST be called inside the caller's transaction (see
     * the class contract); transition() writes its event through here.
     *
     * @param  array<string, mixed>  $metadata
     */
    public function recordEvent(
        Deployment $deployment,
        string $type,
        string $message,
        array $metadata = [],
        ?CarbonImmutable $now = null,
    ): DeploymentEvent {
        $now ??= CarbonImmutable::now();

        $sequence = (int) (DB::table('deployment_events')
            ->where('deployment_id', $deployment->id)
            ->max('sequence') ?? 0) + 1;

        return DeploymentEvent::query()->create([
            'deployment_id' => $deployment->id,
            'sequence' => $sequence,
            'type' => $type,
            'message' => $message,
            'metadata' => $metadata,
            'created_at' => $now,
        ]);
    }

    /**
     * Pinned status-change message: "{from} → {to}" (creation uses
     * "none" for the from side, e.g. "none → queued").
     */
    public static function statusChangedMessage(?DeploymentStatus $from, DeploymentStatus $to): string
    {
        $fromValue = $from === null ? 'none' : $from->value;

        return $fromValue.' → '.$to->value;
    }
}
