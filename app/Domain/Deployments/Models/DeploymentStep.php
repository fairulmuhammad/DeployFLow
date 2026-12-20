<?php

declare(strict_types=1);

namespace App\Domain\Deployments\Models;

use App\Domain\Deployments\Enums\DeploymentStepName;
use App\Domain\Deployments\Enums\DeploymentStepStatus;
use Carbon\CarbonImmutable;
use Database\Factories\DeploymentStepFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One recorded step of a deployment attempt (DATA-MODEL §7). Tenant ownership
 * is inherited from the parent deployment; there is no organization_id column.
 * No created_at/updated_at per the documented schema: started_at/finished_at
 * are the lifecycle timestamps.
 *
 * @property string $id
 * @property string $deployment_id
 * @property DeploymentStepName $name
 * @property int $attempt
 * @property DeploymentStepStatus $status
 * @property CarbonImmutable|null $started_at
 * @property CarbonImmutable|null $finished_at
 * @property string|null $error_code
 * @property array<string, mixed> $metadata
 */
#[Fillable([
    'deployment_id',
    'name',
    'attempt',
    'status',
    'started_at',
    'finished_at',
    'error_code',
    'metadata',
])]
final class DeploymentStep extends Model
{
    /** @use HasFactory<DeploymentStepFactory> */
    use HasFactory;

    use HasUuids;

    public $timestamps = false;

    protected static function newFactory(): DeploymentStepFactory
    {
        return DeploymentStepFactory::new();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'name' => DeploymentStepName::class,
            'attempt' => 'integer',
            'status' => DeploymentStepStatus::class,
            'started_at' => 'immutable_datetime',
            'finished_at' => 'immutable_datetime',
            'metadata' => 'array',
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
     * Mark every queued/running step of a deployment skipped (DF-021
     * review M2, cancellation paths). Mirrors FailJob's skipped
     * semantics: status becomes skipped and finished_at stays null.
     * Succeeded/failed steps are never touched. MUST be called inside
     * the caller's transaction (rows are locked for update).
     */
    public static function skipLiveStepsForDeployment(string $deploymentId): void
    {
        self::query()
            ->where('deployment_id', $deploymentId)
            ->whereIn('status', [DeploymentStepStatus::Queued->value, DeploymentStepStatus::Running->value])
            ->lockForUpdate()
            ->get()
            ->each(static function (DeploymentStep $step): void {
                $step->status = DeploymentStepStatus::Skipped;
                $step->finished_at = null;
                $step->save();
            });
    }
}
