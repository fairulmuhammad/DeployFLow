<?php

declare(strict_types=1);

namespace App\Domain\GitHub\Actions;

use App\Domain\GitHub\Exceptions\RepositoryUnavailable;
use App\Domain\GitHub\Models\Repository;

/**
 * Reusable repository availability check for repository selection and later
 * new-work checks. Failure is exposed as `REPOSITORY_UNAVAILABLE`.
 */
final class RepositoryAvailability
{
    public const FAILURE_CODE = 'REPOSITORY_UNAVAILABLE';

    /**
     * @return array{available: bool, failure_code: ?string, unavailable_reason: ?string}
     */
    public function execute(Repository $repository): array
    {
        $reason = $this->unavailableReason($repository);
        $available = $reason === null;

        return [
            'available' => $available,
            'failure_code' => $available ? null : self::FAILURE_CODE,
            'unavailable_reason' => $reason,
        ];
    }

    public function isAvailable(Repository $repository): bool
    {
        return $this->unavailableReason($repository) === null;
    }

    public function assertAvailable(Repository $repository): void
    {
        $reason = $this->unavailableReason($repository);

        if ($reason !== null) {
            throw new RepositoryUnavailable($reason);
        }
    }

    public function unavailableReason(Repository $repository): ?string
    {
        $installation = $repository->installation()->first();

        if ($installation === null) {
            return 'missing_installation';
        }

        if ($installation->status === 'revoked') {
            return 'revoked';
        }

        if ($installation->status === 'suspended') {
            return 'suspended';
        }

        if ($installation->status !== 'active') {
            return 'inactive';
        }

        if ($repository->is_archived) {
            return 'archived';
        }

        return null;
    }
}
