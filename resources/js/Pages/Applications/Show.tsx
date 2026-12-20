import type { FormEvent } from 'react';
import { Head, Link, router, useForm } from '@inertiajs/react';
import DataTable from '../../Components/DataTable';
import FormField from '../../Components/FormField';
import PrimaryButton from '../../Components/PrimaryButton';
import TextInput from '../../Components/TextInput';
import AppLayout from '../../Layouts/AppLayout';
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

export default function ApplicationsShow({
    organization,
    application,
    environments,
    can_update,
    can_archive,
    can_restore,
    can_manage_environments,
}: ShowProps) {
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

    const archive = () => {
        if (window.confirm(`Archive ${application.name}?`)) {
            router.delete(`/applications/${application.id}`);
        }
    };

    const restore = () => {
        router.post(`/applications/${application.id}/restore`);
    };

    const isArchived = application.status === 'archived';

    return (
        <AppLayout title={application.name} description={`${repositoryName(application)} · ${application.slug}`}>
            <Head title={application.name} />

            <div className="space-y-8">
                <section className="rounded-xl border border-slate-200 bg-white p-6">
                    <div className="flex flex-wrap items-center justify-between gap-4">
                        <div>
                            <p className="text-sm text-slate-600">Repository</p>
                            <p className="mt-1 font-medium text-slate-900">{repositoryName(application)}</p>
                        </div>
                        <div className="text-right text-sm text-slate-600">
                            <p>{application.status}</p>
                            <Link
                                href={`/organizations/${organization.slug}/applications`}
                                className="mt-1 inline-block text-slate-700 hover:underline"
                            >
                                All applications
                            </Link>
                        </div>
                    </div>

                    <div className="mt-4 flex flex-wrap gap-3">
                        {can_archive && !isArchived && (
                            <button type="button" className="text-sm font-medium text-red-600 hover:underline" onClick={archive}>
                                Archive application
                            </button>
                        )}

                        {can_restore && isArchived && (
                            <button type="button" className="text-sm font-medium text-slate-700 hover:underline" onClick={restore}>
                                Restore application
                            </button>
                        )}
                    </div>
                </section>

                <section className="rounded-xl border border-slate-200 bg-white p-6">
                    <div className="flex flex-wrap items-center justify-between gap-4">
                        <h2 className="text-base font-semibold text-slate-900">Environments</h2>
                        <div className="flex flex-wrap gap-3">
                            <Link
                                href={`/applications/${application.id}/deployments`}
                                className="text-sm font-medium text-slate-700 hover:underline"
                            >
                                Deployments
                            </Link>
                            {can_manage_environments && (
                                <Link
                                    href={`/applications/${application.id}/environments`}
                                    className="text-sm font-medium text-slate-700 hover:underline"
                                >
                                    Manage environments
                                </Link>
                            )}
                        </div>
                    </div>

                    {environments.length === 0 ? (
                        <p className="mt-4 text-sm text-slate-600">
                            No environments yet.{' '}
                            {can_manage_environments
                                ? 'Create one to configure a branch and public host.'
                                : 'A developer or admin can create one.'}
                        </p>
                    ) : (
                        <div className="mt-4">
                            <DataTable
                                caption="Environments"
                                headings={['Name', 'Branch', 'Auto-deploy', 'Status', 'Public host']}
                            >
                                {environments.map((environment) => (
                                    <tr key={environment.id} className="border-b border-slate-100 last:border-none">
                                        <td className="py-2 pr-4">
                                            <Link
                                                href={`/environments/${environment.id}`}
                                                className="font-medium text-slate-900 hover:underline"
                                            >
                                                {environment.name}
                                            </Link>
                                        </td>
                                        <td className="py-2 pr-4 text-slate-600">{environment.branch}</td>
                                        <td className="py-2 pr-4 text-slate-600">{environment.is_auto_deploy ? 'On' : 'Off'}</td>
                                        <td className="py-2 pr-4 text-slate-600">{environment.status}</td>
                                        <td className="py-2 text-slate-600">{environment.public_host ?? '—'}</td>
                                    </tr>
                                ))}
                            </DataTable>
                        </div>
                    )}
                </section>

                {can_update && !isArchived ? (
                    <section className="rounded-xl border border-slate-200 bg-white p-6">
                        <h2 className="text-base font-semibold text-slate-900">Settings</h2>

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

                            <FormField label="Health check path" htmlFor="app-health-check-path" error={form.errors.health_check_path}>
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

                            <div className="sm:col-start-2">
                                <PrimaryButton type="submit" disabled={form.processing}>
                                    Save changes
                                </PrimaryButton>
                            </div>
                        </form>
                    </section>
                ) : (
                    <section className="rounded-xl border border-slate-200 bg-white p-6">
                        <h2 className="text-base font-semibold text-slate-900">Settings</h2>
                        <p className="mt-4 text-sm text-slate-600">
                            {isArchived
                                ? 'Restore this application before editing it.'
                                : 'You have read-only access to this application.'}
                        </p>
                    </section>
                )}
            </div>
        </AppLayout>
    );
}
