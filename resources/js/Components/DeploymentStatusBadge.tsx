import { deploymentStatusLabel, humanizeIdentifier } from '../lib/deployments';

/**
 * Status colors per docs/UI-SPEC.md §4. Text always accompanies color.
 * Deployment states reuse the same palette as step states.
 */
const STATUS_CLASSES: Record<string, string> = {
    // neutral
    queued: 'border-slate-200 bg-slate-100 text-slate-700',
    cancelled: 'border-slate-200 bg-slate-50 text-slate-500',
    skipped: 'border-slate-200 bg-slate-50 text-slate-500',
    // info (in progress)
    cloning: 'border-blue-200 bg-blue-50 text-blue-800',
    building: 'border-blue-200 bg-blue-50 text-blue-800',
    pushing: 'border-blue-200 bg-blue-50 text-blue-800',
    deploying: 'border-blue-200 bg-blue-50 text-blue-800',
    health_checking: 'border-blue-200 bg-blue-50 text-blue-800',
    running: 'border-blue-200 bg-blue-50 text-blue-800',
    pending: 'border-slate-200 bg-slate-100 text-slate-700',
    // success
    succeeded: 'border-green-200 bg-green-50 text-green-800',
    success: 'border-green-200 bg-green-50 text-green-800',
    active: 'border-green-200 bg-green-50 text-green-800',
    // danger
    failed: 'border-red-200 bg-red-50 text-red-800',
    failure: 'border-red-200 bg-red-50 text-red-800',
    error: 'border-red-200 bg-red-50 text-red-800',
};

const STEP_STATUS_LABELS: Record<string, string> = {
    queued: 'Queued',
    running: 'Running',
    succeeded: 'Succeeded',
    failed: 'Failed',
    skipped: 'Skipped',
    cancelled: 'Cancelled',
};

interface DeploymentStatusBadgeProps {
    status: string;
}

export default function DeploymentStatusBadge({ status }: DeploymentStatusBadgeProps) {
    const label = STEP_STATUS_LABELS[status] ?? deploymentStatusLabel(status);
    const classes = STATUS_CLASSES[status] ?? 'border-slate-200 bg-slate-100 text-slate-700';

    return (
        <span
            className={`inline-flex shrink-0 items-center rounded-full border px-2.5 py-0.5 text-xs font-medium ${classes}`}
        >
            {label}
        </span>
    );
}

export function stepStatusLabel(status: string): string {
    return STEP_STATUS_LABELS[status] ?? humanizeIdentifier(status);
}
