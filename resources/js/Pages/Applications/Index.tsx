import type { FormEvent } from 'react';
import { useState } from 'react';
import { Head, Link, router, useForm } from '@inertiajs/react';
import Alert from '../../Components/Alert';
import Button from '../../Components/Button';
import DangerDialog from '../../Components/DangerDialog';
import DataTable from '../../Components/DataTable';
import EmptyState from '../../Components/EmptyState';
import FormField from '../../Components/FormField';
import Icon from '../../Components/Icon';
import SelectInput from '../../Components/SelectInput';
import StatusBadge from '../../Components/StatusBadge';
import TextInput from '../../Components/TextInput';
import AppLayout from '../../Layouts/AppLayout';
import { cardClass, cardPaddingClass, tableCellClass, tableRowClass } from '../../lib/ui';
import type { ApplicationSummary, MemberRole, RepositorySummary } from '../../types';

interface OrganizationSummary {
    id: string;
    name: string;
    slug: string;
    role: MemberRole | null;
}

interface IndexProps {
    organization: OrganizationSummary;
    applications: ApplicationSummary[];
    repositories: RepositorySummary[];
    can_create: boolean;
}

function slugify(value: string): string {
    return value
        .toLowerCase()
        .trim()
        .replace(/[^a-z0-9]+/g, '-')
        .replace(/^-+|-+$/g, '')
        .slice(0, 80);
}

function repositoryName(application: ApplicationSummary): string {
    if ('full_name' in application.repository && typeof application.repository.full_name === 'string') {
        return application.repository.full_name;
    }

    return 'Unknown repository';
}

function repositoryAvailable(application: ApplicationSummary): boolean {
    const repository = application.repository;

    return 'available' in repository && repository.available === true;
}

