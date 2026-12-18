<?php

declare(strict_types=1);

namespace App\Http\Requests\Workers;

use App\Application\DTOs\Workers\FailJobData;
use App\Domain\Deployments\Enums\DeploymentStepName;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * Job failure report input (WORKER-CONTRACTS §10, fail.schema.json).
 * `retriable` is accepted because the schema requires it, but control-plane
 * retryability is derived from WorkerFailureCode::isRetryable().
 */
final class FailJobRequest extends FormRequest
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
            'code' => ['required', 'string', 'max:64', 'regex:/^[A-Z][A-Z0-9_]*$/'],
            'message' => ['required', 'string', 'min:1', 'max:200'],
            'step' => ['required', 'string', 'in:clone,build,push,pull,deploy,health_check,activate'],
            'retriable' => ['required', 'boolean'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            foreach (array_diff(array_keys($this->all()), [
                'lease_token',
                'code',
                'message',
                'step',
                'retriable',
            ]) as $key) {
                $validator->errors()->add((string) $key, 'The '.$key.' field is not supported.');
            }
        });
    }

    public function toData(): FailJobData
    {
        $validated = $this->validated();

        return new FailJobData(
            leaseToken: (string) $validated['lease_token'],
            code: (string) $validated['code'],
            message: (string) $validated['message'],
            step: DeploymentStepName::from((string) $validated['step']),
            retriable: (bool) $validated['retriable'],
        );
    }
}
