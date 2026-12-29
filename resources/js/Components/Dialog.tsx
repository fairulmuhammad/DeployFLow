import { useId, useRef, type ReactNode } from 'react';
import { createPortal } from 'react-dom';
import { useFocusTrap } from '../lib/useFocusTrap';
import Icon from './Icon';

interface DialogProps {
    open: boolean;
    onClose: () => void;
    title: string;
    description?: ReactNode;
    children?: ReactNode;
    size?: 'sm' | 'md' | 'lg';
    /** When false, Escape, backdrop clicks, and the close button are disabled (e.g. while submitting). */
    dismissible?: boolean;
    /** Resolves the element focused when the dialog opens. Defaults to the dialog panel itself. */
    initialFocus?: () => HTMLElement | null;
}

const SIZE_CLASSES: Record<NonNullable<DialogProps['size']>, string> = {
    sm: 'max-w-md',
    md: 'max-w-lg',
    lg: 'max-w-2xl',
};

/**
 * Accessible modal dialog: rendered in a portal, labelled by its heading,
 * traps Tab focus, closes on Escape/backdrop unless `dismissible` is false,
 * locks body scroll, and restores focus to the trigger on close.
 */
export default function Dialog({
    open,
    onClose,
    title,
    description,
    children,
    size = 'md',
    dismissible = true,
    initialFocus,
}: DialogProps) {
    const titleId = useId();
    const descriptionId = useId();
    const panelRef = useRef<HTMLDivElement>(null);

    useFocusTrap(open, panelRef, {
        onEscape: () => {
            if (dismissible) {
                onClose();
            }
        },
        getInitialFocus: () => initialFocus?.() ?? panelRef.current,
    });

    if (!open || typeof document === 'undefined') {
        return null;
    }

    return createPortal(
        <div
            className="fixed inset-0 z-50 flex items-end justify-center overflow-y-auto bg-ink/50 p-4 sm:items-center"
            onMouseDown={(event) => {
                if (event.target === event.currentTarget && dismissible) {
                    onClose();
                }
            }}
        >
            <div
                ref={panelRef}
                role="dialog"
                aria-modal="true"
                aria-labelledby={titleId}
                aria-describedby={description ? descriptionId : undefined}
                className={`relative my-auto w-full ${SIZE_CLASSES[size]} rounded-2xl border border-default bg-surface p-5 shadow-xl outline-none sm:p-6`}
            >
                <div className="flex items-start justify-between gap-4">
                    <h2 id={titleId} className="text-base font-semibold tracking-tight text-ink">
                        {title}
                    </h2>

                    <button
                        type="button"
                        aria-label="Close dialog"
                        disabled={!dismissible}
                        onClick={onClose}
                        className="-mt-1 -mr-1.5 inline-flex h-8 w-8 shrink-0 items-center justify-center rounded-lg text-muted transition-colors hover:bg-neutral-surface hover:text-ink focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-focus focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-40"
                    >
                        <Icon name="x" className="h-4 w-4" />
                    </button>
                </div>

                {description && (
                    <div id={descriptionId} className="mt-1.5 text-sm text-muted">
                        {description}
                    </div>
                )}

                <div className="mt-5">{children}</div>
            </div>
        </div>,
        document.body,
    );
}
