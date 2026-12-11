<?php

declare(strict_types=1);

namespace App\Http\Requests\Environments;

use Illuminate\Foundation\Http\FormRequest;

final class StoreEnvironmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        // Policy authorization happens in EnvironmentController.
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:40', 'regex:/^[a-z][a-z0-9-]*$/'],
            'branch' => ['required', 'string', 'max:255'],
            'is_auto_deploy' => ['sometimes', 'boolean'],
            'public_host' => ['nullable', 'string', 'max:255'],
            'health_check_path' => ['nullable', 'string', 'max:255'],
            'health_check_port' => ['nullable', 'integer', 'min:1', 'max:65535'],
            'deployment_strategy' => ['prohibited'],
            'status' => ['prohibited'],
        ];
    }

    protected function prepareForValidation(): void
    {
        if (! $this->has('is_auto_deploy')) {
            $this->merge(['is_auto_deploy' => false]);
        }
    }
}
