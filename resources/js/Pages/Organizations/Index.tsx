import type { FormEvent } from 'react';
import { Head, Link, useForm } from '@inertiajs/react';
import Button from '../../Components/Button';
import EmptyState from '../../Components/EmptyState';
import FormField from '../../Components/FormField';
import Icon from '../../Components/Icon';
import TextInput from '../../Components/TextInput';
import AppLayout from '../../Layouts/AppLayout';
import { humanizeIdentifier } from '../../lib/deployments';
import { cardClass, cardPaddingClass } from '../../lib/ui';
import type { OrganizationSummary } from '../../types';

interface IndexProps {
    organizations: OrganizationSummary[];
}

export default function OrganizationsIndex({ organizations }: IndexProps) {
    const createForm = useForm({
        name: '',
        slug: '',
    });

    const submit = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();

        createForm.post('/organizations', {
            onSuccess: () => createForm.reset('name', 'slug'),
        });
    };

    return (
        <AppLayout
            title="Organizations"
            description="Tenant boundaries. Every application, environment, and deployment lives inside one."
        >
            <Head title="Organizations" />

            <div className="space-y-6">
                <section className={`${cardClass} ${cardPaddingClass}`}>
                    <div className="flex flex-wrap items-center justify-between gap-3">
                        <h2 className="flex items-center gap-2 text-base font-semibold text-ink">
                            <Icon name="building" className="h-4 w-4 text-muted" />
                            Your organizations
                        </h2>
                        {organizations.length > 0 && (
                            <span className="rounded-full border border-default bg-surface-muted px-2.5 py-0.5 text-xs font-medium text-muted">
                                {organizations.length}
                            </span>
                        )}
                    </div>

                    {organizations.length === 0 ? (
                        <EmptyState
                            className="mt-4"
                            icon="building"
                            title="No organizations yet"
                            description="Create one to get started."
                        />
                    ) : (
                        <ul className="mt-4 divide-y divide-default">
                            {organizations.map((organization) => (
                                <li
                                    key={organization.id}
                                    className="flex flex-wrap items-center justify-between gap-3 py-3 first:pt-0 last:pb-0"
                                >
                                    <div className="min-w-0">
                                        <Link
                                            href={`/organizations/${organization.slug}`}
                                            className="text-sm font-semibold text-ink underline-offset-4 hover:text-accent hover:underline"
                                        >
                                            {organization.name}
                                        </Link>
                                        <p className="mt-0.5 flex flex-wrap items-center gap-2 text-xs text-subtle">
                                            <span className="font-mono">{organization.slug}</span>
                                            <span className="inline-flex rounded-full border border-default bg-surface-muted px-2 py-0.5 font-medium text-ink-soft">
                                                {humanizeIdentifier(organization.role ?? 'member')}
                                            </span>
                                        </p>
                                    </div>

                                    <Link
                                        href={`/organizations/${organization.slug}`}
                                        className="inline-flex items-center gap-1 rounded-lg px-2.5 py-1.5 text-sm font-medium text-accent underline-offset-4 hover:bg-accent-soft focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-focus focus-visible:ring-offset-2"
                                    >
                                        Open
                                        <Icon name="arrow-right" className="h-3.5 w-3.5" />
                                    </Link>
                                </li>
                            ))}
                        </ul>
                    )}
                </section>

                <section className={`${cardClass} ${cardPaddingClass}`}>
                    <h2 className="flex items-center gap-2 text-base font-semibold text-ink">
                        <Icon name="plus" className="h-4 w-4 text-muted" />
                        Create an organization
                    </h2>

                    <form onSubmit={submit} className="mt-4 grid grid-cols-1 gap-4 sm:grid-cols-2">
                        <FormField label="Name" htmlFor="new-org-name" error={createForm.errors.name}>
                            <TextInput
                                id="new-org-name"
                                type="text"
                                name="name"
                                value={createForm.data.name}
                                required
                                maxLength={120}
                                onChange={(event) => createForm.setData('name', event.target.value)}
                            />
                        </FormField>

                        <FormField
                            label="Slug (optional)"
                            htmlFor="new-org-slug"
                            error={createForm.errors.slug}
                            help="Lowercase letters, numbers, and dashes. Defaults to the name."
                        >
                            <TextInput
                                id="new-org-slug"
                                type="text"
                                name="slug"
                                value={createForm.data.slug}
                                maxLength={80}
                                onChange={(event) => createForm.setData('slug', event.target.value)}
                            />
                        </FormField>

                        <div className="flex items-center justify-end sm:col-start-2">
                            <Button type="submit" disabled={createForm.processing}>
                                {createForm.processing ? 'Creating…' : 'Create organization'}
                            </Button>
                        </div>
                    </form>
                </section>
            </div>
        </AppLayout>
    );
}
