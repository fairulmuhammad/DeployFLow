<?php

declare(strict_types=1);

namespace App\Domain\Secrets\Actions;

use App\Domain\Environments\Models\Environment;
use App\Domain\Secrets\Models\EnvironmentVariable;
use Illuminate\Database\Eloquent\Collection;

/**
 * Safe variable list output: key names and flags only, never values (SEC-13).
 */
final class ListEnvironmentVariables
{
    /**
     * @return array<int, array<string, mixed>>
     */
    public function execute(Environment $environment): array
    {
        /** @var Collection<int, EnvironmentVariable> $variables */
        $variables = EnvironmentVariable::query()
            ->select(['key', 'is_secret', 'created_at', 'updated_at'])
            ->where('environment_id', $environment->getKey())
            ->orderBy('key')
            ->get();

        return $variables
            ->map(fn (EnvironmentVariable $variable): array => $this->summary($variable))
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function summary(EnvironmentVariable $variable): array
    {
        return [
            'key' => $variable->key,
            'is_secret' => $variable->is_secret,
            'created_at' => $variable->created_at?->toIso8601String(),
            'updated_at' => $variable->updated_at?->toIso8601String(),
        ];
    }
}
