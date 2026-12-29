import { cloneElement, isValidElement, type ReactNode } from 'react';
import Icon from './Icon';

interface FormFieldProps {
    label: string;
    htmlFor: string;
    error?: string;
    help?: string;
    className?: string;
    children: ReactNode;
}

/**
 * Label, help text, and inline validation error. When the child is a single
 * form control, `aria-describedby` and `aria-invalid` are wired automatically
 * (existing `aria-describedby` values are preserved and deduplicated).
 */
export default function FormField({ label, htmlFor, error, help, className = '', children }: FormFieldProps) {
    const helpId = help && !error ? `${htmlFor}-help` : null;
    const errorId = error ? `${htmlFor}-error` : null;

    let control: ReactNode = children;

    if (isValidElement<{ 'aria-describedby'?: string; 'aria-invalid'?: boolean }>(children)) {
        const describedBy = Array.from(
            new Set(
                [children.props['aria-describedby'], helpId, errorId].filter(
                    (value): value is string => typeof value === 'string' && value !== '',
                ),
            ),
        ).join(' ');

        control = cloneElement(children, {
            'aria-describedby': describedBy === '' ? undefined : describedBy,
            'aria-invalid': children.props['aria-invalid'] ?? (error ? true : undefined),
        });
    }

    return (
        <div className={className}>
            <label htmlFor={htmlFor} className="block text-sm font-medium text-ink-soft">
                {label}
            </label>

            <div className="mt-1.5">{control}</div>

            {help && !error && (
                <p id={`${htmlFor}-help`} className="mt-1.5 text-xs leading-relaxed text-subtle">
                    {help}
                </p>
            )}

            {error && (
                <p
                    id={`${htmlFor}-error`}
                    role="alert"
                    className="mt-1.5 flex items-start gap-1.5 text-sm text-danger"
                >
                    <Icon name="alert-triangle" className="mt-0.5 h-3.5 w-3.5 shrink-0" />
                    <span>{error}</span>
                </p>
            )}
        </div>
    );
}
