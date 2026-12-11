<?php

declare(strict_types=1);

namespace App\Http\Requests\Applications;

use Illuminate\Foundation\Http\FormRequest;

final class UpdateApplicationRequest extends FormRequest
{
    public function authorize(): bool
    {
        // Policy authorization happens in ApplicationController.
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'required', 'string', 'max:120'],
            'slug' => ['sometimes', 'required', 'string', 'max:80', 'regex:/^[a-z0-9-]+$/'],
            'description' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'framework' => ['sometimes', 'nullable', 'string', 'max:40'],
            'build_configuration' => ['sometimes', 'array'],
            'build_configuration.dockerfile_path' => ['sometimes', 'nullable', 'string', 'max:255'],
            'build_configuration.context' => ['sometimes', 'nullable', 'string', 'max:255'],
            'build_configuration.container_port' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:65535'],
            'health_check_path' => ['sometimes', 'required', 'string', 'max:255'],
            'health_check_port' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:65535'],
        ];
    }

    protected function prepareForValidation(): void
    {
        if (! $this->has('build_configuration')) {
            return;
        }

        $buildConfiguration = $this->input('build_configuration');

        if (! is_array($buildConfiguration)) {
            return;
        }

        $this->merge([
            'build_configuration' => array_filter(
                $buildConfiguration,
                fn (mixed $value): bool => $value !== null,
            ),
        ]);
    }
}
