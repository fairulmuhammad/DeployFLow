<?php

declare(strict_types=1);

namespace App\Http\Requests\Workers;

use App\Application\DTOs\Workers\CompleteJobData;
use App\Domain\Deployments\Enums\ReleaseSlot;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * Completion report input: the union of build-complete
 * (WORKER-CONTRACTS §5) and deploy-complete (§6) shapes. Exactly one
 * shape is accepted — build (image_uri present and non-null →
 * image/digest/steps rules) XOR deploy (slot present and non-null →
 * slot/container_id/health rules; null values count as absent,
 * no image/manifest/steps keys) — both or neither is 422. Shape,
 * status, and duplicate validation are 422 here; set-equality and DB
 * step state are lease/state checks in CompleteJob (409
 * STATE_CONFLICT). A manifest_sha256 that disagrees with image_digest
 * is not a shape error — it is a registry verification mismatch
 * handled in the action.
 */
final class CompleteJobRequest extends FormRequest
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
            'lease_token' => ['required', 'string', 'uuid'],
            'image_uri' => ['nullable', 'string', 'regex:/^[^@\s\/]+\/[a-z0-9]+(?:[._\/-]+[a-z0-9]+)*@sha256:[0-9a-f]{64}$/'],
            'image_digest' => ['nullable', 'string', 'regex:/^sha256:[0-9a-f]{64}$/'],
            'manifest_sha256' => ['nullable', 'string', 'regex:/^sha256:[0-9a-f]{64}$/'],
            'steps' => ['nullable', 'array', 'min:1'],
            'steps.*.name' => ['required', 'string', 'in:clone,build,push'],
            'steps.*.status' => ['required', 'string', 'in:succeeded'],
            'slot' => ['nullable', 'string', 'in:blue,green'],
            'container_id' => ['nullable', 'string', 'min:1', 'max:128'],
            'health' => ['nullable', 'array'],
            'health.status' => ['nullable', 'string', 'in:succeeded'],
            'health.attempts' => ['nullable', 'integer', 'min:1'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $input = $this->all();

            foreach (array_diff(array_keys($input), [
                'lease_token',
                'image_uri',
                'image_digest',
                'manifest_sha256',
                'steps',
                'slot',
                'container_id',
                'health',
            ]) as $key) {
                $validator->errors()->add((string) $key, 'The '.$key.' field is not supported.');
            }

            // Null values count as absent: a null slot/image_uri does
            // not claim a shape (reviewer L2), so such reports fail
            // shape validation here (422) instead of leaking through
            // to a state conflict in the action.
            $present = static fn (string $key): bool => array_key_exists($key, $input) && $input[$key] !== null;

            $hasBuild = $present('image_uri');
            $hasDeploy = $present('slot');

            if ($hasBuild && $hasDeploy) {
                $validator->errors()->add('image_uri', 'The completion report must use exactly one of the build or deploy shapes.');
                $validator->errors()->add('slot', 'The completion report must use exactly one of the build or deploy shapes.');

                return;
            }

            if (! $hasBuild && ! $hasDeploy) {
                $validator->errors()->add('image_uri', 'The completion report must use exactly one of the build or deploy shapes.');

                return;
            }

            if ($hasBuild) {
                foreach (['image_digest', 'steps'] as $required) {
                    if (! $present($required)) {
                        $validator->errors()->add($required, 'The '.$required.' field is required for a build completion.');
                    }
                }

                foreach (['slot', 'container_id', 'health'] as $forbidden) {
                    if ($present($forbidden)) {
                        $validator->errors()->add($forbidden, 'The '.$forbidden.' field is not supported in a build completion.');
                    }
                }

                $this->validateSteps($validator, $input);

                return;
            }

            // Deploy shape.
            foreach (['container_id', 'health'] as $required) {
                if (! $present($required)) {
                    $validator->errors()->add($required, 'The '.$required.' field is required for a deploy completion.');
                }
            }

            foreach (['image_uri', 'image_digest', 'manifest_sha256', 'steps'] as $forbidden) {
                if ($present($forbidden)) {
                    $validator->errors()->add($forbidden, 'The '.$forbidden.' field is not supported in a deploy completion.');
                }
            }

            $health = $input['health'] ?? null;

            if (is_array($health)) {
                foreach (array_diff(array_keys($health), ['status', 'attempts']) as $key) {
                    $validator->errors()->add('health.'.$key, 'The '.$key.' field is not supported.');
                }

                if (! array_key_exists('status', $health) || $health['status'] === null) {
                    $validator->errors()->add('health.status', 'The health status field is required.');
                }
            }
        });
    }

    public function toData(): CompleteJobData
    {
        $validated = $this->validated();

        $slot = $validated['slot'] ?? null;

        if (is_string($slot) && $slot !== '') {
            $health = is_array($validated['health'] ?? null) ? $validated['health'] : [];
            $attempts = $health['attempts'] ?? null;

            return new CompleteJobData(
                leaseToken: (string) $validated['lease_token'],
                imageUri: null,
                imageDigest: null,
                manifestSha256: null,
                stepNames: [],
                slot: ReleaseSlot::from($slot),
                containerId: (string) $validated['container_id'],
                healthAttempts: is_numeric($attempts) ? (int) $attempts : null,
            );
        }

        $stepNames = [];
        $steps = is_array($validated['steps'] ?? null) ? $validated['steps'] : [];

        foreach ($steps as $step) {
            if (is_array($step) && is_string($step['name'] ?? null)) {
                $stepNames[] = $step['name'];
            }
        }

        $manifest = $validated['manifest_sha256'] ?? null;

        return new CompleteJobData(
            leaseToken: (string) $validated['lease_token'],
            imageUri: is_string($validated['image_uri'] ?? null) ? $validated['image_uri'] : null,
            imageDigest: is_string($validated['image_digest'] ?? null) ? $validated['image_digest'] : null,
            manifestSha256: is_string($manifest) && $manifest !== '' ? $manifest : null,
            stepNames: $stepNames,
        );
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function validateSteps(Validator $validator, array $input): void
    {
        $steps = $input['steps'] ?? null;

        if (! is_array($steps)) {
            return;
        }

        $names = [];

        foreach ($steps as $index => $step) {
            if (! is_array($step)) {
                continue;
            }

            foreach (array_diff(array_keys($step), ['name', 'status']) as $key) {
                $validator->errors()->add('steps.'.$index.'.'.$key, 'The '.$key.' field is not supported.');
            }

            $name = $step['name'] ?? null;

            if (is_string($name)) {
                if (in_array($name, $names, true)) {
                    $validator->errors()->add('steps.'.$index.'.name', 'The step name is duplicated.');
                }

                $names[] = $name;
            }
        }
    }
}
