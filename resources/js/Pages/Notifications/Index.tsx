import type { MouseEvent, ReactNode } from 'react';
import { Head, Link, router } from '@inertiajs/react';
import Button from '../../Components/Button';
import EmptyState from '../../Components/EmptyState';
import Icon from '../../Components/Icon';
import AppLayout from '../../Layouts/AppLayout';
import { formatAbsoluteDate, relativeTime } from '../../lib/dates';
import { cardClass, cardPaddingClass } from '../../lib/ui';
import type { AppNotification, Paginator } from '../../types';

interface IndexProps {
    notifications: Paginator<AppNotification>;
    unreadCount: number;
}

function DateCell({ value }: { value: string | null }) {
    if (!value) {
        return <span className="text-subtle">—</span>;
    }

    return (
        <time dateTime={value} title={formatAbsoluteDate(value)}>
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
            router.post(
                `/notifications/${notification.id}/read`,
                {},
                {
                    preserveScroll: true,
                    preserveState: true,
                    onFinish: () => {
                        if (deploymentUrl !== null) {
                            router.visit(deploymentUrl);
                        }
                    },
                },
            );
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
        const className = `${
            isUnread ? 'font-semibold text-ink' : 'font-medium text-ink-soft'
        } underline-offset-4 hover:text-accent hover:underline`;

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
                <button type="button" className={`${className} text-left`} onClick={(event) => handleTitleClick(event, notification)}>
                    {title}
                </button>
            );
        }

        return <span className="font-medium text-ink-soft">{title}</span>;
    };

    return (
        <AppLayout title="Notifications" description="Deployment failures and other updates for your account.">
            <Head title="Notifications" />

            <section className={`${cardClass} ${cardPaddingClass}`}>
                <div className="flex flex-wrap items-center justify-between gap-4">
                    <div>
                        <h2 className="flex items-center gap-2 text-base font-semibold text-ink">
                            <Icon name="bell" className="h-4 w-4 text-muted" />
                            Notifications
                        </h2>
                        <p className="mt-1 text-sm text-muted" role="status">
                            {unreadCount > 0
                                ? `${unreadCount} ${unreadCount === 1 ? 'unread notification' : 'unread notifications'}`
                                : 'All caught up.'}
                        </p>
                    </div>
                    <Button type="button" variant="secondary" disabled={unreadCount === 0} onClick={markAllRead}>
                        <Icon name="check" className="h-4 w-4" />
                        Mark all read
                    </Button>
                </div>

                {notifications.data.length === 0 && notifications.total === 0 ? (
                    <EmptyState
                        className="mt-4"
                        icon="bell"
                        title="No notifications yet"
                        description="Deployment failures and other updates for your account will appear here."
                    />
                ) : (
                    <>
                        {notifications.data.length === 0 && (
                            <p className="mt-4 text-sm text-muted">No notifications on this page.</p>
                        )}
                        <ol className="mt-4 divide-y divide-default border-t border-default">
                            {notifications.data.map((notification) => {
                                const isUnread = notification.read_at === null;
                                const deploymentId = notification.data?.deployment_id ?? null;
                                const failureCode = notification.data?.failure_code ?? null;
                                const isClickable = isUnread || deploymentId !== null;

                                return (
                                    <li
                                        key={notification.id}
                                        className={`flex items-start gap-3 px-2 py-3.5 transition-colors ${
                                            isClickable ? 'cursor-pointer hover:bg-surface-muted' : ''
                                        } ${isUnread ? 'bg-accent-soft/60' : ''}`}
                                        onClick={() => openNotification(notification)}
                                    >
                                        <span
                                            aria-hidden="true"
                                            className={`mt-2 h-2 w-2 shrink-0 rounded-full ${
                                                isUnread ? 'bg-accent' : 'bg-transparent'
                                            }`}
                                        />
                                        <span className="mt-0.5 flex h-8 w-8 shrink-0 items-center justify-center rounded-full border border-danger-border bg-danger-surface text-danger">
                                            <Icon name="x-circle" className="h-4 w-4" />
                                        </span>
                                        <div className="min-w-0 flex-1">
                                            <div className="flex flex-wrap items-center gap-2">
                                                {renderTitle(notification, isUnread)}
                                                {failureCode && (
                                                    <span className="inline-flex items-center rounded-full border border-danger-border bg-danger-surface px-2 py-0.5 font-mono text-xs font-medium text-danger">
                                                        {failureCode}
                                                    </span>
                                                )}
                                                {isUnread && <span className="sr-only">Unread</span>}
                                            </div>
                                        </div>
                                        <span className="shrink-0 text-xs whitespace-nowrap text-subtle">
                                            <DateCell value={notification.created_at} />
                                        </span>
                                    </li>
                                );
                            })}
                        </ol>

                        <nav
                            aria-label="Notification pages"
                            className="mt-4 flex flex-wrap items-center justify-between gap-3 text-sm text-muted"
                        >
                            <p>
                                Page {page} of {lastPage} · {notifications.total}{' '}
                                {notifications.total === 1 ? 'notification' : 'notifications'}
                            </p>
                            <div className="flex items-center gap-2">
                                <Button
                                    type="button"
                                    variant="secondary"
                                    size="sm"
                                    disabled={page <= 1}
                                    onClick={() => goToPage(page - 1)}
                                >
                                    <Icon name="chevron-left" className="h-3.5 w-3.5" />
                                    Previous
                                </Button>
                                <Button
                                    type="button"
                                    variant="secondary"
                                    size="sm"
                                    disabled={page >= lastPage}
                                    onClick={() => goToPage(page + 1)}
                                >
                                    Next
                                    <Icon name="chevron-right" className="h-3.5 w-3.5" />
                                </Button>
                            </div>
                        </nav>
                    </>
                )}
            </section>
        </AppLayout>
    );
}
