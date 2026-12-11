import type { FormEvent } from 'react';
import { Head, Link, useForm } from '@inertiajs/react';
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

interface IndexProps {
    organization: OrganizationSummary;
    application: ApplicationSummary;
    environments: EnvironmentSummary[];
    can_manage: boolean;
}

export default function EnvironmentsIndex({ organization, application, environments, can_manage }: IndexProps) {
    const form = useForm({
        name: '',
        branch: application.repository.default_branch ?? 'main',
        is_auto_deploy: false,
        public_host: '',
        health_check_path: application.health_check_path as string | null,
        health_check_port: application.health_check_port,
    });

    const submit = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();

        form.post(`/applications/${application.id}/environments`, {
            preserveScroll: true,
            onSuccess: () => form.reset('name', 'public_host'),
        });
    };

    return (
        <AppLayout
            title="Environments"
            description={`${application.name} — one branch, one public host per environment.`}
        >
            <Head title={`${application.name} environments`} />

            <div className="space-y-8">
                <section className="rounded-xl border border-slate-200 bg-white p-6">
                    <div className="flex flex-wrap items-center justify-between gap-4">
                        <div>
                            <h2 className="text-base font-semibold text-slate-900">Environments</h2>
                            <p className="mt-1 text-sm text-slate-600">{application.name}</p>
                        </div>
                        <Link
                            href={`/applications/${application.id}`}
                            className="text-sm font-medium text-slate-700 hover:underline"
                        >
                            Back to application
                        </Link>
                    </div>

                    {environments.length === 0 ? (
                        <p className="mt-4 text-sm text-slate-600">
                            No environments yet. Create one to configure a branch and public host.
                        </p>
                    ) : (
                        <div className="mt-4">
                            <DataTable
                                caption="Environments"
                                headings={['Name', 'Branch', 'Auto-deploy', 'Strategy', 'Status', 'Public host']}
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
                                        <td className="py-2 pr-4 text-slate-600">
                                            {environment.is_auto_deploy ? 'On' : 'Off'}
                                        </td>
                                        <td className="py-2 pr-4 text-slate-600">{environment.deployment_strategy}</td>
                                        <td className="py-2 pr-4 text-slate-600">{environment.status}</td>
                                        <td className="py-2 text-slate-600">{environment.public_host ?? '—'}</td>
                                    </tr>
                                ))}
                            </DataTable>
                        </div>
                    )}
                </section>

                {can_manage ? (
                    <section className="rounded-xl border border-slate-200 bg-white p-6">
                        <h2 className="text-base font-semibold text-slate-900">New environment</h2>

                        <form onSubmit={submit} className="mt-4 grid grid-cols-1 gap-4 sm:grid-cols-2">
                            <FormField
                                label="Name"
                                htmlFor="environment-name"
                                error={form.errors.name}
                                help="Lowercase letters, numbers, and dashes; unique per application."
                            >
                                <TextInput
                                    id="environment-name"
                                    value={form.data.name}
                                    onChange={(event) => form.setData('name', event.target.value)}
                                    required
                                    maxLength={40}
                                    pattern="[a-z][a-z0-9-]*"
                                />
                            </FormField>

                            <FormField label="Branch" htmlFor="environment-branch" error={form.errors.branch}>
                                <TextInput
                                    id="environment-branch"
                                    value={form.data.branch}
                                    onChange={(event) => form.setData('branch', event.target.value)}
                                    required
                                    maxLength={255}
                                />
                            </FormField>

                            <FormField
                                label="Public host"
                                htmlFor="environment-public-host"
                                error={form.errors.public_host}
                                help="Leave blank to derive it from the environment and application slug."
                            >
                                <TextInput
                                    id="environment-public-host"
                                    value={form.data.public_host}
                                    onChange={(event) => form.setData('public_host', event.target.value)}
                                    maxLength={255}
                                />
                            </FormField>

                            <FormField
                                label="Health check path"
                                htmlFor="environment-health-check-path"
                                error={form.errors.health_check_path}
                                help="Leave blank to inherit the application setting."
                            >
                                <TextInput
                                    id="environment-health-check-path"
                                    value={form.data.health_check_path ?? ''}
                                    onChange={(event) =>
                                        form.setData('health_check_path', event.target.value === '' ? null : event.target.value)
                                    }
                                    maxLength={255}
                                />
                            </FormField>

                            <FormField
                                label="Health check port"
                                htmlFor="environment-health-check-port"
                                error={form.errors.health_check_port}
                                help="Leave blank to use the container port."
                            >
                                <TextInput
                                    id="environment-health-check-port"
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

                            <label className="flex items-center gap-2 text-sm text-slate-700">
                                <input
                                    type="checkbox"
                                    checked={form.data.is_auto_deploy}
                                    onChange={(event) => form.setData('is_auto_deploy', event.target.checked)}
                                />
                                Deploy automatically when the branch moves
                            </label>

                            <div className="sm:col-start-2">
                                <PrimaryButton type="submit" disabled={form.processing}>
                                    Create environment
                                </PrimaryButton>
                            </div>
                        </form>
                    </section>
                ) : (
                    <section className="rounded-xl border border-slate-200 bg-white p-6">
                        <p className="text-sm text-slate-600">
                            {application.status === 'archived'
                                ? 'Restore this application before adding environments.'
                                : 'A developer or admin can create environments.'}
                        </p>
                    </section>
                )}

                <p className="text-sm text-slate-500">
                    Organization: {organization.name}
                </p>
            </div>
        </AppLayout>
    );
}
