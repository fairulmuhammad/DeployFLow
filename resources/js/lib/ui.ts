/**
 * Shared Tailwind class strings. Keeping full class names in source lets
 * Tailwind's scanner pick them up while keeping pages free of repeated markup.
 */
export const cardClass = 'rounded-xl border border-default bg-surface shadow-xs';

export const cardPaddingClass = 'p-5 sm:p-6';

export const tableRowClass = 'border-b border-default last:border-0';

export const tableCellClass = 'px-3 py-2.5 align-middle';

export const tableActionLinkClass =
    'font-medium text-accent underline-offset-4 hover:underline disabled:cursor-not-allowed disabled:opacity-50';

export const mutedTextClass = 'text-sm text-muted';

export const focusRingClass =
    'focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-focus';
