/**
 * Operator next steps for deployment failure codes, derived from the
 * "Operator action" column of docs/ERROR-CODES.md §2 (docs/UI-SPEC.md §5.6/§8).
 */
export const FAILURE_ACTIONS = {
    GIT_CLONE_FAILED: 'Check GitHub status, then retry the deployment.',
    GIT_AUTH_FAILED: 'Reconnect the GitHub installation or check token permissions.',
    COMMIT_NOT_FOUND: 'Verify the commit SHA exists on the repository.',
    BRANCH_NOT_FOUND: 'Fix the environment branch.',
    REPOSITORY_ARCHIVED: 'Unarchive the repository or pick another one.',
    DOCKERFILE_MISSING: 'Fix the Dockerfile path in the application build configuration.',
    BUILD_FAILED: 'Read the build logs, then fix the source.',
    BUILD_TIMEOUT: 'Raise the build limit or reduce build time.',
    BUILD_OOM: 'Reduce build memory use or raise the build limit.',
    BUILD_CONTEXT_TOO_LARGE: 'Add a .dockerignore to shrink the build context.',
    REGISTRY_AUTH_FAILED: 'Fix the registry credentials.',
    REGISTRY_UNAVAILABLE: 'Retry the deployment; the registry is temporarily unavailable.',
    PUSH_FAILED: 'Check the registry quota and network, then retry the deployment.',
    DIGEST_MISMATCH: 'Treat the image as tampered or corrupted and investigate before retrying.',
    IMAGE_PULL_FAILED: 'Check the registry credentials and that the image digest exists.',
    IMAGE_NOT_ALLOWED: 'Use an image from the configured registry allowlist.',
    CONTAINER_START_FAILED: 'Read the container logs and check environment variables and ports.',
    PORT_NOT_LISTENING: 'Make the app listen on the configured container port.',
    HEALTH_CHECK_FAILED: 'Fix the health check path or the app startup.',
    HEALTH_CHECK_TIMEOUT: 'Reduce startup time or raise the health check timeout.',
    TRAFFIC_SWITCH_FAILED: 'Check the Traefik file provider and dynamic configuration.',
    ROUTE_VERIFY_FAILED: 'Check the public host and proxy configuration.',
    ACTIVATION_CONFLICT: 'Another release was activated at the same time; retry the deployment.',
    ROLLBACK_FAILED: 'Investigate the failure; the current release was left untouched.',
    ROLLBACK_TARGET_INVALID: 'Pick a verified release to roll back to.',
    WORKER_LOST: 'Check the worker logs and health, then retry the deployment.',
    LEASE_EXPIRED: 'The deployment will requeue automatically if attempts remain.',
    CANCELLED: 'No action needed; a user cancelled this deployment.',
    STUCK_DEPLOYMENT: 'Investigate manually; it is safe to retry.',
    INTERNAL_ERROR: 'Retry the deployment, or report the failure with the deployment ID.',
} as const satisfies Record<string, string>;

export type FailureCode = keyof typeof FAILURE_ACTIONS;

const FALLBACK_ACTION = 'Check the build logs and configuration, then deploy again.';

/** Returns the operator next step for a failure code, or a safe generic fallback. */
export function failureAction(code: string | null | undefined): string {
    if (code === null || code === undefined || !Object.prototype.hasOwnProperty.call(FAILURE_ACTIONS, code)) {
        return FALLBACK_ACTION;
    }

    return FAILURE_ACTIONS[code as FailureCode];
}
