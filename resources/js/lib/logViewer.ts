import type { DeploymentLogChunk, DeploymentLogChunkSummary } from '../types';

/**
 * Pure helpers for the deployment log viewer (DF-027): response validation,
 * render caps, cursor derivation, and chunk-append selection. No React, no
 * fetching — the component owns all side effects and feeds results in here.
 */

export const MAX_RENDERED_CHUNKS = 1000;
export const MAX_RENDERED_CHARS = 2_000_000;

/** How far back follow polling re-reads, to absorb delayed/out-of-order chunks. */
export const FOLLOW_OVERLAP_SEQUENCES = 4;

export interface LogPageData {
    chunks: DeploymentLogChunkSummary[];
    next_cursor: number | null;
}

function asRecord(value: unknown): Record<string, unknown> | null {
    return typeof value === 'object' && value !== null ? (value as Record<string, unknown>) : null;
}

/** Validates a `GET /deployments/{id}/logs` envelope; null when malformed. */
export function parseLogPage(body: unknown): LogPageData | null {
    const data = asRecord(asRecord(body)?.['data']);

    if (data === null || !Array.isArray(data['chunks'])) {
        return null;
    }

    const chunks: DeploymentLogChunkSummary[] = [];

    for (const item of data['chunks'] as unknown[]) {
        const chunk = asRecord(item);
        const step = chunk?.['step'];

        if (
            chunk === null ||
            typeof chunk['sequence'] !== 'number' ||
            typeof chunk['size_bytes'] !== 'number' ||
            typeof chunk['url'] !== 'string' ||
            (step !== null && step !== undefined && typeof step !== 'string')
        ) {
            return null;
        }

        chunks.push({
            sequence: chunk['sequence'],
            step: typeof step === 'string' ? step : null,
            size_bytes: chunk['size_bytes'],
            url: chunk['url'],
        });
    }

    const nextCursor = data['next_cursor'];

    if (nextCursor !== null && nextCursor !== undefined && typeof nextCursor !== 'number') {
        return null;
    }

    return { chunks, next_cursor: typeof nextCursor === 'number' ? nextCursor : null };
}

export type RenderCapReason = 'chunks' | 'chars';

export interface RenderCapResult {
    merged: DeploymentLogChunk[];
    capped: boolean;
    capReason: RenderCapReason | null;
}

/**
 * Appends `incoming` to `existing`, keeping at most MAX_RENDERED_CHUNKS
 * chunks and MAX_RENDERED_CHARS of rendered text. Duplicates (by sequence,
 * e.g. the follow-poll overlap window) are dropped and the result is sorted
 * by sequence. `capReason` says which limit stopped loading.
 */
export function applyRenderCap(
    existing: DeploymentLogChunk[],
    incoming: DeploymentLogChunk[],
): RenderCapResult {
    const seen = new Set(existing.map((chunk) => chunk.sequence));
    let totalChars = existing.reduce((sum, chunk) => sum + (chunk.content?.length ?? 0), 0);
    const merged = [...existing];
    let stoppedReason: RenderCapReason | null = null;

    const sorted = [...incoming].sort((a, b) => a.sequence - b.sequence);

    for (const chunk of sorted) {
        if (seen.has(chunk.sequence)) {
            continue;
        }

        const length = chunk.content?.length ?? 0;

        if (merged.length >= MAX_RENDERED_CHUNKS) {
            stoppedReason = 'chunks';
            break;
        }

        if (totalChars + length > MAX_RENDERED_CHARS) {
            stoppedReason = 'chars';
            break;
        }

        merged.push(chunk);
        seen.add(chunk.sequence);
        totalChars += length;
    }

    merged.sort((a, b) => a.sequence - b.sequence);

    const capReason: RenderCapReason | null =
        merged.length >= MAX_RENDERED_CHUNKS
            ? 'chunks'
            : (stoppedReason ?? (totalChars >= MAX_RENDERED_CHARS ? 'chars' : null));

    return { merged, capped: capReason !== null, capReason };
}

/**
 * Cursor/done derivation after a page. A blocked page (see
 * `selectAppendableChunks`) holds the cursor at the blocked sequence and is
 * never `done`; otherwise the server's `next_cursor` rules, with the render
 * cap forcing `done`.
 */
export function derivePageCursor(
    data: LogPageData,
    blockedAt: number | null,
    capped: boolean,
): { cursor: number | null; done: boolean } {
    if (blockedAt !== null) {
        return { cursor: blockedAt, done: false };
    }

    return { cursor: data.next_cursor, done: data.next_cursor === null || capped };
}

/** Follow-poll cursor: last appended sequence minus the overlap window. */
export function followPollCursor(lastSequence: number | null): number | null {
    if (lastSequence === null) {
        return null;
    }

    return Math.max(0, lastSequence - FOLLOW_OVERLAP_SEQUENCES);
}

export type ChunkFetchOutcome =
    | { sequence: number; step: string | null; ok: true; content: string }
    | { sequence: number; step: string | null; ok: false; status: number | null };

export interface AppendableChunks {
    /** Contiguous successful prefix of the page, in sequence order. */
    chunks: DeploymentLogChunk[];
    /** Sequence the cursor must stay at, or null when the page completed. */
    blockedAt: number | null;
}

/**
 * Selects what of a fetched page may be appended. The cursor must never
 * advance past a failed chunk, so only the contiguous successful prefix (in
 * sequence order) is appendable; the first non-404 failure blocks at its
 * sequence and everything from there on is absent until refetched.
 *
 * Exception, pinned: a content 404 for a chunk the list still returns is a
 * permanently missing object. That chunk is appended as an error placeholder
 * and selection continues, so the cursor advances past it instead of
 * retry-looping on the same sequence forever.
 */
export function selectAppendableChunks(outcomes: readonly ChunkFetchOutcome[]): AppendableChunks {
    const sorted = [...outcomes].sort((a, b) => a.sequence - b.sequence);
    const chunks: DeploymentLogChunk[] = [];

    for (const outcome of sorted) {
        if (outcome.ok) {
            chunks.push({ sequence: outcome.sequence, step: outcome.step, content: outcome.content });
        } else if (outcome.status === 404) {
            chunks.push({ sequence: outcome.sequence, step: outcome.step, error: true });
        } else {
            return { chunks, blockedAt: outcome.sequence };
        }
    }

    return { chunks, blockedAt: null };
}
