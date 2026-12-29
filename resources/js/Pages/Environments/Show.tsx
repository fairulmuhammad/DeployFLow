import { useEffect, useState, type FormEvent } from 'react';
import { Head, Link, router, useForm } from '@inertiajs/react';
import Alert from '../../Components/Alert';
import Button from '../../Components/Button';
import CopyField from '../../Components/CopyField';
import DangerDialog from '../../Components/DangerDialog';
import DataTable from '../../Components/DataTable';
import DeployDialog from '../../Components/DeployDialog';
import FormField from '../../Components/FormField';
import Icon from '../../Components/Icon';
import SelectInput from '../../Components/SelectInput';
import StatusBadge from '../../Components/StatusBadge';
import TextInput from '../../Components/TextInput';
import AppLayout from '../../Layouts/AppLayout';
import { formatAbsoluteDate, relativeTime } from '../../lib/dates';
import { cardClass, cardPaddingClass, tableCellClass, tableRowClass } from '../../lib/ui';
import type { ApplicationSummary, EnvironmentSummary, EnvironmentVariableSummary, MemberRole } from '../../types';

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
    variables: EnvironmentVariableSummary[];
    can_update: boolean;
    can_manage_variables: boolean;
    can_deploy?: boolean;
}

type VariableFormName = 'add' | 'replace';

/**
 * Upsert payloads are indexed arrays, so the server validates `variables.0.<field>`.
 * Reads the indexed key first and falls back to the flat key.
 */
function fieldError(errors: Record<string, string | undefined>, field: string): string | undefined {
    return errors[`variables.0.${field}`] ?? errors[field];
}

function variableHeadings(canManage: boolean): string[] {
    return canManage ? ['Key', 'Secret', 'Updated', 'Actions'] : ['Key', 'Secret', 'Updated'];
}

