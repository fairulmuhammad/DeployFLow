import { Head, Link, usePage } from '@inertiajs/react';
import Alert from '../Components/Alert';
import { buttonClassName } from '../Components/Button';
import Icon, { type IconName } from '../Components/Icon';
import { InlineCode } from '../Components/CodeBlock';
import { cardClass, cardPaddingClass } from '../lib/ui';
import type { SharedProps } from '../types';

type Status = 'done' | 'in_progress' | 'planned';

interface CurrentMilestone {
    id: string;
    name: string;
    status: Status;
}

interface Milestone {
    id: string;
    name: string;
    detail: string;
    status: Status;
}

interface BuildTask {
    id: string;
    title: string;
    status: Status;
    note: string | null;
}

interface HomeProps {
    laravelVersion: string;
    phpVersion: string;
    milestone: CurrentMilestone;
    milestones: Milestone[];
    tasks: BuildTask[];
    nextSteps: string[];
}

const statusLabels: Record<Status, string> = {
    done: 'Done',
    in_progress: 'In progress',
    planned: 'Planned',
};

const statusChipClasses: Record<Status, string> = {
    done: 'border-success-border bg-success-surface text-success',
    in_progress: 'border-info-border bg-info-surface text-info',
    planned: 'border-default bg-surface-muted text-muted',
};

const statusIcons: Record<Status, { name: IconName; spin?: boolean }> = {
    done: { name: 'check' },
    in_progress: { name: 'spinner', spin: true },
    planned: { name: 'clock' },
};

function StatusChip({ status }: { status: Status }) {
    const icon = statusIcons[status];

    return (
        <span
            className={`inline-flex shrink-0 items-center gap-1.5 rounded-full border px-2.5 py-0.5 text-xs font-medium ${statusChipClasses[status]}`}
        >
            <Icon
                name={icon.name}
                strokeWidth={2}
                className={`h-3.5 w-3.5 shrink-0 ${icon.spin ? 'animate-spin' : ''}`}
            />
            {statusLabels[status]}
        </span>
    );
}

