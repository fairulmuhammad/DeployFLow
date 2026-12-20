<?php

declare(strict_types=1);

namespace App\Http\Requests\Workers;

use App\Application\DTOs\Workers\UploadJobLogData;
use App\Domain\Deployments\Enums\DeploymentStepName;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * Log chunk upload input (WORKER-CONTRACTS §9, log-chunk.schema.json).
 *
 * Shape follows the contract schema exactly; unknown fields are 422.
 * The 64 KiB wire limit is byte-based: Laravel `max:` counts characters,
 * so an explicit strlen() check runs in the after-hook. The content is
 * never logged by this layer.
 */
final class UploadJobLogRequest extends FormRequest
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
            'sequence' => ['required', 'integer', 'min:0'],
            'step' => ['required', 'string', 'in:clone,build,push,pull,deploy,health_check,activate'],
            'stream' => ['required', 'string', 'in:stdout,stderr'],
            // `present` (not `required`) + nullable: the schema allows an
            // empty string, and ConvertEmptyStringsToNull turns '' into
            // null before validation.
            'content' => ['present', 'nullable', 'string'],
            'truncated' => ['required', 'boolean'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            foreach (array_diff(array_keys($this->all()), [
                'lease_token',
                'sequence',
                'step',
                'stream',
                'content',
                'truncated',
            ]) as $key) {
                $validator->errors()->add((string) $key, 'The '.$key.' field is not supported.');
            }

            $content = $this->input('content');
            $maxBytes = (int) config('deployflow.logs.chunk_max_bytes', 65536);

            if (is_string($content) && strlen($content) > $maxBytes) {
                $validator->errors()->add('content', 'The content field must not exceed '.$maxBytes.' bytes.');
            }
        });
    }

    public function toData(): UploadJobLogData
    {
        $validated = $this->validated();

        return new UploadJobLogData(
            leaseToken: (string) $validated['lease_token'],
            sequence: (int) $validated['sequence'],
            step: DeploymentStepName::from((string) $validated['step']),
            stream: (string) $validated['stream'],
            content: is_string($validated['content'] ?? null) ? $validated['content'] : '',
            truncated: (bool) $validated['truncated'],
        );
    }
}
