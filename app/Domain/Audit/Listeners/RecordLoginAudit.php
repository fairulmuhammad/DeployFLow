<?php

declare(strict_types=1);

namespace App\Domain\Audit\Listeners;

use App\Domain\Audit\Enums\AuditAction;
use App\Domain\Identity\Models\User;
use App\Infrastructure\Audit\AuditRecorder;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * SECURITY §14 (DF-033): login success/failure audit rows.
 *
 * Platform-level events (no organization). Failed attempts store
 * only an HMAC (app key) of the submitted email — never the raw
 * address or any credential material — plus the guard name. The
 * current request (when bound) supplies ip/user_agent. Audit
 * failures are swallowed with a class-only warning: logging a
 * login must never break the login itself (DF-033 review).
 */
final class RecordLoginAudit
{
    public function __construct(
        private readonly AuditRecorder $audits,
    ) {}

    public function handleLogin(Login $event): void
    {
        $this->guarded(function () use ($event): void {
            $actor = $event->user instanceof User ? $event->user : null;

            $this->audits->record(
                organization: null,
                actor: $actor,
                action: AuditAction::AuthLoginSucceeded,
                resourceType: 'user',
                resourceId: $actor !== null ? (string) $actor->getKey() : null,
                metadata: ['guard' => $event->guard],
                request: $this->currentRequest(),
            );
        });
    }

    public function handleFailed(Failed $event): void
    {
        $this->guarded(function () use ($event): void {
            $actor = $event->user instanceof User ? $event->user : null;

            $email = $event->credentials['email'] ?? null;
            $metadata = ['guard' => $event->guard];

            if (is_string($email) && $email !== '') {
                $metadata['email_hash'] = hash_hmac(
                    'sha256',
                    mb_strtolower(trim($email)),
                    (string) config('app.key'),
                );
            }

            $this->audits->record(
                organization: null,
                actor: $actor,
                action: AuditAction::AuthLoginFailed,
                resourceType: 'user',
                resourceId: $actor !== null ? (string) $actor->getKey() : null,
                metadata: $metadata,
                request: $this->currentRequest(),
            );
        });
    }

    private function currentRequest(): Request
    {
        return request();
    }

    private function guarded(callable $callback): void
    {
        try {
            $callback();
        } catch (Throwable $exception) {
            Log::warning('auth.audit_failed', ['error_class' => $exception::class]);
        }
    }
}
