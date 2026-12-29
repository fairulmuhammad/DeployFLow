import CopyButton from './CopyButton';

interface CopyFieldProps {
    label?: string;
    value: string | null | undefined;
    emptyLabel?: string;
    /** Accessible name for the copy button, e.g. "commit SHA". */
    copyLabel?: string;
    className?: string;
}

/**
 * Read-only value with a copy button. Never pass secret values here
 * (environment variable values are write-only and must not be displayed).
 */
export default function CopyField({ label, value, emptyLabel = '—', copyLabel, className = '' }: CopyFieldProps) {
    const isEmpty = value === null || value === undefined || value === '';

    return (
        <div className={className}>
            {label && <p className="text-xs font-medium tracking-wide text-subtle uppercase">{label}</p>}

            <div className="mt-1 flex items-start gap-2">
                <code className="min-w-0 flex-1 rounded-md bg-surface-muted px-2 py-1 font-mono text-xs leading-5 break-all text-ink-soft">
                    {isEmpty ? emptyLabel : value}
                </code>

                {!isEmpty && <CopyButton value={value} label={copyLabel ?? label} />}
            </div>
        </div>
    );
}
