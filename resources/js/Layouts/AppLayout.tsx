import { useEffect, useRef, useState, type ReactNode } from 'react';
import { Link, usePage } from '@inertiajs/react';
import Alert from '../Components/Alert';
import Icon, { type IconName } from '../Components/Icon';
import PageHeader, { type Breadcrumb } from '../Components/PageHeader';
import { subscribeToasts } from '../lib/toast';
import { useFocusTrap } from '../lib/useFocusTrap';
import type { OrganizationSummary, SharedProps } from '../types';

interface AppLayoutProps {
    title: string;
    description?: string;
    breadcrumbs?: Breadcrumb[];
    actions?: ReactNode;
    children: ReactNode;
}

interface NavItem {
    key: string;
    label: string;
    href: string;
    icon: IconName;
    active: boolean;
    badge?: number;
}

const ICON_BUTTON_CLASS =
    'relative inline-flex h-9 w-9 items-center justify-center rounded-lg text-muted transition-colors hover:bg-neutral-surface hover:text-ink focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-focus focus-visible:ring-offset-2';

export default function AppLayout({ title, description, breadcrumbs, actions, children }: AppLayoutProps) {
    const page = usePage<SharedProps>();
    const { auth, status, error, organizations, notificationUnreadCount, organization } = page.props;
    const unreadCount = notificationUnreadCount ?? 0;
    const [drawerOpen, setDrawerOpen] = useState(false);
    const [toast, setToast] = useState<string | null>(null);
    const drawerRef = useRef<HTMLDivElement>(null);
    const drawerCloseRef = useRef<HTMLButtonElement>(null);

    useEffect(() => subscribeToasts(setToast), []);

    useEffect(() => {
        if (toast === null) {
            return;
        }

        const timer = window.setTimeout(() => setToast(null), 6000);

        return () => window.clearTimeout(timer);
    }, [toast]);

    const path = page.url.split('?')[0] ?? '/';
    const urlOrganizationMatch = /^\/organizations\/([^/]+)/.exec(path);
    const urlOrganizationSlug = urlOrganizationMatch?.[1] !== undefined ? decodeURIComponent(urlOrganizationMatch[1]) : null;
    const organizationSlug = organization?.slug ?? urlOrganizationSlug;
    const organizationFromList = organizationSlug
        ? organizations.find((candidate) => candidate.slug === organizationSlug)
        : undefined;
    const organizationName = organization?.name ?? organizationFromList?.name ?? null;
    const activeSwitcherSlug =
        organizationSlug !== null && organizations.some((candidate) => candidate.slug === organizationSlug)
            ? organizationSlug
            : '';

    useEffect(() => {
        setDrawerOpen(false);
    }, [path]);

    useEffect(() => {
        if (!drawerOpen) {
            return;
        }

        const desktop = window.matchMedia('(min-width: 1024px)');
        const closeAtDesktop = () => {
            if (desktop.matches) {
                setDrawerOpen(false);
            }
        };

        closeAtDesktop();
        desktop.addEventListener('change', closeAtDesktop);

        return () => desktop.removeEventListener('change', closeAtDesktop);
    }, [drawerOpen]);

    useFocusTrap(drawerOpen, drawerRef, {
        onEscape: () => setDrawerOpen(false),
        getInitialFocus: () => drawerCloseRef.current ?? drawerRef.current,
    });

    const orgBase = organizationSlug !== null ? `/organizations/${organizationSlug}` : null;
    const inApplicationArea = /^\/(applications|environments|deployments)(\/|$)/.test(path);

    const workspaceItems: NavItem[] = [
        {
            key: 'organizations',
            label: 'Organizations',
            href: '/organizations',
            icon: 'building',
            active: path === '/organizations',
        },
    ];

    if (orgBase !== null) {
        workspaceItems.push(
            {
                key: 'organization',
                label: 'Organization overview',
                href: orgBase,
                icon: 'shield',
                active: path === orgBase || path === `${orgBase}/`,
            },
            {
                key: 'applications',
                label: 'Applications',
                href: `${orgBase}/applications`,
                icon: 'layers',
                active:
                    path.startsWith(`${orgBase}/applications`) ||
                    inApplicationArea,
            },
            {
                key: 'repositories',
                label: 'Repositories',
                href: `${orgBase}/repositories`,
                icon: 'git-branch',
                active: path.startsWith(`${orgBase}/repositories`),
            },
            {
                key: 'members',
                label: 'Members',
                href: `${orgBase}/members`,
                icon: 'users',
                active: path.startsWith(`${orgBase}/members`),
            },
        );
    }

    const accountItems: NavItem[] = [
        {
            key: 'notifications',
            label: 'Notifications',
            href: '/notifications',
            icon: 'bell',
            active: path.startsWith('/notifications'),
            badge: unreadCount,
        },
        {
            key: 'profile',
            label: 'Profile',
            href: '/settings/profile',
            icon: 'user',
            active: path.startsWith('/settings/profile'),
        },
    ];

    const navProps = {
        workspace: workspaceItems,
        account: accountItems,
        organizationName,
        organizationSlug,
        onNavigate: () => setDrawerOpen(false),
    };

    return (
        <div className="flex min-h-screen flex-col">
            <a
                href="#main-content"
                className="sr-only focus:not-sr-only focus:fixed focus:top-3 focus:left-3 focus:z-[60] focus:rounded-lg focus:bg-surface focus:px-4 focus:py-2 focus:text-sm focus:font-semibold focus:text-ink focus:shadow-lg"
            >
                Skip to main content
            </a>

            <header className="sticky top-0 z-30 border-b border-default bg-surface/95 backdrop-blur">
                <div className="flex h-16 items-center gap-2 px-4 sm:gap-3 sm:px-6">
                    <button
                        type="button"
                        aria-label="Open navigation"
                        aria-haspopup="dialog"
                        aria-expanded={drawerOpen}
                        aria-controls={drawerOpen ? 'app-sidebar-mobile' : undefined}
                        onClick={() => setDrawerOpen(true)}
                        className={`${ICON_BUTTON_CLASS} lg:hidden`}
                    >
                        <Icon name="menu" className="h-5 w-5" />
                    </button>

                    <Link
                        href="/"
                        className="flex items-center gap-2 rounded-lg focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-focus focus-visible:ring-offset-2"
                    >
                        <span className="flex h-8 w-8 items-center justify-center rounded-lg bg-accent text-accent-contrast shadow-xs">
                            <Icon name="rocket" className="h-4 w-4" />
                        </span>
                        <span className="text-sm font-semibold tracking-tight text-ink">DeployFlow</span>
                    </Link>

                    <span aria-hidden="true" className="mx-1 hidden h-6 w-px bg-default sm:block" />

                    <div className="hidden min-w-0 sm:block">
                        <OrganizationSwitcher organizations={organizations} activeSlug={activeSwitcherSlug} />
                    </div>

                    {auth.user && (
                        <div className="ml-auto flex items-center gap-1 sm:gap-1.5">
                            <Link
                                href="/notifications"
                                aria-label={
                                    unreadCount > 0 ? `Notifications, ${unreadCount} unread` : 'Notifications'
                                }
                                className={ICON_BUTTON_CLASS}
                            >
                                <Icon name="bell" className="h-5 w-5" />
                                {unreadCount > 0 && (
                                    <span
                                        aria-hidden="true"
                                        className="absolute -top-0.5 -right-0.5 inline-flex min-w-4 items-center justify-center rounded-full border border-surface bg-danger px-1 py-px text-[11px] leading-tight font-semibold text-danger-contrast"
                                    >
                                        {unreadCount > 99 ? '99+' : unreadCount}
                                    </span>
                                )}
                            </Link>

                            <Link
                                href="/settings/profile"
                                className="inline-flex h-9 items-center gap-1.5 rounded-lg px-2 text-sm font-medium text-ink-soft transition-colors hover:bg-neutral-surface hover:text-ink focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-focus focus-visible:ring-offset-2"
                            >
                                <Icon name="user" className="h-4 w-4" />
                                <span className="hidden sm:inline">Profile</span>
                                <span className="sr-only sm:hidden">Profile</span>
                            </Link>

                            <Link
                                href="/logout"
                                method="post"
                                as="button"
                                className="inline-flex h-9 items-center gap-1.5 rounded-lg px-2 text-sm font-medium text-ink-soft transition-colors hover:bg-neutral-surface hover:text-ink focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-focus focus-visible:ring-offset-2"
                            >
                                <Icon name="log-out" className="h-4 w-4" />
                                <span className="hidden sm:inline">Log out</span>
                                <span className="sr-only sm:hidden">Log out</span>
                            </Link>
                        </div>
                    )}
                </div>

                {organizations.length > 0 && (
                    <div className="border-t border-default px-4 py-2 sm:hidden">
                        <OrganizationSwitcher
                            organizations={organizations}
                            activeSlug={activeSwitcherSlug}
                            fullWidth
                        />
                    </div>
                )}
            </header>

            <div className="flex flex-1">
                <aside
                    aria-label="Sidebar"
                    className="sticky top-16 hidden h-[calc(100vh-4rem)] w-64 shrink-0 flex-col border-r border-default bg-surface lg:flex"
                >
                    <SidebarContent {...navProps} />
                </aside>

                <main id="main-content" tabIndex={-1} className="min-w-0 flex-1 focus:outline-none">
                    <div className="mx-auto max-w-6xl px-4 py-8 sm:px-6 lg:px-8">
                        <PageHeader
                            title={title}
                            description={description}
                            breadcrumbs={breadcrumbs}
                            actions={actions}
                        />

                        {(status || error) && (
                            <div className="mb-6 space-y-3">
                                {status && <Alert tone="success">{status}</Alert>}
                                {error && <Alert tone="error">{error}</Alert>}
                            </div>
                        )}

                        {children}
                    </div>
                </main>
            </div>

            {drawerOpen && (
                <div className="fixed inset-0 z-50 lg:hidden">
                    <div
                        aria-hidden="true"
                        className="absolute inset-0 bg-ink/50"
                        onClick={() => setDrawerOpen(false)}
                    />

                    <div
                        ref={drawerRef}
                        id="app-sidebar-mobile"
                        role="dialog"
                        aria-modal="true"
                        aria-label="Navigation"
                        className="absolute inset-y-0 left-0 flex w-72 max-w-[85vw] flex-col bg-surface shadow-xl outline-none"
                    >
                        <div className="flex h-16 items-center justify-between border-b border-default px-4">
                            <span className="flex items-center gap-2">
                                <span className="flex h-8 w-8 items-center justify-center rounded-lg bg-accent text-accent-contrast">
                                    <Icon name="rocket" className="h-4 w-4" />
                                </span>
                                <span className="text-sm font-semibold tracking-tight text-ink">DeployFlow</span>
                            </span>

                            <button
                                ref={drawerCloseRef}
                                type="button"
                                aria-label="Close navigation"
                                onClick={() => setDrawerOpen(false)}
                                className={ICON_BUTTON_CLASS}
                            >
                                <Icon name="x" className="h-4 w-4" />
                            </button>
                        </div>

                        <div className="min-h-0 flex-1">
                            <SidebarContent {...navProps} />
                        </div>
                    </div>
                </div>
            )}

            {toast !== null && (
                <div className="pointer-events-none fixed inset-x-0 bottom-4 z-50 flex justify-center px-4">
                    <div
                        role="status"
                        aria-live="polite"
                        className="pointer-events-auto flex max-w-md items-center gap-3 rounded-lg border border-success-border bg-success-surface px-4 py-3 text-sm text-success shadow-lg"
                    >
                        <Icon name="check-circle" className="h-4 w-4 shrink-0" />
                        <span className="min-w-0 flex-1">{toast}</span>
                        <button
                            type="button"
                            aria-label="Dismiss notification"
                            onClick={() => setToast(null)}
                            className="inline-flex h-6 w-6 shrink-0 items-center justify-center rounded-md hover:bg-success-border/40 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-focus focus-visible:ring-offset-2"
                        >
                            <Icon name="x" className="h-3.5 w-3.5" />
                        </button>
                    </div>
                </div>
            )}
        </div>
    );
}

