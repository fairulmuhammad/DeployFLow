<?php

declare(strict_types=1);

namespace App\Infrastructure\Execution;

use Illuminate\Http\Request;

/**
 * HMAC-SHA256 worker request signing (WORKER-CONTRACTS §3, ADR-020).
 *
 * Canonical string (UTF-8, "\n" separators, no trailing newline):
 *   METHOD \n PATH \n TIMESTAMP \n NONCE \n SHA256_HEX(RAW_BODY)
 * PATH is `$request->path()` — no leading slash, no query string
 * (internal endpoints use none). METHOD is upper-cased. This exact form is
 * pinned by the DF-016 tests; worker implementations must match byte for
 * byte.
 */
final class WorkerRequestVerifier
{
    public function canonicalString(Request $request, string $timestamp, string $nonce): string
    {
        return implode("\n", [
            strtoupper($request->getMethod()),
            $request->path(),
            $timestamp,
            $nonce,
            hash('sha256', $request->getContent()),
        ]);
    }

    public function expectedSignature(Request $request, string $secret, string $timestamp, string $nonce): string
    {
        return hash_hmac('sha256', $this->canonicalString($request, $timestamp, $nonce), $secret);
    }

    public function hasValidSignature(Request $request, string $secret, string $timestamp, string $nonce, string $provided): bool
    {
        return hash_equals(
            $this->expectedSignature($request, $secret, $timestamp, $nonce),
            strtolower($provided),
        );
    }
}
