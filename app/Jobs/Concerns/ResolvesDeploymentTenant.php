<?php

declare(strict_types=1);

namespace App\Jobs\Concerns;

use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use JsonException;

/**
 * Tenant establishment for deployment outbox consumers (I-2).
 *
 * The organization is established BEFORE any tenant-owned query: from
 * the constructor argument (relay passes the outbox payload's
 * organization_id), falling back to the outbox payload itself and
 * finally to a query-builder read of the deployment's organization_id
 * (legacy/manual dispatches without either). The two query-builder
 * reads are discovery-only — they select a single organization_id to
 * scope every subsequent tenant-owned query; they never bypass the
 * scope for tenant data itself.
 *
 * Using classes must expose public readonly ?string $organizationId,
 * $outboxId and string $deploymentId properties.
 */
trait ResolvesDeploymentTenant
{
    protected function establishDeploymentTenant(): bool
    {
        $organizationId = $this->organizationId;

        if (($organizationId === null || $organizationId === '') && $this->outboxId !== null) {
            $payload = DB::table('outbox_messages')
                ->where('id', $this->outboxId)
                ->value('payload');

            if (is_string($payload)) {
                try {
                    /** @var mixed $decoded */
                    $decoded = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);

                    if (is_array($decoded) && isset($decoded['organization_id']) && is_string($decoded['organization_id'])) {
                        $organizationId = $decoded['organization_id'];
                    }
                } catch (JsonException) {
                    $organizationId = null;
                }
            }
        }

        if ($organizationId === null || $organizationId === '') {
            $discovered = DB::table('deployments')
                ->where('id', $this->deploymentId)
                ->value('organization_id');

            $organizationId = is_string($discovered) ? $discovered : null;
        }

        if ($organizationId === null || $organizationId === '') {
            return false;
        }

        app(TenantContext::class)->for($organizationId);

        return true;
    }
}
