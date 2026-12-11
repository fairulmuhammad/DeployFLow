<?php

declare(strict_types=1);

namespace App\Http\Requests\Applications;

use Illuminate\Foundation\Http\FormRequest;

final class StoreApplicationRequest extends FormRequest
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
            'repository_id' => ['required', 'uuid'],
            'name' => ['required', 'string', 'max:120'],
            'slug' => ['nullable', 'string', 'max:80', 'regex:/^[a-z0-9-]+$/'],
            'description' => ['nullable', 'string', 'max:1000'],
            'framework' => ['nullable', 'string', 'max:40'],
            'build_configuration' => ['nullable', 'array'],
            'build_configuration.dockerfile_path' => ['nullable', 'string', 'max:255'],
            'build_configuration.context' => ['nullable', 'string', 'max:255'],
            'build_configuration.container_port' => ['nullable', 'integer', 'min:1', 'max:65535'],
            'health_check_path' => ['nullable', 'string', 'max:255'],
            'health_check_port' => ['nullable', 'integer', 'min:1', 'max:65535'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $buildConfiguration = $this->input('build_configuration', []);

        if ($this->has('build_configuration') && ! is_array($buildConfiguration)) {
            $this->merge(['health_check_path' => $this->input('health_check_path') ?? '/health']);

            return;
        }

        /** @var array<string, mixed> $buildConfiguration */
        $buildConfiguration = $buildConfiguration ?? [];

        $buildConfiguration = array_filter(
            $buildConfiguration,
            fn (mixed $value): bool => $value !== null,
        );

        $this->merge([
            'build_configuration' => $buildConfiguration,
            'health_check_path' => $this->input('health_check_path') ?? '/health',
        ]);
    }
}
