/**
 * Minimal JSON POST helper for the session JSON endpoints (deploy / cancel),
 * which return plain JSON rather than an Inertia page response.
 *
 * Inertia's router expects Inertia responses, so these endpoints are called
 * with fetch (mirroring how Environments/Show surfaces local errors for its
 * actions). The CSRF token comes from the `csrf-token` meta tag rendered by
 * the app layout, with the XSRF cookie as a fallback.
 */

export interface JsonPostResult {
    status: number;
    body: unknown;
}

export interface ApiErrorInfo {
    code: string | null;
    message: string | null;
    fieldErrors: Record<string, string>;
    deploymentId: string | null;
    requestId: string | null;
}

function csrfHeaders(): Record<string, string> {
    if (typeof document === 'undefined') {
        return {};
    }

    const meta = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]');

    if (meta && meta.content !== '') {
        return { 'X-CSRF-TOKEN': meta.content };
    }

    const cookie = document.cookie
        .split(';')
        .map((part) => part.trim())
        .find((part) => part.startsWith('XSRF-TOKEN='));

    // Laravel's VerifyCsrfToken expects the encrypted cookie value verbatim
    // in X-XSRF-TOKEN; decoding it would break the HMAC check.
    if (cookie) {
        return { 'X-XSRF-TOKEN': cookie.slice('XSRF-TOKEN='.length) };
    }

    return {};
}

export async function postJson(
    url: string,
    payload: Record<string, string>,
    extraHeaders: Record<string, string> = {},
): Promise<JsonPostResult> {
    const headers: Record<string, string> = {
        'Content-Type': 'application/json',
        Accept: 'application/json',
        'X-Requested-With': 'XMLHttpRequest',
        ...csrfHeaders(),
        ...extraHeaders,
    };

    const response = await fetch(url, {
        method: 'POST',
        credentials: 'same-origin',
        headers,
        body: JSON.stringify(payload),
    });

    const text = await response.text();
    let body: unknown = null;

    if (text !== '') {
        try {
            body = JSON.parse(text) as unknown;
        } catch {
            body = null;
        }
    }

    return { status: response.status, body };
}

function asRecord(value: unknown): Record<string, unknown> | null {
    return typeof value === 'object' && value !== null ? (value as Record<string, unknown>) : null;
}

function asString(value: unknown): string | null {
    return typeof value === 'string' && value !== '' ? value : null;
}

/**
 * Best-effort extraction of `{code, message, errors, deployment id}` from the
 * various JSON error shapes the API may return. Never throws.
 *
 * The canonical backend envelope is `{error:{code,message,details}}`, where
 * a 422 puts field messages under `details` (`{field:[msgs]}`) and a 409
 * already-running puts `details.deployment_id`. Flat `{errors}` / `{details}`
 * shapes are tolerated as fallbacks.
 */
export function apiErrorInfo(body: unknown): ApiErrorInfo {
    const root = asRecord(body);
    const nested = root ? asRecord(root['error']) : null;
    const data = root ? asRecord(root['data']) : null;
    const deployment = root ? asRecord(root['deployment']) : null;
    const meta = root ? asRecord(root['meta']) : null;

    const code = asString(nested?.['code']) ?? asString(root?.['code']);
    const message = asString(nested?.['message']) ?? asString(root?.['message']) ?? asString(root?.['error']);

    const details = asRecord(nested?.['details']);
    const rawFieldErrors = details ?? asRecord(root?.['errors']) ?? asRecord(root?.['details']);

    const fieldErrors: Record<string, string> = {};

    if (rawFieldErrors !== null) {
        for (const [field, value] of Object.entries(rawFieldErrors)) {
            if (typeof value === 'string') {
                fieldErrors[field] = value;
            } else if (Array.isArray(value)) {
                const first = value.find((item) => typeof item === 'string');

                if (typeof first === 'string') {
                    fieldErrors[field] = first;
                }
            }
        }
    }

    const deploymentId =
        asString(details?.['deployment_id']) ??
        asString(data?.['id']) ??
        asString(deployment?.['id']) ??
        asString(root?.['deployment_id']) ??
        asString(data?.['deployment_id']);

    const requestId = asString(meta?.['request_id']) ?? asString(root?.['request_id']);

    return { code, message, fieldErrors, deploymentId, requestId };
}

/** Append the server request id (UI-SPEC §6) to a user-facing error message. */
export function errorWithRequestId(message: string, requestId: string | null): string {
    return requestId === null ? message : `${message} (Request ID: ${requestId})`;
}

export function createdId(body: unknown): string | null {
    const data = asRecord(asRecord(body)?.['data']);

    return asString(data?.['id']);
}