export default function Home({ laravelVersion, phpVersion, milestone, milestones, tasks, nextSteps }: HomeProps) {
    const { auth, status } = usePage<SharedProps>().props;

    return (
        <>
            <Head title="Overview" />

            <header className="sticky top-0 z-30 border-b border-default bg-surface/90 backdrop-blur">
                <div className="mx-auto flex max-w-4xl items-center justify-between gap-4 px-4 py-3 sm:px-6">
                    <Link
                        href="/"
                        className="flex items-center gap-2 rounded-lg focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-focus focus-visible:ring-offset-2"
                    >
                        <span className="flex h-7 w-7 items-center justify-center rounded-lg bg-accent text-accent-contrast shadow-xs">
                            <Icon name="rocket" className="h-4 w-4" />
                        </span>
                        <span className="text-sm font-semibold tracking-tight text-ink">DeployFlow</span>
                    </Link>

                    <nav aria-label="Account" className="flex items-center gap-4 text-sm">
                        {auth.user ? (
                            <>
                                <Link
                                    href="/settings/profile"
                                    className="font-medium text-muted underline-offset-4 hover:text-ink hover:underline"
                                >
                                    Profile
                                </Link>
                                <Link
                                    href="/logout"
                                    method="post"
                                    as="button"
                                    className="font-medium text-muted underline-offset-4 hover:text-ink hover:underline"
                                >
                                    Log out
                                </Link>
                            </>
                        ) : (
                            <>
                                <Link
                                    href="/login"
                                    className="font-medium text-muted underline-offset-4 hover:text-ink hover:underline"
                                >
                                    Sign in
                                </Link>
                                <Link href="/register" className={buttonClassName('primary', 'sm')}>
                                    Create account
                                </Link>
                            </>
                        )}
                    </nav>
                </div>
            </header>

            <main className="mx-auto max-w-4xl px-4 py-10 sm:px-6 sm:py-12">
                <p className="text-xs font-semibold tracking-wide text-subtle uppercase">
                    Deployment control plane
                </p>

                <h1 className="mt-2 text-3xl font-semibold tracking-tight text-ink sm:text-4xl">DeployFlow</h1>

                <p className="mt-3 max-w-2xl text-base text-muted sm:text-lg">
                    Build a commit into an immutable image, deploy it blue-green, verify health, and keep
                    the previous release available for rollback.
                </p>

                {status && (
                    <div className="mt-6 max-w-2xl">
                        <Alert tone="success">{status}</Alert>
                    </div>
                )}

                <section
                    aria-labelledby="current-milestone-heading"
                    className={`mt-10 ${cardClass} ${cardPaddingClass}`}
                >
                    <div className="flex flex-wrap items-start justify-between gap-4">
                        <div>
                            <p className="text-xs font-semibold tracking-wide text-subtle uppercase">
                                Current milestone
                            </p>
                            <h2
                                id="current-milestone-heading"
                                className="mt-1 text-lg font-semibold text-ink"
                            >
                                {milestone.id} — {milestone.name}
                            </h2>
                        </div>

                        <StatusChip status={milestone.status} />
                    </div>
                </section>

                <dl className="mt-6 grid grid-cols-1 gap-4 sm:grid-cols-3">
                    <div className={`${cardClass} p-4`}>
                        <dt className="text-xs font-semibold tracking-wide text-subtle uppercase">Framework</dt>
                        <dd className="mt-1 text-lg font-medium text-ink">Laravel {laravelVersion}</dd>
                    </div>

                    <div className={`${cardClass} p-4`}>
                        <dt className="text-xs font-semibold tracking-wide text-subtle uppercase">Runtime</dt>
                        <dd className="mt-1 text-lg font-medium text-ink">PHP {phpVersion}</dd>
                    </div>

                    <div className={`${cardClass} p-4`}>
                        <dt className="text-xs font-semibold tracking-wide text-subtle uppercase">Status</dt>
                        <dd className="mt-1 flex flex-wrap items-center gap-2">
                            <span className="text-lg font-medium text-ink">
                                {milestone.id} — {milestone.name}
                            </span>
                            <StatusChip status={milestone.status} />
                        </dd>
                    </div>
                </dl>

                <section
                    aria-labelledby="milestones-heading"
                    className={`mt-10 ${cardClass} ${cardPaddingClass}`}
                >
                    <h2 id="milestones-heading" className="text-base font-semibold text-ink">
                        Milestones
                    </h2>

                    <ol className="mt-4 divide-y divide-default">
                        {milestones.map((item) => (
                            <li
                                key={item.id}
                                className="flex flex-wrap items-start justify-between gap-3 py-3 first:pt-0 last:pb-0"
                            >
                                <div className="min-w-0">
                                    <p className="text-sm font-medium text-ink">
                                        {item.id} — {item.name}
                                    </p>
                                    <p className="mt-1 text-sm text-muted">{item.detail}</p>
                                </div>
                                <StatusChip status={item.status} />
                            </li>
                        ))}
                    </ol>
                </section>

                <section aria-labelledby="tasks-heading" className={`mt-6 ${cardClass} ${cardPaddingClass}`}>
                    <h2 id="tasks-heading" className="text-base font-semibold text-ink">
                        {milestone.id} — {milestone.name} tasks
                    </h2>

                    <ul className="mt-4 divide-y divide-default">
                        {tasks.map((task) => (
                            <li
                                key={task.id}
                                className="flex flex-wrap items-start justify-between gap-3 py-3 first:pt-0 last:pb-0"
                            >
                                <div className="min-w-0">
                                    <p className="text-sm font-medium text-ink">
                                        <span className="font-mono text-xs text-subtle">{task.id}</span>{' '}
                                        {task.title}
                                    </p>
                                    {task.note && <p className="mt-1 text-sm text-muted">{task.note}</p>}
                                </div>
                                <StatusChip status={task.status} />
                            </li>
                        ))}
                    </ul>
                </section>

                <section aria-labelledby="next-steps-heading" className={`mt-6 ${cardClass} ${cardPaddingClass}`}>
                    <h2 id="next-steps-heading" className="text-base font-semibold text-ink">
                        Next steps
                    </h2>

                    <ul className="mt-4 list-disc space-y-2 pl-5 text-sm text-muted marker:text-subtle">
                        {nextSteps.map((step) => (
                            <li key={step}>{step}</li>
                        ))}
                    </ul>
                </section>

                <p className="mt-10 text-sm text-subtle">
                    Read <InlineCode>docs/ROADMAP.md</InlineCode> for the full plan and{' '}
                    <InlineCode>docs/TASKS.md</InlineCode> for task-level status.
                </p>
            </main>
        </>
    );
}
