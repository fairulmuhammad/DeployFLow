import type { FormEvent } from 'react';
import { Head, Link, useForm } from '@inertiajs/react';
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
    environment: EnvironmentSummary;
    can_update: boolean;
}

export default function EnvironmentsShow({ organization, application, environment, can_update }: ShowProps) {
    const form = useForm({
        name: environment.name,
        branch: environment.branch,
        is_auto_deploy: environment.is_auto_deploy,
        status: environment.status,
        public_host: environment.public_host ?? '',
        health_check_path: environment.health_check_path ?? '',
        health_check_port: environment.health_check_port,
    });

    const submit = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();

        form.patch(`/environments/${environment.id}`, { preserveScroll: true });
    };

    return (
        <AppLayout
            title={environment.name}
            description={`${application.name} · ${environment.branch} · ${environment.deployment_strategy}`}
        >
            <Head title={`${environment.name} environment`} />

            <div className="space-y-8">
                <section className="rounded-xl border border-slate-200 bg-white p-6">
                    <div className="flex flex-wrap items-center justify-between gap-4">
                        <div>
                            <p className="text-sm text-slate-600">Public host</p>
                            <p className="mt-1 font-medium text-slate-900">{environment.public_host ?? '—'}</p>
                        </div>
                        <div className="text-right text-sm text-slate-600">
                            <p>{environment.status}</p>
                            <Link
                                href={`/applications/${application.id}/environments`}
                                className="mt-1 inline-block text-slate-700 hover:underline"
                            >
                                All environments
                            </Link>
                        </div>
                    </div>

                    <dl className="mt-4 grid grid-cols-1 gap-4 text-sm sm:grid-cols-3">
                        <div>
                            <dt className="text-slate-600">Application</dt>
                            <dd className="mt-1 font-medium text-slate-900">{application.name}</dd>
                        </div>
                        <div>
                            <dt className="text-slate-600">Branch</dt>
                            <dd className="mt-1 font-medium text-slate-900">{environment.branch}</dd>
                        </div>
                        <div>
                            <dt className="text-slate-600">Auto-deploy</dt>
                            <dd className="mt-1 font-medium text-slate-900">
                                {environment.is_auto_deploy ? 'On' : 'Off'}
                            </dd>
                        </div>
                    </dl>

                    {environment.is_disabled && (
                        <p className="mt-4 rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-800">
                            This environment is disabled. Deployments are blocked until it is active again.
                        </p>
                    )}
                </section>

                {can_update ? (
                    <section className="rounded-xl border border-slate-200 bg-white p-6">
                        <h2 className="text-base font-semibold text-slate-900">Settings</h2>

                        <form onSubmit={submit} className="mt-4 grid grid-cols-1 gap-4 sm:grid-cols-2">
                            <FormField label="Name" htmlFor="environment-name" error={form.errors.name}>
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
                                help="A lowercase DNS name under the configured base domain."
                            >
                                <TextInput
                                    id="environment-public-host"
                                    value={form.data.public_host}
                                    onChange={(event) => form.setData('public_host', event.target.value)}
                                    maxLength={255}
                                />
                            </FormField>

                            <FormField label="Status" htmlFor="environment-status" error={form.errors.status}>
                                <select
                                    id="environment-status"
                                    className="block w-full rounded-md border border-slate-300 bg-white px-3 py-2 text-sm text-slate-900"
                                    value={form.data.status}
                                    onChange={(event) =>
                                        form.setData('status', event.target.value as EnvironmentSummary['status'])
                                    }
                                >
                                    <option value="active">active</option>
                                    <option value="disabled">disabled</option>
                                </select>
                            </FormField>

                            <FormField
                                label="Health check path"
                                htmlFor="environment-health-check-path"
                                error={form.errors.health_check_path}
                                help="Leave blank to inherit the application setting."
                            >
                                <TextInput
                                    id="environment-health-check-path"
                                    value={form.data.health_check_path}
                                    onChange={(event) => form.setData('health_check_path', event.target.value)}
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
                                    Save changes
                                </PrimaryButton>
                            </div>
                        </form>
                    </section>
                ) : (
                    <section className="rounded-xl border border-slate-200 bg-white p-6">
                        <h2 className="text-base font-semibold text-slate-900">Settings</h2>
                        <p className="mt-4 text-sm text-slate-600">
                            You have read-only access to this environment.
                        </p>
                    </section>
                )}

                <p className="text-sm text-slate-500">Organization: {organization.name}</p>
            </div>
        </AppLayout>
    );
}
