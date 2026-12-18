import { Head, Link, usePage } from '@inertiajs/react';
import Alert from '../Components/Alert';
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
    done: 'border-green-200 bg-green-50 text-green-800',
    in_progress: 'border-blue-200 bg-blue-50 text-blue-800',
    planned: 'border-slate-200 bg-slate-100 text-slate-600',
};

function StatusChip({ status }: { status: Status }) {
    return (
        <span
            className={`inline-flex shrink-0 items-center rounded-full border px-2.5 py-0.5 text-xs font-medium ${statusChipClasses[status]}`}
        >
            {statusLabels[status]}
        </span>
    );
}

export default function Home({ laravelVersion, phpVersion, milestone, milestones, tasks, nextSteps }: HomeProps) {
    const { auth, status } = usePage<SharedProps>().props;

    return (
        <>
            <Head title="Overview" />

            <header className="border-b border-slate-200 bg-white">
                <div className="mx-auto flex max-w-4xl items-center justify-between px-6 py-3">
                    <span className="text-sm font-semibold tracking-tight text-slate-900">DeployFlow</span>

                    <nav aria-label="Account" className="flex items-center gap-4 text-sm">
                        {auth.user ? (
                            <>
                                <Link
                                    href="/settings/profile"
                                    className="text-slate-600 hover:text-slate-900"
                                >
                                    Profile
                                </Link>
                                <Link
                                    href="/logout"
                                    method="post"
                                    as="button"
                                    className="font-medium text-slate-600 hover:text-slate-900"
                                >
                                    Log out
                                </Link>
                            </>
                        ) : (
                            <>
                                <Link href="/login" className="text-slate-600 hover:text-slate-900">
                                    Sign in
                                </Link>
                                <Link
                                    href="/register"
                                    className="rounded-md bg-slate-900 px-3 py-1.5 font-medium text-white hover:bg-slate-800"
                                >
                                    Create account
                                </Link>
                            </>
                        )}
                    </nav>
                </div>
            </header>

            <main className="mx-auto max-w-4xl px-6 py-12">
                <p className="text-sm font-medium tracking-wide text-slate-500 uppercase">
                    Deployment control plane
                </p>

                <h1 className="mt-3 text-4xl font-semibold tracking-tight text-slate-900">DeployFlow</h1>

                <p className="mt-4 max-w-2xl text-lg text-slate-600">
                    Build a commit into an immutable image, deploy it blue-green, verify health, and keep
                    the previous release available for rollback.
                </p>

                {status && (
                    <div className="mt-6 max-w-2xl">
                        <Alert>{status}</Alert>
                    </div>
                )}

                <section
                    aria-labelledby="current-milestone-heading"
                    className="mt-10 rounded-xl border border-slate-200 bg-white p-6"
                >
                    <div className="flex flex-wrap items-start justify-between gap-4">
                        <div>
                            <p className="text-xs font-medium tracking-wide text-slate-500 uppercase">
                                Current milestone
                            </p>
                            <h2
                                id="current-milestone-heading"
                                className="mt-1 text-lg font-semibold text-slate-900"
                            >
                                {milestone.id} — {milestone.name}
                            </h2>
                        </div>

                        <StatusChip status={milestone.status} />
                    </div>
                </section>

                <dl className="mt-6 grid grid-cols-1 gap-4 sm:grid-cols-3">
                    <div className="rounded-lg border border-slate-200 bg-white p-4">
                        <dt className="text-xs font-medium tracking-wide text-slate-500 uppercase">
                            Framework
                        </dt>
                        <dd className="mt-1 text-lg font-medium text-slate-900">
                            Laravel {laravelVersion}
                        </dd>
                    </div>

                    <div className="rounded-lg border border-slate-200 bg-white p-4">
                        <dt className="text-xs font-medium tracking-wide text-slate-500 uppercase">
                            Runtime
                        </dt>
                        <dd className="mt-1 text-lg font-medium text-slate-900">PHP {phpVersion}</dd>
                    </div>

                    <div className="rounded-lg border border-slate-200 bg-white p-4">
                        <dt className="text-xs font-medium tracking-wide text-slate-500 uppercase">
                            Status
                        </dt>
                        <dd className="mt-1 flex flex-wrap items-center gap-2">
                            <span className="text-lg font-medium text-slate-900">
                                {milestone.id} — {milestone.name}
                            </span>
                            <StatusChip status={milestone.status} />
                        </dd>
                    </div>
                </dl>

                <section
                    aria-labelledby="milestones-heading"
                    className="mt-10 rounded-xl border border-slate-200 bg-white p-6"
                >
                    <h2 id="milestones-heading" className="text-base font-semibold text-slate-900">
                        Milestones
                    </h2>

                    <ol className="mt-4 divide-y divide-slate-100">
                        {milestones.map((item) => (
                            <li
                                key={item.id}
                                className="flex flex-wrap items-start justify-between gap-3 py-3 first:pt-0 last:pb-0"
                            >
                                <div className="min-w-0">
                                    <p className="text-sm font-medium text-slate-900">
                                        {item.id} — {item.name}
                                    </p>
                                    <p className="mt-1 text-sm text-slate-600">{item.detail}</p>
                                </div>
                                <StatusChip status={item.status} />
                            </li>
                        ))}
                    </ol>
                </section>

                <section
                    aria-labelledby="tasks-heading"
                    className="mt-6 rounded-xl border border-slate-200 bg-white p-6"
                >
                    <h2 id="tasks-heading" className="text-base font-semibold text-slate-900">
                        {milestone.id} — {milestone.name} tasks
                    </h2>

                    <ul className="mt-4 divide-y divide-slate-100">
                        {tasks.map((task) => (
                            <li
                                key={task.id}
                                className="flex flex-wrap items-start justify-between gap-3 py-3 first:pt-0 last:pb-0"
                            >
                                <div className="min-w-0">
                                    <p className="text-sm font-medium text-slate-900">
                                        <span className="text-slate-500">{task.id}</span> {task.title}
                                    </p>
                                    {task.note && <p className="mt-1 text-sm text-slate-600">{task.note}</p>}
                                </div>
                                <StatusChip status={task.status} />
                            </li>
                        ))}
                    </ul>
                </section>

                <section
                    aria-labelledby="next-steps-heading"
                    className="mt-6 rounded-xl border border-slate-200 bg-white p-6"
                >
                    <h2 id="next-steps-heading" className="text-base font-semibold text-slate-900">
                        Next steps
                    </h2>

                    <ul className="mt-4 list-disc space-y-2 pl-5 text-sm text-slate-600">
                        {nextSteps.map((step) => (
                            <li key={step}>{step}</li>
                        ))}
                    </ul>
                </section>

                <p className="mt-10 text-sm text-slate-500">
                    Read <code className="rounded bg-slate-200 px-1.5 py-0.5">docs/ROADMAP.md</code> for the full
                    plan and <code className="rounded bg-slate-200 px-1.5 py-0.5">docs/TASKS.md</code> for
                    task-level status.
                </p>
            </main>
        </>
    );
}
