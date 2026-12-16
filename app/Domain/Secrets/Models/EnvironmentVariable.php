<?php

declare(strict_types=1);

namespace App\Domain\Secrets\Models;

use App\Domain\Environments\Models\Environment;
use App\Domain\Organizations\Models\Organization;
use App\Domain\Tenancy\BelongsToOrganization;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * Encrypted runtime environment variable.
 *
 * The plaintext value is never part of a resource, response, log record, or
 * audit entry (I-4). `plainValue()` exists only for the control plane and the
 * future worker configuration fetch; callers must never serialize it.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $environment_id
 * @property string $key
 * @property string $encrypted_value
 * @property bool $is_secret
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable([
    'organization_id',
    'environment_id',
    'key',
    'encrypted_value',
    'is_secret',
])]
final class EnvironmentVariable extends Model
{
    use BelongsToOrganization;
    use HasUuids;

    /**
     * Never include the encrypted payload in array/JSON output.
     *
     * @var list<string>
     */
    protected $hidden = ['encrypted_value'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'encrypted_value' => 'encrypted',
            'is_secret' => 'boolean',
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
     * @return BelongsTo<Environment, $this>
     */
    public function environment(): BelongsTo
    {
        return $this->belongsTo(Environment::class);
    }

    /**
     * Decrypted value for server-side consumers only.
     *
     * Fails closed when the caller selected a projection without
     * `encrypted_value`: returning an empty string would silently deliver an
     * empty secret to a runtime consumer.
     */
    public function plainValue(): string
    {
        if (! array_key_exists('encrypted_value', $this->getAttributes())) {
            throw new LogicException('The encrypted value was not selected; include encrypted_value before reading it.');
        }

        return (string) $this->encrypted_value;
    }
}
