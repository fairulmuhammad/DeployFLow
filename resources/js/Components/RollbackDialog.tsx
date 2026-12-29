import { useRef, useState, type FormEvent } from 'react';
import { Link, router } from '@inertiajs/react';
import Alert from './Alert';
import Button from './Button';
import DeploymentStatusBadge from './DeploymentStatusBadge';
import Dialog from './Dialog';
import { humanizeIdentifier, shortDigest } from '../lib/deployments';
import { apiErrorInfo, createdId, errorWithRequestId, postJson } from '../lib/jsonPost';
import { showToast } from '../lib/toast';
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
    const firstRadioRef = useRef<HTMLInputElement>(null);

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
                showToast('Rollback queued');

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
                    errorWithRequestId(
                        info.message ??
                            'Another deployment is already running for this environment. Wait for it to finish, then roll back again.',
                        info.requestId,
                    ),
                );
                setRunningDeploymentId(info.deploymentId);
            } else if (info.code === 'STATE_CONFLICT') {
                setError(
                    errorWithRequestId(
                        info.message ??
                            'This deployment cannot be rolled back right now. Refresh the page and try again.',
                        info.requestId,
                    ),
                );
            } else if (result.status === 403) {
                setError(
                    errorWithRequestId(
                        'Your role does not allow rolling back deployments. Ask an organization owner or admin for the developer role or higher.',
                        info.requestId,
                    ),
                );
            } else if (result.status === 404) {
                setError(
                    errorWithRequestId(
                        info.message ?? 'The selected release could not be found for this environment.',
                        info.requestId,
                    ),
                );
            } else if (result.status === 422) {
                setError(errorWithRequestId(info.message ?? 'Check the selected release, then try again.', info.requestId));
            } else {
                setError(errorWithRequestId(info.message ?? FALLBACK_ERROR, info.requestId));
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
            <Button type="button" variant="secondary" size="sm" onClick={openDialog}>
                Roll back
            </Button>

            <Dialog
                open={open}
                onClose={() => setOpen(false)}
                title="Roll back deployment"
                description="A new deployment will be created from this release. No rebuild occurs."
                dismissible={!submitting}
                initialFocus={() => firstRadioRef.current}
            >
                <form onSubmit={(event) => void submit(event)} className="space-y-4">
                    <fieldset>
                        <legend className="text-sm font-medium text-ink-soft">Target release</legend>

                        {releases.length === 0 ? (
                            <p className="mt-2 text-sm text-muted">No previous release is available to roll back to.</p>
                        ) : (
                            <div className="mt-2 max-h-64 space-y-2 overflow-y-auto pr-1">
                                {releases.map((release, index) => {
                                    const inputId = `rollback-release-${release.id}`;

                                    return (
                                        <label
                                            key={release.id}
                                            htmlFor={inputId}
                                            className="flex cursor-pointer items-start gap-3 rounded-lg border border-default p-3 transition-colors hover:border-strong has-[:checked]:border-accent has-[:checked]:bg-accent-soft/50 has-[:focus-visible]:ring-2 has-[:focus-visible]:ring-focus has-[:focus-visible]:ring-offset-2"
                                        >
                                            <input
                                                ref={index === 0 ? firstRadioRef : undefined}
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
                                                className="mt-0.5 h-4 w-4 shrink-0 accent-accent"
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
                                                    <span className="font-medium text-ink">
                                                        {humanizeIdentifier(release.slot)} slot
                                                    </span>
                                                    <DeploymentStatusBadge status={release.status} kind="release" />
                                                    {release.is_current_source && (
                                                        <span className="text-xs font-medium text-muted">
                                                            (this deployment)
                                                        </span>
                                                    )}
                                                </span>
                                                <span className="mt-1 block font-mono text-xs break-all text-muted">
                                                    <span title={release.image_digest ?? undefined}>
                                                        {shortDigest(release.image_digest)}
                                                    </span>
                                                </span>
                                                <span className="mt-0.5 block text-xs text-subtle">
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
                            <p id="rollback-release_id-error" role="alert" className="mt-2 text-sm text-danger">
                                {releaseFieldError}
                            </p>
                        )}
                    </fieldset>

                    {error && (
                        <Alert tone="error">
                            {error}{' '}
                            {runningDeploymentId !== null && (
                                <Link
                                    href={`/deployments/${runningDeploymentId}`}
                                    className="font-semibold underline underline-offset-4"
                                >
                                    View the running deployment
                                </Link>
                            )}
                        </Alert>
                    )}

                    <div className="flex flex-wrap items-center justify-end gap-3 pt-1">
                        <Button type="button" variant="secondary" disabled={submitting} onClick={() => setOpen(false)}>
                            Cancel
                        </Button>
                        <Button
                            type="submit"
                            disabled={submitting || selectedReleaseId === '' || releases.length === 0}
                        >
                            {submitting ? 'Rolling back…' : 'Roll back'}
                        </Button>
                    </div>
                </form>
            </Dialog>
        </>
    );
}
