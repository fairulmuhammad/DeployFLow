<?php

declare(strict_types=1);

namespace App\Domain\Deployments\Models;

use App\Domain\Deployments\Enums\ReleaseSlot;
use App\Domain\Deployments\Enums\ReleaseStatus;
use App\Domain\Environments\Models\Environment;
use App\Domain\Organizations\Models\Organization;
use App\Domain\Tenancy\BelongsToOrganization;
use Carbon\CarbonImmutable;
use Database\Factories\ReleaseFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Immutable image reference activated for an environment slot
 * (DATA-MODEL §releases, ADR-009). Exactly one active release per
 * environment (partial unique index); activation/deactivation happen
 * in CompleteJob's deploy completion transaction (DF-025).
 *
 * @property string $id
 * @property string $organization_id
 * @property string $deployment_id
 * @property string $environment_id
 * @property string $image_uri
 * @property string $image_digest
 * @property ReleaseSlot $slot
 * @property ReleaseStatus $status
 * @property CarbonImmutable|null $activated_at
 * @property CarbonImmutable|null $deactivated_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable([
    'organization_id',
    'deployment_id',
    'environment_id',
    'image_uri',
    'image_digest',
    'slot',
    'status',
    'activated_at',
    'deactivated_at',
])]
final class Release extends Model
{
    use BelongsToOrganization;

    /** @use HasFactory<ReleaseFactory> */
    use HasFactory;

    use HasUuids;

    protected static function newFactory(): ReleaseFactory
    {
        return ReleaseFactory::new();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'slot' => ReleaseSlot::class,
            'status' => ReleaseStatus::class,
            'activated_at' => 'immutable_datetime',
            'deactivated_at' => 'immutable_datetime',
        ];
    }

    public function isActive(): bool
    {
        return $this->status->isActive();
    }

    /**
     * @return BelongsTo<Organization, $this>
     */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /**
     * @return BelongsTo<Deployment, $this>
     */
    public function deployment(): BelongsTo
    {
        return $this->belongsTo(Deployment::class);
    }

    /**
     * @return BelongsTo<Environment, $this>
     */
    public function environment(): BelongsTo
    {
        return $this->belongsTo(Environment::class);
    }
}
