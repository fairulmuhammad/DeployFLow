<?php

declare(strict_types=1);

namespace App\Domain\GitHub\Models;

use App\Domain\Organizations\Models\Organization;
use App\Infrastructure\GitHub\GitHubAppClientAdapter;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A GitHub App installation bound to an organization.
 *
 * An installation is the source of truth for which repositories are accessible.
 * Installations can be `active`, `suspended`, or `revoked`; only `active`
 * installations may be used for repository access and deploys.
 *
 * The GitHub App private key and webhook secret are never stored here (I-4);
 * they come from `config('services.github.*')`.
 *
 * @property string $organization_id
 * @property int $installation_id
 * @property string $account_login
 * @property string $account_type
 * @property string $status
 * @property Carbon|null $suspended_at
 * @property Carbon|null $revoked_at
 */
#[Fillable(['organization_id', 'installation_id', 'account_login', 'account_type', 'status'])]
class GitHubInstallation extends Model
{
    use HasUuids;

    public const CREATED_AT = 'created_at';

    public const UPDATED_AT = 'updated_at';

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
        return $this->hasMany(Repository::class);
    }

    /**
     * Whether the installation is active and usable for deployments.
     */
    public function isActive(): bool
    {
        return $this->status === 'active';
    }

    /**
     * List repositories accessible to this installation.
     *
     * @return array<int, array<string, mixed>>
     */
    public function listRepositories(): array
    {
        /** @var GitHubAppClientAdapter $adapter */
        $adapter = app(GitHubAppClientAdapter::class);

        return $adapter->listRepositories((int) $this->installation_id);
    }
}
