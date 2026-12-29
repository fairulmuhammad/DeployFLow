import type { ReactNode } from 'react';
import Icon, { type IconName } from './Icon';

export type AlertTone = 'success' | 'error' | 'warning' | 'info';

interface AlertProps {
    tone?: AlertTone;
    title?: string;
    className?: string;
    children: ReactNode;
}

const TONE_META: Record<AlertTone, { classes: string; icon: IconName }> = {
    success: { classes: 'border-success-border bg-success-surface text-success', icon: 'check-circle' },
    error: { classes: 'border-danger-border bg-danger-surface text-danger', icon: 'x-circle' },
    warning: { classes: 'border-warning-border bg-warning-surface text-warning', icon: 'alert-triangle' },
    info: { classes: 'border-info-border bg-info-surface text-info', icon: 'info' },
};

export default function Alert({ tone = 'success', title, className = '', children }: AlertProps) {
    const meta = TONE_META[tone];
    const role = tone === 'error' || tone === 'warning' ? 'alert' : 'status';

    return (
        <div role={role} className={`flex items-start gap-3 rounded-lg border px-4 py-3 text-sm ${meta.classes} ${className}`}>
            <Icon name={meta.icon} className="mt-0.5 h-4 w-4 shrink-0" />
            <div className="min-w-0 flex-1">
                {title && <p className="font-semibold">{title}</p>}
                <div className={title ? 'mt-0.5' : ''}>{children}</div>
            </div>
        </div>
    );
}