function OrganizationSwitcher({
    organizations,
    activeSlug,
    fullWidth = false,
}: {
    organizations: OrganizationSummary[];
    activeSlug: string;
    fullWidth?: boolean;
}) {
    if (organizations.length === 0) {
        return (
            <Link
                href="/organizations"
                className="inline-flex items-center gap-1.5 rounded-lg border border-dashed border-strong px-2.5 py-1.5 text-xs font-medium text-muted transition-colors hover:border-accent hover:text-ink focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-focus focus-visible:ring-offset-2"
            >
                <Icon name="plus" className="h-3.5 w-3.5" />
                Create organization
            </Link>
        );
    }

    return (
        <span className={`relative block ${fullWidth ? 'w-full' : ''}`}>
            <select
                aria-label="Active organization"
                value={activeSlug}
                onChange={(event) => {
                    if (event.target.value !== '') {
                        window.location.href = `/organizations/${event.target.value}`;
                    }
                }}
                className={`appearance-none rounded-lg border border-default bg-surface py-1.5 pr-8 pl-3 text-sm font-medium text-ink shadow-xs transition-colors hover:border-strong focus:border-focus focus:ring-2 focus:ring-focus/25 focus:outline-none ${
                    fullWidth ? 'w-full' : 'max-w-[10rem] lg:max-w-[15rem]'
                }`}
            >
                <option value="" disabled>
                    Select organization
                </option>

                {organizations.map((candidate) => (
                    <option key={candidate.id} value={candidate.slug}>
                        {candidate.name}
                    </option>
                ))}
            </select>

            <Icon
                name="chevron-down"
                className="pointer-events-none absolute top-1/2 right-2.5 h-3.5 w-3.5 -translate-y-1/2 text-subtle"
            />
        </span>
    );
}

