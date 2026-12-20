import { useState } from 'react';
import { Head, Link, router } from '@inertiajs/react';
import DataTable from '../../Components/DataTable';
import DeploymentStatusBadge from '../../Components/DeploymentStatusBadge';
import FormField from '../../Components/FormField';
import AppLayout from '../../Layouts/AppLayout';
import {
    DEPLOYMENT_STATUSES,
    deploymentStatusLabel,
    durationBetween,
    humanizeIdentifier,
    shortCommitSha,
    shortDigest,
} from '../../lib/deployments';
import type { DeploymentStatus, DeploymentSummary, Paginator } from '../../types';

interface ApplicationContext {
    id: string;
    name: string;
    slug: string;
}

interface EnvironmentOption {
    id: string;
    name: string;
    status: string;
    public_host: string | null;
}

interface IndexProps {
    application: ApplicationContext;
    environments: EnvironmentOption[];
    filters: {
        status: string | null;
        environment_id: string | null;
    };
    deployments: Paginator<DeploymentSummary>;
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

export default function DeploymentsIndex({ application, environments, filters, deployments }: IndexProps) {
    const [statusFilter, setStatusFilter] = useState(filters.status ?? '');
    const [environmentFilter, setEnvironmentFilter] = useState(filters.environment_id ?? '');

    const hasActiveFilters = statusFilter !== '' || environmentFilter !== '';
    const page = deployments.current_page;
    const lastPage = deployments.last_page;

    const buildQuery = (status: string, environmentId: string, targetPage?: number): Record<string, string> => {
        const query: Record<string, string> = {};

        if (status !== '') {
            query.status = status;
        }

        if (environmentId !== '') {
            query.environment_id = environmentId;
        }

        if (targetPage !== undefined && targetPage > 1) {
            query.page = String(targetPage);
        }

        return query;
    };

    const applyFilters = (status: string, environmentId: string) => {
        setStatusFilter(status);
        setEnvironmentFilter(environmentId);
        router.get(`/applications/${application.id}/deployments`, buildQuery(status, environmentId), {
            preserveState: true,
            preserveScroll: true,
            replace: true,
        });
    };

    const goToPage = (targetPage: number) => {
        router.get(
            `/applications/${application.id}/deployments`,
            buildQuery(statusFilter, environmentFilter, targetPage),
            { preserveState: true, preserveScroll: true, replace: true },
        );
    };

    const clearFilters = () => {
        applyFilters('', '');
    };

    const headings = [
        'Status',
        'Commit',
        'Branch',
        'Trigger',
        'Environment',
        'Actor',
        'Image digest',
        'Created',
        'Duration',
        'Failure',
    ];

    return (
        <AppLayout
            title="Deployments"
            description={`${application.name} (${application.slug}) — deployment history for every environment.`}
        >
            <Head title={`${application.name} deployments`} />

            <div className="space-y-8">
                <section className="rounded-xl border border-slate-200 bg-white p-6">
                    <div className="flex flex-wrap items-center justify-between gap-4">
                        <div>
                            <h2 className="text-base font-semibold text-slate-900">Deployment history</h2>
                            <p className="mt-1 text-sm text-slate-600">
                                <Link
                                    href={`/applications/${application.id}`}
                                    className="font-medium text-slate-900 hover:underline"
                                >
                                    {application.name}
                                </Link>{' '}
                                · {application.slug}
                            </p>
                        </div>
                        <Link
                            href={`/applications/${application.id}`}
                            className="text-sm font-medium text-slate-700 hover:underline"
                        >
                            Back to application
                        </Link>
                    </div>

                    <div className="mt-4 grid grid-cols-1 gap-4 sm:grid-cols-2">
                        <FormField label="Status" htmlFor="deployment-status-filter">
                            <select
                                id="deployment-status-filter"
                                className="block w-full rounded-md border border-slate-300 bg-white px-3 py-2 text-sm text-slate-900"
                                value={statusFilter}
                                onChange={(event) => applyFilters(event.target.value, environmentFilter)}
                            >
                                <option value="">All statuses</option>
                                {DEPLOYMENT_STATUSES.map((status: DeploymentStatus) => (
                                    <option key={status} value={status}>
                                        {deploymentStatusLabel(status)}
                                    </option>
                                ))}
                            </select>
                        </FormField>

                        <FormField label="Environment" htmlFor="deployment-environment-filter">
                            <select
                                id="deployment-environment-filter"
                                className="block w-full rounded-md border border-slate-300 bg-white px-3 py-2 text-sm text-slate-900"
                                value={environmentFilter}
                                onChange={(event) => applyFilters(statusFilter, event.target.value)}
                            >
                                <option value="">All environments</option>
                                {environments.map((environment) => (
                                    <option key={environment.id} value={environment.id}>
                                        {environment.name}
                                    </option>
                                ))}
                            </select>
                        </FormField>
                    </div>

                    {hasActiveFilters && (
                        <p className="mt-3 text-sm text-slate-600">
                            Showing filtered deployments.{' '}
                            <button
                                type="button"
                                className="font-medium text-slate-700 underline-offset-4 hover:underline"
                                onClick={clearFilters}
                            >
                                Clear filters
                            </button>
                        </p>
                    )}
                </section>

                <section className="rounded-xl border border-slate-200 bg-white p-6">
                    <h2 className="text-base font-semibold text-slate-900">Deployments</h2>

                    {deployments.data.length === 0 ? (
                        hasActiveFilters ? (
                            <p className="mt-4 text-sm text-slate-600">
                                No deployments match these filters. Try a different status or environment, or{' '}
                                <button
                                    type="button"
                                    className="font-medium text-slate-700 underline-offset-4 hover:underline"
                                    onClick={clearFilters}
                                >
                                    clear the filters
                                </button>
                                .
                            </p>
                        ) : (
                            <div className="mt-4 space-y-2">
                                <p className="text-sm text-slate-600">
                                    No deployments yet. Deploy an environment to build and release your first image.
                                </p>
                                <p className="text-sm text-slate-600">
                                    <Link
                                        href={`/applications/${application.id}/environments`}
                                        className="font-medium text-slate-700 hover:underline"
                                    >
                                        Go to environments
                                    </Link>{' '}
                                    to start a deployment, or go{' '}
                                    <Link
                                        href={`/applications/${application.id}`}
                                        className="font-medium text-slate-700 hover:underline"
                                    >
                                        back to {application.name}
                                    </Link>
                                    .
                                </p>
                            </div>
                        )
                    ) : (
                        <>
                            <div className="mt-4">
                                <DataTable caption="Deployment history" headings={headings}>
                                    {deployments.data.map((deployment) => (
                                        <tr
                                            key={deployment.id}
                                            className="cursor-pointer border-b border-slate-100 last:border-none hover:bg-slate-50"
                                            onClick={() => router.visit(`/deployments/${deployment.id}`)}
                                        >
                                            <td className="py-2 pr-4">
                                                <DeploymentStatusBadge status={deployment.status} />
                                            </td>
                                            <td className="py-2 pr-4">
                                                <Link
                                                    href={`/deployments/${deployment.id}`}
                                                    className="font-mono font-medium text-slate-900 hover:underline"
                                                    title={deployment.commit_sha}
                                                    onClick={(event) => event.stopPropagation()}
                                                >
                                                    {shortCommitSha(deployment.commit_sha)}
                                                </Link>
                                            </td>
                                            <td className="py-2 pr-4 text-slate-600">{deployment.branch ?? '—'}</td>
                                            <td className="py-2 pr-4 text-slate-600">
                                                {humanizeIdentifier(deployment.trigger_type)}
                                            </td>
                                            <td className="py-2 pr-4 text-slate-600">{deployment.environment.name}</td>
                                            <td className="py-2 pr-4 text-slate-600">
                                                {deployment.actor ? deployment.actor.name : '—'}
                                            </td>
                                            <td
                                                className="py-2 pr-4 font-mono text-xs text-slate-600"
                                                title={deployment.image_digest ?? undefined}
                                            >
                                                {shortDigest(deployment.image_digest)}
                                            </td>
                                            <td className="py-2 pr-4 whitespace-nowrap text-slate-600">
                                                <DateCell value={deployment.created_at} />
                                            </td>
                                            <td className="py-2 pr-4 whitespace-nowrap text-slate-600">
                                                {durationBetween(deployment.started_at, deployment.finished_at)}
                                            </td>
                                            <td className="py-2 font-mono text-xs text-red-600">
                                                {deployment.status === 'failed' && deployment.failure_code
                                                    ? deployment.failure_code
                                                    : '—'}
                                            </td>
                                        </tr>
                                    ))}
                                </DataTable>
                            </div>

                            <nav
                                aria-label="Deployment history pages"
                                className="mt-4 flex flex-wrap items-center justify-between gap-3 text-sm text-slate-600"
                            >
                                <p>
                                    Page {page} of {lastPage} · {deployments.total}{' '}
                                    {deployments.total === 1 ? 'deployment' : 'deployments'}
                                </p>
                                <div className="flex gap-3">
                                    <button
                                        type="button"
                                        disabled={page <= 1}
                                        className="font-medium text-slate-700 underline-offset-4 hover:underline disabled:cursor-not-allowed disabled:text-slate-300 disabled:no-underline"
                                        onClick={() => goToPage(page - 1)}
                                    >
                                        Previous
                                    </button>
                                    <button
                                        type="button"
                                        disabled={page >= lastPage}
                                        className="font-medium text-slate-700 underline-offset-4 hover:underline disabled:cursor-not-allowed disabled:text-slate-300 disabled:no-underline"
                                        onClick={() => goToPage(page + 1)}
                                    >
                                        Next
                                    </button>
                                </div>
                            </nav>
                        </>
                    )}
                </section>
            </div>
        </AppLayout>
    );
}
