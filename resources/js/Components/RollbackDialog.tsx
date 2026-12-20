import { useEffect, useRef, useState, type FormEvent } from 'react';
import { Link, router } from '@inertiajs/react';
import DeploymentStatusBadge from './DeploymentStatusBadge';
import PrimaryButton from './PrimaryButton';
import { humanizeIdentifier, shortDigest } from '../lib/deployments';
import { apiErrorInfo, createdId, postJson } from '../lib/jsonPost';
import type { DeploymentRelease } from '../types';

interface RollbackDialogProps {
    deploymentId: string;
    releases: DeploymentRelease[];
}

const FALLBACK_ERROR = 'Rollback could not be started. Check your connection and try again.';

const dateFormatter = new Intl.DateTimeFormat(undefined, { dateStyle: 'medium', timeStyle: 'short' });

/**
 * Rollback confirmation dialog (DF-028, UI-SPEC §5.6), mirroring DeployDialog:
 * focus trap, Escape/backdrop disabled while submitting, inline API errors.
 *
 * Default selection mirrors the API default when `release_id` is omitted:
 * the most recent release excluding this deployment's own release. The
 * current-source release stays selectable (the API allows an active target)
 * but is labelled clearly.
 */
function defaultReleaseId(releases: DeploymentRelease[]): string {
    return releases.find((release) => !release.is_current_source)?.id ?? releases[0]?.id ?? '';
}