function SidebarContent({
    workspace,
    account,
    organizationName,
    organizationSlug,
    onNavigate,
}: {
    workspace: NavItem[];
    account: NavItem[];
    organizationName: string | null;
    organizationSlug: string | null;
    onNavigate: () => void;
}) {
    return (
        <div className="flex h-full flex-col gap-6 overflow-y-auto px-4 py-5">
            <div className="rounded-xl border border-default bg-surface-muted/70 p-3">
                <p className="text-xs font-semibold tracking-wide text-subtle uppercase">Active organization</p>
                <p className="mt-1 flex items-center gap-2 text-sm font-semibold text-ink">
                    <Icon name="building" className="h-4 w-4 shrink-0 text-muted" />
                    <span className="truncate">{organizationName ?? 'No organization selected'}</span>
                </p>

                {organizationSlug !== null ? (
                    <p className="mt-0.5 truncate font-mono text-xs text-subtle">{organizationSlug}</p>
                ) : (
                    <Link
                        href="/organizations"
                        onClick={onNavigate}
                        className="mt-1 inline-block text-xs font-medium text-accent underline-offset-4 hover:underline"
                    >
                        Choose an organization
                    </Link>
                )}
            </div>

            <nav aria-label="Workspace" className="flex-1 space-y-6">
                <NavSection title="Workspace" items={workspace} onNavigate={onNavigate} />
                <NavSection title="Account" items={account} onNavigate={onNavigate} />
            </nav>

            <p className="text-xs leading-relaxed text-subtle">Self-hosted deployment control plane.</p>
        </div>
    );
}

