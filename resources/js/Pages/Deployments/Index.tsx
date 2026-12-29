import { useState } from 'react';
import { Head, Link, router } from '@inertiajs/react';
import Button from '../../Components/Button';
import DataTable from '../../Components/DataTable';
import DeploymentStatusBadge from '../../Components/DeploymentStatusBadge';
import EmptyState from '../../Components/EmptyState';
import FormField from '../../Components/FormField';
import Icon from '../../Components/Icon';
import SelectInput from '../../Components/SelectInput';
import AppLayout from '../../Layouts/AppLayout';
import { formatAbsoluteDate, relativeTime } from '../../lib/dates';
import {
    DEPLOYMENT_STATUSES,
    deploymentStatusLabel,
    durationBetween,
    humanizeIdentifier,
    shortCommitSha,
    shortDigest,
} from '../../lib/deployments';
import { cardClass, cardPaddingClass, tableCellClass, tableRowClass } from '../../lib/ui';
import type { DeploymentStatus, DeploymentSummary, MemberRole, Paginator } from '../../types';

interface OrganizationSummary {
    id: string;
    name: string;
    slug: string;
    role: MemberRole | null;
}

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
    organization: OrganizationSummary;
    application: ApplicationContext;
    environments: EnvironmentOption[];
    filters: {
        status: string | null;
        environment_id: string | null;
    };
    deployments: Paginator<DeploymentSummary>;
}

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