export default function RollbackDialog({ deploymentId, releases }: RollbackDialogProps) {
    const [open, setOpen] = useState(false);
    const [selectedReleaseId, setSelectedReleaseId] = useState<string>(() => defaultReleaseId(releases));
    const [submitting, setSubmitting] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const [fieldErrors, setFieldErrors] = useState<Record<string, string>>({});
    const [runningDeploymentId, setRunningDeploymentId] = useState<string | null>(null);
    const dialogRef = useRef<HTMLDivElement>(null);

    // Autofocus the first release option when the dialog opens.
    useEffect(() => {
        if (!open) {
            return;
        }

        dialogRef.current?.querySelector<HTMLInputElement>('input[type="radio"]:not([disabled])')?.focus();
    }, [open]);

    useEffect(() => {
        if (!open) {
            return;
        }

        const onKeyDown = (event: KeyboardEvent) => {
            if (event.key === 'Escape') {
                if (!submitting) {
                    setOpen(false);
                }

                return;
            }

            if (event.key !== 'Tab' || dialogRef.current === null) {
                return;
            }

            // Simple focus trap: cycle Tab within the dialog's focusable elements.
            const focusable = Array.from(
                dialogRef.current.querySelectorAll<HTMLElement>(
                    'a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])',
                ),
            ).filter((element) => element.offsetParent !== null || element === document.activeElement);

            if (focusable.length === 0) {
                return;
            }

            const first = focusable[0] as HTMLElement;
            const last = focusable[focusable.length - 1] as HTMLElement;
            const active = document.activeElement;

            if (event.shiftKey) {
                if (active === first || !focusable.includes(active as HTMLElement)) {
                    event.preventDefault();
                    last.focus();
                }
            } else if (active === last || !focusable.includes(active as HTMLElement)) {
                event.preventDefault();
                first.focus();
            }
        };

        document.addEventListener('keydown', onKeyDown);

        return () => document.removeEventListener('keydown', onKeyDown);
    }, [open, submitting]);

    const openDialog = () => {
        setSelectedReleaseId(defaultReleaseId(releases));
        setError(null);
        setFieldErrors({});
        setRunningDeploymentId(null);
        setOpen(true);
    };

    const submit = async (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();

        if (selectedReleaseId === '') {
            return;
        }

        setSubmitting(true);
        setError(null);
        setFieldErrors({});
        setRunningDeploymentId(null);

        try {
            const result = await postJson(`/deployments/${deploymentId}/rollback`, {
                release_id: selectedReleaseId,
            });

            if (result.status >= 200 && result.status < 300) {
                const newDeploymentId = createdId(result.body) ?? apiErrorInfo(result.body).deploymentId;

                setOpen(false);

                if (newDeploymentId !== null) {
                    router.visit(`/deployments/${newDeploymentId}`);
                } else {
                    router.reload();
                }

                return;
            }

            const info = apiErrorInfo(result.body);
            setFieldErrors(info.fieldErrors);

            if (info.code === 'DEPLOYMENT_ALREADY_RUNNING') {
                setError(
                    info.message ??
                        'Another deployment is already running for this environment. Wait for it to finish, then roll back again.',
                );
                setRunningDeploymentId(info.deploymentId);
            } else if (info.code === 'STATE_CONFLICT') {
                setError(
                    info.message ??
                        'This deployment cannot be rolled back right now. Refresh the page and try again.',
                );
            } else if (result.status === 403) {
                setError(info.message ?? 'You do not have permission to roll back this deployment.');
            } else if (result.status === 404) {
                setError(info.message ?? 'The selected release could not be found for this environment.');
            } else if (result.status === 422) {
                setError(info.message ?? 'Check the selected release, then try again.');
            } else {
                setError(info.message ?? FALLBACK_ERROR);
            }
        } catch {
            setError(FALLBACK_ERROR);
        } finally {
            setSubmitting(false);
        }
    };

    const releaseFieldError = fieldErrors['release_id'];

    return (
        <>
            <button
                type="button"
                className="font-medium text-slate-700 underline-offset-4 hover:underline"
                onClick={openDialog}
            >
                Roll back
            </button>

            {open && (
                <div
                    className="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 px-4"
                    onClick={(event) => {
                        if (event.target === event.currentTarget && !submitting) {
                            setOpen(false);
                        }
                    }}
                >
                    <div
                        ref={dialogRef}
                        role="dialog"
                        aria-modal="true"
                        aria-labelledby="rollback-dialog-title"
                        className="w-full max-w-lg rounded-xl bg-white p-6 shadow-xl"
                    >
                        <h3 id="rollback-dialog-title" className="text-base font-semibold text-slate-900">
                            Roll back deployment
                        </h3>
                        <p className="mt-1 text-sm text-slate-600">
                            A new deployment will be created from this release. No rebuild occurs.
                        </p>

                        <form onSubmit={(event) => void submit(event)} className="mt-4 space-y-4">
                            <fieldset>
                                <legend className="text-sm font-medium text-slate-700">Target release</legend>

                                {releases.length === 0 ? (
                                    <p className="mt-2 text-sm text-slate-600">
                                        No previous release is available to roll back to.
                                    </p>
                                ) : (
                                    <div className="mt-2 max-h-64 space-y-2 overflow-y-auto pr-1">
                                        {releases.map((release) => {
                                            const inputId = `rollback-release-${release.id}`;

                                            return (
                                                <label
                                                    key={release.id}
                                                    htmlFor={inputId}
                                                    className="flex cursor-pointer items-start gap-3 rounded-lg border border-slate-200 p-3 has-[:checked]:border-slate-900 has-[:focus-visible]:ring-2 has-[:focus-visible]:ring-slate-900 has-[:focus-visible]:ring-offset-2"
                                                >
                                                    <input
                                                        id={inputId}
                                                        type="radio"
                                                        name="release_id"
                                                        value={release.id}
                                                        checked={selectedReleaseId === release.id}
                                                        disabled={submitting}
                                                        aria-invalid={releaseFieldError !== undefined}
                                                        aria-describedby={
                                                            releaseFieldError !== undefined
                                                                ? 'rollback-release_id-error'
                                                                : undefined
                                                        }
                                                        className="mt-0.5 h-4 w-4 shrink-0 accent-slate-900"
                                                        onChange={() => {
                                                            setSelectedReleaseId(release.id);
                                                            setError(null);
                                                            setFieldErrors((current) => {
                                                                const next = { ...current };
                                                                delete next['release_id'];
                                                                return next;
                                                            });
                                                        }}
                                                    />
                                                    <span className="min-w-0 text-sm">
                                                        <span className="flex flex-wrap items-center gap-2">
                                                            <span className="font-medium text-slate-900">
                                                                {humanizeIdentifier(release.slot)} slot
                                                            </span>
                                                            <DeploymentStatusBadge status={release.status} />
                                                            {release.is_current_source && (
                                                                <span className="text-xs font-medium text-slate-600">
                                                                    (this deployment)
                                                                </span>
                                                            )}
                                                        </span>
                                                        <span className="mt-1 block font-mono text-xs break-all text-slate-600">
                                                            <span title={release.image_digest ?? undefined}>
                                                                {shortDigest(release.image_digest)}
                                                            </span>
                                                        </span>
                                                        <span className="mt-0.5 block text-xs text-slate-500">
                                                            Activated{' '}
                                                            {release.activated_at
                                                                ? dateFormatter.format(new Date(release.activated_at))
                                                                : '—'}
                                                        </span>
                                                    </span>
                                                </label>
                                            );
                                        })}
                                    </div>
                                )}

                                {releaseFieldError && (
                                    <p
                                        id="rollback-release_id-error"
                                        role="alert"
                                        className="mt-2 text-sm text-red-600"
                                    >
                                        {releaseFieldError}
                                    </p>
                                )}
                            </fieldset>

                            {error && (
                                <p role="alert" className="text-sm text-red-600">
                                    {error}{' '}
                                    {runningDeploymentId !== null && (
                                        <Link
                                            href={`/deployments/${runningDeploymentId}`}
                                            className="font-medium underline-offset-4 hover:underline"
                                        >
                                            View the running deployment
                                        </Link>
                                    )}
                                </p>
                            )}

                            <div className="flex flex-wrap items-center gap-4">
                                <PrimaryButton
                                    type="submit"
                                    disabled={submitting || selectedReleaseId === '' || releases.length === 0}
                                >
                                    {submitting ? 'Rolling back…' : 'Roll back'}
                                </PrimaryButton>
                                <button
                                    type="button"
                                    disabled={submitting}
                                    className="text-sm font-medium text-slate-600 underline-offset-4 hover:underline disabled:cursor-not-allowed disabled:opacity-50"
                                    onClick={() => setOpen(false)}
                                >
                                    Cancel
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            )}
        </>
    );
}
