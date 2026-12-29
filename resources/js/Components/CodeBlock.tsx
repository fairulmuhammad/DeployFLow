import type { ReactNode } from 'react';
import CopyButton from './CopyButton';

interface CodeBlockProps {
    children: ReactNode;
    copyValue?: string;
    copyLabel?: string;
    className?: string;
}

export default function CodeBlock({ children, copyValue, copyLabel, className = '' }: CodeBlockProps) {
    return (
        <div className={`relative ${className}`}>
            <pre className="overflow-x-auto rounded-lg border border-default bg-surface-muted px-3 py-2 font-mono text-xs leading-relaxed break-all whitespace-pre-wrap text-ink-soft">
                <code>{children}</code>
            </pre>

            {copyValue !== undefined && (
                <div className="absolute top-1.5 right-1.5">
                    <CopyButton value={copyValue} label={copyLabel} />
                </div>
            )}
        </div>
    );
}

export function InlineCode({ children, className = '' }: { children: ReactNode; className?: string }) {
    return (
        <code className={`rounded bg-neutral-surface px-1.5 py-0.5 font-mono text-[0.85em] text-ink-soft ${className}`}>
            {children}
        </code>
    );
}