export default function DeploymentsIndex({
    organization,
    application,
    environments,
    filters,
    deployments,
}: IndexProps) {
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
            breadcrumbs={[
                { label: 'Applications', href: `/organizations/${organization.slug}/applications` },
                { label: application.name, href: `/applications/${application.id}` },
                { label: 'Deployments' },
            ]}
            actions={
                <Link
                    href={`/applications/${application.id}`}
                    className="inline-flex items-center gap-1.5 rounded-lg border border-strong bg-surface px-3 py-2 text-sm font-semibold text-ink-soft shadow-xs transition-colors hover:bg-surface-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-focus focus-visible:ring-offset-2"
                >
                    <Icon name="arrow-left" className="h-4 w-4" />
                    Back to application
                </Link>
            }
        >
            <Head title={`${application.name} deployments`} />

            <div className="space-y-6">
                <section className={`${cardClass} ${cardPaddingClass}`}>
                    <div>
                        <h2 className="flex items-center gap-2 text-base font-semibold text-ink">
                            <Icon name="terminal" className="h-4 w-4 text-muted" />
                            Deployment history
                        </h2>
                        <p className="mt-1 text-sm text-muted">
                            <Link
                                href={`/applications/${application.id}`}
                                className="font-medium text-ink underline-offset-4 hover:text-accent hover:underline"
                            >
                                {application.name}
                            </Link>{' '}
                            · <span className="font-mono text-xs">{application.slug}</span>
                        </p>
                    </div>

                    <div className="mt-4 grid grid-cols-1 gap-4 sm:grid-cols-2">
                        <FormField label="Status" htmlFor="deployment-status-filter">
                            <SelectInput
                                id="deployment-status-filter"
                                value={statusFilter}
                                onChange={(event) => applyFilters(event.target.value, environmentFilter)}
                            >
                                <option value="">All statuses</option>
                                {DEPLOYMENT_STATUSES.map((status: DeploymentStatus) => (
                                    <option key={status} value={status}>
                                        {deploymentStatusLabel(status)}
                                    </option>
                                ))}
                            </SelectInput>
                        </FormField>

                        <FormField label="Environment" htmlFor="deployment-environment-filter">
                            <SelectInput
                                id="deployment-environment-filter"
                                value={environmentFilter}
                                onChange={(event) => applyFilters(statusFilter, event.target.value)}
                            >
                                <option value="">All environments</option>
                                {environments.map((environment) => (
                                    <option key={environment.id} value={environment.id}>
                                        {environment.name}
                                    </option>
                                ))}
                            </SelectInput>
                        </FormField>
                    </div>

                    {hasActiveFilters && (
                        <p className="mt-3 flex flex-wrap items-center gap-2 text-sm text-muted">
                            Showing filtered deployments.
                            <button
                                type="button"
                                className="font-medium text-accent underline-offset-4 hover:underline"
                                onClick={clearFilters}
                            >
                                Clear filters
                            </button>
                        </p>
                    )}
                </section>

                <section className={`${cardClass} ${cardPaddingClass}`}>
                    <h2 className="text-base font-semibold text-ink">Deployments</h2>

                    {deployments.data.length === 0 ? (
                        hasActiveFilters ? (
                            <EmptyState
                                className="mt-4"
                                icon="search"
                                title="No deployments match these filters"
                                description="Try a different status or environment, or clear the filters."
                                action={
                                    <Button type="button" variant="secondary" onClick={clearFilters}>
                                        Clear filters
                                    </Button>
                                }
                            />
                        ) : (
                            <EmptyState
                                className="mt-4"
                                icon="rocket"
                                title="No deployments yet"
                                description="Deploy an environment to build and release your first image."
                                action={
                                    <>
                                        <Link
                                            href={`/applications/${application.id}/environments`}
                                            className="inline-flex items-center gap-1.5 rounded-lg bg-accent px-3 py-2 text-sm font-semibold text-accent-contrast shadow-xs transition-colors hover:bg-accent-hover focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-focus focus-visible:ring-offset-2"
                                        >
                                            Go to environments
                                        </Link>
                                        <Link
                                            href={`/applications/${application.id}`}
                                            className="inline-flex items-center gap-1.5 rounded-lg border border-strong bg-surface px-3 py-2 text-sm font-semibold text-ink-soft transition-colors hover:bg-surface-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-focus focus-visible:ring-offset-2"
                                        >
                                            Back to {application.name}
                                        </Link>
                                    </>
                                }
                            />
                        )
                    ) : (
                        <>
                            <div className="mt-4">
                                <DataTable caption="Deployment history" headings={headings}>
                                    {deployments.data.map((deployment) => (
                                        <tr
                                            key={deployment.id}
                                            className={`${tableRowClass} cursor-pointer hover:bg-surface-muted`}
                                            onClick={() => router.visit(`/deployments/${deployment.id}`)}
                                        >
                                            <td className={tableCellClass} data-label="Status">
                                                <DeploymentStatusBadge status={deployment.status} kind="deployment" />
                                            </td>
                                            <td className={tableCellClass} data-label="Commit">
                                                <Link
                                                    href={`/deployments/${deployment.id}`}
                                                    className="font-mono font-medium text-ink underline-offset-4 hover:text-accent hover:underline"
                                                    title={deployment.commit_sha}
                                                    onClick={(event) => event.stopPropagation()}
                                                >
                                                    {shortCommitSha(deployment.commit_sha)}
                                                </Link>
                                            </td>
                                            <td className={`${tableCellClass} text-muted`} data-label="Branch">
                                                {deployment.branch ?? '—'}
                                            </td>
                                            <td className={`${tableCellClass} text-muted`} data-label="Trigger">
                                                {humanizeIdentifier(deployment.trigger_type)}
                                            </td>
                                            <td className={`${tableCellClass} text-muted`} data-label="Environment">
                                                {deployment.environment.name}
                                            </td>
                                            <td className={`${tableCellClass} text-muted`} data-label="Actor">
                                                {deployment.actor ? deployment.actor.name : '—'}
                                            </td>
                                            <td
                                                className={`${tableCellClass} font-mono text-xs text-muted`}
                                                title={deployment.image_digest ?? undefined}
                                                data-label="Image digest"
                                            >
                                                {shortDigest(deployment.image_digest)}
                                            </td>
                                            <td className={`${tableCellClass} whitespace-nowrap text-muted`} data-label="Created">
                                                <DateCell value={deployment.created_at} />
                                            </td>
                                            <td className={`${tableCellClass} whitespace-nowrap text-muted`} data-label="Duration">
                                                {durationBetween(deployment.started_at, deployment.finished_at)}
                                            </td>
                                            <td className={`${tableCellClass} font-mono text-xs`} data-label="Failure">
                                                {deployment.status === 'failed' && deployment.failure_code ? (
                                                    <span className="text-danger">{deployment.failure_code}</span>
                                                ) : (
                                                    <span className="text-subtle">—</span>
                                                )}
                                            </td>
                                        </tr>
                                    ))}
                                </DataTable>
                            </div>

                            <nav
                                aria-label="Deployment history pages"
                                className="mt-4 flex flex-wrap items-center justify-between gap-3 text-sm text-muted"
                            >
                                <p>
                                    Page {page} of {lastPage} · {deployments.total}{' '}
                                    {deployments.total === 1 ? 'deployment' : 'deployments'}
                                </p>
                                <div className="flex items-center gap-2">
                                    <Button
                                        type="button"
                                        variant="secondary"
                                        size="sm"
                                        disabled={page <= 1}
                                        onClick={() => goToPage(page - 1)}
                                    >
                                        <Icon name="chevron-left" className="h-3.5 w-3.5" />
                                        Previous
                                    </Button>
                                    <Button
                                        type="button"
                                        variant="secondary"
                                        size="sm"
                                        disabled={page >= lastPage}
                                        onClick={() => goToPage(page + 1)}
                                    >
                                        Next
                                        <Icon name="chevron-right" className="h-3.5 w-3.5" />
                                    </Button>
                                </div>
                            </nav>
                        </>
                    )}
                </section>
            </div>
        </AppLayout>
    );
}
