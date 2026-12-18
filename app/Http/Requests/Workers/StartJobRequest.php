<?php

declare(strict_types=1);

namespace App\Http\Requests\Workers;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * Job start input (DF-018; POST /internal/jobs/{job}/start).
 *
 * No separate contract schema exists for start (docs/API.md §7): the body is
 * only the lease token identifying the live lease being started.
 */
final class StartJobRequest extends FormRequest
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
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            foreach (array_diff(array_keys($this->all()), ['lease_token']) as $key) {
                $validator->errors()->add((string) $key, 'The '.$key.' field is not supported.');
            }
        });
    }

    public function leaseToken(): string
    {
        return (string) $this->validated('lease_token');
    }
}
