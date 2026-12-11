import type { FormEvent } from 'react';
import { useMemo, useState } from 'react';
import { Head, useForm } from '@inertiajs/react';
import Alert from '../../Components/Alert';
import DataTable from '../../Components/DataTable';
import FormField from '../../Components/FormField';
import PrimaryButton from '../../Components/PrimaryButton';
import TextInput from '../../Components/TextInput';
import AppLayout from '../../Layouts/AppLayout';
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
        >
            <Head title="Repositories" />

            <div className="space-y-8">
                {can_sync && (
                    <section className="rounded-xl border border-slate-200 bg-white p-6">
                        <h2 className="text-base font-semibold text-slate-900">Sync repositories</h2>
                        <p className="mt-1 text-sm text-slate-600">
                            Refresh metadata from GitHub for active installations. Matching uses numeric repository ids;
                            renames are safe.
                        </p>

                        <form onSubmit={submitSync} className="mt-4">
                            <PrimaryButton type="submit" disabled={syncForm.processing}>
                                Sync repositories
                            </PrimaryButton>
                        </form>
                    </section>
                )}

                <section className="rounded-xl border border-slate-200 bg-white p-6">
                    <h2 className="text-base font-semibold text-slate-900">Repository selection</h2>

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
                            <select
                                id="repository-selection"
                                className="block w-full rounded-md border border-slate-300 bg-white px-3 py-2 text-sm text-slate-900"
                                value={selectedRepositoryId}
                                onChange={(event) => setSelectedRepositoryId(event.target.value)}
                            >
                                <option value="">Select a repository</option>
                                {selectableRepositories.map((repository) => (
                                    <option key={repository.id} value={repository.id}>
                                        {repository.full_name}
                                    </option>
                                ))}
                            </select>
                        </FormField>
                    </div>

                    <div className="mt-4">
                        <label className="flex items-center gap-2 text-sm text-slate-600">
                            <input
                                type="checkbox"
                                checked={onlyAvailable}
                                onChange={(event) => setOnlyAvailable(event.target.checked)}
                            />
                            Show only available repositories
                        </label>
                    </div>

                    {selectedRepository ? (
                        <div className="mt-4 rounded-md border border-slate-200 bg-slate-50 p-4 text-sm">
                            <p className="font-medium text-slate-900">{selectedRepository.full_name}</p>
                            <p className="mt-1 text-slate-600">
                                {selectedRepository.default_branch} ·{' '}
                                {selectedRepository.is_private ? 'Private' : 'Public'} ·{' '}
                                {selectedRepository.installation_account_login}
                            </p>
                        </div>
                    ) : selectableRepositories.length === 0 ? (
                        <div className="mt-4">
                            <Alert>
                                REPOSITORY_UNAVAILABLE — connect GitHub, restore repository access, or choose another
                                repository.
                            </Alert>
                        </div>
                    ) : null}
                </section>

                <section className="rounded-xl border border-slate-200 bg-white p-6">
                    <h2 className="text-base font-semibold text-slate-900">Accessible repositories</h2>

                    {repositories.length === 0 ? (
                        <p className="mt-4 text-sm text-slate-600">
                            No repositories are known yet. Connect GitHub or sync repositories.
                        </p>
                    ) : filteredRepositories.length === 0 ? (
                        <p className="mt-4 text-sm text-slate-600">No repositories match your search.</p>
                    ) : (
                        <div className="mt-4">
                            <DataTable
                                caption="Repositories"
                                headings={['Repository', 'Branch', 'Installation', 'Status', 'Failure']}
                            >
                                {filteredRepositories.map((repository) => (
                                    <tr key={repository.id} className="border-b border-slate-100 last:border-none">
                                        <td className="py-2 pr-4">
                                            <span className="font-medium text-slate-900">{repository.full_name}</span>
                                            <span className="ml-2 text-xs text-slate-500">
                                                {repository.is_private ? 'Private' : 'Public'}
                                            </span>
                                        </td>
                                        <td className="py-2 pr-4 text-slate-600">{repository.default_branch}</td>
                                        <td className="py-2 pr-4 text-slate-600">
                                            {repository.installation_account_login || 'Unknown'}
                                            <span className="ml-2 text-xs text-slate-500">
                                                {repository.installation_status}
                                            </span>
                                        </td>
                                        <td className="py-2 pr-4 text-slate-600">{repositoryStatus(repository)}</td>
                                        <td className="py-2 text-slate-600">
                                            {repository.available ? '—' : repository.failure_code ?? 'REPOSITORY_UNAVAILABLE'}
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
