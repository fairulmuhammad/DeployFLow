<?php

declare(strict_types=1);

namespace App\Http\Requests\Workers;

use App\Application\DTOs\Workers\RegisterWorkerData;
use App\Domain\Workers\Enums\WorkerType;
use App\Domain\Workers\Exceptions\WorkerUnauthorized;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * Registration is authenticated by the operator bootstrap token only
 * (WORKER-CONTRACTS §2). Fail-closed: an unconfigured token rejects every
 * registration with the generic worker 401, never a distinct error.
 */
final class RegisterWorkerRequest extends FormRequest
{
    public function authorize(): bool
    {
        $configured = config('deployflow.workers.bootstrap_token');
        $provided = $this->header('X-Bootstrap-Token');

        if (! is_string($configured) || $configured === ''
            || ! is_string($provided) || ! hash_equals($configured, $provided)) {
            throw new WorkerUnauthorized;
        }

        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:120', 'regex:/^[A-Za-z0-9][A-Za-z0-9._-]*$/'],
            'type' => ['required', 'string', 'in:build,deploy'],
            'version' => ['required', 'string', 'max:32', 'regex:/^[0-9]+\.[0-9]+\.[0-9]+(?:-[0-9A-Za-z.-]+)?(?:\+[0-9A-Za-z.-]+)?$/'],
            'capabilities' => ['required', 'array'],
            'capabilities.*' => [self::capabilityValueRule()],
            'labels' => ['required', 'array'],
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
        $allowed = ['name', 'type', 'version', 'capabilities', 'labels', 'max_concurrency'];

        $validator->after(function (Validator $validator) use ($allowed): void {
            foreach (array_diff(array_keys($this->all()), $allowed) as $key) {
                $validator->errors()->add((string) $key, 'The '.$key.' field is not supported.');
            }
        });
    }

    public function toData(): RegisterWorkerData
    {
        $validated = $this->validated();
        $capabilities = $validated['capabilities'] ?? [];
        $labels = $validated['labels'] ?? [];

        return new RegisterWorkerData(
            name: (string) $validated['name'],
            type: WorkerType::from((string) $validated['type']),
            version: (string) $validated['version'],
            capabilities: is_array($capabilities) ? $capabilities : [],
            labels: is_array($labels) ? $labels : [],
            maxConcurrency: isset($validated['max_concurrency']) ? (int) $validated['max_concurrency'] : 1,
        );
    }
}
