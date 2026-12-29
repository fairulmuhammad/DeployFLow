import { useEffect, useId, useRef, useState, type FormEvent, type ReactNode } from 'react';
import Button from './Button';
import Dialog from './Dialog';
import FormField from './FormField';
import TextInput from './TextInput';

interface DangerDialogProps {
    open: boolean;
    onClose: () => void;
    onConfirm: () => void;
    title: string;
    description?: ReactNode;
    /** Extra content rendered above the confirmation actions (e.g. a list or consequences). */
    children?: ReactNode;
    confirmLabel: string;
    cancelLabel?: string;
    /** Disables dismissal and the confirm button while the action is in flight. */
    processing?: boolean;
    /**
     * Exact resource name the user must type before confirmation enables
     * (UI-SPEC §3: DangerDialog requires typing the resource name).
     */
    confirmPhrase?: string;
    /** Explanation of the consequence; shown as the dialog description by default. */
    hint?: string;
}

/**
 * Confirmation dialog for destructive actions. Focus starts on Cancel (or the
 * confirmation input when typing is required) so Enter never triggers a
 * destructive action by accident.
 */
export default function DangerDialog({
    open,
    onClose,
    onConfirm,
    title,
    description,
    children,
    confirmLabel,
    cancelLabel = 'Cancel',
    processing = false,
    confirmPhrase,
    hint,
}: DangerDialogProps) {
    const [typed, setTyped] = useState('');
    const cancelRef = useRef<HTMLButtonElement>(null);
    const inputRef = useRef<HTMLInputElement>(null);
    const inputId = useId();

    useEffect(() => {
        setTyped('');
    }, [open, confirmPhrase]);

    const phraseMatches = confirmPhrase === undefined || typed === confirmPhrase;
    const confirmDisabled = processing || !phraseMatches;

    const submit = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();

        if (confirmDisabled) {
            return;
        }

        onConfirm();
    };

    return (
        <Dialog
            open={open}
            onClose={onClose}
            title={title}
            description={description}
            size="sm"
            dismissible={!processing}
            initialFocus={() => (confirmPhrase !== undefined ? inputRef.current : cancelRef.current)}
        >
            <form onSubmit={submit} className="space-y-4">
                {children}

                {confirmPhrase !== undefined && (
                    <FormField
                        label={`Type ${confirmPhrase} to confirm`}
                        htmlFor={inputId}
                        help={hint ?? 'This action cannot be undone.'}
                    >
                        <TextInput
                            ref={inputRef}
                            id={inputId}
                            value={typed}
                            onChange={(event) => setTyped(event.target.value)}
                            autoComplete="off"
                            spellCheck={false}
                            disabled={processing}
                            placeholder={confirmPhrase}
                        />
                    </FormField>
                )}

                <div className="flex flex-wrap items-center justify-end gap-3 pt-1">
                    <Button ref={cancelRef} type="button" variant="secondary" onClick={onClose} disabled={processing}>
                        {cancelLabel}
                    </Button>
                    <Button type="submit" variant="danger" disabled={confirmDisabled}>
                        {processing ? 'Working…' : confirmLabel}
                    </Button>
                </div>
            </form>
        </Dialog>
    );
}
