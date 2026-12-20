import { useEffect, useRef, useState, type FormEvent } from 'react';
import { Link, router } from '@inertiajs/react';
import FormField from './FormField';
import PrimaryButton from './PrimaryButton';
import TextInput from './TextInput';
import { apiErrorInfo, createdId, postJson } from '../lib/jsonPost';

interface DeployDialogProps {
    applicationId: string;
    environmentId: string;
    environmentName: string;
    defaultBranch: string;
    disabled?: boolean;
    disabledReason?: string;
}

/**
 * Idempotency-Key is generated once per dialog open (UI-SPEC §5.5), so
 * re-submitting the same dialog is safe while a fresh open starts fresh.
 */
function newIdempotencyKey(): string {
    if (typeof crypto !== 'undefined' && 'randomUUID' in crypto) {
        return crypto.randomUUID();
    }

    return `deploy-${Date.now()}-${Math.random().toString(36).slice(2)}`;
}

const FALLBACK_ERROR = 'Deployment could not be started. Check your connection and try again.';

export default function DeployDialog({
    applicationId,
    environmentId,
    environmentName,
    defaultBranch,
    disabled = false,
    disabledReason,
}: DeployDialogProps) {
    const [open, setOpen] = useState(false);
    const [branch, setBranch] = useState(defaultBranch);
    const [commitSha, setCommitSha] = useState('');
    const [idempotencyKey, setIdempotencyKey] = useState('');
    const [submitting, setSubmitting] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const [fieldErrors, setFieldErrors] = useState<Record<string, string>>({});
    const [runningDeploymentId, setRunningDeploymentId] = useState<string | null>(null);
    const branchInputRef = useRef<HTMLInputElement>(null);
    const dialogRef = useRef<HTMLDivElement>(null);

    // Autofocus the first input when the dialog opens.
    useEffect(() => {
        if (!open) {
            return;
        }

        const target =
            branchInputRef.current ?? dialogRef.current?.querySelector<HTMLInputElement>('#deploy-branch');
        target?.focus();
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
        setBranch(defaultBranch);
        setCommitSha('');
        setIdempotencyKey(newIdempotencyKey());
        setError(null);
        setFieldErrors({});
        setRunningDeploymentId(null);
        setOpen(true);
    };

    const submit = async (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();

        const payload: Record<string, string> = {};

        if (branch.trim() !== '') {
            payload.branch = branch.trim();
        }

        // commit_sha is required by the API (40-char lowercase hex);
        // there is no branch-head resolution endpoint yet.
        payload.commit_sha = commitSha.trim().toLowerCase();

        setSubmitting(true);
        setError(null);
        setFieldErrors({});
        setRunningDeploymentId(null);

        try {
            const result = await postJson(`/environments/${environmentId}/deployments`, payload, {
                'Idempotency-Key': idempotencyKey,
            });

            if (result.status >= 200 && result.status < 300) {
                const deploymentId = createdId(result.body) ?? apiErrorInfo(result.body).deploymentId;

                setOpen(false);

                if (deploymentId !== null) {
                    router.visit(`/deployments/${deploymentId}`);
                } else {
                    router.visit(`/applications/${applicationId}/deployments`);
                }

                return;
            }

            const info = apiErrorInfo(result.body);
            setFieldErrors(info.fieldErrors);

            if (info.code === 'DEPLOYMENT_ALREADY_RUNNING') {
                setError(
                    info.message ??
                        'Another deployment is already running for this environment. Wait for it to finish, then deploy again.',
                );
                setRunningDeploymentId(info.deploymentId);
            } else if (result.status === 403) {
                setError(info.message ?? 'You do not have permission to deploy this environment.');
            } else if (result.status === 422) {
                setError(info.message ?? 'Check the branch and commit, then try again.');
            } else {
                setError(info.message ?? FALLBACK_ERROR);
            }
        } catch {
            setError(FALLBACK_ERROR);
        } finally {
            setSubmitting(false);
        }
    };

    return (
        <section className="rounded-xl border border-slate-200 bg-white p-6">
            <div className="flex flex-wrap items-start justify-between gap-4">
                <div>
                    <h2 className="text-base font-semibold text-slate-900">Deploy</h2>
                    <p className="mt-1 text-sm text-slate-600">
                        Build and release a commit from this environment&apos;s branch as a new deployment.
                    </p>
                </div>
                <Link
                    href={`/applications/${applicationId}/deployments`}
                    className="text-sm font-medium text-slate-700 hover:underline"
                >
                    Deployment history
                </Link>
            </div>

            {disabled && disabledReason && (
                <p className="mt-3 rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-800">
                    {disabledReason}
                </p>
            )}

            <div className="mt-4">
                <PrimaryButton type="button" onClick={openDialog} disabled={disabled}>
                    Deploy {environmentName}
                </PrimaryButton>
            </div>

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
                        aria-labelledby="deploy-dialog-title"
                        className="w-full max-w-lg rounded-xl bg-white p-6 shadow-xl"
                    >
                        <h3 id="deploy-dialog-title" className="text-base font-semibold text-slate-900">
                            Deploy {environmentName}
                        </h3>
                        <p className="mt-1 text-sm text-slate-600">
                            Paste the full commit SHA to deploy from this environment&apos;s branch.
                        </p>

                        <form onSubmit={(event) => void submit(event)} className="mt-4 space-y-4">
                            <FormField
                                label="Branch"
                                htmlFor="deploy-branch"
                                error={fieldErrors['branch']}
                                help="Defaults to this environment's branch."
                            >
                                <TextInput
                                    ref={branchInputRef}
                                    id="deploy-branch"
                                    value={branch}
                                    onChange={(event) => setBranch(event.target.value)}
                                    maxLength={255}
                                    spellCheck={false}
                                    aria-invalid={fieldErrors['branch'] !== undefined}
                                />
                            </FormField>

                            <FormField
                                label="Commit SHA"
                                htmlFor="deploy-commit-sha"
                                error={fieldErrors['commit_sha']}
                                help="A full 40-character commit SHA on this branch."
                            >
                                <TextInput
                                    id="deploy-commit-sha"
                                    value={commitSha}
                                    onChange={(event) => setCommitSha(event.target.value)}
                                    maxLength={40}
                                    pattern="[0-9a-fA-F]{40}"
                                    placeholder="40-character commit SHA"
                                    autoComplete="off"
                                    spellCheck={false}
                                    required
                                    aria-invalid={fieldErrors['commit_sha'] !== undefined}
                                />
                            </FormField>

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
                                <PrimaryButton type="submit" disabled={submitting}>
                                    {submitting ? 'Queuing…' : 'Deploy'}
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
        </section>
    );
}
