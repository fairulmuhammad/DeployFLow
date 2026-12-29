import { useEffect, useRef, useState } from 'react';
import { Head, useForm } from '@inertiajs/react';
import Button from '../../Components/Button';
import DataTable from '../../Components/DataTable';
import Dialog from '../../Components/Dialog';
import SelectInput from '../../Components/SelectInput';
import AppLayout from '../../Layouts/AppLayout';
import { formatAbsoluteDate, relativeTime } from '../../lib/dates';
import { humanizeIdentifier } from '../../lib/deployments';
import { cardClass, cardPaddingClass, tableCellClass, tableRowClass } from '../../lib/ui';
import type { MemberRole } from '../../types';

interface MembersProps {
    organization: {
        id: string;
        slug: string;
        name: string;
        role: MemberRole | null;
    };
    members: {
        id: string;
        name: string | null;
        email: string | null;
        role: MemberRole;
        is_owner: boolean;
        can_manage?: boolean;
        created_at: string | null;
    }[];
}

export default function Members({ organization, members }: MembersProps) {
    const canManage = organization.role === 'owner' || organization.role === 'admin';

    return (
        <AppLayout
            title={`Members · ${organization.name}`}
            description={`${members.length} member${members.length === 1 ? '' : 's'}`}
            breadcrumbs={[
                { label: 'Organizations', href: '/organizations' },
                { label: organization.name, href: `/organizations/${organization.slug}` },
                { label: 'Members' },
            ]}
        >
            <Head title={`Members · ${organization.name}`} />

            <section className={`${cardClass} ${cardPaddingClass}`}>
                <DataTable caption={`Members of ${organization.name}`} headings={['Name', 'Email', 'Role', 'Joined']}>
                    {members.map((member) => (
                        <MemberRow
                            key={member.id}
                            member={member}
                            organizationSlug={organization.slug}
                            canManage={canManage}
                        />
                    ))}
                </DataTable>
            </section>
        </AppLayout>
    );
}

function MemberRow({
    member,
    organizationSlug,
    canManage,
}: {
    member: MembersProps['members'][number];
    organizationSlug: string;
    canManage: boolean;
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

    const ROLE_OPTIONS: MemberRole[] = ['admin', 'developer', 'viewer'];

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
                                aria-describedby={roleForm.errors.role ? `member-role-error-${member.id}` : undefined}
                                onChange={(event) => changeRole(event.target.value as MemberRole)}
                            >
                                {ROLE_OPTIONS.map((option) => (
                                    <option key={option} value={option}>
                                        {humanizeIdentifier(option)}
                                    </option>
                                ))}
                            </SelectInput>
                            {roleForm.errors.role && (
                                <p
                                    id={`member-role-error-${member.id}`}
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
