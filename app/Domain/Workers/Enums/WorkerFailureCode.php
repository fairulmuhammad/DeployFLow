<?php

declare(strict_types=1);

namespace App\Domain\Workers\Enums;

/**
 * Deployment failure codes a worker may report (docs/ERROR-CODES.md §2).
 *
 * This enum is the single PHP source for the code list; the contract harness
 * asserts it stays identical to the §2 Source table and Step mapping table.
 * Codes are written by the control plane after validating a worker report —
 * workers never write deployment state directly (WORKER-CONTRACTS §1).
 *
 * Rollback-stage codes (ROLLBACK_FAILED, ROLLBACK_TARGET_INVALID) are
 * control-plane-derived: `rollback` is not a worker step, so a rollback job
 * reports step-specific codes (pull/deploy/health_check/activate) and the
 * control plane translates target failures itself. Retryability is likewise
 * derived here from ERROR-CODES §2; a worker-reported `retriable` flag in a
 * fail payload is advisory only (DF-017).
 */
enum WorkerFailureCode: string
{
    case GitCloneFailed = 'GIT_CLONE_FAILED';
    case GitAuthFailed = 'GIT_AUTH_FAILED';
    case CommitNotFound = 'COMMIT_NOT_FOUND';
    case BranchNotFound = 'BRANCH_NOT_FOUND';
    case RepositoryArchived = 'REPOSITORY_ARCHIVED';

    case DockerfileMissing = 'DOCKERFILE_MISSING';
    case BuildFailed = 'BUILD_FAILED';
    case BuildTimeout = 'BUILD_TIMEOUT';
    case BuildOom = 'BUILD_OOM';
    case BuildContextTooLarge = 'BUILD_CONTEXT_TOO_LARGE';

    case RegistryAuthFailed = 'REGISTRY_AUTH_FAILED';
    case RegistryUnavailable = 'REGISTRY_UNAVAILABLE';
    case PushFailed = 'PUSH_FAILED';
    case DigestMismatch = 'DIGEST_MISMATCH';

    case ImagePullFailed = 'IMAGE_PULL_FAILED';
    case ImageNotAllowed = 'IMAGE_NOT_ALLOWED';

    case ContainerStartFailed = 'CONTAINER_START_FAILED';

    case PortNotListening = 'PORT_NOT_LISTENING';
    case HealthCheckFailed = 'HEALTH_CHECK_FAILED';
    case HealthCheckTimeout = 'HEALTH_CHECK_TIMEOUT';

    case TrafficSwitchFailed = 'TRAFFIC_SWITCH_FAILED';
    case RouteVerifyFailed = 'ROUTE_VERIFY_FAILED';
    case ActivationConflict = 'ACTIVATION_CONFLICT';

    case RollbackFailed = 'ROLLBACK_FAILED';
    case RollbackTargetInvalid = 'ROLLBACK_TARGET_INVALID';

    case WorkerLost = 'WORKER_LOST';
    case LeaseExpired = 'LEASE_EXPIRED';
    case Cancelled = 'CANCELLED';
    case StuckDeployment = 'STUCK_DEPLOYMENT';
    case InternalError = 'INTERNAL_ERROR';

    /**
     * Worker step this code belongs to (ERROR-CODES §2 "Stage" column),
     * or "any" when the code is valid for every step.
     */
    public function stage(): string
    {
        return match ($this) {
            self::GitCloneFailed, self::GitAuthFailed, self::CommitNotFound,
            self::BranchNotFound, self::RepositoryArchived => 'clone',
            self::DockerfileMissing, self::BuildFailed, self::BuildTimeout,
            self::BuildOom, self::BuildContextTooLarge => 'build',
            self::RegistryAuthFailed, self::RegistryUnavailable, self::PushFailed,
            self::DigestMismatch => 'push',
            self::ImagePullFailed, self::ImageNotAllowed => 'pull',
            self::ContainerStartFailed => 'deploy',
            self::PortNotListening, self::HealthCheckFailed,
            self::HealthCheckTimeout => 'health_check',
            self::TrafficSwitchFailed, self::RouteVerifyFailed,
            self::ActivationConflict => 'activate',
            self::RollbackFailed, self::RollbackTargetInvalid => 'rollback',
            self::WorkerLost, self::LeaseExpired, self::Cancelled,
            self::StuckDeployment, self::InternalError => 'any',
        };
    }

    public function isAllowedForStep(string $step): bool
    {
        return $this->stage() === $step || $this->stage() === 'any';
    }

    /**
     * Retryable column of ERROR-CODES §2: true/false, or null for CANCELLED
     * (user action; the doc marks it "—").
     */
    public function isRetryable(): ?bool
    {
        return match ($this) {
            self::GitCloneFailed, self::BuildTimeout, self::BuildOom,
            self::RegistryUnavailable, self::PushFailed, self::ImagePullFailed,
            self::TrafficSwitchFailed, self::RouteVerifyFailed, self::RollbackFailed,
            self::WorkerLost, self::LeaseExpired, self::InternalError => true,
            self::Cancelled => null,
            default => false,
        };
    }

    /**
     * Unknown worker-reported codes are replaced with INTERNAL_ERROR
     * (WORKER-CONTRACTS §10).
     */
    public static function fromWorkerReport(string $code): self
    {
        return self::tryFrom($code) ?? self::InternalError;
    }

    /**
     * @return array<int, self>
     */
    public static function forStep(string $step): array
    {
        return array_values(array_filter(
            self::cases(),
            static fn (self $code): bool => $code->isAllowedForStep($step),
        ));
    }
}
