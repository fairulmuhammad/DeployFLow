<?php

declare(strict_types=1);

namespace App\Http\Requests\Environments;

use Illuminate\Foundation\Http\FormRequest;

final class UpdateEnvironmentRequest extends FormRequest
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
            'name' => ['sometimes', 'required', 'string', 'max:40', 'regex:/^[a-z][a-z0-9-]*$/'],
            'branch' => ['sometimes', 'required', 'string', 'max:255'],
            'is_auto_deploy' => ['sometimes', 'boolean'],
            'status' => ['sometimes', 'required', 'in:active,disabled'],
            'public_host' => ['sometimes', 'nullable', 'string', 'max:255'],
            'health_check_path' => ['sometimes', 'nullable', 'string', 'max:255'],
            'health_check_port' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:65535'],
            'deployment_strategy' => ['prohibited'],
        ];
    }
}
