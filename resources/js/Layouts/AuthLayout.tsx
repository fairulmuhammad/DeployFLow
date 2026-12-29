import type { ReactNode } from 'react';
import { Link } from '@inertiajs/react';
import Icon from '../Components/Icon';

interface AuthLayoutProps {
    title: string;
    description?: string;
    children: ReactNode;
}

export default function AuthLayout({ title, description, children }: AuthLayoutProps) {
    return (
        <div className="flex min-h-screen flex-col justify-center px-4 py-12 sm:px-6">
            <div className="mx-auto w-full max-w-md">
                <Link
                    href="/"
                    className="flex items-center justify-center gap-2 rounded-lg focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-focus focus-visible:ring-offset-2"
                >
                    <span className="flex h-9 w-9 items-center justify-center rounded-xl bg-accent text-accent-contrast shadow-xs">
                        <Icon name="rocket" className="h-5 w-5" />
                    </span>
                    <span className="text-lg font-semibold tracking-tight text-ink">DeployFlow</span>
                </Link>

                <div className="mt-8 rounded-2xl border border-default bg-surface p-6 shadow-sm sm:p-8">
                    <h1 className="text-xl font-semibold tracking-tight text-ink">{title}</h1>

                    {description && <p className="mt-1.5 text-sm text-muted">{description}</p>}

                    <div className="mt-6">{children}</div>
                </div>

                <p className="mt-6 text-center text-xs text-subtle">Self-hosted deployment control plane.</p>
            </div>
        </div>
    );
}
