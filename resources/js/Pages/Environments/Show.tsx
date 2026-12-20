import { useEffect, useState, type FormEvent } from 'react';
import { Head, Link, router, useForm } from '@inertiajs/react';
import DataTable from '../../Components/DataTable';
import DeployDialog from '../../Components/DeployDialog';
import FormField from '../../Components/FormField';
import PrimaryButton from '../../Components/PrimaryButton';
import TextInput from '../../Components/TextInput';
import AppLayout from '../../Layouts/AppLayout';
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

const absoluteDateFormatter = new Intl.DateTimeFormat(undefined, { dateStyle: 'medium', timeStyle: 'short' });

const relativeDateFormatter = new Intl.RelativeTimeFormat(undefined, { numeric: 'auto' });

const RELATIVE_UNITS: ReadonlyArray<readonly [Intl.RelativeTimeFormatUnit, number]> = [
    ['year', 365 * 24 * 60 * 60],
    ['month', 30 * 24 * 60 * 60],
    ['week', 7 * 24 * 60 * 60],
    ['day', 24 * 60 * 60],
    ['hour', 60 * 60],
    ['minute', 60],
];

function relativeTime(value: string): string {
    const seconds = Math.round((new Date(value).getTime() - Date.now()) / 1000);
    const [unit, size] =
        RELATIVE_UNITS.find(([, unitSeconds]) => Math.abs(seconds) >= unitSeconds) ?? (['second', 1] as const);

    return relativeDateFormatter.format(Math.round(seconds / size), unit);
}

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

    const deleteVariable = (variable: EnvironmentVariableSummary) => {
        if (!window.confirm(`Delete ${variable.key}? Running containers keep the old value until replaced.`)) {
            return;
        }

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
                    <section className="rounded-xl border border-slate-200 bg-white p-6">
                        <h2 className="text-base font-semibold text-slate-900">Deploy</h2>
                        <p className="mt-4 text-sm text-slate-600">
                            A developer or admin can deploy this environment.
                        </p>
                    </section>
                )}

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

                <section className="rounded-xl border border-slate-200 bg-white p-6">
                    <div className="flex flex-wrap items-start justify-between gap-4">
                        <div>
                            <h2 className="text-base font-semibold text-slate-900">Variables</h2>
                            <p className="mt-1 text-sm text-slate-600">
                                Runtime environment variables for this environment. Values are write-only and are never
                                returned or displayed.
                            </p>
                        </div>
                        <p className="max-w-xs text-sm text-slate-500">
                            Value changes are recorded in the audit trail without the value.
                        </p>
                    </div>

                    <div className="mt-4">
                        <DataTable caption={`Environment variables for ${environment.name}`} headings={headings}>
                            {variables.length === 0 ? (
                                <tr>
                                    <td colSpan={headings.length} className="py-4 text-slate-500">
                                        No variables yet.
                                    </td>
                                </tr>
                            ) : (
                                variables.map((variable) => (
                                    <tr key={variable.key} className="border-b border-slate-100 align-top last:border-none">
                                        <td className="py-2 pr-4 font-mono text-slate-900">{variable.key}</td>
                                        <td className="py-2 pr-4 text-slate-700">
                                            {variable.is_secret ? 'Secret' : 'Plain'}
                                        </td>
                                        <td className="py-2 pr-4 text-slate-600">
                                            {variable.updated_at ? (
                                                <time
                                                    dateTime={variable.updated_at}
                                                    title={absoluteDateFormatter.format(new Date(variable.updated_at))}
                                                >
                                                    {relativeTime(variable.updated_at)}
                                                </time>
                                            ) : (
                                                '—'
                                            )}
                                        </td>
                                        {can_manage_variables && (
                                            <td className="py-2">
                                                <div className="flex flex-wrap gap-3">
                                                    <button
                                                        type="button"
                                                        className="text-sm font-medium text-slate-700 underline-offset-4 hover:underline"
                                                        onClick={() => startReplace(variable)}
                                                    >
                                                        Replace value
                                                    </button>
                                                    <button
                                                        type="button"
                                                        className="text-sm font-medium text-red-600 underline-offset-4 hover:underline"
                                                        onClick={() => deleteVariable(variable)}
                                                    >
                                                        Delete
                                                    </button>
                                                </div>
                                            </td>
                                        )}
                                    </tr>
                                ))
                            )}
                        </DataTable>
                    </div>

                    {deleteError && (
                        <p role="alert" className="mt-3 text-sm text-red-600">
                            {deleteError}
                        </p>
                    )}

                    {!can_manage_variables && (
                        <p className="mt-4 text-sm text-slate-600">
                            A developer or admin can add, replace, or delete variables.
                        </p>
                    )}

                    {can_manage_variables && editingVariable !== null && (
                        <form
                            onSubmit={replaceVariable}
                            className="mt-6 rounded-lg border border-slate-200 bg-slate-50 p-4"
                        >
                            <h3 className="text-sm font-semibold text-slate-900">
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
                                        aria-invalid={replaceVariableError('value') !== undefined}
                                        aria-describedby={
                                            replaceVariableError('value') !== undefined
                                                ? 'replace-variable-value-error'
                                                : undefined
                                        }
                                        value={replaceVariableForm.data.value}
                                        onChange={(event) => replaceVariableForm.setData('value', event.target.value)}
                                        required
                                    />
                                </FormField>

                                <label className="flex items-center gap-2 self-end text-sm text-slate-700">
                                    <input
                                        type="checkbox"
                                        checked={replaceVariableForm.data.is_secret}
                                        onChange={(event) =>
                                            replaceVariableForm.setData('is_secret', event.target.checked)
                                        }
                                    />
                                    Mark as secret
                                </label>
                            </div>

                            <div className="mt-4 flex flex-wrap items-center gap-4">
                                <PrimaryButton type="submit" disabled={replaceVariableForm.processing}>
                                    Save value
                                </PrimaryButton>
                                <button
                                    type="button"
                                    className="text-sm font-medium text-slate-600 underline-offset-4 hover:underline"
                                    onClick={clearReplaceState}
                                >
                                    Cancel
                                </button>
                            </div>
                        </form>
                    )}

                    {can_manage_variables && (
                        <form onSubmit={addVariable} className="mt-6 border-t border-slate-200 pt-4">
                            <h3 className="text-sm font-semibold text-slate-900">Add or update a variable</h3>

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
                                        aria-invalid={addVariableError('key') !== undefined}
                                        aria-describedby={
                                            addVariableError('key') !== undefined ? 'variable-key-error' : undefined
                                        }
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
                                        aria-invalid={addVariableError('value') !== undefined}
                                        aria-describedby={
                                            addVariableError('value') !== undefined ? 'variable-value-error' : undefined
                                        }
                                        value={addVariableForm.data.value}
                                        onChange={(event) => addVariableForm.setData('value', event.target.value)}
                                        required
                                    />
                                </FormField>

                                <div className="flex flex-col justify-end gap-3">
                                    <label className="flex items-center gap-2 text-sm text-slate-700">
                                        <input
                                            type="checkbox"
                                            checked={addVariableForm.data.is_secret}
                                            onChange={(event) => addVariableForm.setData('is_secret', event.target.checked)}
                                        />
                                        Mark as secret
                                    </label>

                                    <PrimaryButton type="submit" disabled={addVariableForm.processing}>
                                        Save variable
                                    </PrimaryButton>
                                </div>
                            </div>
                        </form>
                    )}
                </section>

                <p className="text-sm text-slate-500">Organization: {organization.name}</p>
            </div>
        </AppLayout>
    );
}
