import type { FormEvent } from 'react';
import { useEffect, useRef, useState } from 'react';
import { Head, Link, useForm } from '@inertiajs/react';
import Button from '../../Components/Button';
import DangerDialog from '../../Components/DangerDialog';
import DataTable from '../../Components/DataTable';
import Dialog from '../../Components/Dialog';
import FormField from '../../Components/FormField';
import Icon from '../../Components/Icon';
import SelectInput from '../../Components/SelectInput';
import TextInput from '../../Components/TextInput';
import AppLayout from '../../Layouts/AppLayout';
import { formatAbsoluteDate, relativeTime } from '../../lib/dates';
import { humanizeIdentifier } from '../../lib/deployments';
import { cardClass, cardPaddingClass, tableCellClass, tableRowClass } from '../../lib/ui';
import type { Invitation, Member, MemberRole, OrganizationDetail } from '../../types';

interface ShowProps {
    organization: OrganizationDetail;
    members: Member[];
    invitations: Invitation[];
    memberCount: number;
}

type PendingAction =
    | { kind: 'revoke'; invitation: Invitation }
    | { kind: 'remove'; member: Member }
    | { kind: 'archive' };

const ROLE_OPTIONS: MemberRole[] = ['admin', 'developer', 'viewer'];

function pendingPhrase(action: PendingAction | null, organizationName: string): string {
    if (action === null) {
        return '';
    }

    if (action.kind === 'archive') {
        return organizationName;
    }

    if (action.kind === 'revoke') {
        return action.invitation.email;
    }

    return action.member.email || action.member.name || 'this member';
}

