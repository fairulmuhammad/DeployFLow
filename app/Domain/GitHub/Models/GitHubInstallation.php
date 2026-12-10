<?php

declare(strict_types=1);

namespace App\Domain\GitHub\Models;

use App\Domain\Organizations\Models\Organization;
use App\Domain\Tenancy\BelongsToOrganization;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A GitHub App installation bound to an organization (ADR-005, DF-009).
 *
 * An installation is the source of truth for which repositories are
 * accessible. Installations can be `active`, `suspended`, or `revoked`; only
 * `active` installations may be used for repository access and deploys.
 *
 * The GitHub App private key and webhook secret are never stored here (I-4);
 * they come from `config('deployflow.github.*')`.
 *
 * @property string $organization_id
 * @property int $installation_id
 * @property string $account_login
 * @property string $account_type
 * @property string $status
 * @property Carbon|null $suspended_at
 * @property Carbon|null $revoked_at
 */
#[Fillable([
    'organization_id',
    'installation_id',
    'account_login',
    'account_type',
    'status',
    'revoked_at',
    'suspended_at',
])]
class GitHubInstallation extends Model
{
    use BelongsToOrganization;
    use HasUuids;

    /**
     * Explicit: Laravel would pluralize `GitHubInstallation` to
     * `git_hub_installations`.
     */
    protected $table = 'github_installations';

    public const CREATED_AT = 'created_at';

    public const UPDATED_AT = 'updated_at';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'revoked_at' => 'datetime',
            'suspended_at' => 'datetime',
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
     * @return HasMany<Repository, $this>
     */
    public function repositories(): HasMany
    {
        return $this->hasMany(Repository::class, 'github_installation_id');
    }

    /**
     * Whether the installation is active and usable for deployments.
     */
    public function isActive(): bool
    {
        return $this->status === 'active';
    }
}
