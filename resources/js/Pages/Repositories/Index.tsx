import type { FormEvent } from 'react';
import { useMemo, useState } from 'react';
import { Head, useForm } from '@inertiajs/react';
import Alert from '../../Components/Alert';
import Button from '../../Components/Button';
import DataTable from '../../Components/DataTable';
import EmptyState from '../../Components/EmptyState';
import FormField from '../../Components/FormField';
import Icon from '../../Components/Icon';
import SelectInput from '../../Components/SelectInput';
import StatusBadge from '../../Components/StatusBadge';
import TextInput from '../../Components/TextInput';
import AppLayout from '../../Layouts/AppLayout';
import { humanizeIdentifier } from '../../lib/deployments';
import { cardClass, cardPaddingClass, tableCellClass, tableRowClass } from '../../lib/ui';
import type { MemberRole, RepositorySummary } from '../../types';

interface OrganizationSummary {
    id: string;
    name: string;
    slug: string;
    role: MemberRole | null;
}

interface IndexProps {
    organization: OrganizationSummary;
    repositories: RepositorySummary[];
    can_sync: boolean;
}

function repositoryStatus(repository: RepositorySummary): string {
    if (repository.available) {
        return 'Available';
    }

    return repository.unavailable_reason ?? repository.failure_code ?? 'Unavailable';
}

