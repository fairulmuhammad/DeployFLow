<?php

declare(strict_types=1);

namespace App\Domain\Workers\Models;

use App\Domain\Deployments\Models\Deployment;
use App\Domain\Organizations\Models\Organization;
use App\Domain\Tenancy\BelongsToOrganization;
use App\Domain\Workers\Enums\WorkerJobStatus;
use App\Domain\Workers\Enums\WorkerJobType;
use Carbon\CarbonImmutable;
use Database\Factories\WorkerJobFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Lease-able execution job (DATA-MODEL §8, ADR-013). The payload is the
 * job-specific part of the DF-015 contract payload (no runtime secrets);
 * claim-time envelope fields are synthesized from this row. Job rows are
 * never deleted — they are evidence.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $deployment_id
 * @property string|null $worker_id
 * @property WorkerJobType $job_type
 * @property WorkerJobStatus $status
 * @property array<string, mixed> $payload
 * @property int $attempts
 * @property int $max_attempts
 * @property CarbonImmutable $available_at
 * @property CarbonImmutable|null $lease_expires_at
 * @property string|null $lease_token
 * @property string|null $last_error_code
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable([
    'organization_id',
    'deployment_id',
    'worker_id',
    'job_type',
    'status',
    'payload',
    'attempts',
    'max_attempts',
    'available_at',
    'lease_expires_at',
    'lease_token',
    'last_error_code',
])]
final class WorkerJob extends Model
{
    use BelongsToOrganization;

    /** @use HasFactory<WorkerJobFactory> */
    use HasFactory;

    use HasUuids;

    protected static function newFactory(): WorkerJobFactory
    {
        return WorkerJobFactory::new();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'job_type' => WorkerJobType::class,
            'status' => WorkerJobStatus::class,
            'payload' => 'array',
            'attempts' => 'integer',
            'max_attempts' => 'integer',
            'available_at' => 'immutable_datetime',
            'lease_expires_at' => 'immutable_datetime',
        ];
    }

    /**
     * Requeue backoff after a lease expiry (STATE-MACHINES §3):
     * min(30 * 2^(attempts-1), 600) seconds. Attempts is already
     * incremented at claim time, so the first expiry backs off 30 s.
     */
    public static function backoffSecondsFor(int $attempts): int
    {
        $attempts = max(1, $attempts);

        return min(30 * (2 ** ($attempts - 1)), 600);
    }

    public function isLeaseExpired(): bool
    {
        return $this->lease_expires_at !== null && ! $this->lease_expires_at->isFuture();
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
     * @return BelongsTo<Worker, $this>
     */
    public function worker(): BelongsTo
    {
        return $this->belongsTo(Worker::class);
    }
}
