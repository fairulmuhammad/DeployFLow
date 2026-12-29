import { useEffect, useState } from 'react';
import { Head, Link, router } from '@inertiajs/react';
import Alert from '../../Components/Alert';
import Button from '../../Components/Button';
import CopyButton from '../../Components/CopyButton';
import DangerDialog from '../../Components/DangerDialog';
import DeploymentLogViewer from '../../Components/DeploymentLogViewer';
import DeploymentStatusBadge from '../../Components/DeploymentStatusBadge';
import Icon from '../../Components/Icon';
import RollbackDialog from '../../Components/RollbackDialog';
import { statusMeta } from '../../Components/StatusBadge';
import Timeline, { type TimelineItem } from '../../Components/Timeline';
import AppLayout from '../../Layouts/AppLayout';
import { formatAbsoluteDate, relativeTime } from '../../lib/dates';
import { failureAction } from '../../lib/failureActions';
import {
    deploymentStatusLabel,
    durationBetween,
    formatDurationSeconds,
    humanizeIdentifier,
    isTerminalDeploymentStatus,
    shortDigest,
} from '../../lib/deployments';
import { apiErrorInfo, errorWithRequestId, postJson } from '../../lib/jsonPost';
import { cardClass, cardPaddingClass } from '../../lib/ui';
import type {
    DeploymentDetail,
    DeploymentEvent,
    DeploymentRelease,
    DeploymentStep,
    MemberRole,
} from '../../types';

interface OrganizationSummary {
    id: string;
    name: string;
    slug: string;
    role: MemberRole | null;
}

interface ShowProps {
    organization: OrganizationSummary;
    deployment: DeploymentDetail;
    steps: DeploymentStep[];
    events: DeploymentEvent[];
    release: DeploymentRelease | null;
    /** Releases available as rollback targets, most-recent-first (DF-028). */
    releases: DeploymentRelease[];
    can: {
        cancel: boolean;
        rollback: boolean;
    };
}

const POLL_PROPS = ['deployment', 'steps', 'events', 'release', 'releases', 'can'];

function DateCell({ value }: { value: string | null }) {
    if (!value) {
        return <span className="text-subtle">—</span>;
    }

    return (
        <time dateTime={value} title={formatAbsoluteDate(value)}>
            {relativeTime(value)}
        </time>
    );
}

/**
 * For `status_changed` events, surface only the from/to transition —
 * never a raw JSON dump of event metadata.
 */
function transitionText(event: DeploymentEvent): string | null {
    if (event.type !== 'status_changed' || event.metadata === null) {
        return null;
    }

    const from = event.metadata['from'];
    const to = event.metadata['to'];
    const fromLabel = typeof from === 'string' ? deploymentStatusLabel(from) : null;
    const toLabel = typeof to === 'string' ? deploymentStatusLabel(to) : null;

    if (fromLabel && toLabel) {
        return `${fromLabel} → ${toLabel}`;
    }

    if (toLabel) {
        return `To ${toLabel}`;
    }

    if (fromLabel) {
        return `From ${fromLabel}`;
    }

    return null;
}

function eventTone(event: DeploymentEvent): 'neutral' | 'info' | 'success' | 'danger' | 'muted' {
    if (event.type !== 'status_changed' || event.metadata === null) {
        return 'neutral';
    }

    const to = event.metadata['to'];

    return typeof to === 'string' ? statusMeta(to).tone : 'neutral';
}

