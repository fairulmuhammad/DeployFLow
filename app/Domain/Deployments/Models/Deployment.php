<?php

declare(strict_types=1);

namespace App\Domain\Deployments\Models;

use App\Domain\Applications\Models\Application;
use App\Domain\Deployments\Enums\DeploymentStatus;
use App\Domain\Deployments\Enums\DeploymentTrigger;
use App\Domain\Environments\Models\Environment;
use App\Domain\GitHub\Models\GitHubWebhookEvent;
use App\Domain\Identity\Models\User;
use App\Domain\Organizations\Models\Organization;
use App\Domain\Tenancy\BelongsToOrganization;
use App\Domain\Workers\Models\WorkerJob;
use Carbon\CarbonImmutable;
use Database\Factories\DeploymentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * One deployment of an application environment at an immutable commit
 * (DATA-MODEL §8). Status changes only through DeploymentStateMachine
 * (DF-021); terminal states are immutable (I-6).
 *
 * @property string $id
 * @property string $organization_id
 * @property string $application_id
 * @property string $environment_id
 * @property string|null $triggered_by
 * @property DeploymentTrigger $trigger_type
 * @property string|null $source_event_id
 * @property string|null $rollback_of_deployment_id
 * @property string $commit_sha
 * @property string $branch
 * @property string|null $image_uri
 * @property string|null $image_digest
 * @property DeploymentStatus $status
 * @property string|null $failure_code
 * @property string|null $failure_reason
 * @property string|null $idempotency_key
 * @property string|null $request_hash
 * @property CarbonImmutable|null $cancellation_requested_at
 * @property CarbonImmutable|null $started_at
 * @property CarbonImmutable|null $finished_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable([
    'organization_id',
    'application_id',
    'environment_id',
    'triggered_by',
    'trigger_type',
    'source_event_id',
    'rollback_of_deployment_id',
    'commit_sha',
    'branch',
    'image_uri',
    'image_digest',
    'status',
    'failure_code',
    'failure_reason',
    'idempotency_key',
    'request_hash',
    'cancellation_requested_at',
    'started_at',
    'finished_at',
])]
final class Deployment extends Model
{
    use BelongsToOrganization;

    /** @use HasFactory<DeploymentFactory> */
    use HasFactory;

    use HasUuids;

    protected static function newFactory(): DeploymentFactory
    {
        return DeploymentFactory::new();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => DeploymentStatus::class,
            'trigger_type' => DeploymentTrigger::class,
            'cancellation_requested_at' => 'immutable_datetime',
            'started_at' => 'immutable_datetime',
            'finished_at' => 'immutable_datetime',
        ];
    }

    public function isTerminal(): bool
    {
        return $this->status->isTerminal();
    }

    /**
     * @return BelongsTo<Organization, $this>
     */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /**
     * @return BelongsTo<Application, $this>
     */
    public function application(): BelongsTo
    {
        return $this->belongsTo(Application::class);
    }

    /**
     * @return BelongsTo<Environment, $this>
     */
    public function environment(): BelongsTo
    {
        return $this->belongsTo(Environment::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function triggeredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'triggered_by');
    }

    /**
     * @return BelongsTo<GitHubWebhookEvent, $this>
     */
    public function sourceEvent(): BelongsTo
    {
        return $this->belongsTo(GitHubWebhookEvent::class, 'source_event_id');
    }

    /**
     * @return BelongsTo<Deployment, $this>
     */
    public function rollbackOf(): BelongsTo
    {
        return $this->belongsTo(self::class, 'rollback_of_deployment_id');
    }

    /**
     * @return HasMany<WorkerJob, $this>
     */
    public function workerJobs(): HasMany
    {
        return $this->hasMany(WorkerJob::class);
    }

    /**
     * @return HasMany<DeploymentStep, $this>
     */
    public function steps(): HasMany
    {
        return $this->hasMany(DeploymentStep::class);
    }

    /**
     * @return HasMany<DeploymentLog, $this>
     */
    public function logs(): HasMany
    {
        return $this->hasMany(DeploymentLog::class);
    }

    /**
     * @return HasMany<DeploymentEvent, $this>
     */
    public function events(): HasMany
    {
        return $this->hasMany(DeploymentEvent::class);
    }

    /**
     * @return HasOne<Release, $this>
     */
    public function release(): HasOne
    {
        return $this->hasOne(Release::class);
    }
}
