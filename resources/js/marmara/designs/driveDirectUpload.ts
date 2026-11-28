/**
 * Marmara AI fork (app/Marmara/README.md, Designs): the browser half of the
 * direct upload. The server opened a Drive resumable session for the file
 * (POST designs/upload/session) and answered its URI; the bytes go there in
 * 8 MiB chunks with Content-Range, without any token. Google answers 308
 * (with `Range: bytes=0-N`) while it wants more and 200/201 with the file
 * resource at the end. After a network error or a 5xx the upload asks Drive
 * how far it got (`Content-Range: bytes *\/size`) and continues from there.
 * https://developers.google.com/drive/api/guides/manage-uploads#resumable
 */

/** 8 MiB: Drive wants chunks in multiples of 256 KiB (all but the last). */
export const CHUNK_SIZE = 32 * 256 * 1024;

export type DirectUploadFailure = 'expired' | 'interrupted' | 'failed';

export class DirectUploadError extends Error {
    constructor(
        public readonly kind: DirectUploadFailure,
        /** Whether Drive confirmed any bytes (false: nothing reached it, e.g. CORS refused). */
        public readonly started: boolean,
        message?: string,
    ) {
        super(message ?? `Drive upload ${kind}`);
        this.name = 'DirectUploadError';
    }
}

export interface DriveFile {
    id: string;
    [key: string]: unknown;
}

interface PutAnswer {
    status: number;
    range: string | null;
    body: string;
}

interface DirectUploadOptions {
    file: File;
    sessionUri: string;
    signal: AbortSignal;
    chunkSize?: number;
    onProgress?: (sent: number, total: number) => void;
    onResuming?: () => void;
}

const abortError = (): DOMException =>
    new DOMException('Aborted', 'AbortError');

const put = (
    url: string,
    contentRange: string,
    body: Blob | null,
    signal: AbortSignal,
    onProgress?: (loaded: number) => void,
): Promise<PutAnswer> =>
    new Promise((resolve, reject) => {
        if (signal.aborted) {
            reject(abortError());

            return;
        }

        const xhr = new XMLHttpRequest();
        const onAbort = (): void => xhr.abort();

        xhr.open('PUT', url);
        xhr.setRequestHeader('Content-Range', contentRange);

        if (onProgress) {
            xhr.upload.addEventListener('progress', (event) =>
                onProgress(event.loaded),
            );
        }

        xhr.addEventListener('load', () => {
            signal.removeEventListener('abort', onAbort);
            resolve({
                status: xhr.status,
                range: xhr.getResponseHeader('Range'),
                body: xhr.responseText,
            });
        });
        // A network error, or a CORS refusal, which looks the same: status 0.
        xhr.addEventListener('error', () => {
            signal.removeEventListener('abort', onAbort);
            resolve({ status: 0, range: null, body: '' });
        });
        xhr.addEventListener('timeout', () => {
            signal.removeEventListener('abort', onAbort);
            resolve({ status: 0, range: null, body: '' });
        });
        xhr.addEventListener('abort', () => {
            signal.removeEventListener('abort', onAbort);
            reject(abortError());
        });
        signal.addEventListener('abort', onAbort, { once: true });
        xhr.send(body);
    });

/** `bytes=0-8388607` → 8388608; null when Drive has nothing yet. */
const confirmedFrom = (range: string | null): number | null => {
    const match = range?.match(/bytes=\d+-(\d+)/);

    return match ? Number(match[1]) + 1 : null;
};

const finished = (answer: PutAnswer): DriveFile | null => {
    if (answer.status !== 200 && answer.status !== 201) {
        return null;
    }

    let file: DriveFile;

    try {
        file = JSON.parse(answer.body) as DriveFile;
    } catch {
        throw new DirectUploadError('failed', true);
    }

    if (typeof file?.id !== 'string' || file.id === '') {
        throw new DirectUploadError('failed', true);
    }

    return file;
};

const retryable = (status: number): boolean =>
    status === 0 || status === 408 || status === 429 || status >= 500;

const wait = (ms: number, signal: AbortSignal): Promise<void> =>
    new Promise((resolve, reject) => {
        const timer = window.setTimeout(resolve, ms);

        signal.addEventListener(
            'abort',
            () => {
                window.clearTimeout(timer);
                reject(abortError());
            },
            { once: true },
        );
    });

const driveMessage = (body: string): string | undefined => {
    try {
        const message = (JSON.parse(body) as { error?: { message?: unknown } })
            .error?.message;

        return typeof message === 'string' ? message : undefined;
    } catch {
        return undefined;
    }
};

export const uploadToDrive = async ({
    file,
    sessionUri,
    signal,
    chunkSize = CHUNK_SIZE,
    onProgress,
    onResuming,
}: DirectUploadOptions): Promise<DriveFile> => {
    const total = file.size;
    let offset = 0;
    let started = false;
    // Whether the browser may read Google's Range header (exposed by CORS);
    // until it is seen, a chunk answered 308 counts as fully received.
    let rangeReadable = false;
    let failures = 0;

    while (true) {
        const end = Math.min(offset + chunkSize, total);
        const answer = await put(
            sessionUri,
            `bytes ${offset}-${end - 1}/${total}`,
            file.slice(offset, end),
            signal,
            (loaded) => onProgress?.(Math.min(total, offset + loaded), total),
        );

        const done = finished(answer);

        if (done) {
            onProgress?.(total, total);

            return done;
        }

        if (answer.status === 308) {
            const confirmed = confirmedFrom(answer.range);
            rangeReadable ||= answer.range !== null;
            offset = confirmed ?? (rangeReadable ? offset : end);
            started ||= offset > 0;
            failures = 0;
            onProgress?.(offset, total);
            continue;
        }

        if (answer.status === 404 || answer.status === 410) {
            throw new DirectUploadError('expired', started);
        }

        if (!retryable(answer.status)) {
            throw new DirectUploadError(
                'failed',
                started,
                driveMessage(answer.body),
            );
        }

        // Nothing confirmed yet and the first tries fail too: most likely
        // Google refuses the browser (CORS), so give up early for a fallback.
        failures += 1;

        if (failures > (started ? 8 : 2)) {
            throw new DirectUploadError('interrupted', started);
        }

        onResuming?.();
        await wait(Math.min(30000, 1000 * 2 ** (failures - 1)), signal);

        const status = await put(sessionUri, `bytes */${total}`, null, signal);
        const resumed = finished(status);

        if (resumed) {
            onProgress?.(total, total);

            return resumed;
        }

        if (status.status === 404 || status.status === 410) {
            throw new DirectUploadError('expired', started);
        }

        if (status.status === 308) {
            const confirmed = confirmedFrom(status.range);
            rangeReadable ||= status.range !== null;
            offset = confirmed ?? (rangeReadable ? 0 : offset);
            started ||= offset > 0;
            onProgress?.(offset, total);
        }
    }
};

/** Cancels the session on Drive (best effort; it expires on its own after a week). */
export const cancelDriveUpload = (sessionUri: string): void => {
    void fetch(sessionUri, {
        method: 'DELETE',
        mode: 'cors',
        keepalive: true,
    }).catch(() => undefined);
};
