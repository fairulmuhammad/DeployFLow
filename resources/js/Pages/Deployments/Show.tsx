import { useEffect, useState } from 'react';
import { Head, Link, router } from '@inertiajs/react';
import DeploymentLogViewer from '../../Components/DeploymentLogViewer';
import DeploymentStatusBadge from '../../Components/DeploymentStatusBadge';
import RollbackDialog from '../../Components/RollbackDialog';
import {
    deploymentStatusLabel,
    durationBetween,
    formatDurationSeconds,
    humanizeIdentifier,
    isTerminalDeploymentStatus,
    shortDigest,
} from '../../lib/deployments';
import { apiErrorInfo, postJson } from '../../lib/jsonPost';
import AppLayout from '../../Layouts/AppLayout';
import type { DeploymentDetail, DeploymentEvent, DeploymentRelease, DeploymentStep } from '../../types';

interface ShowProps {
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

const absoluteDateFormatter = new Intl.DateTimeFormat(undefined, { dateStyle: 'medium', timeStyle: 'short' });

const relativeDateFormatter = new Intl.RelativeTimeFormat(undefined, { numeric: 'auto' });

const RELATIVE_UNITS: ReadonlyArray<readonly [Intl.RelativeTimeFormatUnit, number]> = [
    ['year', 365 * 24 * 60 * 60],
    ['month', 30 * 24 * 60 * 60],
    ['week', 7 * 24 * 60 * 60],
    ['day', 24 * 60 * 60],
    ['hour', 60 * 60],
    ['minute', 60],
];

function relativeTime(value: string): string {
    const seconds = Math.round((new Date(value).getTime() - Date.now()) / 1000);
    const [unit, size] =
        RELATIVE_UNITS.find(([, unitSeconds]) => Math.abs(seconds) >= unitSeconds) ?? (['second', 1] as const);

    return relativeDateFormatter.format(Math.round(seconds / size), unit);
}

function DateCell({ value }: { value: string | null }) {
    if (!value) {
        return <span>—</span>;
    }

    return (
        <time dateTime={value} title={absoluteDateFormatter.format(new Date(value))}>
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

export default function DeploymentsShow({ deployment, steps, events, release, releases = [], can }: ShowProps) {
    const [cancelling, setCancelling] = useState(false);
    const [cancelError, setCancelError] = useState<string | null>(null);

    const isTerminal = isTerminalDeploymentStatus(deployment.status);
    const logStepNames = [...new Set(steps.map((step) => step.name))];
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
            router.reload({ only: ['deployment', 'steps', 'events', 'release', 'releases', 'can'] });
        }, 2000);

        return () => window.clearInterval(interval);
    }, [deployment.id, isTerminal]);

    const cancel = async () => {
        if (!window.confirm('Cancel this deployment?')) {
            return;
        }

        setCancelError(null);
        setCancelling(true);

        try {
            const result = await postJson(`/deployments/${deployment.id}/cancel`, {});

            if (result.status >= 200 && result.status < 300) {
                router.reload({ only: ['deployment', 'steps', 'events', 'release', 'releases', 'can'] });
                return;
            }

            const info = apiErrorInfo(result.body);

            if (info.code === 'CANNOT_CANCEL_AFTER_ACTIVATION') {
                setCancelError('This deployment has already been activated and cannot be cancelled.');
            } else {
                setCancelError(
                    info.message ?? 'This deployment could not be cancelled. Refresh the page and try again.',
                );
            }
        } catch {
            setCancelError('This deployment could not be cancelled. Check your connection and try again.');
        } finally {
            setCancelling(false);
        }
    };

    return (
        <AppLayout
            title={`Deployment ${deployment.commit_sha.slice(0, 7)}`}
            description={`${deployment.application.name} · ${deployment.environment.name} · ${deploymentStatusLabel(deployment.status)}`}
        >
            <Head title={`Deployment ${deployment.commit_sha.slice(0, 7)}`} />

            <div className="space-y-8">
                {deployment.failure_code && (
                    <div role="alert" className="rounded-xl border border-red-200 bg-red-50 p-6">
                        <h2 className="text-base font-semibold text-red-800">Deployment failed</h2>
                        <p className="mt-1 font-mono text-sm text-red-700">{deployment.failure_code}</p>
                        {deployment.failure_reason && (
                            <p className="mt-2 text-sm text-red-700">{deployment.failure_reason}</p>
                        )}
                        <p className="mt-2 text-sm text-red-700">
                            <span className="font-medium">What to do:</span> Check the build logs and configuration,
                            then deploy again.
                        </p>
                    </div>
                )}

                <section className="rounded-xl border border-slate-200 bg-white p-6">
                    <div className="flex flex-wrap items-center justify-between gap-4">
                        <div className="flex flex-wrap items-center gap-3">
                            <DeploymentStatusBadge status={deployment.status} />
                            {!isTerminal && <span className="text-sm text-slate-500">Updating live…</span>}
                            {release && (
                                <span className="inline-flex items-center rounded-full border border-green-200 bg-green-50 px-2.5 py-0.5 text-xs font-medium text-green-800">
                                    Active release · {humanizeIdentifier(release.slot)} slot
                                </span>
                            )}
                        </div>
                        <div className="flex flex-wrap items-center gap-4 text-sm">
                            <Link
                                href={`/applications/${deployment.application.id}/deployments`}
                                className="font-medium text-slate-700 hover:underline"
                            >
                                Deployment history
                            </Link>
                            {can.rollback && (
                                <RollbackDialog deploymentId={deployment.id} releases={releases} />
                            )}
                            {can.cancel && (
                                <button
                                    type="button"
                                    disabled={cancelling}
                                    className="font-medium text-red-600 underline-offset-4 hover:underline disabled:cursor-not-allowed disabled:opacity-50"
                                    onClick={() => void cancel()}
                                >
                                    Cancel deployment
                                </button>
                            )}
                        </div>
                    </div>

                    {deployment.cancellation_requested_at && !isTerminal && (
                        <p className="mt-3 text-sm text-slate-600">Cancellation requested — waiting for the worker.</p>
                    )}

                    {cancelError && (
                        <p role="alert" className="mt-3 text-sm text-red-600">
                            {cancelError}
                        </p>
                    )}

                    <dl className="mt-4 grid grid-cols-1 gap-4 text-sm sm:grid-cols-3">
                        <div>
                            <dt className="text-slate-600">Commit</dt>
                            <dd className="mt-1 font-mono font-medium break-all text-slate-900">
                                {deployment.commit_sha}
                            </dd>
                            <dd className="text-xs text-slate-500">Short: {deployment.commit_sha.slice(0, 7)}</dd>
                        </div>
                        <div>
                            <dt className="text-slate-600">Branch</dt>
                            <dd className="mt-1 font-medium text-slate-900">{deployment.branch ?? '—'}</dd>
                        </div>
                        <div>
                            <dt className="text-slate-600">Trigger</dt>
                            <dd className="mt-1 font-medium text-slate-900">
                                {humanizeIdentifier(deployment.trigger_type)}
                            </dd>
                        </div>
                        <div>
                            <dt className="text-slate-600">Environment</dt>
                            <dd className="mt-1 font-medium text-slate-900">
                                <Link
                                    href={`/environments/${deployment.environment.id}`}
                                    className="hover:underline"
                                >
                                    {deployment.environment.name}
                                </Link>
                                {deployment.environment.public_host && (
                                    <span className="block text-xs text-slate-500">
                                        {deployment.environment.public_host}
                                    </span>
                                )}
                            </dd>
                        </div>
                        <div>
                            <dt className="text-slate-600">Application</dt>
                            <dd className="mt-1 font-medium text-slate-900">
                                <Link
                                    href={`/applications/${deployment.application.id}`}
                                    className="hover:underline"
                                >
                                    {deployment.application.name}
                                </Link>
                                <span className="block text-xs text-slate-500">{deployment.application.slug}</span>
                            </dd>
                        </div>
                        <div>
                            <dt className="text-slate-600">Actor</dt>
                            <dd className="mt-1 font-medium text-slate-900">
                                {deployment.actor ? deployment.actor.name : '—'}
                            </dd>
                        </div>
                        <div>
                            <dt className="text-slate-600">Duration</dt>
                            <dd className="mt-1 font-medium text-slate-900">{duration}</dd>
                        </div>
                        <div>
                            <dt className="text-slate-600">Started</dt>
                            <dd className="mt-1 font-medium whitespace-nowrap text-slate-900">
                                <DateCell value={deployment.started_at} />
                            </dd>
                        </div>
                        <div>
                            <dt className="text-slate-600">Finished</dt>
                            <dd className="mt-1 font-medium whitespace-nowrap text-slate-900">
                                <DateCell value={deployment.finished_at} />
                            </dd>
                        </div>
                        <div className="sm:col-span-3">
                            <dt className="text-slate-600">Image digest</dt>
                            <dd className="mt-1 font-mono break-all text-slate-900">
                                {deployment.image_digest ?? '—'}
                            </dd>
                            {deployment.image_uri && (
                                <dd className="mt-1 font-mono text-xs break-all text-slate-500">
                                    {deployment.image_uri}
                                </dd>
                            )}
                        </div>
                        <div>
                            <dt className="text-slate-600">Created</dt>
                            <dd className="mt-1 font-medium whitespace-nowrap text-slate-900">
                                <DateCell value={deployment.created_at} />
                            </dd>
                        </div>
                    </dl>
                </section>

                {release && (
                    <section className="rounded-xl border border-slate-200 bg-white p-6">
                        <h2 className="text-base font-semibold text-slate-900">Active release</h2>
                        <dl className="mt-4 grid grid-cols-1 gap-4 text-sm sm:grid-cols-4">
                            <div>
                                <dt className="text-slate-600">Slot</dt>
                                <dd className="mt-1 font-medium text-slate-900">
                                    {humanizeIdentifier(release.slot)}
                                </dd>
                            </div>
                            <div>
                                <dt className="text-slate-600">Status</dt>
                                <dd className="mt-1">
                                    <DeploymentStatusBadge status={release.status} />
                                </dd>
                            </div>
                            <div>
                                <dt className="text-slate-600">Image digest</dt>
                                <dd
                                    className="mt-1 font-mono text-xs break-all text-slate-900"
                                    title={release.image_digest ?? undefined}
                                >
                                    {shortDigest(release.image_digest)}
                                </dd>
                            </div>
                            <div>
                                <dt className="text-slate-600">Activated</dt>
                                <dd className="mt-1 font-medium whitespace-nowrap text-slate-900">
                                    <DateCell value={release.activated_at} />
                                </dd>
                            </div>
                        </dl>
                    </section>
                )}

                <section className="rounded-xl border border-slate-200 bg-white p-6">
                    <h2 className="text-base font-semibold text-slate-900">Steps</h2>

                    {steps.length === 0 ? (
                        <p className="mt-4 text-sm text-slate-600">No steps yet. Steps appear once a worker starts.</p>
                    ) : (
                        <ol className="mt-4 divide-y divide-slate-100">
                            {steps.map((step) => (
                                <li key={step.id} className="py-3 first:pt-0 last:pb-0">
                                    <div className="flex flex-wrap items-center gap-3">
                                        <span className="text-sm font-medium text-slate-900">
                                            {humanizeIdentifier(step.name)}
                                        </span>
                                        <DeploymentStatusBadge status={step.status} />
                                        <span className="inline-flex items-center rounded-full border border-slate-200 bg-slate-50 px-2 py-0.5 text-xs font-medium text-slate-600">
                                            Attempt {step.attempt}
                                        </span>
                                    </div>
                                    <p className="mt-1 text-sm text-slate-600">
                                        <DateCell value={step.started_at} /> → <DateCell value={step.finished_at} />
                                        {(step.started_at || step.finished_at) && (
                                            <span> · {durationBetween(step.started_at, step.finished_at)}</span>
                                        )}
                                    </p>
                                    {step.status === 'failed' && step.error_code && (
                                        <p role="alert" className="mt-1 font-mono text-xs text-red-600">
                                            {step.error_code}
                                        </p>
                                    )}
                                </li>
                            ))}
                        </ol>
                    )}
                </section>

                <section className="rounded-xl border border-slate-200 bg-white p-6">
                    <h2 className="text-base font-semibold text-slate-900">Events</h2>

                    {events.length === 0 ? (
                        <p className="mt-4 text-sm text-slate-600">No events recorded yet.</p>
                    ) : (
                        <ol className="mt-4 divide-y divide-slate-100">
                            {events.map((event) => {
                                const transition = transitionText(event);

                                return (
                                    <li key={event.sequence} className="py-3 first:pt-0 last:pb-0">
                                        <div className="flex flex-wrap items-center gap-3 text-sm">
                                            <span className="text-xs text-slate-400">#{event.sequence}</span>
                                            <span className="font-mono text-xs text-slate-700">{event.type}</span>
                                            <span className="whitespace-nowrap text-slate-500">
                                                <DateCell value={event.created_at} />
                                            </span>
                                        </div>
                                        {event.message && (
                                            <p className="mt-1 text-sm text-slate-700">{event.message}</p>
                                        )}
                                        {transition && <p className="mt-1 text-xs text-slate-500">{transition}</p>}
                                    </li>
                                );
                            })}
                        </ol>
                    )}
                </section>

                <DeploymentLogViewer
                    deploymentId={deployment.id}
                    deploymentStatus={deployment.status}
                    steps={logStepNames}
                />
            </div>
        </AppLayout>
    );
}
