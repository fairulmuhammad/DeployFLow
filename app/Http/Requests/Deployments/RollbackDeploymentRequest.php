<?php

declare(strict_types=1);

namespace App\Http\Requests\Deployments;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * Rollback trigger (docs/API.md §5, DF-028).
 *
 * `release_id` is optional: omitted, the API defaults to the most
 * recent release in the environment excluding the source
 * deployment's own release. Unknown fields are rejected with 422.
 */
final class RollbackDeploymentRequest extends FormRequest
{
    public function authorize(): bool
    {
        // Policy authorization happens in DeploymentController.
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'release_id' => ['sometimes', 'nullable', 'string', 'uuid'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            foreach (array_keys($this->all()) as $field) {
                if (! in_array($field, ['release_id'], true)) {
                    $validator->errors()->add((string) $field, 'This field is not allowed.');
                }
            }
        });
    }
}
