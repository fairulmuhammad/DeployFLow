<?php

declare(strict_types=1);

namespace App\Http\Requests\Workers;

use App\Application\DTOs\Workers\ClaimJobData;
use App\Domain\Workers\Enums\WorkerJobType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * Job claim input (WORKER-CONTRACTS §4, claim-request schema). HMAC auth
 * already happened in VerifyWorkerSignature.
 */
final class ClaimJobRequest extends FormRequest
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
            'types' => ['required', 'array', 'min:1'],
            'types.*' => ['string', 'in:build,deploy,rollback'],
            'capacity' => ['required', 'integer', 'between:1,1000'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $types = $this->input('types');

            if (is_array($types) && count($types) !== count(array_unique($types))) {
                $validator->errors()->add('types', 'The types field must not contain duplicates.');
            }

            foreach (array_diff(array_keys($this->all()), ['types', 'capacity']) as $key) {
                $validator->errors()->add((string) $key, 'The '.$key.' field is not supported.');
            }
        });
    }

    public function toData(): ClaimJobData
    {
        $validated = $this->validated();
        $types = $validated['types'] ?? [];

        return new ClaimJobData(
            types: array_map(
                static fn (mixed $type): WorkerJobType => WorkerJobType::from((string) $type),
                is_array($types) ? $types : [],
            ),
            capacity: (int) $validated['capacity'],
        );
    }
}
