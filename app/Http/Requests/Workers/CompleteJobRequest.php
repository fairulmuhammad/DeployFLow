<?php

declare(strict_types=1);

namespace App\Http\Requests\Workers;

use App\Application\DTOs\Workers\CompleteJobData;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * Build completion report input (WORKER-CONTRACTS §5,
 * build-complete.schema.json). Shape/status/duplicates are validation
 * here (422); set-equality of the step names and DB step state are
 * lease/state checks in CompleteJob (409 STATE_CONFLICT). A
 * manifest_sha256 that disagrees with image_digest is not a shape
 * error — it is a registry verification mismatch handled in the action.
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
            'image_uri' => ['required', 'string', 'regex:/^[^@\s\/]+\/[a-z0-9]+(?:[._\/-]+[a-z0-9]+)*@sha256:[0-9a-f]{64}$/'],
            'image_digest' => ['required', 'string', 'regex:/^sha256:[0-9a-f]{64}$/'],
            'manifest_sha256' => ['nullable', 'string', 'regex:/^sha256:[0-9a-f]{64}$/'],
            'steps' => ['required', 'array', 'min:1'],
            'steps.*.name' => ['required', 'string', 'in:clone,build,push'],
            'steps.*.status' => ['required', 'string', 'in:succeeded'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            foreach (array_diff(array_keys($this->all()), [
                'lease_token',
                'image_uri',
                'image_digest',
                'manifest_sha256',
                'steps',
            ]) as $key) {
                $validator->errors()->add((string) $key, 'The '.$key.' field is not supported.');
            }

            $steps = $this->input('steps');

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
        });
    }

    public function toData(): CompleteJobData
    {
        $validated = $this->validated();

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
            imageUri: (string) $validated['image_uri'],
            imageDigest: (string) $validated['image_digest'],
            manifestSha256: is_string($manifest) && $manifest !== '' ? $manifest : null,
            stepNames: $stepNames,
        );
    }
}
