<?php

declare(strict_types=1);

namespace App\Domain\Workers\Models;

use App\Domain\Workers\Enums\WorkerStatus;
use App\Domain\Workers\Enums\WorkerType;
use Carbon\CarbonImmutable;
use Database\Factories\WorkerFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Registered execution worker (build or deployment agent).
 *
 * Platform-level identity: workers belong to no organization and never use
 * tenant scoping. Credentials live in worker_credentials; the plaintext
 * secret exists only in the registration response (WORKER-CONTRACTS §2).
 *
 * @property string $id
 * @property string $name
 * @property WorkerType $type
 * @property WorkerStatus $status
 * @property string $version
 * @property array<string, mixed> $capabilities
 * @property array<string, string> $labels
 * @property int $max_concurrency
 * @property CarbonImmutable|null $last_heartbeat_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable([
    'name',
    'type',
    'status',
    'version',
    'capabilities',
    'labels',
    'max_concurrency',
    'last_heartbeat_at',
])]
final class Worker extends Model
{
    /** @use HasFactory<WorkerFactory> */
    use HasFactory;

    use HasUuids;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => WorkerType::class,
            'status' => WorkerStatus::class,
            'capabilities' => 'array',
            'labels' => 'array',
            'max_concurrency' => 'integer',
            'last_heartbeat_at' => 'immutable_datetime',
        ];
    }

    protected static function newFactory(): WorkerFactory
    {
        return WorkerFactory::new();
    }

    /**
     * @return HasMany<WorkerCredential, $this>
     */
    public function credentials(): HasMany
    {
        return $this->hasMany(WorkerCredential::class);
    }

    /**
     * @return HasMany<WorkerJob, $this>
     */
    public function jobs(): HasMany
    {
        return $this->hasMany(WorkerJob::class);
    }

    /**
     * The credential whose secret verifies worker signatures right now:
     * not revoked and not expired, newest first.
     */
    public function currentCredential(): ?WorkerCredential
    {
        return $this->credentials()
            ->whereNull('revoked_at')
            ->where(static fn (Builder $query): Builder => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->first();
    }
}
