import type { FormEvent } from 'react';
import { useState } from 'react';
import { Head, Link, router, useForm } from '@inertiajs/react';
import DataTable from '../../Components/DataTable';
import FormField from '../../Components/FormField';
import PrimaryButton from '../../Components/PrimaryButton';
import TextInput from '../../Components/TextInput';
import AppLayout from '../../Layouts/AppLayout';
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

export default function ApplicationsIndex({ organization, applications, repositories, can_create }: IndexProps) {
    const [slugTouched, setSlugTouched] = useState(false);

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

    const archive = (application: ApplicationSummary) => {
        if (window.confirm(`Archive ${application.name}?`)) {
            router.delete(`/applications/${application.id}`, { preserveScroll: true });
        }
    };

    const restore = (application: ApplicationSummary) => {
        router.post(`/applications/${application.id}/restore`, {}, { preserveScroll: true });
    };

    return (
        <AppLayout
            title="Applications"
            description={`Deployable units for ${organization.name}. Bind repositories, build configuration, and health checks.`}
        >
            <Head title="Applications" />

            <div className="space-y-8">
                <section className="rounded-xl border border-slate-200 bg-white p-6">
                    <h2 className="text-base font-semibold text-slate-900">Active applications</h2>

                    {activeApplications.length === 0 ? (
                        <p className="mt-4 text-sm text-slate-600">
                            No active applications. Connect an available repository to create your first application.
                        </p>
                    ) : (
                        <div className="mt-4">
                            <DataTable caption="Active applications" headings={['Name', 'Repository', 'Environments', 'Status', 'Actions']}>
                                {activeApplications.map((application) => (
                                    <tr key={application.id} className="border-b border-slate-100 last:border-none">
                                        <td className="py-2 pr-4">
                                            <Link
                                                href={`/applications/${application.id}`}
                                                className="font-medium text-slate-900 hover:underline"
                                            >
                                                {application.name}
                                            </Link>
                                            <span className="ml-2 text-xs text-slate-500">{application.slug}</span>
                                        </td>
                                        <td className="py-2 pr-4 text-slate-600">{repositoryName(application)}</td>
                                        <td className="py-2 pr-4 text-slate-600">{application.environments_count}</td>
                                        <td className="py-2 pr-4 text-slate-600">{application.status}</td>
                                        <td className="py-2">
                                            {form.processing ? null : (
                                                <button
                                                    type="button"
                                                    className="text-sm font-medium text-red-600 underline-offset-4 hover:underline"
                                                    onClick={() => archive(application)}
                                                >
                                                    Archive
                                                </button>
                                            )}
                                        </td>
                                    </tr>
                                ))}
                            </DataTable>
                        </div>
                    )}
                </section>

                {archivedApplications.length > 0 && (
                    <section className="rounded-xl border border-slate-200 bg-white p-6">
                        <h2 className="text-base font-semibold text-slate-900">Archived applications</h2>
                        <div className="mt-4">
                            <DataTable caption="Archived applications" headings={['Name', 'Repository', 'Environments', 'Actions']}>
                                {archivedApplications.map((application) => (
                                    <tr key={application.id} className="border-b border-slate-100 last:border-none">
                                        <td className="py-2 pr-4 font-medium text-slate-900">{application.name}</td>
                                        <td className="py-2 pr-4 text-slate-600">{repositoryName(application)}</td>
                                        <td className="py-2 pr-4 text-slate-600">{application.environments_count}</td>
                                        <td className="py-2">
                                            <button
                                                type="button"
                                                className="text-sm font-medium text-slate-700 underline-offset-4 hover:underline"
                                                onClick={() => restore(application)}
                                            >
                                                Restore
                                            </button>
                                        </td>
                                    </tr>
                                ))}
                            </DataTable>
                        </div>
                    </section>
                )}

                {can_create && (
                    <section className="rounded-xl border border-slate-200 bg-white p-6">
                        <h2 className="text-base font-semibold text-slate-900">New application</h2>

                        <form onSubmit={submit} className="mt-4 grid grid-cols-1 gap-4 sm:grid-cols-2">
                            <FormField label="Repository" htmlFor="application-repository" error={form.errors.repository_id}>
                                <select
                                    id="application-repository"
                                    className="block w-full rounded-md border border-slate-300 bg-white px-3 py-2 text-sm text-slate-900"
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
                                </select>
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
                                <FormField label="Description" htmlFor="application-description" error={form.errors.description}>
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

                            <div className="sm:col-start-2">
                                <PrimaryButton type="submit" disabled={form.processing || availableRepositories.length === 0}>
                                    Create application
                                </PrimaryButton>
                            </div>
                        </form>

                        {availableRepositories.length === 0 && (
                            <p className="mt-4 text-sm text-slate-600">
                                REPOSITORY_UNAVAILABLE — sync GitHub repositories or restore repository access.
                            </p>
                        )}
                    </section>
                )}
            </div>
        </AppLayout>
    );
}
