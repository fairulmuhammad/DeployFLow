<?php

declare(strict_types=1);

namespace App\Http\Requests\Workers;

use App\Application\DTOs\Workers\ReportJobStepData;
use App\Domain\Deployments\Enums\DeploymentStepName;
use App\Domain\Deployments\Enums\DeploymentStepStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * Step report input (WORKER-CONTRACTS §8, step-report.schema.json).
 *
 * Shape follows the contract schema; ordering/per-step validity is enforced
 * in ReportJobStep (409 STATE_CONFLICT). metadata is capped at 4096 encoded
 * bytes and must not contain secret-like keys, absolute paths, or traversal.
 */
final class ReportStepRequest extends FormRequest
{
    private const MAX_METADATA_BYTES = 4096;

    private const SECRET_KEY_PATTERN = '/(secret|token|password|credential|authorization|private[_-]?key)/i';

    private const TRAVERSAL_SEGMENT_PATTERN = '/(^|[\/\\\\])\.\.($|[\/\\\\])/';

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
            'step' => ['required', 'string', 'in:clone,build,push,pull,deploy,health_check,activate'],
            'status' => ['required', 'string', 'in:running,succeeded,failed'],
            'attempt' => ['required', 'integer', 'min:1'],
            'error_code' => ['nullable', 'string', 'max:64', 'regex:/^[A-Z][A-Z0-9_]*$/'],
            'metadata' => ['sometimes', 'array'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            foreach (array_diff(array_keys($this->all()), [
                'lease_token',
                'step',
                'status',
                'attempt',
                'error_code',
                'metadata',
            ]) as $key) {
                $validator->errors()->add((string) $key, 'The '.$key.' field is not supported.');
            }

            $status = $this->input('status');
            $errorCode = $this->input('error_code');

            if ($status === 'failed' && ($errorCode === null || $errorCode === '')) {
                $validator->errors()->add('error_code', 'An error code is required when a step fails.');
            }

            if (! $this->has('metadata')) {
                return;
            }

            $metadata = $this->input('metadata');

            if (! is_array($metadata)) {
                return;
            }

            if ($metadata !== [] && array_is_list($metadata)) {
                $validator->errors()->add('metadata', 'The metadata field must be an object.');

                return;
            }

            $encoded = json_encode($metadata);

            if ($encoded === false || strlen($encoded) > self::MAX_METADATA_BYTES) {
                $validator->errors()->add('metadata', 'The metadata field must not exceed 4096 bytes.');

                return;
            }

            $violation = $this->metadataViolation($metadata);

            if ($violation !== null) {
                $validator->errors()->add('metadata', $violation);
            }
        });
    }

    public function toData(): ReportJobStepData
    {
        $validated = $this->validated();
        $errorCode = $validated['error_code'] ?? null;
        $metadata = array_key_exists('metadata', $validated) && is_array($validated['metadata'])
            ? $validated['metadata']
            : null;

        return new ReportJobStepData(
            leaseToken: (string) $validated['lease_token'],
            step: DeploymentStepName::from((string) $validated['step']),
            status: DeploymentStepStatus::from((string) $validated['status']),
            attempt: (int) $validated['attempt'],
            errorCode: is_string($errorCode) ? $errorCode : null,
            metadata: $metadata,
        );
    }

    /**
     * @param  array<array-key, mixed>  $data
     */
    private function metadataViolation(array $data): ?string
    {
        foreach ($data as $key => $value) {
            if (is_string($key) && preg_match(self::SECRET_KEY_PATTERN, $key) === 1) {
                return 'The metadata field must not contain secret-like keys.';
            }

            if (is_array($value)) {
                $nested = $this->metadataViolation($value);

                if ($nested !== null) {
                    return $nested;
                }

                continue;
            }

            if (! is_string($value)) {
                continue;
            }

            if (str_starts_with($value, '/')
                || preg_match('/^[A-Za-z]:[\\\\\/]/', $value) === 1
                || preg_match(self::TRAVERSAL_SEGMENT_PATTERN, $value) === 1) {
                return 'The metadata field must not contain absolute paths or path traversal.';
            }
        }

        return null;
    }
}
