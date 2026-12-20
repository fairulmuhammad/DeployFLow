<?php

declare(strict_types=1);

namespace App\Domain\Workers\Models;

use Carbon\CarbonImmutable;
use Database\Factories\WorkerCredentialFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * HMAC credential for one worker.
 *
 * The secret is stored encrypted (never hashed): signature verification
 * needs the original value (SECURITY §Worker authentication). `prefix`
 * (first 12 chars of the plaintext) exists for lookup/display only.
 *
 * @property string $id
 * @property string $worker_id
 * @property string $prefix
 * @property string $secret_encrypted
 * @property CarbonImmutable|null $expires_at
 * @property CarbonImmutable|null $revoked_at
 * @property CarbonImmutable|null $last_used_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable([
    'worker_id',
    'prefix',
    'secret_encrypted',
    'expires_at',
    'revoked_at',
    'last_used_at',
])]
final class WorkerCredential extends Model
{
    /** @use HasFactory<WorkerCredentialFactory> */
    use HasFactory;

    use HasUuids;

    /**
     * Never include the encrypted payload in array/JSON output.
     *
     * @var list<string>
     */
    protected $hidden = ['secret_encrypted'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'secret_encrypted' => 'encrypted',
            'expires_at' => 'immutable_datetime',
            'revoked_at' => 'immutable_datetime',
            'last_used_at' => 'immutable_datetime',
        ];
    }

    protected static function newFactory(): WorkerCredentialFactory
    {
        return WorkerCredentialFactory::new();
    }

    /**
     * @return BelongsTo<Worker, $this>
     */
    public function worker(): BelongsTo
    {
        return $this->belongsTo(Worker::class);
    }

    public function isRevoked(): bool
    {
        return $this->revoked_at !== null;
    }

    public function isExpired(): bool
    {
        // Aligned with Worker::currentCredential(): expires_at == now is expired.
        return $this->expires_at !== null && ! $this->expires_at->isFuture();
    }

    public function isActive(): bool
    {
        return ! $this->isRevoked() && ! $this->isExpired();
    }
}
