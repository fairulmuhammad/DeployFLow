import type { MouseEvent, ReactNode } from 'react';
import { Head, Link, router } from '@inertiajs/react';
import PrimaryButton from '../../Components/PrimaryButton';
import AppLayout from '../../Layouts/AppLayout';
import type { AppNotification, Paginator } from '../../types';

interface IndexProps {
    notifications: Paginator<AppNotification>;
    unreadCount: number;
}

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

function DateCell({ value }: { value: string | null }) {
    if (!value) {
        return <span>—</span>;
    }

    return (
        <time dateTime={value} title={absoluteDateFormatter.format(new Date(value))}>
            {relativeTime(value)}
        </time>
    );
}

function notificationTitle(type: string): string {
    if (type === 'deployment.failed') {
        return 'Deployment failed';
    }

    const words = type.replace(/[._]/g, ' ').trim();

    if (words === '') {
        return type;
    }

    return words.charAt(0).toUpperCase() + words.slice(1);
}

function FailureIcon() {
    return (
        <svg
            aria-hidden="true"
            className="h-5 w-5 shrink-0 text-red-600"
            fill="none"
            viewBox="0 0 24 24"
            stroke="currentColor"
            strokeWidth={1.8}
        >
            <path
                strokeLinecap="round"
                strokeLinejoin="round"
                d="m9.75 9.75 4.5 4.5m0-4.5-4.5 4.5M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0Z"
            />
        </svg>
    );
}

export default function NotificationsIndex({ notifications, unreadCount }: IndexProps) {
    const page = notifications.current_page;
    const lastPage = notifications.last_page;

    const goToPage = (targetPage: number) => {
        router.get('/notifications', targetPage > 1 ? { page: String(targetPage) } : {}, {
            preserveState: true,
            preserveScroll: true,
            replace: true,
        });
    };

    const markAllRead = () => {
        router.post('/notifications/read-all', {}, { preserveScroll: true });
    };

    /**
     * Unread rows mark themselves read first (idempotent Inertia redirect
     * endpoint), then navigate to the deployment on finish; read rows go
     * straight to the deployment. Rows without a deployment only mark read.
     */
    const openNotification = (notification: AppNotification) => {
        const deploymentId = notification.data?.deployment_id ?? null;
        const deploymentUrl = deploymentId ? `/deployments/${deploymentId}` : null;

        if (notification.read_at === null) {
            router.post(`/notifications/${notification.id}/read`, {}, {
                preserveScroll: true,
                preserveState: true,
                onFinish: () => {
                    if (deploymentUrl !== null) {
                        router.visit(deploymentUrl);
                    }
                },
            });
            return;
        }

        if (deploymentUrl !== null) {
            router.visit(deploymentUrl);
        }
    };

    const handleTitleClick = (event: MouseEvent, notification: AppNotification) => {
        event.stopPropagation();
        event.preventDefault();
        openNotification(notification);
    };

    const renderTitle = (notification: AppNotification, isUnread: boolean): ReactNode => {
        const deploymentId = notification.data?.deployment_id ?? null;
        const title = notificationTitle(notification.type);
        const className = isUnread
            ? 'font-semibold text-slate-900 hover:underline'
            : 'font-medium text-slate-900 hover:underline';

        if (deploymentId) {
            return (
                <Link
                    href={`/deployments/${deploymentId}`}
                    className={className}
                    onClick={(event) => handleTitleClick(event, notification)}
                >
                    {title}
                </Link>
            );
        }

        if (isUnread) {
            return (
                <button
                    type="button"
                    className={`${className} text-left`}
                    onClick={(event) => handleTitleClick(event, notification)}
                >
                    {title}
                </button>
            );
        }

        return <span className="font-medium text-slate-900">{title}</span>;
    };

    return (
        <AppLayout title="Notifications" description="Deployment failures and other updates for your account.">
            <Head title="Notifications" />

            <section className="rounded-xl border border-slate-200 bg-white p-6">
                <div className="flex flex-wrap items-center justify-between gap-4">
                    <div>
                        <h2 className="text-base font-semibold text-slate-900">Notifications</h2>
                        <p className="mt-1 text-sm text-slate-600">
                            {unreadCount > 0
                                ? `${unreadCount} ${unreadCount === 1 ? 'unread notification' : 'unread notifications'}`
                                : 'All caught up.'}
                        </p>
                    </div>
                    <PrimaryButton type="button" disabled={unreadCount === 0} onClick={markAllRead}>
                        Mark all read
                    </PrimaryButton>
                </div>

                {notifications.data.length === 0 && notifications.total === 0 ? (
                    <p className="mt-4 text-sm text-slate-600">No notifications yet.</p>
                ) : (
                    <>
                        {notifications.data.length === 0 && (
                            <p className="mt-4 text-sm text-slate-600">No notifications on this page.</p>
                        )}
                        <ol className="mt-4 divide-y divide-slate-100">
                            {notifications.data.map((notification) => {
                                const isUnread = notification.read_at === null;
                                const deploymentId = notification.data?.deployment_id ?? null;
                                const failureCode = notification.data?.failure_code ?? null;
                                const isClickable = isUnread || deploymentId !== null;

                                return (
                                    <li
                                        key={notification.id}
                                        className={`flex items-start gap-3 rounded-md px-2 py-3 first:pt-2 last:pb-2 ${
                                            isClickable ? 'cursor-pointer hover:bg-slate-50' : ''
                                        } ${isUnread ? 'bg-blue-50 hover:bg-blue-50' : ''}`}
                                        onClick={() => openNotification(notification)}
                                    >
                                        <span
                                            aria-hidden="true"
                                            className={`mt-2 h-2 w-2 shrink-0 rounded-full ${
                                                isUnread ? 'bg-blue-600' : 'bg-transparent'
                                            }`}
                                        />
                                        <FailureIcon />
                                        <div className="min-w-0 flex-1">
                                            <div className="flex flex-wrap items-center gap-2">
                                                {renderTitle(notification, isUnread)}
                                                {failureCode && (
                                                    <span className="inline-flex items-center rounded-full border border-red-200 bg-red-50 px-2.5 py-0.5 font-mono text-xs font-medium text-red-800">
                                                        {failureCode}
                                                    </span>
                                                )}
                                                {isUnread && <span className="sr-only">Unread</span>}
                                            </div>
                                        </div>
                                        <span className="shrink-0 text-sm whitespace-nowrap text-slate-500">
                                            <DateCell value={notification.created_at} />
                                        </span>
                                    </li>
                                );
                            })}
                        </ol>

                        <nav
                            aria-label="Notification pages"
                            className="mt-4 flex flex-wrap items-center justify-between gap-3 text-sm text-slate-600"
                        >
                            <p>
                                Page {page} of {lastPage} · {notifications.total}{' '}
                                {notifications.total === 1 ? 'notification' : 'notifications'}
                            </p>
                            <div className="flex gap-3">
                                <button
                                    type="button"
                                    disabled={page <= 1}
                                    className="font-medium text-slate-700 underline-offset-4 hover:underline disabled:cursor-not-allowed disabled:text-slate-300 disabled:no-underline"
                                    onClick={() => goToPage(page - 1)}
                                >
                                    Previous
                                </button>
                                <button
                                    type="button"
                                    disabled={page >= lastPage}
                                    className="font-medium text-slate-700 underline-offset-4 hover:underline disabled:cursor-not-allowed disabled:text-slate-300 disabled:no-underline"
                                    onClick={() => goToPage(page + 1)}
                                >
                                    Next
                                </button>
                            </div>
                        </nav>
                    </>
                )}
            </section>
        </AppLayout>
    );
}