function NavSection({ title, items, onNavigate }: { title: string; items: NavItem[]; onNavigate: () => void }) {
    return (
        <div>
            <p className="px-3 text-xs font-semibold tracking-wide text-subtle uppercase">{title}</p>

            <ul className="mt-1.5 space-y-0.5">
                {items.map((item) => (
                    <li key={item.key}>
                        <Link
                            href={item.href}
                            onClick={onNavigate}
                            aria-current={item.active ? 'page' : undefined}
                            className={`flex items-center gap-2.5 rounded-lg px-3 py-2 text-sm transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-focus focus-visible:ring-offset-2 ${
                                item.active
                                    ? 'bg-accent-soft font-semibold text-accent'
                                    : 'font-medium text-ink-soft hover:bg-neutral-surface hover:text-ink'
                            }`}
                        >
                            <Icon name={item.icon} className="h-4 w-4 shrink-0" />
                            <span className="truncate">{item.label}</span>

                            {item.badge !== undefined && item.badge > 0 && (
                                <>
                                    <span
                                        aria-hidden="true"
                                        className="ml-auto inline-flex min-w-5 items-center justify-center rounded-full bg-danger px-1.5 py-px text-[11px] leading-tight font-semibold text-danger-contrast"
                                    >
                                        {item.badge > 99 ? '99+' : item.badge}
                                    </span>
                                    <span className="sr-only">, {item.badge} unread</span>
                                </>
                            )}
                        </Link>
                    </li>
                ))}
            </ul>
        </div>
    );
}