export default function DeploymentsShow({
    organization,
    deployment,
    steps,
    events,
    release,
    releases = [],
    can,
}: ShowProps) {
    const [cancelling, setCancelling] = useState(false);
    const [cancelError, setCancelError] = useState<string | null>(null);
    const [cancelDialogOpen, setCancelDialogOpen] = useState(false);

    const isTerminal = isTerminalDeploymentStatus(deployment.status);
    const logStepNames = [...new Set(steps.map((step) => step.name))];
    const shortSha = deployment.commit_sha.slice(0, 7);
    const duration =
        deployment.duration_seconds !== null
            ? formatDurationSeconds(deployment.duration_seconds)
            : durationBetween(deployment.started_at, deployment.finished_at);

    // Poll every 2 s while non-terminal (UI-SPEC §5.6); stops on terminal status.
    useEffect(() => {
        if (isTerminal) {
            return;
        }

        const interval = window.setInterval(() => {
            router.reload({ only: POLL_PROPS });
        }, 2000);

        return () => window.clearInterval(interval);
    }, [deployment.id, isTerminal]);

    const cancel = async () => {
        setCancelError(null);
        setCancelling(true);

        try {
            const result = await postJson(`/deployments/${deployment.id}/cancel`, {});

            if (result.status >= 200 && result.status < 300) {
                setCancelDialogOpen(false);
                router.reload({ only: POLL_PROPS });
                return;
            }

            const info = apiErrorInfo(result.body);
            const message =
                info.code === 'CANNOT_CANCEL_AFTER_ACTIVATION'
                    ? 'This deployment has already been activated and cannot be cancelled.'
                    : result.status === 403
                      ? 'Your role does not allow cancelling deployments. Ask an organization owner or admin for the developer role or higher.'
                      : (info.message ?? 'This deployment could not be cancelled. Refresh the page and try again.');

            setCancelError(errorWithRequestId(message, info.requestId));
        } catch {
            setCancelError('This deployment could not be cancelled. Check your connection and try again.');
        } finally {
            setCancelling(false);
        }
    };

    const stepItems: TimelineItem[] = steps.map((step) => {
        const meta = statusMeta(step.status);

        return {
            id: step.id,
            title: humanizeIdentifier(step.name),
            meta: (
                <>
                    <DeploymentStatusBadge status={step.status} kind="step" />
                    <span className="inline-flex items-center rounded-full border border-default bg-surface-muted px-2 py-0.5 text-xs font-medium text-muted">
                        Attempt {step.attempt}
                    </span>
                </>
            ),
            description: (
                <span className="text-xs text-muted">
                    <DateCell value={step.started_at} /> → <DateCell value={step.finished_at} />
                    {(step.started_at || step.finished_at) && (
                        <span> · {durationBetween(step.started_at, step.finished_at)}</span>
                    )}
                </span>
            ),
            detail:
                step.status === 'failed' && step.error_code ? (
                    <span role="alert">{step.error_code}</span>
                ) : undefined,
            tone: meta.tone,
            icon: meta.icon,
            spin: meta.spin,
        };
    });

    const eventItems: TimelineItem[] = events.map((event) => {
        const transition = transitionText(event);
        const tone = eventTone(event);
        const meta = statusMeta(
            typeof event.metadata?.['to'] === 'string' ? (event.metadata['to'] as string) : 'event',
        );

        return {
            id: event.sequence,
            title: event.message ? (
                <span className="text-sm font-medium text-ink">{event.message}</span>
            ) : (
                <span className="font-mono text-xs font-medium text-ink-soft">{event.type}</span>
            ),
            meta: (
                <>
                    <span className="font-mono text-xs text-subtle">#{event.sequence}</span>
                    {event.message && <span className="font-mono text-xs text-subtle">{event.type}</span>}
                </>
            ),
            description: transition ? <span className="text-xs text-muted">{transition}</span> : undefined,
            timestamp: <DateCell value={event.created_at} />,
            tone,
            icon: event.type === 'status_changed' ? meta.icon : 'clock',
            spin: false,
        };
    });

    return (
        <AppLayout
            title={`Deployment ${shortSha}`}
            description={`${deployment.application.name} · ${deployment.environment.name} · ${deploymentStatusLabel(deployment.status)}`}
            breadcrumbs={[
                { label: 'Applications', href: `/organizations/${organization.slug}/applications` },
                { label: deployment.application.name, href: `/applications/${deployment.application.id}` },
                {
                    label: 'Deployments',
                    href: `/applications/${deployment.application.id}/deployments`,
                },
                { label: `Deployment ${shortSha}` },
            ]}
        >
            <Head title={`Deployment ${shortSha}`} />

            <div className="space-y-6">
                {deployment.failure_code && (
                    <Alert tone="error" title="Deployment failed">
                        <p className="font-mono text-xs break-all">{deployment.failure_code}</p>
                        {deployment.failure_reason && (
                            <p className="mt-1.5 text-sm text-ink-soft">{deployment.failure_reason}</p>
                        )}
                        <p className="mt-1.5 text-sm text-ink-soft">
                            <span className="font-semibold">What to do:</span>{' '}
                            {failureAction(deployment.failure_code)}
                        </p>
                    </Alert>
                )}

                <section className={`${cardClass} ${cardPaddingClass}`}>
                    <div className="flex flex-wrap items-center justify-between gap-4">
                        <div className="flex flex-wrap items-center gap-2.5">
                            <DeploymentStatusBadge status={deployment.status} kind="deployment" />
                            {!isTerminal && (
                                <span className="inline-flex items-center gap-1.5 text-sm text-muted" role="status">
                                    <Icon name="refresh" className="h-3.5 w-3.5 animate-spin" />
                                    Updating live…
                                </span>
                            )}
                            {release && (
                                <span className="inline-flex items-center gap-1.5 rounded-full border border-success-border bg-success-surface px-2.5 py-0.5 text-xs font-medium text-success">
                                    <Icon name="check" className="h-3.5 w-3.5" strokeWidth={2} />
                                    Active release · {humanizeIdentifier(release.slot)} slot
                                </span>
                            )}
                        </div>

                        <div className="flex flex-wrap items-center gap-2">
                            <Link
                                href={`/applications/${deployment.application.id}/deployments`}
                                className="inline-flex items-center gap-1.5 rounded-lg px-2.5 py-1.5 text-sm font-medium text-ink-soft transition-colors hover:bg-neutral-surface hover:text-ink focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-focus focus-visible:ring-offset-2"
                            >
                                <Icon name="arrow-left" className="h-4 w-4" />
                                Deployment history
                            </Link>
                            {can.rollback && <RollbackDialog deploymentId={deployment.id} releases={releases} />}
                            {can.cancel && (
                                <Button
                                    type="button"
                                    variant="danger"
                                    size="sm"
                                    disabled={cancelling}
                                    onClick={() => {
                                        setCancelError(null);
                                        setCancelDialogOpen(true);
                                    }}
                                >
                                    Cancel deployment
                                </Button>
                            )}
                        </div>
                    </div>

                    {deployment.cancellation_requested_at && !isTerminal && (
                        <Alert tone="info" className="mt-4">
                            Cancellation requested — waiting for the worker.
                        </Alert>
                    )}

                    {cancelError && !cancelDialogOpen && (
                        <Alert tone="error" className="mt-4">
                            {cancelError}
                        </Alert>
                    )}

                    <dl className="mt-5 grid grid-cols-1 gap-x-8 gap-y-4 border-t border-default pt-5 text-sm sm:grid-cols-3">
                        <div className="sm:col-span-3">
                            <dt className="text-xs font-semibold tracking-wide text-subtle uppercase">Commit</dt>
                            <dd className="mt-1">
                                <div className="flex flex-wrap items-start gap-2">
                                    <code className="min-w-0 rounded-md bg-surface-muted px-2 py-1 font-mono text-xs leading-5 break-all text-ink">
                                        {deployment.commit_sha}
                                    </code>
                                    <CopyButton value={deployment.commit_sha} label="commit SHA" />
                                </div>
                                <p className="mt-1 text-xs text-subtle">Short: {shortSha}</p>
                            </dd>
                        </div>

                        <div>
                            <dt className="text-xs font-semibold tracking-wide text-subtle uppercase">Branch</dt>
                            <dd className="mt-1 font-mono text-xs font-medium text-ink">{deployment.branch ?? '—'}</dd>
                        </div>
                        <div>
                            <dt className="text-xs font-semibold tracking-wide text-subtle uppercase">Trigger</dt>
                            <dd className="mt-1 font-medium text-ink">{humanizeIdentifier(deployment.trigger_type)}</dd>
                        </div>
                        <div>
                            <dt className="text-xs font-semibold tracking-wide text-subtle uppercase">Actor</dt>
                            <dd className="mt-1 font-medium text-ink">{deployment.actor ? deployment.actor.name : '—'}</dd>
                        </div>

                        <div>
                            <dt className="text-xs font-semibold tracking-wide text-subtle uppercase">Environment</dt>
                            <dd className="mt-1 font-medium text-ink">
                                <Link
                                    href={`/environments/${deployment.environment.id}`}
                                    className="underline-offset-4 hover:text-accent hover:underline"
                                >
                                    {deployment.environment.name}
                                </Link>
                                {deployment.environment.public_host && (
                                    <span className="mt-0.5 block font-mono text-xs font-normal text-subtle">
                                        {deployment.environment.public_host}
                                    </span>
                                )}
                            </dd>
                        </div>
                        <div>
                            <dt className="text-xs font-semibold tracking-wide text-subtle uppercase">Application</dt>
                            <dd className="mt-1 font-medium text-ink">
                                <Link
                                    href={`/applications/${deployment.application.id}`}
                                    className="underline-offset-4 hover:text-accent hover:underline"
                                >
                                    {deployment.application.name}
                                </Link>
                                <span className="mt-0.5 block font-mono text-xs font-normal text-subtle">
                                    {deployment.application.slug}
                                </span>
                            </dd>
                        </div>
                        <div>
                            <dt className="text-xs font-semibold tracking-wide text-subtle uppercase">Duration</dt>
                            <dd className="mt-1 font-medium text-ink">{duration}</dd>
                        </div>

                        <div>
                            <dt className="text-xs font-semibold tracking-wide text-subtle uppercase">Started</dt>
                            <dd className="mt-1 font-medium whitespace-nowrap text-ink">
                                <DateCell value={deployment.started_at} />
                            </dd>
                        </div>
                        <div>
                            <dt className="text-xs font-semibold tracking-wide text-subtle uppercase">Finished</dt>
                            <dd className="mt-1 font-medium whitespace-nowrap text-ink">
                                <DateCell value={deployment.finished_at} />
                            </dd>
                        </div>
                        <div>
                            <dt className="text-xs font-semibold tracking-wide text-subtle uppercase">Created</dt>
                            <dd className="mt-1 font-medium whitespace-nowrap text-ink">
                                <DateCell value={deployment.created_at} />
                            </dd>
                        </div>

                        <div className="sm:col-span-3">
                            <dt className="text-xs font-semibold tracking-wide text-subtle uppercase">Image digest</dt>
                            <dd className="mt-1">
                                {deployment.image_digest ? (
                                    <div className="flex flex-wrap items-start gap-2">
                                        <code className="min-w-0 rounded-md bg-surface-muted px-2 py-1 font-mono text-xs leading-5 break-all text-ink">
                                            {deployment.image_digest}
                                        </code>
                                        <CopyButton value={deployment.image_digest} label="image digest" />
                                    </div>
                                ) : (
                                    <span className="text-muted">—</span>
                                )}
                                {deployment.image_uri && (
                                    <p className="mt-1.5 font-mono text-xs break-all text-subtle">{deployment.image_uri}</p>
                                )}
                            </dd>
                        </div>
                    </dl>
                </section>

                {release && (
                    <section className={`${cardClass} ${cardPaddingClass}`}>
                        <h2 className="flex items-center gap-2 text-base font-semibold text-ink">
                            <Icon name="shield" className="h-4 w-4 text-muted" />
                            Active release
                        </h2>
                        <dl className="mt-4 grid grid-cols-1 gap-4 text-sm sm:grid-cols-4">
                            <div>
                                <dt className="text-xs font-semibold tracking-wide text-subtle uppercase">Slot</dt>
                                <dd className="mt-1 font-medium text-ink">{humanizeIdentifier(release.slot)}</dd>
                            </div>
                            <div>
                                <dt className="text-xs font-semibold tracking-wide text-subtle uppercase">Status</dt>
                                <dd className="mt-1">
                                    <DeploymentStatusBadge status={release.status} kind="release" />
                                </dd>
                            </div>
                            <div>
                                <dt className="text-xs font-semibold tracking-wide text-subtle uppercase">
                                    Image digest
                                </dt>
                                <dd
                                    className="mt-1 font-mono text-xs break-all text-ink"
                                    title={release.image_digest ?? undefined}
                                >
                                    {shortDigest(release.image_digest)}
                                </dd>
                            </div>
                            <div>
                                <dt className="text-xs font-semibold tracking-wide text-subtle uppercase">Activated</dt>
                                <dd className="mt-1 font-medium whitespace-nowrap text-ink">
                                    <DateCell value={release.activated_at} />
                                </dd>
                            </div>
                        </dl>
                    </section>
                )}

                <section className={`${cardClass} ${cardPaddingClass}`}>
                    <h2 className="flex items-center gap-2 text-base font-semibold text-ink">
                        <Icon name="layers" className="h-4 w-4 text-muted" />
                        Steps
                    </h2>

                    {steps.length === 0 ? (
                        <p className="mt-4 text-sm text-muted">No steps yet. Steps appear once a worker starts.</p>
                    ) : (
                        <Timeline items={stepItems} ariaLabel="Deployment steps" className="mt-5" />
                    )}
                </section>

                <section className={`${cardClass} ${cardPaddingClass}`}>
                    <h2 className="flex items-center gap-2 text-base font-semibold text-ink">
                        <Icon name="clock" className="h-4 w-4 text-muted" />
                        Events
                    </h2>

                    {events.length === 0 ? (
                        <p className="mt-4 text-sm text-muted">No events recorded yet.</p>
                    ) : (
                        <Timeline items={eventItems} ariaLabel="Deployment events" className="mt-5" />
                    )}
                </section>

                <DeploymentLogViewer
                    deploymentId={deployment.id}
                    deploymentStatus={deployment.status}
                    steps={logStepNames}
                />
            </div>

            <DangerDialog
                open={cancelDialogOpen}
                onClose={() => {
                    if (!cancelling) {
                        setCancelDialogOpen(false);
                        setCancelError(null);
                    }
                }}
                onConfirm={() => void cancel()}
                title="Cancel deployment"
                description={
                    <>
                        Cancel deployment <span className="font-mono font-semibold text-ink">{shortSha}</span> for{' '}
                        <span className="font-semibold text-ink">{deployment.environment.name}</span>? A deployment
                        already past activation can no longer be cancelled.
                    </>
                }
                confirmLabel="Cancel deployment"
                cancelLabel="Keep deployment"
                confirmPhrase={shortSha}
                processing={cancelling}
            >
                {cancelError && <Alert tone="error">{cancelError}</Alert>}
            </DangerDialog>
        </AppLayout>
    );
}
