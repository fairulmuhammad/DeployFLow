import { deploymentStatusLabel, humanizeIdentifier } from '../lib/deployments';
import Icon, { type IconName } from './Icon';

export type StatusTone = 'neutral' | 'info' | 'success' | 'danger' | 'muted';

export interface StatusMeta {
    label: string;
    tone: StatusTone;
    icon: IconName;
    spin: boolean;
}

const STATUS_META: Record<string, Partial<StatusMeta>> = {
    // Neutral — waiting
    queued: { label: 'Queued', tone: 'neutral', icon: 'clock' },
    // Info — in progress
    cloning: { label: 'Cloning repository', tone: 'info', icon: 'spinner', spin: true },
    building: { label: 'Building image', tone: 'info', icon: 'spinner', spin: true },
    pushing: { label: 'Pushing image', tone: 'info', icon: 'spinner', spin: true },
    deploying: { label: 'Starting container', tone: 'info', icon: 'spinner', spin: true },
    health_checking: { label: 'Checking health', tone: 'info', icon: 'spinner', spin: true },
    running: { label: 'Running', tone: 'info', icon: 'spinner', spin: true },
    // Success
    succeeded: { label: 'Succeeded', tone: 'success', icon: 'check' },
    active: { label: 'Active', tone: 'success', icon: 'check' },
    available: { label: 'Available', tone: 'success', icon: 'check' },
    // Danger
    failed: { label: 'Failed', tone: 'danger', icon: 'x' },
    suspended: { label: 'Suspended', tone: 'danger', icon: 'pause' },
    revoked: { label: 'Revoked', tone: 'danger', icon: 'slash' },
    // Muted / terminal-neutral
    cancelled: { label: 'Cancelled', tone: 'muted', icon: 'slash' },
    skipped: { label: 'Skipped', tone: 'muted', icon: 'slash' },
    disabled: { label: 'Disabled', tone: 'muted', icon: 'pause' },
    inactive: { label: 'Inactive', tone: 'muted', icon: 'pause' },
    archived: { label: 'Archived', tone: 'muted', icon: 'archive' },
};

const TONE_CLASSES: Record<StatusTone, string> = {
    neutral: 'border-default bg-neutral-surface text-ink-soft',
    info: 'border-info-border bg-info-surface text-info',
    success: 'border-success-border bg-success-surface text-success',
    danger: 'border-danger-border bg-danger-surface text-danger',
    muted: 'border-default bg-surface-muted text-muted',
};

export function statusMeta(status: string): StatusMeta {
    const known = STATUS_META[status];

    if (known !== undefined) {
        return {
            label: known.label ?? deploymentStatusLabel(status),
            tone: known.tone ?? 'neutral',
            icon: known.icon ?? 'clock',
            spin: known.spin ?? false,
        };
    }

    return {
        label: humanizeIdentifier(status),
        tone: 'neutral',
        icon: 'clock',
        spin: false,
    };
}

export function statusToneClasses(tone: StatusTone): string {
    return TONE_CLASSES[tone];
}

interface StatusBadgeProps {
    status: string;
    label?: string;
    className?: string;
}

/**
 * Status colors per docs/UI-SPEC.md §4. An icon and text always accompany
 * color so state is never conveyed by color alone.
 */
export default function StatusBadge({ status, label, className = '' }: StatusBadgeProps) {
    const meta = statusMeta(status);

    return (
        <span
            className={`inline-flex shrink-0 items-center gap-1.5 rounded-full border px-2.5 py-0.5 text-xs font-medium whitespace-nowrap ${TONE_CLASSES[meta.tone]} ${className}`}
        >
            <Icon
                name={meta.icon}
                strokeWidth={2}
                className={`h-3.5 w-3.5 shrink-0 ${meta.spin ? 'animate-spin' : ''}`}
            />
            {label ?? meta.label}
        </span>
    );
}
