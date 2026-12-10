<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Infrastructure\GitHub\WebhookVerifier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Receive GitHub webhook deliveries.
 *
 * Authentication for this public route is GitHub HMAC over the exact raw body;
 * it is deliberately separate from session/CSRF authentication. Raw bodies and
 * signature headers are never logged or returned. Persistence + async dispatch
 * are added in a later DF-010 chunk.
 */
final class GitHubWebhookController extends Controller
{
    public const int MAX_BODY_BYTES = 2 * 1024 * 1024;

    public function __construct(
        private readonly WebhookVerifier $verifier,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        if ($this->contentLengthExceedsLimit($request)) {
            return $this->error($request, 'PAYLOAD_TOO_LARGE', 'Webhook payload exceeds 2 MiB.', 413);
        }

        // Do not read or process the body until the Content-Length pre-check passes.
        // A client can lie about Content-Length, so verify the actual raw byte count too.
        $rawBody = $request->getContent();

        if (strlen($rawBody) > self::MAX_BODY_BYTES) {
            return $this->error($request, 'PAYLOAD_TOO_LARGE', 'Webhook payload exceeds 2 MiB.', 413);
        }

        $signature = $request->header('X-Hub-Signature-256');
        $signature = is_string($signature) ? $signature : null;

        if (! $this->verifier->verify($rawBody, $signature)) {
            return $this->error($request, 'SIGNATURE_INVALID', 'Webhook signature is invalid.', 401);
        }

        return response()->json([
            'meta' => [
                'request_id' => $request->headers->get('X-Request-Id'),
            ],
        ], 202);
    }

    private function contentLengthExceedsLimit(Request $request): bool
    {
        $contentLength = $request->headers->get('Content-Length');

        if ($contentLength === null || ! ctype_digit($contentLength)) {
            return false;
        }

        return (int) $contentLength > self::MAX_BODY_BYTES;
    }

    private function error(Request $request, string $code, string $message, int $status): JsonResponse
    {
        return response()->json([
            'error' => [
                'code' => $code,
                'message' => $message,
            ],
            'meta' => [
                'request_id' => $request->headers->get('X-Request-Id'),
            ],
        ], $status);
    }
}