export default function RepositoriesIndex({ organization, repositories, can_sync }: IndexProps) {
    const [query, setQuery] = useState('');
    const [onlyAvailable, setOnlyAvailable] = useState(false);
    const [selectedRepositoryId, setSelectedRepositoryId] = useState('');

    const syncForm = useForm({});

    const filteredRepositories = useMemo(() => {
        const normalizedQuery = query.trim().toLowerCase();

        return repositories.filter((repository) => {
            const matchesQuery =
                normalizedQuery === '' ||
                repository.full_name.toLowerCase().includes(normalizedQuery) ||
                repository.installation_account_login.toLowerCase().includes(normalizedQuery) ||
                repository.default_branch.toLowerCase().includes(normalizedQuery);

            const matchesAvailability = !onlyAvailable || repository.available;

            return matchesQuery && matchesAvailability;
        });
    }, [query, onlyAvailable, repositories]);

    const selectableRepositories = repositories.filter((repository) => repository.available);
    const selectedRepository = repositories.find((repository) => repository.id === selectedRepositoryId) ?? null;

    const submitSync = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();

        syncForm.post(`/organizations/${organization.slug}/repositories/sync`, {
            preserveScroll: true,
        });
    };

    return (
        <AppLayout
            title="Repositories"
            description={`Repositories available to ${organization.name}. Only active installations and unarchived repositories can be selected.`}
            breadcrumbs={[
                { label: 'Organizations', href: '/organizations' },
                { label: organization.name, href: `/organizations/${organization.slug}` },
                { label: 'Repositories' },
            ]}
        >
            <Head title="Repositories" />

            <div className="space-y-6">
                {can_sync && (
                    <section className={`${cardClass} ${cardPaddingClass}`}>
                        <div className="flex flex-wrap items-start justify-between gap-4">
                            <div className="max-w-2xl">
                                <h2 className="flex items-center gap-2 text-base font-semibold text-ink">
                                    <Icon name="refresh" className="h-4 w-4 text-muted" />
                                    Sync repositories
                                </h2>
                                <p className="mt-1.5 text-sm text-muted">
                                    Refresh metadata from GitHub for active installations. Matching uses numeric
                                    repository ids; renames are safe.
                                </p>
                            </div>

                            <form onSubmit={submitSync}>
                                <Button type="submit" variant="secondary" disabled={syncForm.processing}>
                                    <Icon
                                        name="refresh"
                                        className={`h-4 w-4 ${syncForm.processing ? 'animate-spin' : ''}`}
                                    />
                                    {syncForm.processing ? 'Syncing…' : 'Sync repositories'}
                                </Button>
                            </form>
                        </div>
                    </section>
                )}

                <section className={`${cardClass} ${cardPaddingClass}`}>
                    <h2 className="flex items-center gap-2 text-base font-semibold text-ink">
                        <Icon name="search" className="h-4 w-4 text-muted" />
                        Repository selection
                    </h2>

                    <div className="mt-4 grid grid-cols-1 gap-4 sm:grid-cols-2">
                        <FormField
                            label="Find a repository"
                            htmlFor="repository-search"
                            help="Search repository, installation, or branch."
                        >
                            <TextInput
                                id="repository-search"
                                type="search"
                                value={query}
                                onChange={(event) => setQuery(event.target.value)}
                            />
                        </FormField>

                        <FormField label="Repository" htmlFor="repository-selection">
                            <SelectInput
                                id="repository-selection"
                                value={selectedRepositoryId}
                                onChange={(event) => setSelectedRepositoryId(event.target.value)}
                            >
                                <option value="">Select a repository</option>
                                {selectableRepositories.map((repository) => (
                                    <option key={repository.id} value={repository.id}>
                                        {repository.full_name}
                                    </option>
                                ))}
                            </SelectInput>
                        </FormField>
                    </div>

                    <div className="mt-4">
                        <label className="flex items-center gap-2 text-sm font-medium text-ink-soft">
                            <input
                                type="checkbox"
                                className="h-4 w-4 rounded border-strong accent-accent"
                                checked={onlyAvailable}
                                onChange={(event) => setOnlyAvailable(event.target.checked)}
                            />
                            Show only available repositories
                        </label>
                    </div>

                    {selectedRepository ? (
                        <div className="mt-4 rounded-xl border border-default bg-surface-muted p-4 text-sm">
                            <p className="font-mono font-medium text-ink">{selectedRepository.full_name}</p>
                            <p className="mt-1 flex flex-wrap items-center gap-x-2 gap-y-1 text-muted">
                                <span className="font-mono text-xs">{selectedRepository.default_branch}</span>
                                <span aria-hidden="true">·</span>
                                <span>{selectedRepository.is_private ? 'Private' : 'Public'}</span>
                                <span aria-hidden="true">·</span>
                                <span>{selectedRepository.installation_account_login}</span>
                            </p>
                        </div>
                    ) : selectableRepositories.length === 0 ? (
                        <Alert tone="warning" className="mt-4">
                            REPOSITORY_UNAVAILABLE — connect GitHub, restore repository access, or choose another
                            repository.
                        </Alert>
                    ) : null}
                </section>

                <section className={`${cardClass} ${cardPaddingClass}`}>
                    <div className="flex flex-wrap items-center justify-between gap-3">
                        <h2 className="flex items-center gap-2 text-base font-semibold text-ink">
                            <Icon name="git-branch" className="h-4 w-4 text-muted" />
                            Accessible repositories
                        </h2>
                        {repositories.length > 0 && (
                            <span className="rounded-full border border-default bg-surface-muted px-2.5 py-0.5 text-xs font-medium text-muted">
                                {filteredRepositories.length} of {repositories.length}
                            </span>
                        )}
                    </div>

                    {repositories.length === 0 ? (
                        <EmptyState
                            className="mt-4"
                            icon="git-branch"
                            title="No repositories are known yet"
                            description="Connect GitHub or sync repositories."
                        />
                    ) : filteredRepositories.length === 0 ? (
                        <EmptyState
                            className="mt-4"
                            icon="search"
                            title="No repositories match your search."
                            description="Try a different repository name, installation, or branch."
                        />
                    ) : (
                        <div className="mt-4">
                            <DataTable
                                caption="Repositories"
                                headings={['Repository', 'Branch', 'Installation', 'Status', 'Failure']}
                            >
                                {filteredRepositories.map((repository) => (
                                    <tr key={repository.id} className={tableRowClass}>
                                        <td className={tableCellClass} data-label="Repository">
                                            <span className="font-mono text-xs font-medium text-ink">
                                                {repository.full_name}
                                            </span>
                                            <span className="mt-0.5 block text-xs text-subtle">
                                                {repository.is_private ? 'Private' : 'Public'}
                                            </span>
                                        </td>
                                        <td className={`${tableCellClass} font-mono text-xs text-muted`} data-label="Branch">
                                            {repository.default_branch}
                                        </td>
                                        <td className={tableCellClass} data-label="Installation">
                                            <span className="block text-muted">
                                                {repository.installation_account_login || 'Unknown'}
                                            </span>
                                            <span className="mt-1 block">
                                                <StatusBadge status={repository.installation_status} />
                                            </span>
                                        </td>
                                        <td className={tableCellClass} data-label="Status">
                                            <StatusBadge
                                                status={repository.available ? 'available' : 'failed'}
                                                label={humanizeIdentifier(repositoryStatus(repository))}
                                            />
                                        </td>
                                        <td className={`${tableCellClass} font-mono text-xs`} data-label="Failure">
                                            {repository.available ? (
                                                <span className="text-subtle">—</span>
                                            ) : (
                                                <span className="text-danger">
                                                    {repository.failure_code ?? 'REPOSITORY_UNAVAILABLE'}
                                                </span>
                                            )}
                                        </td>
                                    </tr>
                                ))}
                            </DataTable>
                        </div>
                    )}
                </section>
            </div>
        </AppLayout>
    );
}
