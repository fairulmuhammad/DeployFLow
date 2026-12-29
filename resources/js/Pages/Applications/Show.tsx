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
import StatusBadge from '../../Components/StatusBadge';
import TextInput from '../../Components/TextInput';
import AppLayout from '../../Layouts/AppLayout';
import { cardClass, cardPaddingClass, tableActionLinkClass, tableCellClass, tableRowClass } from '../../lib/ui';
import type { ApplicationSummary, EnvironmentSummary, MemberRole } from '../../types';

interface OrganizationSummary {
    id: string;
    name: string;
    slug: string;
    role: MemberRole | null;
}

interface ShowProps {
    organization: OrganizationSummary;
    application: ApplicationSummary;
    environments: EnvironmentSummary[];
    can_update: boolean;
    can_archive: boolean;
    can_restore: boolean;
    can_manage_environments: boolean;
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

export default function ApplicationsShow({
    organization,
    application,
    environments,
    can_update,
    can_archive,
    can_restore,
    can_manage_environments,
}: ShowProps) {
    const [archiveOpen, setArchiveOpen] = useState(false);
    const [archiving, setArchiving] = useState(false);
    const [restoring, setRestoring] = useState(false);
    const [restoreError, setRestoreError] = useState<string | null>(null);

    const form = useForm({
        name: application.name,
        slug: application.slug,
        description: application.description ?? '',
        framework: application.framework ?? '',
        build_configuration: {
            dockerfile_path: application.build_configuration.dockerfile_path ?? 'Dockerfile',
            context: application.build_configuration.context ?? '.',
            container_port: application.build_configuration.container_port ?? 8080,
        },
        health_check_path: application.health_check_path,
        health_check_port: application.health_check_port,
    });

    const submit = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();

        form.patch(`/applications/${application.id}`, { preserveScroll: true });
    };

    const confirmArchive = () => {
        setArchiving(true);

        router.delete(`/applications/${application.id}`, {
            preserveScroll: true,
            onFinish: () => {
                setArchiving(false);
                setArchiveOpen(false);
            },
        });
    };

    const restore = () => {
        setRestoreError(null);
        setRestoring(true);

        router.post(`/applications/${application.id}/restore`, {}, {
            preserveScroll: true,
            onError: (errors) => {
                const message =
                    Object.values(errors)[0] ??
                    'This application could not be restored. Check the repository status and try again.';

                setRestoreError(message);
            },
            onFinish: () => {
                setRestoring(false);
            },
        });
    };

    const isArchived = application.status === 'archived';
    const canRestoreNow = can_restore && isArchived && repositoryAvailable(application);

