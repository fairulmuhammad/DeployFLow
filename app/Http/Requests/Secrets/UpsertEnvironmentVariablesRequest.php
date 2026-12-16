<?php

declare(strict_types=1);

namespace App\Http\Requests\Secrets;

use App\Domain\Environments\Models\Environment;
use App\Domain\Secrets\Models\EnvironmentVariable;
use Illuminate\Foundation\Http\FormRequest;

final class UpsertEnvironmentVariablesRequest extends FormRequest
{
    public function authorize(): bool
    {
        $environment = $this->route('environment');

        return $environment instanceof Environment
            && $this->user()?->can('upsert', [EnvironmentVariable::class, $environment]) === true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'variables' => ['required', 'array', 'min:1', 'max:100'],
            'variables.*' => ['required', 'array'],
            'variables.*.key' => ['required', 'string', 'max:255'],
            'variables.*.value' => ['present', 'string', 'max:65535'],
            'variables.*.is_secret' => ['sometimes', 'boolean'],
        ];
    }
}
