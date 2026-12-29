import { useRef, useState, type FormEvent } from 'react';
import { Link, router } from '@inertiajs/react';
import Alert from './Alert';
import Button from './Button';
import Dialog from './Dialog';
import FormField from './FormField';
import Icon from './Icon';
import TextInput from './TextInput';
import { apiErrorInfo, createdId, errorWithRequestId, postJson } from '../lib/jsonPost';
import { showToast } from '../lib/toast';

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
    const commitInputRef = useRef<HTMLInputElement>(null);

    const openDialog = () => {
        setBranch(defaultBranch);
        setCommitSha('');
        setIdempotencyKey(newIdempotencyKey());
        setError(null);
        setFieldErrors({});
        setRunningDeploymentId(null);
        setOpen(true);
    };

    const clearFieldError = (field: string) => {
        setFieldErrors((current) => {
            if (current[field] === undefined) {
                return current;
            }

            const next = { ...current };
            delete next[field];
            return next;
        });
    };

    const submit = async (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();

        const normalizedSha = commitSha.trim().toLowerCase();

        // The form uses noValidate so inline errors stay consistent across
        // browsers; validate the documented SHA shape before sending.
        if (!/^[0-9a-f]{40}$/.test(normalizedSha)) {
            setError(null);
            setRunningDeploymentId(null);
            setFieldErrors({
                commit_sha: 'Enter the full 40-character commit SHA using letters a-f and numbers 0-9.',
            });
            commitInputRef.current?.focus();
            return;
        }

        const payload: Record<string, string> = {};

        if (branch.trim() !== '') {
            payload.branch = branch.trim();
        }

        // commit_sha is required by the API (40-char lowercase hex);
        // there is no branch-head resolution endpoint yet.
        payload.commit_sha = normalizedSha;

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
                showToast('Deployment queued');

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
                    errorWithRequestId(
                        info.message ??
                            'Another deployment is already running for this environment. Wait for it to finish, then deploy again.',
                        info.requestId,
                    ),
                );
                setRunningDeploymentId(info.deploymentId);
            } else if (result.status === 403) {
                setError(
                    errorWithRequestId(
                        'Your role does not allow deploying this environment. Ask an organization owner or admin for the developer role or higher.',
                        info.requestId,
                    ),
                );
            } else if (result.status === 422) {
                setError(errorWithRequestId(info.message ?? 'Check the branch and commit, then try again.', info.requestId));
            } else {
                setError(errorWithRequestId(info.message ?? FALLBACK_ERROR, info.requestId));
            }
        } catch {
            setError(FALLBACK_ERROR);
        } finally {
            setSubmitting(false);
        }
    };

    return (
        <section className="rounded-xl border border-default bg-surface p-5 shadow-xs sm:p-6">
            <div className="flex flex-wrap items-start justify-between gap-4">
                <div className="flex items-start gap-3">
                    <span className="hidden h-9 w-9 shrink-0 items-center justify-center rounded-lg border border-info-border bg-info-surface text-info sm:flex">
                        <Icon name="rocket" className="h-4 w-4" />
                    </span>
                    <div>
                        <h2 className="text-base font-semibold text-ink">Deploy</h2>
                        <p className="mt-1 max-w-xl text-sm text-muted">
                            Build and release a commit from this environment&apos;s branch as a new deployment.
                        </p>
                    </div>
                </div>
                <Link
                    href={`/applications/${applicationId}/deployments`}
                    className="inline-flex items-center gap-1 text-sm font-medium text-accent underline-offset-4 hover:underline"
                >
                    Deployment history
                    <Icon name="arrow-right" className="h-3.5 w-3.5" />
                </Link>
            </div>

            {disabled && disabledReason && (
                <Alert tone="warning" className="mt-4">
                    {disabledReason}
                </Alert>
            )}

            <div className="mt-4">
                <Button type="button" onClick={openDialog} disabled={disabled}>
                    <Icon name="rocket" className="h-4 w-4" />
                    Deploy {environmentName}
                </Button>
            </div>

            <Dialog
                open={open}
                onClose={() => setOpen(false)}
                title={`Deploy ${environmentName}`}
                description="Paste the full commit SHA to deploy from this environment's branch."
                dismissible={!submitting}
                initialFocus={() => branchInputRef.current}
            >
                <form onSubmit={(event) => void submit(event)} className="space-y-4" noValidate>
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
                            onChange={(event) => {
                                setBranch(event.target.value);
                                clearFieldError('branch');
                            }}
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
                            ref={commitInputRef}
                            id="deploy-commit-sha"
                            value={commitSha}
                            onChange={(event) => {
                                setCommitSha(event.target.value);
                                clearFieldError('commit_sha');
                            }}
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
                        <Button type="submit" disabled={submitting}>
                            {submitting ? 'Queuing…' : 'Deploy'}
                        </Button>
                    </div>
                </form>
            </Dialog>
        </section>
    );
}
