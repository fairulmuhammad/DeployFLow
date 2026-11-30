<?php

declare(strict_types=1);

namespace App\Domain\GitHub\Models;

use App\Domain\Tenancy\BelongsToOrganization;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A GitHub repository granted by an installation.
 *
 * This is the tenant-visible view of a repository: we persist only the fields
 * needed for repository selection and deployment metadata, not the full GitHub
 * payload. `external_id` is GitHub's numeric repository ID.
 *
 * @property string $organization_id
 * @property string $github_installation_id
 * @property int $external_id
 * @property string $full_name
 * @property string $default_branch
 * @property bool $is_private
 * @property bool $is_archived
 */
#[Fillable([
    'organization_id',
    'github_installation_id',
    'external_id',
    'full_name',
    'default_branch',
    'is_private',
    'is_archived',
])]
class Repository extends Model
{
    use BelongsToOrganization;
    use HasUuids;

    public const CREATED_AT = 'created_at';

    public const UPDATED_AT = 'updated_at';

    /**
     * @return BelongsTo<GitHubInstallation, $this>
     */
    public function installation(): BelongsTo
    {
        return $this->belongsTo(GitHubInstallation::class, 'github_installation_id');
    }
}
