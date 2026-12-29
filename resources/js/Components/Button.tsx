import type { ComponentProps } from 'react';

export type ButtonVariant = 'primary' | 'secondary' | 'danger' | 'ghost' | 'danger-ghost';

export type ButtonSize = 'sm' | 'md';

const VARIANT_CLASSES: Record<ButtonVariant, string> = {
    primary:
        'border border-transparent bg-accent text-accent-contrast shadow-xs hover:bg-accent-hover focus-visible:ring-focus',
    secondary:
        'border border-strong bg-surface text-ink-soft hover:bg-surface-muted focus-visible:ring-focus',
    danger:
        'border border-transparent bg-danger text-danger-contrast shadow-xs hover:bg-danger-hover focus-visible:ring-danger',
    ghost: 'border border-transparent text-ink-soft hover:bg-neutral-surface focus-visible:ring-focus',
    'danger-ghost': 'border border-transparent text-danger hover:bg-danger-surface focus-visible:ring-danger',
};

const SIZE_CLASSES: Record<ButtonSize, string> = {
    sm: 'gap-1.5 px-2.5 py-1.5 text-xs',
    md: 'gap-2 px-4 py-2 text-sm',
};

export interface ButtonProps extends ComponentProps<'button'> {
    variant?: ButtonVariant;
    size?: ButtonSize;
}

export function buttonClassName(variant: ButtonVariant = 'primary', size: ButtonSize = 'md', className = ''): string {
    return `inline-flex items-center justify-center rounded-lg font-semibold transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-2 focus-visible:ring-offset-surface disabled:cursor-not-allowed disabled:opacity-50 ${SIZE_CLASSES[size]} ${VARIANT_CLASSES[variant]} ${className}`;
}

export default function Button({ variant = 'primary', size = 'md', className = '', type = 'button', ...props }: ButtonProps) {
    return <button {...props} type={type} className={buttonClassName(variant, size, className)} />;
}
