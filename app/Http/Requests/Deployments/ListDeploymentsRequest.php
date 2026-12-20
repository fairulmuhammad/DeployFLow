<?php

declare(strict_types=1);

namespace App\Http\Requests\Deployments;

use App\Domain\Deployments\Enums\DeploymentStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Deployment history filters (DF-026). Invalid status/environment_id
 * values are validation failures (422 for JSON callers); page
 * navigation is handled by the paginator's `page` parameter.
 */
final class ListDeploymentsRequest extends FormRequest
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
            'status' => ['sometimes', 'nullable', Rule::enum(DeploymentStatus::class)],
            'environment_id' => ['sometimes', 'nullable', 'uuid'],
        ];
    }
}
