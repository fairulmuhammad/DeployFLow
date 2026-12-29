import type { ReactNode } from 'react';
import Icon, { type IconName } from './Icon';

interface EmptyStateProps {
    icon?: IconName;
    title: string;
    description?: ReactNode;
    action?: ReactNode;
    className?: string;
}

export default function EmptyState({ icon = 'layers', title, description, action, className = '' }: EmptyStateProps) {
    return (
        <div
            className={`flex flex-col items-center justify-center rounded-xl border border-dashed border-strong bg-surface-muted/60 px-6 py-10 text-center ${className}`}
        >
            <span className="flex h-10 w-10 items-center justify-center rounded-full border border-default bg-surface text-muted">
                <Icon name={icon} className="h-5 w-5" />
            </span>

            <p className="mt-3 text-sm font-semibold text-ink">{title}</p>

            {description && <div className="mt-1 max-w-md text-sm text-muted">{description}</div>}

            {action && <div className="mt-4 flex flex-wrap items-center justify-center gap-3">{action}</div>}
        </div>
    );
}
