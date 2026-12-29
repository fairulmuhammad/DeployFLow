import type { ComponentProps } from 'react';
import Icon from './Icon';

export const selectClassName =
    'block w-full appearance-none rounded-lg border border-strong bg-surface py-2 pr-9 pl-3 text-sm text-ink shadow-xs outline-none transition-colors focus:border-focus focus:ring-2 focus:ring-focus/25 disabled:cursor-not-allowed disabled:bg-surface-muted disabled:text-muted aria-invalid:border-danger';

export default function SelectInput({ className = '', children, ...props }: ComponentProps<'select'>) {
    return (
        <span className="relative block">
            <select {...props} className={`${selectClassName} ${className}`}>
                {children}
            </select>
            <Icon
                name="chevron-down"
                className="pointer-events-none absolute top-1/2 right-3 h-4 w-4 -translate-y-1/2 text-subtle"
            />
        </span>
    );
}
