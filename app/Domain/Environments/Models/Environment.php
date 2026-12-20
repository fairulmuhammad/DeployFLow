<?php

declare(strict_types=1);

namespace App\Domain\Environments\Models;

use App\Domain\Applications\Models\Application;
use App\Domain\Deployments\Enums\ReleaseStatus;
use App\Domain\Deployments\Models\Release;
use App\Domain\Environments\Enums\DeploymentStrategy;
use App\Domain\Environments\Enums\EnvironmentStatus;
use App\Domain\Organizations\Models\Organization;
use App\Domain\Secrets\Models\EnvironmentVariable;
use App\Domain\Tenancy\BelongsToOrganization;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * Deployable target inside an application: one branch, one public host.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $application_id
 * @property string $name
 * @property string $branch
 * @property bool $is_auto_deploy
 * @property EnvironmentStatus $status
 * @property DeploymentStrategy $deployment_strategy
 * @property string|null $health_check_path
 * @property int|null $health_check_port
 * @property string|null $public_host
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable([
    'organization_id',
    'application_id',
    'name',
    'branch',
    'is_auto_deploy',
    'status',
    'deployment_strategy',
    'health_check_path',
    'health_check_port',
    'public_host',
])]
final class Environment extends Model
{
    use BelongsToOrganization;
    use HasUuids;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_auto_deploy' => 'boolean',
            'status' => EnvironmentStatus::class,
            'deployment_strategy' => DeploymentStrategy::class,
            'health_check_port' => 'integer',
        ];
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
     * @return HasMany<EnvironmentVariable, $this>
     */
    public function variables(): HasMany
    {
        return $this->hasMany(EnvironmentVariable::class);
    }

    /**
     * @return HasMany<Release, $this>
     */
    public function releases(): HasMany
    {
        return $this->hasMany(Release::class);
    }

    /**
     * @return HasOne<Release, $this>
     */
    public function activeRelease(): HasOne
    {
        return $this->hasOne(Release::class)
            ->where('status', ReleaseStatus::Active->value);
    }

    public function isDisabled(): bool
    {
        return $this->status->isDisabled();
    }
}
