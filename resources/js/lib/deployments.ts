import type { DeploymentStatus } from '../types';

/**
 * Human labels for deployment states, per docs/STATE-MACHINES.md §2.
 */
export const DEPLOYMENT_STATUS_LABELS: Record<DeploymentStatus, string> = {
    queued: 'Queued',
    cloning: 'Cloning repository',
    building: 'Building image',
    pushing: 'Pushing image',
    deploying: 'Starting container',
    health_checking: 'Checking health',
    succeeded: 'Deployed',
    failed: 'Failed',
    cancelled: 'Cancelled',
};

export const DEPLOYMENT_STATUSES: readonly DeploymentStatus[] = [
    'queued',
    'cloning',
    'building',
    'pushing',
    'deploying',
    'health_checking',
    'succeeded',
    'failed',
    'cancelled',
];

const TERMINAL_STATUSES: ReadonlySet<string> = new Set(['succeeded', 'failed', 'cancelled']);

export function isTerminalDeploymentStatus(status: string): boolean {
    return TERMINAL_STATUSES.has(status);
}

export function deploymentStatusLabel(status: string): string {
    if (status in DEPLOYMENT_STATUS_LABELS) {
        return DEPLOYMENT_STATUS_LABELS[status as DeploymentStatus];
    }

    return humanizeIdentifier(status);
}

/**
 * Turns snake_case identifiers (`health_check`, `manual`) into sentence text.
 */
export function humanizeIdentifier(value: string): string {
    const words = value.replace(/_/g, ' ').trim();

    if (words === '') {
        return value;
    }

    return words.charAt(0).toUpperCase() + words.slice(1);
}

export function shortCommitSha(commitSha: string | null | undefined): string {
    if (!commitSha) {
        return '—';
    }

    return commitSha.slice(0, 7);
}

export function shortDigest(digest: string | null | undefined): string {
    if (!digest) {
        return '—';
    }

    const separatorIndex = digest.indexOf(':');
    const algorithm = separatorIndex > 0 ? digest.slice(0, separatorIndex) : null;
    const hex = separatorIndex > 0 ? digest.slice(separatorIndex + 1) : digest;

    return algorithm ? `${algorithm}:${hex.slice(0, 12)}…` : `${hex.slice(0, 12)}…`;
}

export function formatDurationSeconds(totalSeconds: number | null | undefined): string {
    if (totalSeconds === null || totalSeconds === undefined || Number.isNaN(totalSeconds)) {
        return '—';
    }

    const seconds = Math.max(0, Math.round(totalSeconds));
    const hours = Math.floor(seconds / 3600);
    const minutes = Math.floor((seconds % 3600) / 60);
    const remainingSeconds = seconds % 60;

    if (hours > 0) {
        return `${hours}h ${minutes}m`;
    }

    if (minutes > 0) {
        return `${minutes}m ${remainingSeconds}s`;
    }

    return `${remainingSeconds}s`;
}

export function durationBetween(startedAt: string | null, finishedAt: string | null): string {
    if (!startedAt || !finishedAt) {
        return '—';
    }

    const seconds = (new Date(finishedAt).getTime() - new Date(startedAt).getTime()) / 1000;

    return Number.isNaN(seconds) ? '—' : formatDurationSeconds(seconds);
}
