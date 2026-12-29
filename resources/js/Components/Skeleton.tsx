interface SkeletonProps {
    className?: string;
}

/** Placeholder block for loading states; hidden from assistive technology. */
export default function Skeleton({ className = 'h-4 w-full' }: SkeletonProps) {
    return <span aria-hidden="true" className={`block animate-pulse rounded-md bg-neutral-surface ${className}`} />;
}

export function SkeletonText({ lines = 3, className = '' }: { lines?: number; className?: string }) {
    return (
        <div aria-hidden="true" className={`space-y-2 ${className}`}>
            {Array.from({ length: lines }, (_, index) => (
                <span
                    key={index}
                    className={`block h-3.5 animate-pulse rounded-md bg-neutral-surface ${index === lines - 1 ? 'w-2/3' : 'w-full'}`}
                />
            ))}
        </div>
    );
}
