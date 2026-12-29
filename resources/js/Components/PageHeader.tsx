import type { ReactNode } from 'react';
import { Link } from '@inertiajs/react';
import Icon from './Icon';

export interface Breadcrumb {
    label: string;
    href?: string;
}

interface PageHeaderProps {
    title: string;
    description?: string;
    breadcrumbs?: Breadcrumb[];
    actions?: ReactNode;
}

export default function PageHeader({ title, description, breadcrumbs, actions }: PageHeaderProps) {
    return (
        <div className="mb-8">
            {breadcrumbs && breadcrumbs.length > 0 && (
                <nav aria-label="Breadcrumb" className="mb-3">
                    <ol className="flex flex-wrap items-center gap-1.5 text-sm text-muted">
                        {breadcrumbs.map((crumb, index) => {
                            const isLast = index === breadcrumbs.length - 1;

                            return (
                                <li key={`${crumb.label}-${index}`} className="flex items-center gap-1.5">
                                    {crumb.href && !isLast ? (
                                        <Link
                                            href={crumb.href}
                                            className="rounded-sm font-medium text-muted underline-offset-4 hover:text-ink hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-focus focus-visible:ring-offset-2"
                                        >
                                            {crumb.label}
                                        </Link>
                                    ) : (
                                        <span
                                            aria-current={isLast ? 'page' : undefined}
                                            className={isLast ? 'font-medium text-ink-soft' : undefined}
                                        >
                                            {crumb.label}
                                        </span>
                                    )}
                                    {!isLast && <Icon name="chevron-right" className="h-3.5 w-3.5 text-subtle" />}
                                </li>
                            );
                        })}
                    </ol>
                </nav>
            )}

            <div className="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
                <div className="min-w-0">
                    <h1 className="text-2xl leading-8 font-semibold tracking-tight text-ink">{title}</h1>
                    {description && <p className="mt-1.5 max-w-3xl text-sm text-muted">{description}</p>}
                </div>

                {actions && <div className="flex shrink-0 flex-wrap items-center gap-2">{actions}</div>}
            </div>
        </div>
    );
}
