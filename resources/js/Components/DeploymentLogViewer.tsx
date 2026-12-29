import { useEffect, useRef, useState } from 'react';
import { humanizeIdentifier, isTerminalDeploymentStatus } from '../lib/deployments';
import { apiErrorInfo, errorWithRequestId } from '../lib/jsonPost';
import {
    MAX_RENDERED_CHUNKS,
    applyRenderCap,
    derivePageCursor,
    followPollCursor,
    parseLogPage,
    selectAppendableChunks,
    type ChunkFetchOutcome,
    type LogPageData,
} from '../lib/logViewer';
import type { DeploymentLogChunk, DeploymentLogChunkSummary } from '../types';
import Alert from './Alert';
import Button from './Button';
import FormField from './FormField';
import Icon from './Icon';
import SelectInput from './SelectInput';
import { SkeletonText } from './Skeleton';

interface DeploymentLogViewerProps {
    deploymentId: string;
    deploymentStatus: string;
    /** Distinct step names available for the filter, in deployment order. */
    steps: string[];
    /**
     * When false, follow polling never runs. Defaults to true; polling only
     * runs while the deployment is non-terminal either way.
     */
    pollWhileActive?: boolean;
}

const PAGE_LIMIT = 100;
const POLL_INTERVAL_MS = 2000;
const CHUNK_RETRY_DELAY_MS = 1000;

type PageOutcome =
    | { kind: 'ok'; data: LogPageData }
    | { kind: 'not-found' }
    | { kind: 'error'; message: string };

type FailedOp = 'initial' | 'more';

function sleep(ms: number): Promise<void> {
    return new Promise((resolve) => {
        window.setTimeout(resolve, ms);
    });
}

/**
 * Log viewer for a deployment (DF-027). Lists chunks via
 * `GET /deployments/{id}/logs` and resolves each chunk's bytes through the
 * same-origin content proxy (`.../logs/content?sequence=…`), since chunk
 * URLs are signed/storage-backed and not rendered directly.
 *
 * Cursor safety (DF-027 review H1): the cursor never advances past a failed
 * chunk. Only the contiguous successful prefix of a page is appended (a
 * content-404 chunk is placeholdered instead — permanently missing object);
 * a blocked page holds the cursor at the failing sequence so the tail is
 * refetched by Load more / the next follow tick.
 */
