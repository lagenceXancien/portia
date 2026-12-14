`use strict`;

/**
 * The browser listens on the event server (docs/infrastructure/REALTIME.md, § 7 and § 9).
 *
 * A signed-in page keeps one stream open on its person's channel (« user:<id> »), with its session
 * cookie. The server only rings: on every connection, and on every signal, the page is told by a window
 * event (`realtime:connected`, `realtime:jobs`) and whoever listens reads the API; `realtime:stopped` says the page
 * stopped listening for good, so what waits for a ring has to read for itself again. Nothing is ever asked
 * on a timer: a lost connection comes back after a growing wait, and the waits start over only once a
 * connection held for a minute.
 */

/** The server pings every 25 s: a stream silent for this long is dead. */
export const SILENCE = 60_000;

/** A connection that held this long was a good one: the next loss starts the waits from the beginning. */
export const STEADY = 60_000;

/** The longest event read; longer, the connection is treated as lost. */
export const MAX_EVENT = 64 * 1024;

const BACKOFF_FIRST = 1_000;
const BACKOFF_CAP = 30_000;

/** The longest wait before coming back after `failures` failed attempts in a row: 1 s, 2 s, 4 s … 30 s. */
export function backoffCap(failures) {
    return Math.min(BACKOFF_FIRST * 2 ** Math.min(failures, 5), BACKOFF_CAP);
}

/**
 * Codes that mean « do not come back »: 4500-4999 not admitted with this session (logged out, ended,
 * another site), 3500 the request itself is wrong, 3504 this person already holds every connection
 * allowed.
 */
export function isFinal(code) {
    return (code >= 4500 && code <= 4999) || code === 3500 || code === 3504;
}

/** What one event's data says: connected, a signal (with its kind), a disconnection, or nothing. */
export function classify(data) {
    let push;
    try {
        push = JSON.parse(data);
    } catch {
        return { type: 'nothing' };
    }
    if (push === null || typeof push !== 'object' || Array.isArray(push)) {
        return { type: 'nothing' };
    }
    if ('connect' in push) {
        return { type: 'connected' };
    }
    if ('pub' in push) {
        return { type: 'signal', kind: push.pub?.data?.t ?? null };
    }
    if ('disconnect' in push) {
        return { type: 'disconnect', code: Number(push.disconnect?.code) || 0 };
    }

    return { type: 'nothing' };
}

/**
 * Server-sent events, read as they arrive: a blank line ends an event, `:` starts a comment, the `data`
 * lines of one event are joined with `\n`, other fields are ignored. Throws past MAX_EVENT.
 */
export class Events {
    constructor() {
        this.line = '';
        this.data = null;
    }

    feed(text) {
        const done = [];
        for (const char of text) {
            if (char !== '\n') {
                this.line += char;
                if (this.line.length + (this.data?.length ?? 0) > MAX_EVENT) {
                    throw new Error('event too long');
                }
                continue;
            }
            const line = this.line.endsWith('\r') ? this.line.slice(0, -1) : this.line;
            this.line = '';
            if (line === '') {
                if (this.data !== null) {
                    done.push(this.data);
                }
                this.data = null;
                continue;
            }
            const colon = line.indexOf(':');
            const field = colon === -1 ? line : line.slice(0, colon);
            let value = colon === -1 ? '' : line.slice(colon + 1);
            if (value.startsWith(' ')) {
                value = value.slice(1);
            }
            if (field === 'data') {
                this.data = this.data === null ? value : this.data + '\n' + value;
            }
        }

        return done;
    }
}

/**
 * One listener. Everything it touches is given, so that it is tested without a network or a clock:
 * `fetch`, `dispatch(name)`, `now()`, `random()`, `setTimeout`, `clearTimeout`.
 */
