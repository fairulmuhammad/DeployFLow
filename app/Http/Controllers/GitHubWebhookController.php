<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\GitHub\Actions\RecordGitHubWebhookEvent;
use App\Infrastructure\GitHub\WebhookEventClassifier;
use App\Infrastructure\GitHub\WebhookVerifier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use JsonException;

/**
 * Receive GitHub webhook deliveries.
 *
 * Authentication for this public route is GitHub HMAC over the exact raw body;
 * it is deliberately separate from session/CSRF authentication. Raw bodies and
 * signature headers are never logged or returned. Supported events persist +
 * create transactional outbox rows; async relay/processing land separately.
 */
final class GitHubWebhookController extends Controller
{
    public const int MAX_BODY_BYTES = 2 * 1024 * 1024;

    public function __construct(
        private readonly WebhookVerifier $verifier,
        private readonly WebhookEventClassifier $classifier,
        private readonly RecordGitHubWebhookEvent $recorder,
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

        $eventTypeHeader = $request->header('X-GitHub-Event');
        $eventType = is_string($eventTypeHeader) ? trim($eventTypeHeader) : '';

        // Unknown + `pull_request` + other event types are accepted but ignored;
        // no payload parsing, persistence, or processing for those events.
        if (! $this->classifier->supports($eventType)) {
            return $this->accepted($request);
        }

        $deliveryIdHeader = $request->header('X-GitHub-Delivery');
        $deliveryId = is_string($deliveryIdHeader) ? trim($deliveryIdHeader) : '';

        if ($deliveryId === '') {
            return $this->error($request, 'VALIDATION_FAILED', 'Missing X-GitHub-Delivery header.', 422);
        }

        if (strlen($deliveryId) > 64) {
            return $this->error($request, 'VALIDATION_FAILED', 'X-GitHub-Delivery exceeds 64 characters.', 422);
        }

        try {
            // Normalize + validate supported event payloads. Payload remains
            // untrusted data, never instructions.
            $event = $this->classifier->classify($rawBody, $eventType, $deliveryId);

            if ($event === null) {
                return $this->accepted($request); // unreachable; supports() was checked
            }

            // Unique `delivery_id` + pending `ProcessGithubWebhook` outbox row
            // commit in one transaction. Duplicate deliveries get 202 + no second dispatch.
            $this->recorder->execute($event);
        } catch (JsonException) {
            return $this->error($request, 'VALIDATION_FAILED', 'Webhook payload must be a JSON object.', 422);
        }

        return $this->accepted($request);
    }

    private function contentLengthExceedsLimit(Request $request): bool
    {
        $contentLength = $request->headers->get('Content-Length');

        if ($contentLength === null || ! ctype_digit($contentLength)) {
            return false;
        }

        return (int) $contentLength > self::MAX_BODY_BYTES;
    }

    private function accepted(Request $request): JsonResponse
    {
        return response()->json([
            'meta' => [
                'request_id' => $request->headers->get('X-Request-Id'),
            ],
        ], 202);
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
