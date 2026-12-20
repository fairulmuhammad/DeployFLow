<?php

declare(strict_types=1);

namespace App\Http\Requests\Deployments;

use App\Domain\Environments\ValueObjects\EnvironmentBranch;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;

/**
 * Manual deployment trigger (docs/API.md §5, DF-026).
 *
 * `commit_sha` is REQUIRED: `GitHubAppClient` exposes no branch-head
 * resolution method (DF-009 interface: installation, repositories,
 * installed check, state only), so there is no clean way to resolve
 * the environment branch head at creation time. Optional branch-head
 * resolution is a follow-up once such a client method exists.
 * Unknown fields are rejected with 422.
 */
final class StoreDeploymentRequest extends FormRequest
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
            'commit_sha' => ['required', 'string', 'regex:/^[0-9a-f]{40}$/'],
            'branch' => ['sometimes', 'nullable', 'string', 'max:255'],
        ];
    }

    protected function prepareForValidation(): void
    {
        // Normalize before the lowercase-hex regex rule so uppercase
        // SHAs are accepted and stored in canonical lowercase form.
        $commitSha = $this->input('commit_sha');

        if (is_string($commitSha)) {
            $this->merge(['commit_sha' => strtolower($commitSha)]);
        }
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            foreach (array_keys($this->all()) as $field) {
                if (! in_array($field, ['commit_sha', 'branch'], true)) {
                    $validator->errors()->add((string) $field, 'This field is not allowed.');
                }
            }

            // Branch must be a valid git ref per the shared
            // EnvironmentBranch rules (same validation as environment
            // create/update), not just a short string.
            $branch = $this->input('branch');

            if (is_string($branch) && $branch !== '') {
                try {
                    EnvironmentBranch::validate($branch);
                } catch (ValidationException $exception) {
                    foreach ($exception->errors() as $field => $messages) {
                        foreach ($messages as $message) {
                            $validator->errors()->add($field, $message);
                        }
                    }
                }
            }
        });
    }
}
