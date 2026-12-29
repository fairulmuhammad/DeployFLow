import { useEffect, useRef, useState } from 'react';
import Icon from './Icon';

type CopyState = 'idle' | 'copied' | 'error';

interface CopyButtonProps {
    value: string;
    /** What is being copied, used in the accessible label ("Copy commit SHA"). */
    label?: string;
    className?: string;
}

async function copyText(value: string): Promise<boolean> {
    if (typeof navigator !== 'undefined' && navigator.clipboard !== undefined) {
        try {
            await navigator.clipboard.writeText(value);
            return true;
        } catch {
            // Fall through to the legacy selection fallback.
        }
    }

    if (typeof document === 'undefined') {
        return false;
    }

    const textarea = document.createElement('textarea');
    textarea.value = value;
    textarea.setAttribute('readonly', '');
    textarea.style.position = 'fixed';
    textarea.style.opacity = '0';
    document.body.appendChild(textarea);
    textarea.select();

    try {
        return document.execCommand('copy');
    } catch {
        return false;
    } finally {
        document.body.removeChild(textarea);
    }
}

export default function CopyButton({ value, label, className = '' }: CopyButtonProps) {
    const [state, setState] = useState<CopyState>('idle');
    const timerRef = useRef<number | null>(null);

    useEffect(
        () => () => {
            if (timerRef.current !== null) {
                window.clearTimeout(timerRef.current);
            }
        },
        [],
    );

    const copy = async () => {
        const ok = await copyText(value);
        setState(ok ? 'copied' : 'error');

        if (timerRef.current !== null) {
            window.clearTimeout(timerRef.current);
        }

        timerRef.current = window.setTimeout(() => setState('idle'), 2000);
    };

    const text = state === 'copied' ? 'Copied' : state === 'error' ? 'Copy failed' : 'Copy';
    const icon = state === 'copied' ? 'check' : state === 'error' ? 'alert-triangle' : 'copy';

    return (
        <button
            type="button"
            onClick={() => void copy()}
            aria-label={label ? `Copy ${label}` : 'Copy value'}
            className={`inline-flex shrink-0 items-center gap-1.5 rounded-md border border-strong bg-surface px-2 py-1 text-xs font-medium text-ink-soft transition-colors hover:bg-surface-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-focus focus-visible:ring-offset-1 ${state === 'error' ? 'text-danger' : ''} ${className}`}
        >
            <Icon name={icon} className="h-3.5 w-3.5" />
            <span aria-live="polite">{text}</span>
        </button>
    );
}
