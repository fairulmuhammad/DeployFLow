<?php

declare(strict_types=1);

namespace App\Domain\Applications\Models;

use App\Domain\Environments\Models\Environment;
use App\Domain\GitHub\Models\Repository;
use App\Domain\Identity\Models\User;
use App\Domain\Organizations\Models\Organization;
use App\Domain\Tenancy\BelongsToOrganization;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Deployable unit bound to exactly one repository.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $repository_id
 * @property string $name
 * @property string $slug
 * @property string|null $description
 * @property string|null $framework
 * @property array<string, mixed> $build_configuration
 * @property string $health_check_path
 * @property int|null $health_check_port
 * @property string $created_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $archived_at
 */
#[Fillable([
    'organization_id',
    'repository_id',
    'name',
    'slug',
    'description',
    'framework',
    'build_configuration',
    'health_check_path',
    'health_check_port',
    'created_by',
    'archived_at',
])]
final class Application extends Model
{
    use BelongsToOrganization;
    use HasUuids;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'build_configuration' => 'array',
            'health_check_port' => 'integer',
            'archived_at' => 'datetime',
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
     * @return BelongsTo<Repository, $this>
     */
    public function repository(): BelongsTo
    {
        return $this->belongsTo(Repository::class);
    }

    /**
     * @return HasMany<Environment, $this>
     */
    public function environments(): HasMany
    {
        return $this->hasMany(Environment::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function isArchived(): bool
    {
        return $this->archived_at !== null;
    }
}
