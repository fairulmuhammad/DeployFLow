const absoluteDateFormatter = new Intl.DateTimeFormat(undefined, { dateStyle: 'medium', timeStyle: 'short' });

const shortDateFormatter = new Intl.DateTimeFormat(undefined, { dateStyle: 'medium' });

const relativeDateFormatter = new Intl.RelativeTimeFormat(undefined, { numeric: 'auto' });

const RELATIVE_UNITS: ReadonlyArray<readonly [Intl.RelativeTimeFormatUnit, number]> = [
    ['year', 365 * 24 * 60 * 60],
    ['month', 30 * 24 * 60 * 60],
    ['week', 7 * 24 * 60 * 60],
    ['day', 24 * 60 * 60],
    ['hour', 60 * 60],
    ['minute', 60],
];

/** Parses an ISO timestamp, returning null for missing or invalid values. */
function toDate(value: string | null | undefined): Date | null {
    if (!value) {
        return null;
    }

    const date = new Date(value);

    return Number.isNaN(date.getTime()) ? null : date;
}

/** Relative time such as "3 minutes ago" for valid ISO timestamps, otherwise "—". */
export function relativeTime(value: string | null | undefined): string {
    const date = toDate(value);

    if (date === null) {
        return '—';
    }

    const seconds = Math.round((date.getTime() - Date.now()) / 1000);
    const [unit, size] =
        RELATIVE_UNITS.find(([, unitSeconds]) => Math.abs(seconds) >= unitSeconds) ?? (['second', 1] as const);

    return relativeDateFormatter.format(Math.round(seconds / size), unit);
}

export function formatAbsoluteDate(value: string | null | undefined): string {
    const date = toDate(value);

    return date === null ? '—' : absoluteDateFormatter.format(date);
}

export function formatShortDate(value: string | null | undefined): string {
    const date = toDate(value);

    return date === null ? '—' : shortDateFormatter.format(date);
}