export default function OrganizationShow({ organization, members, invitations }: ShowProps) {
    const [pending, setPending] = useState<PendingAction | null>(null);
    const [transferConfirmOpen, setTransferConfirmOpen] = useState(false);
    const [transferError, setTransferError] = useState<string | null>(null);
    const transferCancelRef = useRef<HTMLButtonElement>(null);

    const renameForm = useForm({
        name: organization.name,
    });

    const inviteForm = useForm({
        email: '',
        role: 'developer',
    });

    const transferForm = useForm({
        member_id: '',
    });

    const deleteForm = useForm({});

    const submitRename = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();

        renameForm.patch(`/organizations/${organization.slug}`, {
            preserveScroll: true,
        });
    };

    const submitInvite = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();

        inviteForm.post(`/organizations/${organization.slug}/invitations`, {
            preserveScroll: true,
            onSuccess: () => inviteForm.reset(),
        });
    };

    const transferTarget = members.find((member) => member.id === transferForm.data.member_id) ?? null;

    const requestTransfer = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();

        if (transferForm.data.member_id === '') {
            setTransferError('Select a member to become the new owner.');
            return;
        }

        setTransferError(null);
        setTransferConfirmOpen(true);
    };

    const confirmTransfer = () => {
        transferForm.post(`/organizations/${organization.slug}/transfer`, {
            preserveScroll: true,
            onSuccess: () => {
                transferForm.reset();
            },
            onFinish: () => {
                setTransferConfirmOpen(false);
            },
        });
    };

    const confirmPending = () => {
        if (pending === null) {
            return;
        }

        const closeDialog = () => setPending(null);

        if (pending.kind === 'revoke') {
            deleteForm.delete(`/organizations/${organization.slug}/invitations/${pending.invitation.id}`, {
                preserveScroll: true,
                onFinish: closeDialog,
            });
            return;
        }

        if (pending.kind === 'remove') {
            deleteForm.delete(`/organizations/${organization.slug}/members/${pending.member.id}`, {
                preserveScroll: true,
                onFinish: closeDialog,
            });
            return;
        }

        deleteForm.delete(`/organizations/${organization.slug}`, {
            onFinish: closeDialog,
        });
    };

    const dialogCopy =
        pending === null
            ? null
            : pending.kind === 'revoke'
              ? {
                    title: 'Revoke invitation',
                    description: (
                        <>
                            Revoke the invitation for{' '}
                            <span className="font-semibold text-ink">{pending.invitation.email}</span>? The link in that
                            invitation stops working immediately.
                        </>
                    ),
                    confirmLabel: 'Revoke invitation',
                }
              : pending.kind === 'remove'
                ? {
                      title: 'Remove member',
                      description: (
                          <>
                              Remove{' '}
                              <span className="font-semibold text-ink">
                                  {pending.member.name ?? pending.member.email ?? 'this member'}
                              </span>{' '}
                              from <span className="font-semibold text-ink">{organization.name}</span>? They lose access
                              immediately.
                          </>
                      ),
                      confirmLabel: 'Remove member',
                  }
                : {
                      title: 'Archive organization',
                      description: (
                          <>
                              Archive <span className="font-semibold text-ink">{organization.name}</span>? This cannot
                              be undone in v1.
                          </>
                      ),
                      confirmLabel: 'Archive organization',
                  };

    const isOwner = organization.role === 'owner';
    const isAdmin = isOwner || organization.role === 'admin';

    return (
        <AppLayout
            title={organization.name}
            description={`Tenant boundary · ${organization.slug}`}
            breadcrumbs={[{ label: 'Organizations', href: '/organizations' }, { label: organization.name }]}
        >
            <Head title={organization.name} />

            <div className="space-y-6">
                <section className={`${cardClass} ${cardPaddingClass}`}>
                    <h2 className="flex items-center gap-2 text-base font-semibold text-ink">
                        <Icon name="building" className="h-4 w-4 text-muted" />
                        Organization
                    </h2>

                    {isAdmin ? (
                        <form onSubmit={submitRename} className="mt-4 grid grid-cols-1 items-start gap-4 sm:grid-cols-2">
                            <FormField label="Name" htmlFor="org-name" error={renameForm.errors.name}>
                                <TextInput
                                    id="org-name"
                                    type="text"
                                    value={renameForm.data.name}
                                    required
                                    maxLength={120}
                                    onChange={(event) => renameForm.setData('name', event.target.value)}
                                />
                            </FormField>

                            <div className="flex items-end sm:pt-6">
                                <Button type="submit" variant="secondary" disabled={renameForm.processing}>
                                    {renameForm.processing ? 'Renaming…' : 'Rename'}
                                </Button>
                            </div>
                        </form>
                    ) : (
                        <p className="mt-4 text-sm text-muted">{organization.name}</p>
                    )}

                    <p className="mt-4 text-xs text-subtle">
                        Created{' '}
                        {organization.created_at ? (
                            <time
                                dateTime={organization.created_at}
                                title={formatAbsoluteDate(organization.created_at)}
                            >
                                {relativeTime(organization.created_at)}
                            </time>
                        ) : (
                            '-'
                        )}
                    </p>

                    <div className="mt-4 flex flex-wrap items-center gap-4 border-t border-default pt-4">
                        <Link
                            href={`/organizations/${organization.slug}/repositories`}
                            className="inline-flex items-center gap-1.5 text-sm font-medium text-accent underline-offset-4 hover:underline"
                        >
                            <Icon name="git-branch" className="h-3.5 w-3.5" />
                            View repositories
                        </Link>
                        <Link
                            href={`/organizations/${organization.slug}/applications`}
                            className="inline-flex items-center gap-1.5 text-sm font-medium text-accent underline-offset-4 hover:underline"
                        >
                            <Icon name="layers" className="h-3.5 w-3.5" />
                            View applications
                        </Link>
                    </div>

                    {isOwner && (
                        <div className="mt-5 rounded-xl border border-danger-border bg-danger-surface/60 p-4">
                            <h3 className="text-sm font-semibold text-danger">Danger zone</h3>
                            <p className="mt-1 text-sm text-ink-soft">
                                Archiving blocks all work in this organization and cannot be undone in v1.
                            </p>

                            <Button
                                type="button"
                                variant="danger"
                                size="sm"
                                className="mt-3"
                                onClick={() => setPending({ kind: 'archive' })}
                            >
                                <Icon name="archive" className="h-4 w-4" />
                                Archive organization
                            </Button>
                        </div>
                    )}
                </section>

                <section className={`${cardClass} ${cardPaddingClass}`}>
                    <h2 className="flex items-center gap-2 text-base font-semibold text-ink">
                        <Icon name="users" className="h-4 w-4 text-muted" />
                        Members
                    </h2>

                    <div className="mt-4">
                        <DataTable caption="Organization members" headings={['Name', 'Email', 'Role', 'Joined', 'Actions']}>
                            {members.map((member) => (
                                <MemberRow
                                    key={member.id}
                                    member={member}
                                    organizationSlug={organization.slug}
                                    canManage={isAdmin}
                                    onRemove={() => setPending({ kind: 'remove', member })}
                                />
                            ))}
                        </DataTable>
                    </div>

                    {isAdmin && (
                        <form onSubmit={submitInvite} className="mt-6 border-t border-default pt-5">
                            <h3 className="text-sm font-semibold text-ink">Invite a member</h3>

                            <div className="mt-3 grid grid-cols-1 gap-4 sm:grid-cols-3">
                                <FormField label="Email" htmlFor="invite-email" error={inviteForm.errors.email}>
                                    <TextInput
                                        id="invite-email"
                                        type="email"
                                        value={inviteForm.data.email}
                                        required
                                        onChange={(event) => inviteForm.setData('email', event.target.value)}
                                    />
                                </FormField>

                                <FormField label="Role" htmlFor="invite-role" error={inviteForm.errors.role}>
                                    <SelectInput
                                        id="invite-role"
                                        value={inviteForm.data.role}
                                        onChange={(event) => inviteForm.setData('role', event.target.value)}
                                    >
                                        {ROLE_OPTIONS.map((role) => (
                                            <option key={role} value={role}>
                                                {humanizeIdentifier(role)}
                                            </option>
                                        ))}
                                    </SelectInput>
                                </FormField>

                                <div className="flex items-end">
                                    <Button type="submit" disabled={inviteForm.processing}>
                                        {inviteForm.processing ? 'Sending…' : 'Send invitation'}
                                    </Button>
                                </div>
                            </div>
                        </form>
                    )}
                </section>

                {invitations.length > 0 && (
                    <section className={`${cardClass} ${cardPaddingClass}`}>
                        <h2 className="flex items-center gap-2 text-base font-semibold text-ink">
                            <Icon name="clock" className="h-4 w-4 text-muted" />
                            Pending invitations
                        </h2>

                        <ul className="mt-4 divide-y divide-default">
                            {invitations.map((invitation) => (
                                <li
                                    key={invitation.id}
                                    className="flex flex-wrap items-center justify-between gap-3 py-3 first:pt-0 last:pb-0 text-sm"
                                >
                                    <div className="min-w-0">
                                        <span className="font-medium break-all text-ink">{invitation.email}</span>
                                        <span className="mt-1 flex flex-wrap items-center gap-2 text-xs text-subtle">
                                            <span className="inline-flex rounded-full border border-default bg-surface-muted px-2 py-0.5 font-medium text-ink-soft">
                                                {humanizeIdentifier(invitation.role)}
                                            </span>
                                            {invitation.created_at && (
                                                <span title={formatAbsoluteDate(invitation.created_at)}>
                                                    Invited {relativeTime(invitation.created_at)}
                                                </span>
                                            )}
                                            {invitation.expires_at && (
                                                <time
                                                    dateTime={invitation.expires_at}
                                                    title={formatAbsoluteDate(invitation.expires_at)}
                                                >
                                                    Expires {relativeTime(invitation.expires_at)}
                                                </time>
                                            )}
                                        </span>
                                    </div>

                                    {isAdmin && (
                                        <Button
                                            type="button"
                                            variant="danger-ghost"
                                            size="sm"
                                            onClick={() => setPending({ kind: 'revoke', invitation })}
                                            aria-label={`Revoke invitation for ${invitation.email}`}
                                        >
                                            Revoke
                                        </Button>
                                    )}
                                </li>
                            ))}
                        </ul>
                    </section>
                )}

                {isOwner && members.length > 1 && (
                    <section className="rounded-xl border border-warning-border bg-warning-surface p-5 shadow-xs sm:p-6">
                        <h2 className="flex items-center gap-2 text-base font-semibold text-warning">
                            <Icon name="alert-triangle" className="h-4 w-4" />
                            Transfer ownership
                        </h2>

                        <p className="mt-1.5 text-sm text-ink-soft">
                            The new owner gains full control; the current owner becomes an admin.
                        </p>

                        <form onSubmit={requestTransfer} className="mt-4 flex flex-wrap items-end gap-4">
                            <div className="w-full sm:w-64">
                                <FormField
                                    label="New owner"
                                    htmlFor="transfer-member"
                                    error={transferError ?? transferForm.errors.member_id}
                                >
                                    <SelectInput
                                        id="transfer-member"
                                        value={transferForm.data.member_id}
                                        onChange={(event) => {
                                            setTransferError(null);
                                            transferForm.setData('member_id', event.target.value);
                                        }}
                                    >
                                        <option value="" disabled>
                                            Select a member
                                        </option>

                                        {members
                                            .filter((member) => !member.is_owner)
                                            .map((member) => (
                                                <option key={member.id} value={member.id}>
                                                    {member.name ?? member.email}
                                                </option>
                                            ))}
                                    </SelectInput>
                                </FormField>
                            </div>

                            <Button type="submit" variant="secondary" disabled={transferForm.processing}>
                                {transferForm.processing ? 'Transferring…' : 'Transfer ownership'}
                            </Button>
                        </form>
                    </section>
                )}
            </div>

            <Dialog
                open={transferConfirmOpen}
                onClose={() => {
                    if (!transferForm.processing) {
                        setTransferConfirmOpen(false);
                    }
                }}
                title="Transfer ownership"
                description={
                    <>
                        Transfer ownership of{' '}
                        <span className="font-semibold text-ink">{organization.name}</span> to{' '}
                        <span className="font-semibold text-ink">
                            {transferTarget ? (transferTarget.name ?? transferTarget.email ?? 'this member') : 'this member'}
                        </span>
                        ? They gain full control of the organization and you become an admin.
                    </>
                }
                size="sm"
                dismissible={!transferForm.processing}
                initialFocus={() => transferCancelRef.current}
            >
                <div className="flex flex-wrap items-center justify-end gap-3">
                    <Button
                        ref={transferCancelRef}
                        type="button"
                        variant="secondary"
                        disabled={transferForm.processing}
                        onClick={() => setTransferConfirmOpen(false)}
                    >
                        Cancel
                    </Button>
                    <Button type="button" disabled={transferForm.processing} onClick={confirmTransfer}>
                        {transferForm.processing ? 'Transferring…' : 'Transfer ownership'}
                    </Button>
                </div>
            </Dialog>

            <DangerDialog
                open={pending !== null}
                onClose={() => {
                    if (!deleteForm.processing) {
                        setPending(null);
                    }
                }}
                onConfirm={confirmPending}
                title={dialogCopy?.title ?? ''}
                description={dialogCopy?.description}
                confirmLabel={dialogCopy?.confirmLabel ?? 'Confirm'}
                confirmPhrase={pendingPhrase(pending, organization.name)}
                processing={deleteForm.processing}
            />
        </AppLayout>
    );
}

