import { useEffect, useRef, type RefObject } from 'react';

const FOCUSABLE_SELECTOR =
    'a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])';

export interface FocusTrapOptions {
    /** Called when Escape is pressed while active. */
    onEscape?: () => void;
    /** Resolves the element to focus when the trap activates. Defaults to the first focusable element. */
    getInitialFocus?: () => HTMLElement | null;
    /** Locks page scrolling while active. Defaults to true. */
    lockScroll?: boolean;
}

function focusableElements(container: HTMLElement): HTMLElement[] {
    return Array.from(container.querySelectorAll<HTMLElement>(FOCUSABLE_SELECTOR)).filter(
        (element) => element.offsetParent !== null || element === document.activeElement,
    );
}

/**
 * Traps keyboard focus inside `containerRef` while `active` is true,
 * closes on Escape when `onEscape` is provided, optionally locks body
 * scroll, and restores focus to the previously focused element on cleanup.
 *
 * Callbacks are read through a ref so re-renders (for example, a pending
 * flag disabling dismissal) do not re-run the effect or move focus.
 */
export function useFocusTrap(
    active: boolean,
    containerRef: RefObject<HTMLElement | null>,
    options: FocusTrapOptions = {},
): void {
    const optionsRef = useRef(options);
    optionsRef.current = options;

    useEffect(() => {
        if (!active) {
            return;
        }

        const container = containerRef.current;

        if (container === null) {
            return;
        }

        const previousFocus = document.activeElement instanceof HTMLElement ? document.activeElement : null;
        const initial = optionsRef.current.getInitialFocus?.() ?? focusableElements(container)[0] ?? container;

        if (initial === container && !container.hasAttribute('tabindex')) {
            container.setAttribute('tabindex', '-1');
        }

        initial.focus({ preventScroll: true });

        const onKeyDown = (event: KeyboardEvent) => {
            if (event.key === 'Escape') {
                optionsRef.current.onEscape?.();
                return;
            }

            if (event.key !== 'Tab') {
                return;
            }

            const items = focusableElements(container);

            if (items.length === 0) {
                event.preventDefault();
                container.focus();
                return;
            }

            const first = items[0] as HTMLElement;
            const last = items[items.length - 1] as HTMLElement;
            const current = document.activeElement;

            if (event.shiftKey) {
                if (current === first || !items.includes(current as HTMLElement)) {
                    event.preventDefault();
                    last.focus();
                }
            } else if (current === last || !items.includes(current as HTMLElement)) {
                event.preventDefault();
                first.focus();
            }
        };

        document.addEventListener('keydown', onKeyDown);

        let previousOverflow: string | null = null;

        if (optionsRef.current.lockScroll ?? true) {
            previousOverflow = document.body.style.overflow;
            document.body.style.overflow = 'hidden';
        }

        return () => {
            document.removeEventListener('keydown', onKeyDown);

            if (previousOverflow !== null) {
                document.body.style.overflow = previousOverflow;
            }

            if (previousFocus !== null && previousFocus.isConnected) {
                previousFocus.focus({ preventScroll: true });
            }
        };
    }, [active, containerRef]);
}
