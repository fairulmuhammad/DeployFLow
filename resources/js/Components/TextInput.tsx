import type { ComponentProps } from 'react';

export const inputClassName =
    'block w-full rounded-lg border border-strong bg-surface px-3 py-2 text-sm text-ink shadow-xs outline-none transition-colors placeholder:text-subtle focus:border-focus focus:ring-2 focus:ring-focus/25 disabled:cursor-not-allowed disabled:bg-surface-muted disabled:text-muted aria-invalid:border-danger aria-invalid:focus:ring-danger/20';

export default function TextInput({ className = '', ...props }: ComponentProps<'input'>) {
    return <input {...props} className={`${inputClassName} ${className}`} />;
}