function MemberRow({
    member,
    organizationSlug,
    canManage,
    onRemove,
}: {
    member: Member;
    organizationSlug: string;
    canManage: boolean;
    onRemove: () => void;
}) {
    const roleForm = useForm({
        role: member.role,
    });
    const [pendingRole, setPendingRole] = useState<MemberRole | null>(null);
    const cancelDialogRef = useRef<HTMLButtonElement>(null);
    const displayName = member.name ?? member.email ?? 'this member';

    // Keep the select in sync when the server-confirmed role changes (e.g. a refresh).
    useEffect(() => {
        roleForm.setData('role', member.role);
        setPendingRole(null);
    }, [member.role]);

    const patchRole = (role: MemberRole) => {
        roleForm.setData('role', role);
        roleForm.patch(`/organizations/${organizationSlug}/members/${member.id}`, {
            preserveScroll: true,
            onError: () => roleForm.setData('role', member.role),
        });
    };

    const changeRole = (role: MemberRole) => {
        roleForm.setData('role', role);

        if (member.role === 'admin' && role !== 'admin') {
            setPendingRole(role);
            return;
        }

        patchRole(role);
    };

    const cancelRoleChange = () => {
        setPendingRole(null);
        roleForm.setData('role', member.role);
    };

    const confirmRoleChange = () => {
        if (pendingRole === null) {
            return;
        }

        const role = pendingRole;
        setPendingRole(null);
        patchRole(role);
    };

    return (
        <>
            <tr className={tableRowClass}>
                <td className={`${tableCellClass} font-medium text-ink`} data-label="Name">
                    {member.name ?? '—'}
                    {member.is_owner && (
                        <span className="ml-2 inline-flex rounded-full border border-default bg-surface-muted px-2 py-0.5 text-xs font-medium text-muted">
                            Owner
                        </span>
                    )}
                </td>
                <td className={`${tableCellClass} text-muted`} data-label="Email">
                    {member.email ?? '—'}
                </td>
                <td className={tableCellClass} data-label="Role">
                    {canManage && !member.is_owner ? (
                        <>
                            <SelectInput
                                aria-label={`Role for ${member.name ?? member.email ?? 'member'}`}
                                className="min-w-32 text-xs"
                                value={roleForm.data.role}
                                disabled={roleForm.processing}
                                aria-invalid={roleForm.errors.role ? true : undefined}
                                aria-describedby={roleForm.errors.role ? `show-member-role-error-${member.id}` : undefined}
                                onChange={(event) => changeRole(event.target.value as MemberRole)}
                            >
                                {ROLE_OPTIONS.map((role) => (
                                    <option key={role} value={role}>
                                        {humanizeIdentifier(role)}
                                    </option>
                                ))}
                            </SelectInput>
                            {roleForm.errors.role && (
                                <p
                                    id={`show-member-role-error-${member.id}`}
                                    role="alert"
                                    className="mt-1.5 text-xs text-danger"
                                >
                                    {roleForm.errors.role}
                                </p>
                            )}
                        </>
                    ) : (
                        <span className="inline-flex rounded-full border border-default bg-surface-muted px-2.5 py-0.5 text-xs font-medium text-ink-soft">
                            {humanizeIdentifier(member.role)}
                        </span>
                    )}
                </td>
                <td className={`${tableCellClass} text-muted`} data-label="Joined">
                    <time dateTime={member.created_at ?? undefined} title={formatAbsoluteDate(member.created_at)}>
                        {relativeTime(member.created_at)}
                    </time>
                </td>
                <td className={`${tableCellClass} text-right`} data-label="Actions">
                    {canManage && !member.is_owner && (
                        <Button
                            type="button"
                            variant="danger-ghost"
                            size="sm"
                            onClick={onRemove}
                            aria-label={`Remove ${member.name ?? member.email ?? 'member'}`}
                        >
                            Remove
                        </Button>
                    )}
                </td>
            </tr>

            <Dialog
                open={pendingRole !== null}
                onClose={cancelRoleChange}
                title={`Change role for ${displayName}`}
                description={
                    <>
                        {displayName} will lose admin access to this organization and become{' '}
                        {pendingRole !== null ? humanizeIdentifier(pendingRole) : 'a member'}.
                    </>
                }
                size="sm"
                dismissible={!roleForm.processing}
                initialFocus={() => cancelDialogRef.current}
            >
                <div className="flex flex-wrap items-center justify-end gap-3">
                    <Button
                        ref={cancelDialogRef}
                        type="button"
                        variant="secondary"
                        disabled={roleForm.processing}
                        onClick={cancelRoleChange}
                    >
                        Cancel
                    </Button>
                    <Button type="button" disabled={roleForm.processing} onClick={confirmRoleChange}>
                        {roleForm.processing ? 'Changing…' : 'Change role'}
                    </Button>
                </div>
            </Dialog>
        </>
    );
}
