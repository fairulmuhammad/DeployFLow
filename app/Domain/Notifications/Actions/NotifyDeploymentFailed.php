<?php

declare(strict_types=1);

namespace App\Domain\Notifications\Actions;

use App\Domain\Deployments\Models\Deployment;
use App\Domain\Notifications\Models\Notification;
use App\Domain\Organizations\Models\OrganizationMember;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * In-app failure notification funnel (DF-029, DATA-MODEL §9).
 *
 * Called INSIDE the existing failure transactions after
 * DeploymentStateMachine::fail(...) — FailJob's failed branch,
 * ReapExpiredLeases exhaustion, and CompleteJob's verification-failure
 * branch. Never called for cancelled or succeeded outcomes.
 *
 * Every organization member (any role) receives one
 * `deployment.failed` row. Deduplication per (user_id, type,
 * data->>'deployment_id') is checked here as a backstop; the callers'
 * idempotent terminal branches already prevent repeat invocation.
 *
 * Delivery isolation: each user's insert runs in a nested transaction
 * (a PostgreSQL savepoint), so a failed insert rolls back only that
 * savepoint and cannot abort the caller's failure transaction. A
 * per-user failure is logged with ids + exception class only (never
 * the exception message or payload content) and delivery continues
 * with the remaining members.
 *
 * The `data` payload carries ids and the failure code only — never
 * failure_reason, messages, or secrets (I-4).
 */
final class NotifyDeploymentFailed
{
    public const TYPE = 'deployment.failed';

    public function __construct(
        private readonly TenantContext $tenantContext,
    ) {}

    public function execute(Deployment $deployment): void
    {
        $organizationId = (string) $deployment->organization_id;

        $this->tenantContext->run($organizationId, function () use ($deployment, $organizationId): void {
            $memberUserIds = OrganizationMember::query()
                ->where('organization_id', $organizationId)
                ->pluck('user_id');

            $payload = [
                'deployment_id' => (string) $deployment->getKey(),
                'environment_id' => (string) $deployment->environment_id,
                'application_id' => (string) $deployment->application_id,
                'status' => 'failed',
                'failure_code' => $deployment->failure_code,
            ];

            foreach ($memberUserIds as $userId) {
                $userId = (string) $userId;

                try {
                    // Nested transaction = savepoint on PostgreSQL: a
                    // failed insert aborts only this savepoint, never
                    // the caller's failure transaction.
                    DB::transaction(function () use ($deployment, $organizationId, $payload, $userId): void {
                        $exists = Notification::query()
                            ->where('user_id', $userId)
                            ->where('type', self::TYPE)
                            ->where('data->deployment_id', (string) $deployment->getKey())
                            ->exists();

                        if ($exists) {
                            return;
                        }

                        Notification::query()->create([
                            'organization_id' => $organizationId,
                            'user_id' => $userId,
                            'type' => self::TYPE,
                            'data' => $payload,
                            'read_at' => null,
                        ]);
                    }, 1);
                } catch (Throwable $throwable) {
                    Log::warning('notification.delivery_failed', [
                        'deployment_id' => (string) $deployment->getKey(),
                        'user_id' => $userId,
                        'error_class' => $throwable::class,
                    ]);
                }
            }
        });
    }
}
