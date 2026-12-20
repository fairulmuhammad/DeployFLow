<?php

declare(strict_types=1);

namespace App\Domain\Deployments\Models;

use Carbon\CarbonImmutable;
use Database\Factories\DeploymentEventFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One append-only deployment timeline row (DATA-MODEL §7, DF-021).
 *
 * There is no organization_id column, so this model intentionally does
 * NOT use BelongsToOrganization — tenant isolation is inherited from the
 * parent deployment, exactly like DeploymentLog/DeploymentStep. Callers
 * must scope by an already tenant-resolved deployment.
 *
 * @property string $id
 * @property string $deployment_id
 * @property int $sequence
 * @property string $type
 * @property string $message
 * @property array<string, mixed> $metadata
 * @property CarbonImmutable|null $created_at
 */
#[Fillable([
    'deployment_id',
    'sequence',
    'type',
    'message',
    'metadata',
    'created_at',
])]
final class DeploymentEvent extends Model
{
    /** @use HasFactory<DeploymentEventFactory> */
    use HasFactory;

    use HasUuids;

    public const UPDATED_AT = null;

    protected static function newFactory(): DeploymentEventFactory
    {
        return DeploymentEventFactory::new();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'sequence' => 'integer',
            'metadata' => 'array',
            'created_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<Deployment, $this>
     */
    public function deployment(): BelongsTo
    {
        return $this->belongsTo(Deployment::class);
    }
}
