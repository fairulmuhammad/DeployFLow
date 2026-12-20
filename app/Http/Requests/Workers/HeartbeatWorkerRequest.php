<?php

declare(strict_types=1);

namespace App\Http\Requests\Workers;

use App\Application\DTOs\Workers\HeartbeatWorkerData;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * Worker liveness heartbeat (WORKER-CONTRACTS §2). Authentication already
 * happened in VerifyWorkerSignature; every field is optional.
 */
final class HeartbeatWorkerRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'version' => ['sometimes', 'string', 'max:32', 'regex:/^[0-9]+\.[0-9]+\.[0-9]+(?:-[0-9A-Za-z.-]+)?(?:\+[0-9A-Za-z.-]+)?$/'],
            'capabilities' => ['sometimes', 'array'],
            'capabilities.*' => [self::capabilityValueRule()],
            'labels' => ['sometimes', 'array'],
            'labels.*' => ['string'],
            'max_concurrency' => ['sometimes', 'integer', 'between:1,1000'],
        ];
    }

    /**
     * Capability values mirror the contract schema: a string, or a list of
     * distinct strings.
     */
    private static function capabilityValueRule(): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail): void {
            if (is_string($value)) {
                return;
            }

            if (is_array($value)
                && array_filter($value, static fn (mixed $item): bool => ! is_string($item)) === []
                && count($value) === count(array_unique($value))) {
                return;
            }

            $fail('The :attribute must be a string or a list of distinct strings.');
        };
    }

    /**
     * Unknown fields are rejected outright (schema additionalProperties:
     * false) instead of being silently dropped by validated().
     */
    public function withValidator(Validator $validator): void
    {
        $allowed = ['version', 'capabilities', 'labels', 'max_concurrency'];

        $validator->after(function (Validator $validator) use ($allowed): void {
            foreach (array_diff(array_keys($this->all()), $allowed) as $key) {
                $validator->errors()->add((string) $key, 'The '.$key.' field is not supported.');
            }
        });
    }

    public function toData(): HeartbeatWorkerData
    {
        $validated = $this->validated();
        $capabilities = $validated['capabilities'] ?? null;
        $labels = $validated['labels'] ?? null;

        return new HeartbeatWorkerData(
            version: array_key_exists('version', $validated) ? (string) $validated['version'] : null,
            capabilities: is_array($capabilities) ? $capabilities : null,
            labels: is_array($labels) ? $labels : null,
            maxConcurrency: array_key_exists('max_concurrency', $validated) ? (int) $validated['max_concurrency'] : null,
        );
    }
}
