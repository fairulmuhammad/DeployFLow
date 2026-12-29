/**
 * Minimal one-shot toast channel shared by action dialogs and the app shell.
 *
 * Actions that navigate immediately (for example deploying from the deploy
 * dialog) announce success before Inertia swaps the page. The message is kept
 * as a short-lived pending toast so the freshly mounted AppLayout can pick it
 * up even though the previous layout unmounts during the visit.
 */

type ToastListener = (message: string) => void;

const listeners = new Set<ToastListener>();
const PENDING_TOAST_TTL_MS = 5000;

let pending: { message: string; expiresAt: number } | null = null;

export function showToast(message: string): void {
    pending = { message, expiresAt: Date.now() + PENDING_TOAST_TTL_MS };
    listeners.forEach((listener) => listener(message));
}

export function subscribeToasts(listener: ToastListener): () => void {
    listeners.add(listener);

    if (pending !== null) {
        const { message, expiresAt } = pending;
        pending = null;

        if (Date.now() <= expiresAt) {
            listener(message);
        }
    }

    return () => {
        listeners.delete(listener);
    };
}
