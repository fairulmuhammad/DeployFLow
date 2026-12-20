import type { ReactNode } from 'react';
import { Link, usePage } from '@inertiajs/react';
import Alert from '../Components/Alert';
import type { OrganizationSummary, SharedProps } from '../types';

interface AppLayoutProps {
    title: string;
    description?: string;
    children: ReactNode;
}

export default function AppLayout({ title, description, children }: AppLayoutProps) {
    const { auth, status, error, organizations, notificationUnreadCount } = usePage<SharedProps>().props;
    const unreadCount = notificationUnreadCount ?? 0;

    return (
        <div className="min-h-full">
            <header className="border-b border-slate-200 bg-white">
                <div className="mx-auto flex max-w-5xl items-center justify-between gap-4 px-6 py-3">
                    <div className="flex items-center gap-6">
                        <Link href="/" className="text-sm font-semibold tracking-tight text-slate-900">
                            DeployFlow
                        </Link>

                        <OrganizationSwitcher organizations={organizations} />

                        {auth.user && (
                            <nav aria-label="Main">
                                <Link
                                    href="/organizations"
                                    className="text-sm text-slate-600 hover:text-slate-900"
                                >
                                    Organizations
                                </Link>
                            </nav>
                        )}
                    </div>

                    {auth.user && (
                        <div className="flex items-center gap-4">
                            <Link
                                href="/notifications"
                                aria-label={unreadCount > 0 ? `Notifications, ${unreadCount} unread` : 'Notifications'}
                                className="relative inline-flex items-center rounded-md text-slate-600 hover:text-slate-900 focus:outline-none focus-visible:ring-2 focus-visible:ring-slate-900 focus-visible:ring-offset-2"
                            >
                                <svg
                                    aria-hidden="true"
                                    className="h-5 w-5"
                                    fill="none"
                                    viewBox="0 0 24 24"
                                    stroke="currentColor"
                                    strokeWidth={1.8}
                                >
                                    <path
                                        strokeLinecap="round"
                                        strokeLinejoin="round"
                                        d="M14.857 17.082a23.848 23.848 0 0 0 5.454-1.31A8.967 8.967 0 0 1 18 9.75V9A6 6 0 0 0 6 9v.75a8.967 8.967 0 0 1-2.312 6.022c1.733.64 3.56 1.085 5.455 1.31m5.714 0a24.255 24.255 0 0 1-5.714 0m5.714 0a3 3 0 1 1-5.714 0"
                                    />
                                </svg>
                                {unreadCount > 0 && (
                                    <span
                                        aria-hidden="true"
                                        className="absolute -top-1.5 -right-2 inline-flex min-w-4 items-center justify-center rounded-full bg-red-600 px-1 py-px text-[10px] leading-tight font-semibold text-white"
                                    >
                                        {unreadCount > 99 ? '99+' : unreadCount}
                                    </span>
                                )}
                            </Link>

                            <Link
                                href="/settings/profile"
                                className="hidden text-sm text-slate-600 hover:text-slate-900 sm:inline"
                            >
                                Profile
                            </Link>

                            <Link
                                href="/logout"
                                method="post"
                                as="button"
                                className="text-sm font-medium text-slate-600 hover:text-slate-900"
                            >
                                Log out
                            </Link>
                        </div>
                    )}
                </div>
            </header>

            <main className="mx-auto max-w-5xl px-6 py-10">
                <div className="mb-6">
                    <h1 className="text-2xl font-semibold tracking-tight text-slate-900">{title}</h1>

                    {description && <p className="mt-1 text-sm text-slate-600">{description}</p>}
                </div>

                {status && (
                    <div className="mb-6">
                        <Alert>{status}</Alert>
                    </div>
                )}

                {error && (
                    <div className="mb-6">
                        <Alert>{error}</Alert>
                    </div>
                )}

                {children}
            </main>
        </div>
    );
}

function OrganizationSwitcher({ organizations }: { organizations: OrganizationSummary[] }) {
    if (organizations.length === 0) {
        return null;
    }

    return (
        <select
            aria-label="Active organization"
            className="rounded-md border border-slate-300 bg-white px-2 py-1 text-sm text-slate-900"
            defaultValue=""
            onChange={(event) => {
                if (event.target.value !== '') {
                    window.location.href = `/organizations/${event.target.value}`;
                }
            }}
        >
            <option value="" disabled>
                Organization
            </option>

            {organizations.map((organization) => (
                <option key={organization.id} value={organization.slug}>
                    {organization.name}
                </option>
            ))}
        </select>
    );
}