    return (
        <AppLayout
            title={application.name}
            description={`${repositoryName(application)} · ${application.slug}`}
            breadcrumbs={[
                { label: 'Applications', href: `/organizations/${organization.slug}/applications` },
                { label: application.name },
            ]}
            actions={
                <>
                    {can_archive && !isArchived && (
                        <Button type="button" variant="danger" size="sm" onClick={() => setArchiveOpen(true)}>
                            <Icon name="archive" className="h-4 w-4" />
                            Archive application
                        </Button>
                    )}

                    {canRestoreNow && (
                        <Button type="button" variant="secondary" size="sm" disabled={restoring} onClick={restore}>
                            <Icon name="refresh" className="h-4 w-4" />
                            {restoring ? 'Restoring…' : 'Restore application'}
                        </Button>
                    )}
                </>
            }
        >
            <Head title={application.name} />

            <div className="space-y-6">
                {restoreError && <Alert tone="error">{restoreError}</Alert>}

                {can_restore && isArchived && !repositoryAvailable(application) && (
                    <Alert tone="warning">
                        REPOSITORY_UNAVAILABLE — Restore requires an available repository. Reconnect GitHub or restore
                        access in{' '}
                        <Link
                            href={`/organizations/${organization.slug}/repositories`}
                            className="font-semibold underline underline-offset-4"
                        >
                            Repositories
                        </Link>
                        , then try again.
                    </Alert>
                )}

                <section className={`${cardClass} ${cardPaddingClass}`}>
                    <dl className="grid grid-cols-1 gap-x-8 gap-y-4 sm:grid-cols-3">
                        <div className="sm:col-span-2">
                            <dt className="text-xs font-semibold tracking-wide text-subtle uppercase">Repository</dt>
                            <dd className="mt-1 flex items-center gap-2 font-medium text-ink">
                                <Icon name="git-branch" className="h-4 w-4 shrink-0 text-muted" />
                                <span className="break-all">{repositoryName(application)}</span>
                            </dd>
                        </div>

                        <div>
                            <dt className="text-xs font-semibold tracking-wide text-subtle uppercase">Status</dt>
                            <dd className="mt-1">
                                <StatusBadge status={application.status} />
                            </dd>
                        </div>
                    </dl>

                    <div className="mt-5 border-t border-default pt-4">
                        <Link
                            href={`/organizations/${organization.slug}/applications`}
                            className="inline-flex items-center gap-1.5 text-sm font-medium text-accent underline-offset-4 hover:underline"
                        >
                            <Icon name="arrow-left" className="h-3.5 w-3.5" />
                            All applications
                        </Link>
                    </div>
                </section>

                <section className={`${cardClass} ${cardPaddingClass}`}>
                    <div className="flex flex-wrap items-center justify-between gap-3">
                        <h2 className="flex items-center gap-2 text-base font-semibold text-ink">
                            <Icon name="layers" className="h-4 w-4 text-muted" />
                            Environments
                        </h2>

                        <div className="flex flex-wrap items-center gap-4">
                            <Link href={`/applications/${application.id}/deployments`} className={`text-sm ${tableActionLinkClass}`}>
                                Deployments
                            </Link>
                            {can_manage_environments && (
                                <Link
                                    href={`/applications/${application.id}/environments`}
                                    className={`text-sm ${tableActionLinkClass}`}
                                >
                                    Manage environments
                                </Link>
                            )}
                        </div>
                    </div>

                    {environments.length === 0 ? (
                        <EmptyState
                            className="mt-4"
                            icon="layers"
                            title="No environments yet"
                            description={
                                can_manage_environments
                                    ? 'Create one to configure a branch and public host.'
                                    : 'A developer or admin can create one.'
                            }
                        />
                    ) : (
                        <div className="mt-4">
                            <DataTable
                                caption="Environments"
                                headings={['Name', 'Branch', 'Auto-deploy', 'Status', 'Public host']}
                            >
                                {environments.map((environment) => (
                                    <tr key={environment.id} className={tableRowClass}>
                                        <td className={tableCellClass} data-label="Name">
                                            <Link
                                                href={`/environments/${environment.id}`}
                                                className="font-medium text-ink underline-offset-4 hover:text-accent hover:underline"
                                            >
                                                {environment.name}
                                            </Link>
                                        </td>
                                        <td className={`${tableCellClass} font-mono text-xs text-muted`} data-label="Branch">
                                            {environment.branch}
                                        </td>
                                        <td className={`${tableCellClass} text-muted`} data-label="Auto-deploy">
                                            {environment.is_auto_deploy ? 'On' : 'Off'}
                                        </td>
                                        <td className={tableCellClass} data-label="Status">
                                            <StatusBadge status={environment.status} />
                                        </td>
                                        <td className={`${tableCellClass} text-muted`} data-label="Public host">
                                            {environment.public_host ?? '—'}
                                        </td>
                                    </tr>
                                ))}
                            </DataTable>
                        </div>
                    )}
                </section>

                {can_update && !isArchived ? (
                    <section className={`${cardClass} ${cardPaddingClass}`}>
                        <h2 className="flex items-center gap-2 text-base font-semibold text-ink">
                            <Icon name="settings" className="h-4 w-4 text-muted" />
                            Settings
                        </h2>

                        <form onSubmit={submit} className="mt-4 grid grid-cols-1 gap-4 sm:grid-cols-2">
                            <FormField label="Name" htmlFor="app-name" error={form.errors.name}>
                                <TextInput
                                    id="app-name"
                                    value={form.data.name}
                                    onChange={(event) => form.setData('name', event.target.value)}
                                    required
                                    maxLength={120}
                                />
                            </FormField>

                            <FormField label="Slug" htmlFor="app-slug" error={form.errors.slug}>
                                <TextInput
                                    id="app-slug"
                                    value={form.data.slug}
                                    onChange={(event) => form.setData('slug', event.target.value)}
                                    required
                                    maxLength={80}
                                    pattern="[a-z0-9-]+"
                                />
                            </FormField>

                            <FormField label="Framework" htmlFor="app-framework" error={form.errors.framework}>
                                <TextInput
                                    id="app-framework"
                                    value={form.data.framework}
                                    onChange={(event) => form.setData('framework', event.target.value)}
                                    maxLength={40}
                                />
                            </FormField>

                            <FormField label="Description" htmlFor="app-description" error={form.errors.description}>
                                <TextInput
                                    id="app-description"
                                    value={form.data.description}
                                    onChange={(event) => form.setData('description', event.target.value)}
                                    maxLength={1000}
                                />
                            </FormField>

                            <FormField
                                label="Dockerfile path"
                                htmlFor="app-dockerfile-path"
                                error={form.errors['build_configuration.dockerfile_path']}
                            >
                                <TextInput
                                    id="app-dockerfile-path"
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
                                htmlFor="app-build-context"
                                error={form.errors['build_configuration.context']}
                            >
                                <TextInput
                                    id="app-build-context"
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
                                htmlFor="app-container-port"
                                error={form.errors['build_configuration.container_port']}
                            >
                                <TextInput
                                    id="app-container-port"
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
                                htmlFor="app-health-check-path"
                                error={form.errors.health_check_path}
                            >
                                <TextInput
                                    id="app-health-check-path"
                                    value={form.data.health_check_path}
                                    onChange={(event) => form.setData('health_check_path', event.target.value)}
                                    required
                                />
                            </FormField>

                            <FormField
                                label="Health check port"
                                htmlFor="app-health-check-port"
                                error={form.errors.health_check_port}
                                help="Leave blank to use container port."
                            >
                                <TextInput
                                    id="app-health-check-port"
                                    type="number"
                                    min={1}
                                    max={65535}
                                    value={form.data.health_check_port ?? ''}
                                    onChange={(event) =>
                                        form.setData(
                                            'health_check_port',
                                            event.target.value === '' ? null : Number(event.target.value),
                                        )
                                    }
                                />
                            </FormField>

                            <div className="flex items-center justify-end sm:col-span-2">
                                <Button type="submit" disabled={form.processing}>
                                    {form.processing ? 'Saving…' : 'Save changes'}
                                </Button>
                            </div>
                        </form>
                    </section>
                ) : (
                    <section className={`${cardClass} ${cardPaddingClass}`}>
                        <h2 className="flex items-center gap-2 text-base font-semibold text-ink">
                            <Icon name="settings" className="h-4 w-4 text-muted" />
                            Settings
                        </h2>
                        <p className="mt-4 text-sm text-muted">
                            {isArchived
                                ? 'Restore this application before editing it.'
                                : 'You have read-only access to this application.'}
                        </p>
                    </section>
                )}
            </div>

            <DangerDialog
                open={archiveOpen}
                onClose={() => {
                    if (!archiving) {
                        setArchiveOpen(false);
                    }
                }}
                onConfirm={confirmArchive}
                title="Archive application"
                description={
                    <>
                        Archive <span className="font-semibold text-ink">{application.name}</span>? New deployments to
                        its environments are blocked until it is restored.
                    </>
                }
                confirmLabel="Archive application"
                confirmPhrase={application.name}
                processing={archiving}
                hint="You can restore an archived application at any time."
            />
        </AppLayout>
    );
}
