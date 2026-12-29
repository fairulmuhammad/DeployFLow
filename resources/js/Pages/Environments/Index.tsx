import type { FormEvent } from 'react';
import { Head, Link, useForm } from '@inertiajs/react';
import Button from '../../Components/Button';
import DataTable from '../../Components/DataTable';
import EmptyState from '../../Components/EmptyState';
import FormField from '../../Components/FormField';
import Icon from '../../Components/Icon';
import StatusBadge from '../../Components/StatusBadge';
import TextInput from '../../Components/TextInput';
import AppLayout from '../../Layouts/AppLayout';
import { humanizeIdentifier } from '../../lib/deployments';
import { cardClass, cardPaddingClass, tableCellClass, tableRowClass } from '../../lib/ui';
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
            breadcrumbs={[
                { label: 'Applications', href: `/organizations/${organization.slug}/applications` },
                { label: application.name, href: `/applications/${application.id}` },
                { label: 'Environments' },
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
            <Head title={`${application.name} environments`} />

            <div className="space-y-6">
                <section className={`${cardClass} ${cardPaddingClass}`}>
                    <div className="flex flex-wrap items-center justify-between gap-3">
                        <h2 className="flex items-center gap-2 text-base font-semibold text-ink">
                            <Icon name="layers" className="h-4 w-4 text-muted" />
                            Environments
                        </h2>
                        <span className="rounded-full border border-default bg-surface-muted px-2.5 py-0.5 text-xs font-medium text-muted">
                            {application.name}
                        </span>
                    </div>

                    {environments.length === 0 ? (
                        <EmptyState
                            className="mt-4"
                            icon="layers"
                            title="No environments yet"
                            description="Create one to configure a branch and public host."
                        />
                    ) : (
                        <div className="mt-4">
                            <DataTable
                                caption="Environments"
                                headings={['Name', 'Branch', 'Auto-deploy', 'Strategy', 'Status', 'Public host']}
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
                                        <td className={`${tableCellClass} text-muted`} data-label="Strategy">
                                            {humanizeIdentifier(environment.deployment_strategy)}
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

                {can_manage ? (
                    <section className={`${cardClass} ${cardPaddingClass}`}>
                        <h2 className="flex items-center gap-2 text-base font-semibold text-ink">
                            <Icon name="plus" className="h-4 w-4 text-muted" />
                            New environment
                        </h2>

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
                                        form.setData(
                                            'health_check_path',
                                            event.target.value === '' ? null : event.target.value,
                                        )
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

                            <div className="flex items-end sm:col-span-2">
                                <label className="flex items-center gap-2 text-sm font-medium text-ink-soft">
                                    <input
                                        type="checkbox"
                                        className="h-4 w-4 rounded border-strong accent-accent"
                                        checked={form.data.is_auto_deploy}
                                        onChange={(event) => form.setData('is_auto_deploy', event.target.checked)}
                                    />
                                    Deploy automatically when the branch moves
                                </label>
                            </div>

                            <div className="flex items-center justify-end sm:col-span-2">
                                <Button type="submit" disabled={form.processing}>
                                    {form.processing ? 'Creating…' : 'Create environment'}
                                </Button>
                            </div>
                        </form>
                    </section>
                ) : (
                    <section className={`${cardClass} ${cardPaddingClass}`}>
                        <div className="flex items-start gap-3">
                            <Icon name="lock" className="mt-0.5 h-4 w-4 shrink-0 text-muted" />
                            <p className="text-sm text-muted">
                                {application.status === 'archived'
                                    ? 'Restore this application before adding environments.'
                                    : 'A developer or admin can create environments.'}
                            </p>
                        </div>
                    </section>
                )}

                <p className="text-sm text-subtle">Organization: {organization.name}</p>
            </div>
        </AppLayout>
    );
}
