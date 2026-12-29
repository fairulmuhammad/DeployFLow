import type { ReactNode } from 'react';
import Icon, { type IconName } from './Icon';
import { statusToneClasses, type StatusTone } from './StatusBadge';

export interface TimelineItem {
    id: string | number;
    title: ReactNode;
    /** Inline badges or labels rendered next to the title. */
    meta?: ReactNode;
    description?: ReactNode;
    /** Monospace detail such as a failure code. */
    detail?: ReactNode;
    /** Relative timestamp or time element. */
    timestamp?: ReactNode;
    tone?: StatusTone;
    icon?: IconName;
    spin?: boolean;
}

interface TimelineProps {
    items: TimelineItem[];
    ariaLabel?: string;
    className?: string;
}

const ICON_BUBBLE_CLASSES: Record<StatusTone, string> = {
    neutral: statusToneClasses('neutral'),
    info: statusToneClasses('info'),
    success: statusToneClasses('success'),
    danger: statusToneClasses('danger'),
    muted: statusToneClasses('muted'),
};

export default function Timeline({ items, ariaLabel, className = '' }: TimelineProps) {
    return (
        <ol aria-label={ariaLabel} className={`space-y-0 ${className}`}>
            {items.map((item, index) => {
                const tone = item.tone ?? 'neutral';
                const isLast = index === items.length - 1;

                return (
                    <li key={item.id} className="relative flex gap-3 pb-5 last:pb-0">
                        {!isLast && (
                            <span
                                aria-hidden="true"
                                className="absolute top-8 bottom-0 left-4 w-px -translate-x-1/2 bg-default"
                            />
                        )}

                        <span
                            className={`relative z-10 flex h-8 w-8 shrink-0 items-center justify-center rounded-full border ${ICON_BUBBLE_CLASSES[tone]}`}
                        >
                            <Icon
                                name={item.icon ?? 'clock'}
                                strokeWidth={2}
                                className={`h-4 w-4 ${item.spin ? 'animate-spin' : ''}`}
                            />
                        </span>

                        <div className="min-w-0 flex-1 pt-1">
                            <div className="flex flex-wrap items-center gap-x-2 gap-y-1">
                                <span className="text-sm font-medium text-ink">{item.title}</span>
                                {item.meta}
                                {item.timestamp && (
                                    <span className="ml-auto text-xs whitespace-nowrap text-subtle">
                                        {item.timestamp}
                                    </span>
                                )}
                            </div>

                            {item.description && <div className="mt-1 text-sm text-muted">{item.description}</div>}

                            {item.detail && <div className="mt-1 font-mono text-xs text-danger">{item.detail}</div>}
                        </div>
                    </li>
                );
            })}
        </ol>
    );
}
