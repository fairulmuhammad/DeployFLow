<?php

declare(strict_types=1);

namespace App\Domain\Notifications\Models;

use App\Domain\Identity\Models\User;
use App\Domain\Organizations\Models\Organization;
use App\Domain\Tenancy\BelongsToOrganization;
use App\Domain\Tenancy\BelongsToOrganizationScope;
use Carbon\CarbonImmutable;
use Database\Factories\NotificationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One in-app notification row (DATA-MODEL §9, DF-029).
 *
 * Rows are user-targeted (`user_id` set) for every current emitter; a
 * null `user_id` is reserved for future system-wide rows and is never
 * written by DF-029. `data` carries ids/codes only (deployment.failed:
 * deployment_id, environment_id, application_id, status, failure_code)
 * — never failure_reason, messages, or secrets (I-4). Deduplication per
 * (user_id, type, data->>'deployment_id') is enforced by
 * NotifyDeploymentFailed inside the failure transaction.
 *
 * Tenant note: the inbox is per-user across the organizations the user
 * belongs to, so user-facing reads go through {@see self::scopeForUser()}
 * — the single documented escape from the organization global scope,
 * where the mandatory `user_id` predicate (always the authenticated
 * user's id) is the isolation boundary. Funnel writes run inside
 * TenantContext::run(...) so the global scope applies normally there.
 * Allow-listed in docs/SECURITY.md §3 (DF-029).
 *
 * @property string $id
 * @property string $organization_id
 * @property string|null $user_id
 * @property string $type
 * @property array<string, mixed> $data
 * @property CarbonImmutable|null $read_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable([
    'organization_id',
    'user_id',
    'type',
    'data',
    'read_at',
])]
final class Notification extends Model
{
    use BelongsToOrganization;

    /** @use HasFactory<NotificationFactory> */
    use HasFactory;

    use HasUuids;

    protected static function newFactory(): NotificationFactory
    {
        return NotificationFactory::new();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'data' => 'array',
            'read_at' => 'immutable_datetime',
        ];
    }

    /**
     * The authenticated user's inbox across all of their organizations.
     * Removes the organization global scope (see the class docblock) and
     * pins the query to exactly one user; every other predicate
     * (unread, pagination) composes on top of this scope.
     *
     * @param  Builder<Notification>  $query
     * @return Builder<Notification>
     */
    public function scopeForUser(Builder $query, string $userId): Builder
    {
        return $query
            ->withoutGlobalScope(BelongsToOrganizationScope::class)
            ->where('user_id', $userId);
    }

    public function isRead(): bool
    {
        return $this->read_at !== null;
    }

    /**
     * @return BelongsTo<Organization, $this>
     */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
