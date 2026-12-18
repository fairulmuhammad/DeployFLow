<?php

declare(strict_types=1);

namespace App\Http\Requests\Workers;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * Job heartbeat / lease renewal input (WORKER-CONTRACTS §10,
 * heartbeat-request schema). `progress` is validated for shape but not
 * persisted in DF-017 (step reporting lands in DF-018e).
 */
final class RenewLeaseRequest extends FormRequest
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
            'progress' => ['sometimes', 'array'],
            'progress.step' => ['sometimes', 'string', 'in:clone,build,push,pull,deploy,health_check,activate'],
            'progress.percent' => ['sometimes', 'numeric', 'between:0,100'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            foreach (array_diff(array_keys($this->all()), ['lease_token', 'progress']) as $key) {
                $validator->errors()->add((string) $key, 'The '.$key.' field is not supported.');
            }
        });
    }

    public function leaseToken(): string
    {
        return (string) $this->validated('lease_token');
    }
}
