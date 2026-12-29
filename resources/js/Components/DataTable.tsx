import type { ReactNode } from 'react';

interface DataTableProps {
    caption: string;
    headings: string[];
    children: ReactNode;
}

/**
 * Accessible data table: requires a caption (screen-reader only) and renders
 * every column header with `scope="col"`. Below 768px each row becomes a
 * stacked card; cells need a `data-label` matching their column heading so
 * the card layout can show column labels (see `resources/css/app.css` and
 * docs/UI-SPEC.md §2).
 */
export default function DataTable({ caption, headings, children }: DataTableProps) {
    return (
        <div className="data-table overflow-x-auto rounded-lg border border-default">
            <table className="w-full min-w-max border-collapse text-left text-sm">
                <caption className="sr-only">{caption}</caption>
                <thead className="bg-surface-muted">
                    <tr>
                        {headings.map((heading) => (
                            <th
                                key={heading}
                                scope="col"
                                className="border-b border-default px-4 py-2.5 text-xs font-semibold tracking-wide whitespace-nowrap text-muted uppercase"
                            >
                                {heading}
                            </th>
                        ))}
                    </tr>
                </thead>
                <tbody className="divide-y divide-default bg-surface">{children}</tbody>
            </table>
        </div>
    );
}
