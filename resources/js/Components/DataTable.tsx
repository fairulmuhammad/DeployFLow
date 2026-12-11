import type { ReactNode } from 'react';

interface DataTableProps {
    caption: string;
    headings: string[];
    children: ReactNode;
}

export default function DataTable({ caption, headings, children }: DataTableProps) {
    return (
        <div className="overflow-x-auto">
            <table className="w-full text-sm">
                <caption className="sr-only">{caption}</caption>
                <thead>
                    <tr className="border-b border-slate-200 text-left text-xs uppercase tracking-wide text-slate-500">
                        {headings.map((heading) => (
                            <th key={heading} scope="col" className="py-2 pr-4">
                                {heading}
                            </th>
                        ))}
                    </tr>
                </thead>
                <tbody>{children}</tbody>
            </table>
        </div>
    );
}