export default function EnvironmentsShow({
    organization,
    application,
    environment,
    variables,
    can_update,
    can_manage_variables,
    can_deploy,
}: ShowProps) {
    // Server enforces the policy; the role check only hides the action from viewers.
    const showDeploy = can_deploy ?? organization.role !== 'viewer';
    const form = useForm({
        name: environment.name,
        branch: environment.branch,
        is_auto_deploy: environment.is_auto_deploy,
        status: environment.status,
        public_host: environment.public_host ?? '',
        health_check_path: environment.health_check_path ?? '',
        health_check_port: environment.health_check_port,
    });

    const addVariableForm = useForm({
        key: '',
        value: '',
        is_secret: true,
    });

    const replaceVariableForm = useForm({
        value: '',
        is_secret: true,
    });

    const [editingKey, setEditingKey] = useState<string | null>(null);
    const [activeVariableForm, setActiveVariableForm] = useState<VariableFormName | null>(null);
    const [deleteError, setDeleteError] = useState<string | null>(null);
    const [deleteTarget, setDeleteTarget] = useState<EnvironmentVariableSummary | null>(null);
    const [deleting, setDeleting] = useState(false);

    const editingVariable =
        editingKey === null ? null : (variables.find((variable) => variable.key === editingKey) ?? null);

    const headings = variableHeadings(can_manage_variables);

    // Errors come from one shared bag, so only the form that submitted may show them.
    const addVariableError = (field: string): string | undefined =>
        activeVariableForm === 'add' ? fieldError(addVariableForm.errors, field) : undefined;

    const replaceVariableError = (field: string): string | undefined =>
        activeVariableForm === 'replace' ? fieldError(replaceVariableForm.errors, field) : undefined;

    useEffect(() => {
        if (editingKey === null || variables.some((variable) => variable.key === editingKey)) {
            return;
        }

        // The row disappeared (deleted elsewhere): drop the editor and any typed plaintext.
        setEditingKey(null);
        setActiveVariableForm(null);
        replaceVariableForm.reset();
    }, [editingKey, variables, replaceVariableForm]);

    const clearReplaceState = () => {
        replaceVariableForm.reset();
        replaceVariableForm.clearErrors();
        setEditingKey(null);
        setActiveVariableForm(null);
    };

    const addVariable = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();

        setDeleteError(null);
        setActiveVariableForm('add');

        addVariableForm.transform((data) => ({ variables: [data] }));
        addVariableForm.put(`/environments/${environment.id}/variables`, {
            preserveScroll: true,
            onSuccess: () => {
                addVariableForm.reset();
                setActiveVariableForm(null);
            },
        });
    };

    const startReplace = (variable: EnvironmentVariableSummary) => {
        setDeleteError(null);
        setActiveVariableForm('replace');
        setEditingKey(variable.key);
        replaceVariableForm.setData({ value: '', is_secret: variable.is_secret });
        replaceVariableForm.clearErrors();
    };

    const replaceVariable = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();

        if (editingKey === null) {
            return;
        }

        const key = editingKey;

        setActiveVariableForm('replace');

        replaceVariableForm.transform((data) => ({
            variables: [{ key, value: data.value, is_secret: data.is_secret }],
        }));
        replaceVariableForm.put(`/environments/${environment.id}/variables`, {
            preserveScroll: true,
            onSuccess: () => clearReplaceState(),
        });
    };

    const confirmDeleteVariable = () => {
        if (deleteTarget === null) {
            return;
        }

        const variable = deleteTarget;

        setDeleting(true);
        setDeleteError(null);

        router.delete(`/environments/${environment.id}/variables/${encodeURIComponent(variable.key)}`, {
            preserveScroll: true,
            onSuccess: () => {
                if (editingKey === variable.key) {
                    clearReplaceState();
                }
            },
            onError: (errors) => {
                setDeleteError(fieldError(errors, 'key') ?? `${variable.key} could not be deleted. Try again.`);
            },
            onHttpException: () => {
                setDeleteError(`${variable.key} could not be deleted. Refresh the page and try again.`);

                // Suppress Inertia's raw error dialog; the message above is actionable.
                return false;
            },
            onFinish: () => {
                setDeleting(false);
                setDeleteTarget(null);
            },
        });
    };

    const submit = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();

        form.patch(`/environments/${environment.id}`, { preserveScroll: true });
    };

    return (
        <AppLayout
            title={environment.name}
            description={`${application.name} · ${environment.branch} · ${environment.deployment_strategy}`}
            breadcrumbs={[
                { label: 'Applications', href: `/organizations/${organization.slug}/applications` },
                { label: application.name, href: `/applications/${application.id}` },
                { label: 'Environments', href: `/applications/${application.id}/environments` },
                { label: environment.name },
            ]}
        >
            <Head title={`${environment.name} environment`} />

            <div className="space-y-6">
                <section className={`${cardClass} ${cardPaddingClass}`}>
                    <div className="flex flex-wrap items-start justify-between gap-4">
                        <div className="min-w-0">
                            <p className="text-xs font-semibold tracking-wide text-subtle uppercase">Public host</p>
                            <div className="mt-1.5 max-w-md">
                                {environment.public_host ? (
                                    <CopyField value={environment.public_host} copyLabel="public host" />
                                ) : (
                                    <p className="text-sm font-medium text-ink">—</p>
                                )}
                            </div>
                        </div>

                        <div className="flex flex-col items-start gap-2 sm:items-end">
                            <StatusBadge status={environment.status} />
                            <Link
                                href={`/applications/${application.id}/environments`}
                                className="inline-flex items-center gap-1.5 text-sm font-medium text-accent underline-offset-4 hover:underline"
                            >
                                <Icon name="arrow-left" className="h-3.5 w-3.5" />
                                All environments
                            </Link>
                        </div>
                    </div>

                    <dl className="mt-5 grid grid-cols-1 gap-4 border-t border-default pt-5 text-sm sm:grid-cols-3">
                        <div>
                            <dt className="text-xs font-semibold tracking-wide text-subtle uppercase">Application</dt>
                            <dd className="mt-1 font-medium text-ink">
                                <Link
                                    href={`/applications/${application.id}`}
                                    className="underline-offset-4 hover:text-accent hover:underline"
                                >
                                    {application.name}
                                </Link>
                            </dd>
                        </div>
                        <div>
                            <dt className="text-xs font-semibold tracking-wide text-subtle uppercase">Branch</dt>
                            <dd className="mt-1 font-mono text-xs font-medium text-ink">{environment.branch}</dd>
                        </div>
                        <div>
                            <dt className="text-xs font-semibold tracking-wide text-subtle uppercase">Auto-deploy</dt>
                            <dd className="mt-1 font-medium text-ink">
                                {environment.is_auto_deploy ? 'On' : 'Off'}
                            </dd>
                        </div>
                    </dl>

                    {environment.is_disabled && (
                        <Alert tone="warning" className="mt-4">
                            This environment is disabled. Deployments are blocked until it is active again.
                        </Alert>
                    )}
                </section>

                {showDeploy ? (
                    <DeployDialog
                        applicationId={application.id}
                        environmentId={environment.id}
                        environmentName={environment.name}
                        defaultBranch={environment.branch}
                        disabled={environment.is_disabled}
                        disabledReason={
                            environment.is_disabled
                                ? 'This environment is disabled. Deployments are blocked until it is active again.'
                                : undefined
                        }
                    />
                ) : (
                    <section className={`${cardClass} ${cardPaddingClass}`}>
                        <h2 className="flex items-center gap-2 text-base font-semibold text-ink">
                            <Icon name="rocket" className="h-4 w-4 text-muted" />
                            Deploy
                        </h2>
                        <p className="mt-3 text-sm text-muted">A developer or admin can deploy this environment.</p>
                    </section>
                )}

                {can_update ? (
                    <section className={`${cardClass} ${cardPaddingClass}`}>
                        <h2 className="flex items-center gap-2 text-base font-semibold text-ink">
                            <Icon name="settings" className="h-4 w-4 text-muted" />
                            Settings
                        </h2>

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
                                <SelectInput
                                    id="environment-status"
                                    value={form.data.status}
                                    onChange={(event) =>
                                        form.setData('status', event.target.value as EnvironmentSummary['status'])
                                    }
                                >
                                    <option value="active">Active</option>
                                    <option value="disabled">Disabled</option>
                                </SelectInput>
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

                            <div className="flex items-center sm:col-span-2">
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
                        <p className="mt-3 text-sm text-muted">You have read-only access to this environment.</p>
                    </section>
                )}

                <section className={`${cardClass} ${cardPaddingClass}`}>
                    <div className="flex flex-wrap items-start justify-between gap-4">
                        <div className="max-w-2xl">
                            <h2 className="flex items-center gap-2 text-base font-semibold text-ink">
                                <Icon name="key" className="h-4 w-4 text-muted" />
                                Variables
                            </h2>
                            <p className="mt-1.5 text-sm text-muted">
                                Runtime environment variables for this environment. Values are write-only and are never
                                returned or displayed.
                            </p>
                        </div>
                        <p className="max-w-xs text-xs leading-relaxed text-subtle">
                            Value changes are recorded in the audit trail without the value.
                        </p>
                    </div>

                    <div className="mt-4">
                        <DataTable caption={`Environment variables for ${environment.name}`} headings={headings}>
                            {variables.length === 0 ? (
                                <tr>
                                    <td colSpan={headings.length} className="px-4 py-6 text-center text-sm text-muted">
                                        No variables yet.
                                    </td>
                                </tr>
                            ) : (
                                variables.map((variable) => (
                                    <tr key={variable.key} className={`${tableRowClass} align-top`}>
                                        <td
                                            className={`${tableCellClass} font-mono text-xs font-medium text-ink`}
                                            data-label="Key"
                                        >
                                            {variable.key}
                                        </td>
                                        <td className={`${tableCellClass} text-muted`} data-label="Secret">
                                            <span className="inline-flex items-center gap-1.5 text-xs font-medium">
                                                {variable.is_secret && (
                                                    <Icon name="lock" className="h-3.5 w-3.5 text-subtle" />
                                                )}
                                                {variable.is_secret ? 'Secret' : 'Plain'}
                                            </span>
                                        </td>
                                        <td className={`${tableCellClass} text-xs text-muted`} data-label="Updated">
                                            {variable.updated_at ? (
                                                <time
                                                    dateTime={variable.updated_at}
                                                    title={formatAbsoluteDate(variable.updated_at)}
                                                >
                                                    {relativeTime(variable.updated_at)}
                                                </time>
                                            ) : (
                                                '—'
                                            )}
                                        </td>
                                        {can_manage_variables && (
                                            <td className={tableCellClass} data-label="Actions">
                                                <div className="flex flex-wrap items-center gap-1">
                                                    <Button
                                                        type="button"
                                                        variant="ghost"
                                                        size="sm"
                                                        onClick={() => startReplace(variable)}
                                                        aria-label={`Replace value for ${variable.key}`}
                                                    >
                                                        Replace value
                                                    </Button>
                                                    <Button
                                                        type="button"
                                                        variant="danger-ghost"
                                                        size="sm"
                                                        onClick={() => setDeleteTarget(variable)}
                                                        aria-label={`Delete ${variable.key}`}
                                                    >
                                                        Delete
                                                    </Button>
                                                </div>
                                            </td>
                                        )}
                                    </tr>
                                ))
                            )}
                        </DataTable>
                    </div>

                    {deleteError && (
                        <Alert tone="error" className="mt-3">
                            {deleteError}
                        </Alert>
                    )}

                    {!can_manage_variables && (
                        <p className="mt-4 text-sm text-muted">A developer or admin can add, replace, or delete variables.</p>
                    )}

                    {can_manage_variables && editingVariable !== null && (
                        <form
                            onSubmit={replaceVariable}
                            className="mt-6 rounded-xl border border-default bg-surface-muted p-4 sm:p-5"
                        >
                            <h3 className="text-sm font-semibold text-ink">
                                Replace value for <span className="font-mono">{editingVariable.key}</span>
                            </h3>

                            <div className="mt-3 grid grid-cols-1 gap-4 sm:grid-cols-2">
                                <FormField
                                    label="Replace value"
                                    htmlFor="replace-variable-value"
                                    error={replaceVariableError('value')}
                                    help="Write-only. The current value is never shown."
                                >
                                    <TextInput
                                        id="replace-variable-value"
                                        type="password"
                                        autoComplete="new-password"
                                        autoFocus
                                        placeholder="New value"
                                        spellCheck={false}
                                        value={replaceVariableForm.data.value}
                                        onChange={(event) => replaceVariableForm.setData('value', event.target.value)}
                                        required
                                    />
                                </FormField>

                                <label className="flex items-center gap-2 self-end pb-2 text-sm font-medium text-ink-soft">
                                    <input
                                        type="checkbox"
                                        className="h-4 w-4 rounded border-strong accent-accent"
                                        checked={replaceVariableForm.data.is_secret}
                                        onChange={(event) =>
                                            replaceVariableForm.setData('is_secret', event.target.checked)
                                        }
                                    />
                                    Mark as secret
                                </label>
                            </div>

                            <div className="mt-4 flex flex-wrap items-center gap-3">
                                <Button type="submit" disabled={replaceVariableForm.processing}>
                                    {replaceVariableForm.processing ? 'Saving…' : 'Save value'}
                                </Button>
                                <Button type="button" variant="ghost" onClick={clearReplaceState}>
                                    Cancel
                                </Button>
                            </div>
                        </form>
                    )}

                    {can_manage_variables && (
                        <form onSubmit={addVariable} className="mt-6 border-t border-default pt-5">
                            <h3 className="text-sm font-semibold text-ink">Add or update a variable</h3>

                            <div className="mt-3 grid grid-cols-1 gap-4 sm:grid-cols-3">
                                <FormField
                                    label="Key"
                                    htmlFor="variable-key"
                                    error={addVariableError('key')}
                                    help="Uppercase letters, digits, and underscores. Saving an existing key replaces its value."
                                >
                                    <TextInput
                                        id="variable-key"
                                        value={addVariableForm.data.key}
                                        onChange={(event) =>
                                            addVariableForm.setData('key', event.target.value.toUpperCase())
                                        }
                                        required
                                        maxLength={255}
                                        autoComplete="off"
                                        spellCheck={false}
                                        className="font-mono"
                                    />
                                </FormField>

                                <FormField
                                    label="Value"
                                    htmlFor="variable-value"
                                    error={addVariableError('value')}
                                    help="Write-only; existing values are never shown."
                                >
                                    <TextInput
                                        id="variable-value"
                                        type="password"
                                        autoComplete="new-password"
                                        placeholder="Write-only value"
                                        spellCheck={false}
                                        value={addVariableForm.data.value}
                                        onChange={(event) => addVariableForm.setData('value', event.target.value)}
                                        required
                                    />
                                </FormField>

                                <div className="flex flex-col justify-end gap-3">
                                    <label className="flex items-center gap-2 text-sm font-medium text-ink-soft">
                                        <input
                                            type="checkbox"
                                            className="h-4 w-4 rounded border-strong accent-accent"
                                            checked={addVariableForm.data.is_secret}
                                            onChange={(event) => addVariableForm.setData('is_secret', event.target.checked)}
                                        />
                                        Mark as secret
                                    </label>

                                    <Button type="submit" disabled={addVariableForm.processing}>
                                        {addVariableForm.processing ? 'Saving…' : 'Save variable'}
                                    </Button>
                                </div>
                            </div>
                        </form>
                    )}
                </section>

                <p className="text-sm text-subtle">Organization: {organization.name}</p>
            </div>

            <DangerDialog
                open={deleteTarget !== null}
                onClose={() => {
                    if (!deleting) {
                        setDeleteTarget(null);
                    }
                }}
                onConfirm={confirmDeleteVariable}
                title="Delete variable"
                description={
                    <>
                        Delete <span className="font-mono font-semibold text-ink">{deleteTarget?.key}</span>? Running
                        containers keep the old value until replaced.
                    </>
                }
                confirmLabel="Delete variable"
                confirmPhrase={deleteTarget?.key}
                processing={deleting}
            />
        </AppLayout>
    );
}
