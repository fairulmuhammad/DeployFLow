<?php

declare(strict_types=1);

namespace App\Domain\GitHub\Models;

use App\Domain\Organizations\Models\Organization;
use App\Domain\Tenancy\BelongsToOrganization;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Persisted GitHub webhook event; one row per unique GitHub delivery id.
 *
 * Events that cannot be mapped to a tenant retain `organization_id = null`;
 * no tenant-owned repository/application writes occur for those events.
 *
 * @property string $delivery_id
 * @property string $event_type
 * @property string|null $action
 * @property string|null $organization_id
 * @property int|null $installation_external_id
 * @property int|null $repository_external_id
 * @property array<string, mixed> $payload
 * @property string $payload_sha256
 * @property string $status
 * @property string|null $error
 * @property Carbon $received_at
 * @property Carbon|null $processed_at
 */
#[Fillable([
    'delivery_id',
    'event_type',
    'action',
    'organization_id',
    'installation_external_id',
    'repository_external_id',
    'payload',
    'payload_sha256',
    'status',
    'error',
    'received_at',
    'processed_at',
])]
class GitHubWebhookEvent extends Model
{
    use BelongsToOrganization;
    use HasUuids;

    protected $table = 'github_webhook_events';

    public const CREATED_AT = null;

    public const UPDATED_AT = null;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'installation_external_id' => 'integer',
            'repository_external_id' => 'integer',
            'payload' => 'array',
            'received_at' => 'datetime',
            'processed_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Organization, $this>
     */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }
}
