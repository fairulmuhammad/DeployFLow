<?php

declare(strict_types=1);

namespace App\Domain\Audit\Enums;

/**
 * Audited actions. The action column is `varchar(64)`; the enum documents the
 * contract so the UI can filter and humans can reason about history.
 *
 * New actions must be added here and used by their `AuditRecorder` calls.
 */
enum AuditAction: string
{
    case OrganizationCreated = 'organization.created';
    case OrganizationUpdated = 'organization.updated';
    case OrganizationArchived = 'organization.archived';
    case OrganizationOwnerTransferred = 'organization.owner_transferred';
    case MemberRoleUpdated = 'member.role_updated';
    case MemberRemoved = 'member.removed';
    case InvitationCreated = 'invitation.created';
    case InvitationRevoked = 'invitation.revoked';
    case InvitationAccepted = 'invitation.accepted';
    case GitHubInstallationCreated = 'github_installation.created';
    case GitHubInstallationRevoked = 'github_installation.revoked';
    case EnvironmentVariableCreated = 'environment_variable.created';
    case EnvironmentVariableUpdated = 'environment_variable.updated';
    case EnvironmentVariableDeleted = 'environment_variable.deleted';
    case DeploymentCreated = 'deployment.created';
    case DeploymentSucceeded = 'deployment.succeeded';
    case DeploymentFailed = 'deployment.failed';
    case DeploymentCancellationRequested = 'deployment.cancellation_requested';
    case WorkerConfigAccess = 'worker.config_access';
    // DF-033 audit-completion cases (SECURITY §14 gaps closed).
    case ApplicationCreated = 'application.created';
    case ApplicationUpdated = 'application.updated';
    case ApplicationArchived = 'application.archived';
    case ApplicationRestored = 'application.restored';
    case EnvironmentCreated = 'environment.created';
    case EnvironmentUpdated = 'environment.updated';
    case AuthLoginSucceeded = 'auth.login_succeeded';
    case AuthLoginFailed = 'auth.login_failed';
    case WorkerRegistered = 'worker.registered';
    case GitHubInstallationSuspended = 'github_installation.suspended';
}