export function createRealtime({
    url,
    fetch = globalThis.fetch?.bind(globalThis),
    dispatch = name => globalThis.dispatchEvent?.(new CustomEvent(name)),
    now = () => Date.now(),
    random = Math.random,
    setTimeout: later = globalThis.setTimeout.bind(globalThis),
    clearTimeout: cancel = globalThis.clearTimeout.bind(globalThis),
}) {
    let failures = 0;
    let upSince = null;
    let stopped = false;
    let controller = null;
    let retry = null;

    function stop() {
        const was = stopped;
        stopped = true;
        cancel(retry);
        retry = null;
        controller?.abort();
        if (!was) {
            dispatch('realtime:stopped');
        }
    }

    function lost() {
        if (stopped) {
            return;
        }
        if (upSince !== null && now() - upSince >= STEADY) {
            failures = 0;
        }
        upSince = null;
        const wait = Math.floor(Math.min(random(), 0.999999) * backoffCap(failures));
        failures += 1;
        retry = later(connect, wait);
    }

    /** What to do after one event: false when the connection is over. */
    function handle(data) {
        const push = classify(data);
        if (push.type === 'connected') {
            upSince = now();
            dispatch('realtime:connected');
        } else if (push.type === 'signal' && push.kind === 'jobs') {
            dispatch('realtime:jobs');
        } else if (push.type === 'disconnect') {
            if (isFinal(push.code)) {
                stop();
            }
            return false;
        }

        return true;
    }

    async function connect() {
        retry = null;
        if (stopped) {
            return;
        }
        controller = new AbortController();
        const own = controller;
        let silence = null;
        const quiet = () => {
            cancel(silence);
            silence = later(() => own.abort(), SILENCE);
        };

        try {
            quiet();
            const response = await fetch(url, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json' },
                body: '{}',
                cache: 'no-store',
                redirect: 'error',
                signal: own.signal,
            });
            // 429 and 5xx: the event server is busy or away. Anything else will not heal by itself.
            if (!response.ok || !response.body) {
                if (response.status !== 429 && response.status < 500) {
                    stop();
                }
                return;
            }

            const reader = response.body.getReader();
            const decoder = new TextDecoder();
            const events = new Events();
            for (;;) {
                const { value, done } = await reader.read();
                if (done) {
                    return;
                }
                quiet();
                for (const data of events.feed(decoder.decode(value, { stream: true }))) {
                    if (!handle(data)) {
                        own.abort();
                        return;
                    }
                }
            }
        } catch {
            // Cut, silent, too long or never opened: come back later.
        } finally {
            cancel(silence);
            if (controller === own) {
                controller = null;
            }
            lost();
        }
    }

    return {
        start() {
            if (!stopped && controller === null && retry === null) {
                connect();
            }
        },
        stop,
        get stopped() {
            return stopped;
        },
    };
}

/**
 * Starts listening when the page names a stream: only signed-in pages do, when the event server is on.
 * A stream on another origin than the page (the site opened as 127.0.0.1 while the stream is named on
 * localhost) is never opened: the server only admits the site's exact origin, and the browser would send
 * a refused preflight after every wait, for ever.
 */
export function startRealtime(doc = document, page = globalThis.location) {
    const url = doc.querySelector('meta[name="avatawork-realtime-stream"]')?.getAttribute('content');
    if (!url || !page || typeof fetch !== 'function' || typeof AbortController !== 'function') {
        return null;
    }
    let sameOrigin = false;
    try {
        sameOrigin = new URL(url, page.href).origin === page.origin;
    } catch {
        sameOrigin = false;
    }
    if (!sameOrigin) {
        return null;
    }
    const realtime = createRealtime({ url });
    realtime.start();
    current = realtime;

    return realtime;
}

/** The page's listening, once started; null when the page does not listen. */
let current = null;

/**
 * Whether this page listens on the event server (it named a stream it may open, and was not told to stop). A page
 * that does not is never rung: what it waits for, it has to read for itself, as before the event server.
 */
export function listening() {
    return current !== null && !current.stopped;
}