export default function DeploymentLogViewer({
    deploymentId,
    deploymentStatus,
    steps,
    pollWhileActive = true,
}: DeploymentLogViewerProps) {
    const [chunks, setChunks] = useState<DeploymentLogChunk[]>([]);
    const [cursor, setCursor] = useState<number | null>(null);
    const [loading, setLoading] = useState(true);
    const [loadingMore, setLoadingMore] = useState(false);
    const [follow, setFollow] = useState(true);
    const [stepFilter, setStepFilter] = useState('');
    const [error, setError] = useState<string | null>(null);
    const [partialError, setPartialError] = useState(false);
    const [done, setDone] = useState(false);
    const [capped, setCapped] = useState(false);

    // Refs mirror the state the async loaders read/write so interval ticks
    // and in-flight fetches never act on stale render values.
    const chunksRef = useRef<DeploymentLogChunk[]>([]);
    const cursorRef = useRef<number | null>(null);
    const cappedRef = useRef(false);
    const doneRef = useRef(false);
    const followRef = useRef(true);
    const stepFilterRef = useRef('');
    const deploymentIdRef = useRef(deploymentId);
    const inFlightRef = useRef(false);
    const generationRef = useRef(0);
    const scrollRef = useRef<HTMLDivElement | null>(null);
    const lastFailedOpRef = useRef<FailedOp>('initial');
    const previousStatusRef = useRef(deploymentStatus);
    const previousDeploymentIdRef = useRef(deploymentId);
    const finalTailRunRef = useRef(false);

    const pollAllowed = pollWhileActive && !isTerminalDeploymentStatus(deploymentStatus);

    useEffect(() => {
        followRef.current = follow;
    }, [follow]);

    const isStale = (generation: number): boolean => generation !== generationRef.current;

    const commitChunks = (next: DeploymentLogChunk[], isCapped: boolean): void => {
        chunksRef.current = next;
        setChunks(next);
        cappedRef.current = isCapped;
        setCapped(isCapped);
    };

    const commitCursor = (next: number | null, isDone: boolean): void => {
        cursorRef.current = next;
        setCursor(next);
        doneRef.current = isDone;
        setDone(isDone);
    };

    const isNearBottom = (): boolean => {
        const element = scrollRef.current;

        if (element === null) {
            return true;
        }

        return element.scrollTop + element.clientHeight >= element.scrollHeight - 48;
    };

    const scheduleScrollToBottom = (shouldScroll: boolean): void => {
        if (!shouldScroll) {
            return;
        }

        requestAnimationFrame(() => {
            requestAnimationFrame(() => {
                const element = scrollRef.current;

                if (element !== null) {
                    element.scrollTop = element.scrollHeight;
                }
            });
        });
    };

    const appendChunks = (incoming: DeploymentLogChunk[]): void => {
        const shouldScroll = isNearBottom();
        const previousLength = chunksRef.current.length;
        const { merged, capped: nextCapped } = applyRenderCap(chunksRef.current, incoming);
        commitChunks(merged, nextCapped);

        if (merged.length > previousLength) {
            scheduleScrollToBottom(shouldScroll);
        }
    };

    const fetchPage = async (filter: string, pageCursor: number | null): Promise<PageOutcome> => {
        const params = new URLSearchParams({ limit: String(PAGE_LIMIT) });

        if (filter !== '') {
            params.set('step', filter);
        }

        if (pageCursor !== null) {
            params.set('cursor', String(pageCursor));
        }

        let response: Response;

        try {
            response = await fetch(`/deployments/${deploymentIdRef.current}/logs?${params.toString()}`, {
                credentials: 'same-origin',
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            });
        } catch {
            return { kind: 'error', message: 'Could not load logs. Check your connection and try again.' };
        }

        let text: string;

        try {
            text = await response.text();
        } catch {
            return { kind: 'error', message: 'Could not read logs. Please try again.' };
        }

        let body: unknown = null;

        if (text !== '') {
            try {
                body = JSON.parse(text) as unknown;
            } catch {
                body = null;
            }
        }

        if (response.status === 404) {
            return { kind: 'not-found' };
        }

        if (response.status === 403) {
            const info = apiErrorInfo(body);

            return {
                kind: 'error',
                message: errorWithRequestId(
                    'Your role does not allow viewing logs for this deployment. Ask an organization owner or admin for the viewer role or higher.',
                    info.requestId,
                ),
            };
        }

        if (!response.ok) {
            const info = apiErrorInfo(body);

            return {
                kind: 'error',
                message: errorWithRequestId(
                    info.message ?? 'Logs could not be loaded. Please try again.',
                    info.requestId,
                ),
            };
        }

        const data = parseLogPage(body);

        if (data === null) {
            return { kind: 'error', message: 'Logs returned an unexpected response. Please try again.' };
        }

        return { kind: 'ok', data };
    };

    const fetchChunkOutcome = async (
        summary: DeploymentLogChunkSummary,
        generation: number,
    ): Promise<ChunkFetchOutcome> => {
        const failure = (status: number | null): ChunkFetchOutcome => ({
            sequence: summary.sequence,
            step: summary.step,
            ok: false,
            status,
        });

        const attemptOnce = async (): Promise<ChunkFetchOutcome> => {
            let response: Response;

            try {
                response = await fetch(
                    `/deployments/${deploymentIdRef.current}/logs/content?sequence=${summary.sequence}`,
                    {
                        credentials: 'same-origin',
                        headers: { Accept: 'text/plain' },
                    },
                );
            } catch {
                return failure(null);
            }

            if (!response.ok) {
                return failure(response.status);
            }

            // Session-expiry guard: an HTML login redirect is also a 200 —
            // only accept stored chunk bytes served as text/plain.
            const contentType = response.headers.get('Content-Type') ?? '';

            if (!contentType.toLowerCase().includes('text/plain')) {
                return failure(response.status);
            }

            try {
                const content = await response.text();

                return { sequence: summary.sequence, step: summary.step, ok: true, content };
            } catch {
                return failure(response.status);
            }
        };

        const first = await attemptOnce();

        // H1: a 429 must not hole the stream — retry this chunk once after a
        // short delay (still generation-guarded), then classify normally.
        if (!first.ok && first.status === 429) {
            await sleep(CHUNK_RETRY_DELAY_MS);

            if (isStale(generation)) {
                return first;
            }

            return attemptOnce();
        }

        return first;
    };

    const resolveChunks = async (
        summaries: DeploymentLogChunkSummary[],
        generation: number,
    ): Promise<{ chunks: DeploymentLogChunk[]; blockedAt: number | null }> => {
        // Skip sequences already held (follow-overlap refetches): their
        // content is on screen, and a transient refetch failure there must
        // not block the genuinely new tail.
        const held = new Set(chunksRef.current.map((chunk) => chunk.sequence));
        const fresh = summaries.filter((summary) => !held.has(summary.sequence));
        const outcomes = await Promise.all(fresh.map((summary) => fetchChunkOutcome(summary, generation)));

        return selectAppendableChunks(outcomes);
    };

    /** Appends a fetched page's appendable prefix and derives cursor/done. */
    const applyPage = async (data: LogPageData, generation: number): Promise<void> => {
        const { chunks: appendable, blockedAt } = await resolveChunks(data.chunks, generation);

        if (isStale(generation)) {
            return;
        }

        appendChunks(appendable);
        setPartialError(blockedAt !== null);

        const next = derivePageCursor(data, blockedAt, cappedRef.current);
        commitCursor(next.cursor, next.done);
    };

    const loadInitial = async (filter: string): Promise<void> => {
        const generation = ++generationRef.current;
        inFlightRef.current = true;

        stepFilterRef.current = filter;
        setStepFilter(filter);
        commitChunks([], false);
        commitCursor(null, false);
        setError(null);
        setPartialError(false);
        setLoading(true);
        setLoadingMore(false);

        try {
            const outcome = await fetchPage(filter, null);

            if (isStale(generation)) {
                return;
            }

            if (outcome.kind === 'not-found') {
                commitCursor(null, true);
                return;
            }

            if (outcome.kind === 'error') {
                lastFailedOpRef.current = 'initial';
                setError(outcome.message);
                return;
            }

            await applyPage(outcome.data, generation);
        } finally {
            if (!isStale(generation)) {
                setLoading(false);
                inFlightRef.current = false;
            }
        }
    };

    const loadMore = async (): Promise<void> => {
        if (inFlightRef.current || cappedRef.current || doneRef.current || cursorRef.current === null) {
            return;
        }

        const generation = generationRef.current;
        const pageCursor = cursorRef.current;
        inFlightRef.current = true;
        setLoadingMore(true);
        setError(null);

        try {
            const outcome = await fetchPage(stepFilterRef.current, pageCursor);

            if (isStale(generation)) {
                return;
            }

            if (outcome.kind === 'not-found') {
                commitCursor(null, true);
                return;
            }

            if (outcome.kind === 'error') {
                lastFailedOpRef.current = 'more';
                setError(outcome.message);
                return;
            }

            await applyPage(outcome.data, generation);
        } finally {
            if (!isStale(generation)) {
                setLoadingMore(false);
                inFlightRef.current = false;
            }
        }
    };

    const pollFollow = async (): Promise<void> => {
        if (!followRef.current || cappedRef.current || inFlightRef.current) {
            return;
        }

        const generation = generationRef.current;
        const last = chunksRef.current[chunksRef.current.length - 1];
        // Overlap window absorbs delayed/out-of-order chunks; the merge
        // dedupes by sequence. Initial/load-more pages do not overlap.
        const pageCursor = followPollCursor(last !== undefined ? last.sequence : null);
        inFlightRef.current = true;

        try {
            const outcome = await fetchPage(stepFilterRef.current, pageCursor);

            if (isStale(generation)) {
                return;
            }

            if (outcome.kind === 'not-found') {
                // No logs for this deployment/filter yet: stay in the empty
                // state and keep polling while the deployment is active.
                if (chunksRef.current.length === 0) {
                    setError(null);
                    setPartialError(false);
                    commitCursor(null, true);
                }
                return;
            }

            if (outcome.kind === 'error') {
                // Transient poll failures keep the logs already on screen;
                // only surface an error when there is nothing to show.
                if (chunksRef.current.length === 0) {
                    lastFailedOpRef.current = 'initial';
                    setError(outcome.message);
                }
                return;
            }

            setError(null);
            await applyPage(outcome.data, generation);
        } finally {
            if (!isStale(generation)) {
                inFlightRef.current = false;
            }
        }
    };

    /**
     * One final tail fetch on the non-terminal → terminal transition (H2):
     * pages from last+1 (cursor omitted while no chunks) even though follow
     * polling has just stopped, then stops for good.
     */
    const runFinalTail = async (): Promise<void> => {
        if (finalTailRunRef.current) {
            return;
        }

        const generation = generationRef.current;

        // A poll/page load may be in flight at the transition; wait for it
        // to settle (still generation-guarded) instead of racing it. The
        // budget is generous (60 s); if it ever expires, return WITHOUT
        // marking the tail as run so a later trigger can still fetch it.
        let waits = 0;

        while (inFlightRef.current && !isStale(generation) && waits < 240) {
            await sleep(250);
            waits += 1;
        }

        if (isStale(generation) || inFlightRef.current || finalTailRunRef.current) {
            return;
        }

        // Only now — immediately before issuing the fetch — mark it as run.
        finalTailRunRef.current = true;

        const last = chunksRef.current[chunksRef.current.length - 1];
        const pageCursor = last !== undefined ? last.sequence + 1 : null;
        inFlightRef.current = true;

        try {
            const outcome = await fetchPage(stepFilterRef.current, pageCursor);

            if (isStale(generation)) {
                return;
            }

            if (outcome.kind === 'not-found') {
                if (chunksRef.current.length === 0) {
                    setError(null);
                    setPartialError(false);
                    commitCursor(null, true);
                }
                return;
            }

            if (outcome.kind === 'error') {
                if (chunksRef.current.length === 0) {
                    lastFailedOpRef.current = 'initial';
                    setError(outcome.message);
                } else {
                    // Keep a retry affordance at the tail we failed to read.
                    setPartialError(true);
                    commitCursor(pageCursor, false);
                }
                return;
            }

            setError(null);
            await applyPage(outcome.data, generation);
        } finally {
            if (!isStale(generation)) {
                inFlightRef.current = false;
            }
        }
    };

    // Initial load per deployment; a filter change re-runs loadInitial itself.
    useEffect(() => {
        deploymentIdRef.current = deploymentId;
        void loadInitial('');

        return () => {
            generationRef.current += 1;
        };
        // loadInitial intentionally reads/writes refs only.
    }, [deploymentId]);

    useEffect(
        () => () => {
            generationRef.current += 1;
        },
        [],
    );

    // H2: exactly one final tail fetch when the deployment turns terminal.
    useEffect(() => {
        if (previousDeploymentIdRef.current !== deploymentId) {
            previousDeploymentIdRef.current = deploymentId;
            previousStatusRef.current = deploymentStatus;
            finalTailRunRef.current = false;
            return;
        }

        const wasNonTerminal = !isTerminalDeploymentStatus(previousStatusRef.current);
        const nowTerminal = isTerminalDeploymentStatus(deploymentStatus);
        previousStatusRef.current = deploymentStatus;

        if (wasNonTerminal && nowTerminal) {
            if (finalTailRunRef.current) {
                return;
            }

            // The run flag is set inside runFinalTail, only once the fetch
            // actually starts (LOW-1) — not here, before any waiting.
            void runFinalTail();
        } else if (!nowTerminal) {
            finalTailRunRef.current = false;
        }
        // runFinalTail reads refs only.
    }, [deploymentStatus, deploymentId]);

    // Follow polling: every 2 s while following an active deployment.
    // `done` only means "caught up" — new chunks can still arrive, so the
    // poll continues (with the overlap cursor) until terminal/capped.
    useEffect(() => {
        if (!follow || !pollAllowed) {
            return;
        }

        const interval = window.setInterval(() => {
            void pollFollow();
        }, POLL_INTERVAL_MS);

        return () => window.clearInterval(interval);
        // pollFollow reads refs only.
    }, [follow, pollAllowed, deploymentId]);

    const busy = loading || loadingMore;
    const followStatus = loading
        ? 'Loading logs…'
        : !pollAllowed
          ? follow
              ? 'Live updates stopped because this deployment is no longer active.'
              : 'Live updates paused.'
          : capped
            ? 'Live updates paused because the log view reached its display limit.'
            : follow
              ? 'Following new logs…'
              : 'Live updates paused.';

    const retry = (): void => {
        if (busy) {
            return;
        }

        // M1: retry the operation that failed — resume from the current
        // cursor when chunks are loaded, otherwise reload the first page.
        if (chunksRef.current.length > 0 && lastFailedOpRef.current === 'more') {
            void loadMore();
        } else {
            void loadInitial(stepFilterRef.current);
        }
    };

    return (
        <section className="rounded-xl border border-default bg-surface p-5 shadow-xs sm:p-6">
            <div className="flex flex-wrap items-center justify-between gap-3">
                <div className="flex items-center gap-2.5">
                    <span className="flex h-8 w-8 items-center justify-center rounded-lg border border-default bg-surface-muted text-muted">
                        <Icon name="terminal" className="h-4 w-4" />
                    </span>
                    <h2 className="text-base font-semibold text-ink">Logs</h2>
                </div>

                <p
                    id="deployment-log-follow-status"
                    role="status"
                    aria-live="polite"
                    className="text-xs text-subtle"
                >
                    {followStatus}
                </p>
            </div>

            <div className="mt-4 flex flex-wrap items-end gap-4">
                <div className="w-48">
                    <FormField label="Step" htmlFor="deployment-log-step-filter">
                        <SelectInput
                            id="deployment-log-step-filter"
                            value={stepFilter}
                            disabled={loading}
                            onChange={(event) => void loadInitial(event.target.value)}
                        >
                            <option value="">All steps</option>
                            {steps.map((step) => (
                                <option key={step} value={step}>
                                    {humanizeIdentifier(step)}
                                </option>
                            ))}
                        </SelectInput>
                    </FormField>
                </div>

                <label
                    className={`flex items-center gap-2 pb-2 text-sm font-medium ${
                        pollAllowed ? 'text-ink-soft' : 'text-subtle'
                    }`}
                >
                    <input
                        type="checkbox"
                        className="h-4 w-4 rounded border-strong accent-accent disabled:cursor-not-allowed"
                        checked={follow && pollAllowed}
                        disabled={!pollAllowed}
                        aria-describedby="deployment-log-follow-status"
                        onChange={(event) => setFollow(event.target.checked)}
                    />
                    Follow
                </label>
            </div>

            {error && (
                <div className="mt-4 flex flex-wrap items-center gap-3">
                    <Alert tone="error" className="min-w-0 flex-1">
                        {error}
                    </Alert>
                    <Button type="button" variant="secondary" disabled={busy} onClick={retry}>
                        Retry
                    </Button>
                </div>
            )}

            {loading && chunks.length === 0 ? (
                <div className="mt-4 rounded-xl border border-ink/20 bg-ink p-4 shadow-inner">
                    <SkeletonText lines={6} />
                </div>
            ) : chunks.length > 0 ? (
                <div
                    ref={scrollRef}
                    tabIndex={0}
                    role="log"
                    aria-label="Deployment logs"
                    className="mt-4 max-h-96 overflow-y-auto rounded-xl border border-ink/20 bg-ink p-4 shadow-inner focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-focus focus-visible:ring-offset-2"
                >
                    {chunks.map((chunk) => (
                        <div key={chunk.sequence} data-sequence={chunk.sequence}>
                            <pre className="font-mono text-xs leading-relaxed whitespace-pre-wrap break-words text-canvas sm:text-sm">
                                {chunk.error ? '[chunk unavailable]' : (chunk.content ?? '')}
                            </pre>
                        </div>
                    ))}
                </div>
            ) : (
                !loading &&
                !error &&
                !partialError && (
                    <p className="mt-4 rounded-lg border border-dashed border-strong bg-surface-muted/60 px-4 py-6 text-center text-sm text-muted">
                        No logs captured for this deployment yet.
                    </p>
                )
            )}

            {partialError && !error && !capped && (
                <p role="alert" className="mt-4 text-sm text-danger">
                    Some chunks failed to load — retry
                </p>
            )}

            {capped && (
                <p className="mt-4 text-sm text-muted">
                    {chunks.length >= MAX_RENDERED_CHUNKS
                        ? 'Showing first 1000 chunks — narrow by step filter.'
                        : 'Showing first ~2M characters of logs — narrow by step filter.'}
                </p>
            )}

            {!done && !capped && cursor !== null && (chunks.length > 0 || partialError) && (
                <div className="mt-4">
                    <Button type="button" variant="secondary" disabled={busy} onClick={() => void loadMore()}>
                        {loadingMore ? 'Loading logs…' : 'Load more logs'}
                    </Button>
                </div>
            )}
        </section>
    );
}