export default function ApplicationsIndex({ organization, applications, repositories, can_create }: IndexProps) {
    const [slugTouched, setSlugTouched] = useState(false);
    const [archiveTarget, setArchiveTarget] = useState<ApplicationSummary | null>(null);
    const [archiving, setArchiving] = useState(false);
    const [restoringId, setRestoringId] = useState<string | null>(null);
    const [restoreError, setRestoreError] = useState<string | null>(null);
    const canManage = organization.role === 'owner' || organization.role === 'admin';

    const form = useForm({
        repository_id: '',
        name: '',
        slug: '',
        description: '',
        framework: '',
        build_configuration: {
            dockerfile_path: 'Dockerfile',
            context: '.',
            container_port: 8080,
        },
        health_check_path: '/health',
        health_check_port: null as number | null,
    });

    const availableRepositories = repositories.filter((repository) => repository.available && !repository.is_archived);
    const activeApplications = applications.filter((application) => application.status === 'active');
    const archivedApplications = applications.filter((application) => application.status === 'archived');

    const submit = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();

        form.post(`/organizations/${organization.slug}/applications`, {
            preserveScroll: true,
            onSuccess: () => {
                form.reset();
                setSlugTouched(false);
            },
        });
    };

    const confirmArchive = () => {
        if (archiveTarget === null) {
            return;
        }

        setArchiving(true);

        router.delete(`/applications/${archiveTarget.id}`, {
            preserveScroll: true,
            onFinish: () => {
                setArchiving(false);
                setArchiveTarget(null);
            },
            onError: () => {
                setArchiveTarget(null);
            },
        });
    };

    const restore = (application: ApplicationSummary) => {
        setRestoreError(null);
        setRestoringId(application.id);

        router.post(`/applications/${application.id}/restore`, {}, {
            preserveScroll: true,
            onError: (errors) => {
                const message =
                    Object.values(errors)[0] ??
                    'This application could not be restored. Check the repository status and try again.';

                setRestoreError(message);
            },
            onFinish: () => {
                setRestoringId(null);
            },
        });
    };

    return (
        <AppLayout
            title="Applications"
            description={`Deployable units for ${organization.name}. Bind repositories, build configuration, and health checks.`}
        >
            <Head title="Applications" />

            <div className="space-y-6">
                <section className={`${cardClass} ${cardPaddingClass}`}>
                    <div className="flex flex-wrap items-center justify-between gap-3">
                        <h2 className="flex items-center gap-2 text-base font-semibold text-ink">
                            <Icon name="layers" className="h-4 w-4 text-muted" />
                            Active applications
                        </h2>

                        {activeApplications.length > 0 && (
                            <span className="rounded-full border border-default bg-surface-muted px-2.5 py-0.5 text-xs font-medium text-muted">
                                {activeApplications.length}
                            </span>
                        )}
                    </div>

                    {activeApplications.length === 0 ? (
                        <EmptyState
                            className="mt-4"
                            icon="layers"
                            title="No active applications"
                            description={
                                <>
                                    Applications deploy from a GitHub repository connected to this organization. Sync
                                    repositories in{' '}
                                    <Link
                                        href={`/organizations/${organization.slug}/repositories`}
                                        className="font-medium text-accent underline-offset-4 hover:underline"
                                    >
                                        Repositories
                                    </Link>{' '}
                                    to create your first application.
                                </>
                            }
                        />
                    ) : (
                        <div className="mt-4">
                            <DataTable
                                caption="Active applications"
                                headings={
                                    canManage
                                        ? ['Name', 'Repository', 'Environments', 'Status', 'Actions']
                                        : ['Name', 'Repository', 'Environments', 'Status']
                                }
                            >
                                {activeApplications.map((application) => (
                                    <tr key={application.id} className={tableRowClass}>
                                        <td className={tableCellClass} data-label="Name">
                                            <Link
                                                href={`/applications/${application.id}`}
                                                className="font-medium text-ink underline-offset-4 hover:text-accent hover:underline"
                                            >
                                                {application.name}
                                            </Link>
                                            <span className="mt-0.5 block font-mono text-xs text-subtle">
                                                {application.slug}
                                            </span>
                                        </td>
                                        <td className={`${tableCellClass} text-muted`} data-label="Repository">
                                            {repositoryName(application)}
                                        </td>
                                        <td className={`${tableCellClass} text-muted`} data-label="Environments">
                                            {application.environments_count}
                                        </td>
                                        <td className={tableCellClass} data-label="Status">
                                            <StatusBadge status={application.status} />
                                        </td>
                                        {canManage && (
                                            <td className={`${tableCellClass} text-right`} data-label="Actions">
                                                <Button
                                                    type="button"
                                                    variant="danger-ghost"
                                                    size="sm"
                                                    disabled={archiving}
                                                    onClick={() => setArchiveTarget(application)}
                                                    aria-label={`Archive ${application.name}`}
                                                >
                                                    Archive
                                                </Button>
                                            </td>
                                        )}
                                    </tr>
                                ))}
                            </DataTable>
                        </div>
                    )}
                </section>

                {archivedApplications.length > 0 && (
                    <section className={`${cardClass} ${cardPaddingClass}`}>
                        <h2 className="flex items-center gap-2 text-base font-semibold text-ink">
                            <Icon name="archive" className="h-4 w-4 text-muted" />
                            Archived applications
                        </h2>

                        {restoreError && (
                            <Alert tone="error" className="mt-4">
                                {restoreError}
                            </Alert>
                        )}

                        <div className="mt-4">
                            <DataTable
                                caption="Archived applications"
                                headings={
                                    canManage
                                        ? ['Name', 'Repository', 'Environments', 'Actions']
                                        : ['Name', 'Repository', 'Environments']
                                }
                            >
                                {archivedApplications.map((application) => (
                                    <tr key={application.id} className={tableRowClass}>
                                        <td className={tableCellClass} data-label="Name">
                                            <span className="font-medium text-ink">{application.name}</span>
                                            <span className="mt-0.5 block font-mono text-xs text-subtle">
                                                {application.slug}
                                            </span>
                                        </td>
                                        <td className={`${tableCellClass} text-muted`} data-label="Repository">
                                            {repositoryName(application)}
                                        </td>
                                        <td className={`${tableCellClass} text-muted`} data-label="Environments">
                                            {application.environments_count}
                                        </td>
                                        {canManage && (
                                            <td className={`${tableCellClass} text-right`} data-label="Actions">
                                                {repositoryAvailable(application) ? (
                                                    <Button
                                                        type="button"
                                                        variant="secondary"
                                                        size="sm"
                                                        disabled={restoringId !== null}
                                                        onClick={() => restore(application)}
                                                        aria-label={`Restore ${application.name}`}
                                                    >
                                                        {restoringId === application.id ? 'Restoring…' : 'Restore'}
                                                    </Button>
                                                ) : (
                                                    <span className="text-xs text-subtle">Restore unavailable</span>
                                                )}
                                            </td>
                                        )}
                                    </tr>
                                ))}
                            </DataTable>
                        </div>
                    </section>
                )}

                {can_create && (
                    <section className={`${cardClass} ${cardPaddingClass}`}>
                        <h2 className="flex items-center gap-2 text-base font-semibold text-ink">
                            <Icon name="plus" className="h-4 w-4 text-muted" />
                            New application
                        </h2>

                        {availableRepositories.length === 0 && (
                            <Alert tone="warning" className="mt-4">
                                REPOSITORY_UNAVAILABLE — sync GitHub repositories or restore repository access in{' '}
                                <Link
                                    href={`/organizations/${organization.slug}/repositories`}
                                    className="font-semibold underline underline-offset-4"
                                >
                                    Repositories
                                </Link>
                                .
                            </Alert>
                        )}

                        <form onSubmit={submit} className="mt-4 grid grid-cols-1 gap-4 sm:grid-cols-2">
                            <FormField label="Repository" htmlFor="application-repository" error={form.errors.repository_id}>
                                <SelectInput
                                    id="application-repository"
                                    value={form.data.repository_id}
                                    onChange={(event) => form.setData('repository_id', event.target.value)}
                                    required
                                >
                                    <option value="">Select a repository</option>
                                    {availableRepositories.map((repository) => (
                                        <option key={repository.id} value={repository.id}>
                                            {repository.full_name}
                                        </option>
                                    ))}
                                </SelectInput>
                            </FormField>

                            <FormField label="Name" htmlFor="application-name" error={form.errors.name}>
                                <TextInput
                                    id="application-name"
                                    value={form.data.name}
                                    onChange={(event) => {
                                        const name = event.target.value;
                                        form.setData('name', name);

                                        if (!slugTouched) {
                                            form.setData('slug', slugify(name));
                                        }
                                    }}
                                    required
                                    maxLength={120}
                                />
                            </FormField>

                            <FormField
                                label="Slug"
                                htmlFor="application-slug"
                                error={form.errors.slug}
                                help="Lowercase letters, numbers, and dashes; unique per organization."
                            >
                                <TextInput
                                    id="application-slug"
                                    value={form.data.slug}
                                    onChange={(event) => {
                                        setSlugTouched(true);
                                        form.setData('slug', event.target.value);
                                    }}
                                    required
                                    maxLength={80}
                                    pattern="[a-z0-9-]+"
                                />
                            </FormField>

                            <FormField label="Framework" htmlFor="application-framework" error={form.errors.framework}>
                                <TextInput
                                    id="application-framework"
                                    value={form.data.framework}
                                    onChange={(event) => form.setData('framework', event.target.value)}
                                    maxLength={40}
                                />
                            </FormField>

                            <div className="sm:col-span-2">
                                <FormField
                                    label="Description"
                                    htmlFor="application-description"
                                    error={form.errors.description}
                                >
                                    <TextInput
                                        id="application-description"
                                        value={form.data.description}
                                        onChange={(event) => form.setData('description', event.target.value)}
                                        maxLength={1000}
                                    />
                                </FormField>
                            </div>

                            <FormField
                                label="Dockerfile path"
                                htmlFor="application-dockerfile-path"
                                error={form.errors['build_configuration.dockerfile_path']}
                            >
                                <TextInput
                                    id="application-dockerfile-path"
                                    value={form.data.build_configuration.dockerfile_path}
                                    onChange={(event) =>
                                        form.setData('build_configuration', {
                                            ...form.data.build_configuration,
                                            dockerfile_path: event.target.value,
                                        })
                                    }
                                    required
                                />
                            </FormField>

                            <FormField
                                label="Build context"
                                htmlFor="application-build-context"
                                error={form.errors['build_configuration.context']}
                            >
                                <TextInput
                                    id="application-build-context"
                                    value={form.data.build_configuration.context}
                                    onChange={(event) =>
                                        form.setData('build_configuration', {
                                            ...form.data.build_configuration,
                                            context: event.target.value,
                                        })
                                    }
                                    required
                                />
                            </FormField>

                            <FormField
                                label="Container port"
                                htmlFor="application-container-port"
                                error={form.errors['build_configuration.container_port']}
                            >
                                <TextInput
                                    id="application-container-port"
                                    type="number"
                                    min={1}
                                    max={65535}
                                    value={form.data.build_configuration.container_port}
                                    onChange={(event) =>
                                        form.setData('build_configuration', {
                                            ...form.data.build_configuration,
                                            container_port: event.target.value === '' ? 0 : Number(event.target.value),
                                        })
                                    }
                                    required
                                />
                            </FormField>

                            <FormField
                                label="Health check path"
                                htmlFor="application-health-check-path"
                                error={form.errors.health_check_path}
                            >
                                <TextInput
                                    id="application-health-check-path"
                                    value={form.data.health_check_path}
                                    onChange={(event) => form.setData('health_check_path', event.target.value)}
                                    required
                                />
                            </FormField>

                            <div className="flex items-center justify-end sm:col-span-2">
                                <Button
                                    type="submit"
                                    disabled={form.processing || availableRepositories.length === 0}
                                >
                                    {form.processing ? 'Creating…' : 'Create application'}
                                </Button>
                            </div>
                        </form>
                    </section>
                )}
            </div>

            <DangerDialog
                open={archiveTarget !== null}
                onClose={() => {
                    if (!archiving) {
                        setArchiveTarget(null);
                    }
                }}
                onConfirm={confirmArchive}
                title="Archive application"
                description={
                    <>
                        Archive <span className="font-semibold text-ink">{archiveTarget?.name}</span>? New deployments
                        to its environments are blocked until it is restored.
                    </>
                }
                confirmLabel="Archive application"
                confirmPhrase={archiveTarget?.name}
                processing={archiving}
                hint="You can restore an archived application at any time."
            />
        </AppLayout>
    );
}
