<?php

declare(strict_types=1);

namespace App\Domain\Deployments\Models;

use Carbon\CarbonImmutable;
use Database\Factories\DeploymentLogFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One uploaded log chunk index row (DATA-MODEL §7, DF-020). The chunk
 * content itself lives in object storage under storage_key; PostgreSQL
 * stores only this index. Append-only: created_at only, no updated_at.
 *
 * There is no organization_id column (the documented table has none), so
 * this model intentionally does NOT use BelongsToOrganization — tenant
 * isolation is inherited from the parent deployment, exactly like
 * DeploymentStep. Callers must scope by an already tenant-resolved
 * deployment (route binding / lease-guarded job).
 *
 * @property string $id
 * @property string $deployment_id
 * @property string|null $step_id
 * @property int $sequence
 * @property string $storage_key
 * @property int $size_bytes
 * @property CarbonImmutable|null $created_at
 */
#[Fillable([
    'deployment_id',
    'step_id',
    'sequence',
    'storage_key',
    'size_bytes',
    'created_at',
])]
final class DeploymentLog extends Model
{
    /** @use HasFactory<DeploymentLogFactory> */
    use HasFactory;

    use HasUuids;

    public const UPDATED_AT = null;

    protected static function newFactory(): DeploymentLogFactory
    {
        return DeploymentLogFactory::new();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'sequence' => 'integer',
            'size_bytes' => 'integer',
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

    /**
     * @return BelongsTo<DeploymentStep, $this>
     */
    public function step(): BelongsTo
    {
        return $this->belongsTo(DeploymentStep::class, 'step_id');
    }
}
