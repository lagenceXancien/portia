import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest';
import { readFileSync } from 'node:fs';
import {
    backoffCap,
    classify,
    createRealtime,
    Events,
    isFinal,
    listening,
    SILENCE,
    startRealtime,
    STEADY,
} from '../../resources/assets/js/app/realtime.js';

const STREAM = 'https://app.example.test/connection/uni_sse';
const encoder = new TextEncoder();

/** One stream the fake server holds open: the test pushes events, ends it or lets it go silent. */
function stream() {
    let controller;
    const body = new ReadableStream({ start(c) { controller = c; } });
    return {
        body,
        push(data) { controller.enqueue(encoder.encode(`data: ${JSON.stringify(data)}\n\n`)); },
        raw(text) { controller.enqueue(encoder.encode(text)); },
        end() { try { controller.close(); } catch { /* already closed */ } },
    };
}

/** A fetch that hands out the streams one by one, and records each request. */
function server() {
    const requests = [];
    const streams = [];
    const fetch = vi.fn((url, init) => {
        requests.push({ url, init });
        const next = streams.shift();
        if (next?.status) {
            return Promise.resolve({ ok: false, status: next.status, body: null });
        }
        const s = next ?? stream();
        init.signal.addEventListener('abort', () => s.end());
        return Promise.resolve({ ok: true, status: 200, body: s.body });
    });
    return { fetch, requests, streams };
}

const flush = async () => {
    for (let i = 0; i < 20; i++) {
        await Promise.resolve();
    }
};

describe('the browser listens on the event server', () => {
    let events;
    let fake;

    function listener(options = {}) {
        return createRealtime({
            url: STREAM,
            fetch: fake.fetch,
            dispatch: name => events.push(name),
            random: () => 0.5,
            ...options,
        });
    }

    beforeEach(() => {
        vi.useFakeTimers();
        events = [];
        fake = server();
    });
    afterEach(() => vi.useRealTimers());

    it('opens the stream with a POST and the session cookie of this site', async () => {
        listener().start();
        await flush();

        expect(fake.requests).toHaveLength(1);
        const { url, init } = fake.requests[0];
        expect(url).toBe(STREAM);
        expect(init.method).toBe('POST');
        expect(init.credentials).toBe('same-origin');
        expect(init.body).toBe('{}');
        expect(init.redirect).toBe('error');
    });

    it('tells the page on every connection, the first one included, and on every signal of work', async () => {
        const first = stream();
        const second = stream();
        fake.streams.push(first, second);
        listener().start();
        await flush();

        first.push({ connect: { client: 'c', subs: { 'user:u-1': {} } } });
        await flush();
        expect(events).toEqual(['realtime:connected']);

        first.push({ channel: 'user:u-1', pub: { data: { t: 'jobs' } } });
        first.push({ channel: 'user:u-1', pub: { data: { t: 'policy' } } });
        first.push({});
        await flush();
        expect(events).toEqual(['realtime:connected', 'realtime:jobs']);

        first.end();
        await flush();
        await vi.advanceTimersByTimeAsync(backoffCap(0));
        second.push({ connect: {} });
        await flush();
        expect(events).toEqual(['realtime:connected', 'realtime:jobs', 'realtime:connected']);
    });

    it('asks nothing while connected, however long it stays idle', async () => {
        const open = stream();
        fake.streams.push(open);
        listener().start();
        await flush();
        open.push({ connect: {} });

        for (let minute = 0; minute < 30; minute++) {
            await vi.advanceTimersByTimeAsync(25_000);
            open.push({});
            await vi.advanceTimersByTimeAsync(25_000);
            open.push({});
        }

        expect(fake.fetch).toHaveBeenCalledTimes(1);
    });

    it('takes a stream silent for a minute as dead, and comes back', async () => {
        const silent = stream();
        fake.streams.push(silent);
        listener().start();
        await flush();
        silent.push({ connect: {} });
        await flush();

        await vi.advanceTimersByTimeAsync(SILENCE - 1);
        expect(fake.fetch).toHaveBeenCalledTimes(1);
        await vi.advanceTimersByTimeAsync(1 + backoffCap(0));
        expect(fake.fetch).toHaveBeenCalledTimes(2);
    });

    it('waits longer after each failure, up to 30 seconds', async () => {
        const waits = [];
        const later = (fn, ms) => {
            if (ms !== SILENCE) {
                waits.push(ms);
            }
            return setTimeout(fn, ms);
        };
        // The server closes every stream at once, before admitting anyone.
        for (let i = 0; i < 8; i++) {
            const closed = stream();
            closed.end();
            fake.streams.push(closed);
        }
        listener({ random: () => 0.999999, setTimeout: later, clearTimeout }).start();

        for (let i = 0; i < 8; i++) {
            await flush();
            await vi.advanceTimersByTimeAsync(waits.at(-1) ?? 0);
        }

        expect(waits.slice(0, 7)).toEqual([999, 1999, 3999, 7999, 15999, 29999, 29999]);
    });

    it('starts the waits over only after a connection that held for a minute', async () => {
        const waits = [];
        const later = (fn, ms) => {
            if (ms !== SILENCE) {
                waits.push(ms);
            }
            return setTimeout(fn, ms);
        };
        const streams = Array.from({ length: 5 }, () => stream());
        fake.streams.push(...streams);
        listener({ random: () => 0.999999, setTimeout: later, clearTimeout }).start();
        await flush();

        // Admitted, then cut a moment later: being admitted proves nothing.
        for (const s of streams.slice(0, 3)) {
            s.push({ connect: {} });
            await vi.advanceTimersByTimeAsync(1_000);
            s.end();
            await flush();
            await vi.advanceTimersByTimeAsync(waits.at(-1));
        }
        expect(waits).toEqual([999, 1999, 3999]);

        // Held 59 seconds, pinged on the way: still not a good one.
        streams[3].push({ connect: {} });
        await vi.advanceTimersByTimeAsync(25_000);
        streams[3].push({});
        await vi.advanceTimersByTimeAsync(25_000);
        streams[3].push({});
        await vi.advanceTimersByTimeAsync(9_000);
        streams[3].end();
        await flush();
        expect(waits.at(-1)).toBe(7999);
        await vi.advanceTimersByTimeAsync(waits.at(-1));

        // Held a full minute: the next loss starts from the first wait.
        streams[4].push({ connect: {} });
        for (let s = 0; s < 3; s++) {
            await vi.advanceTimersByTimeAsync(STEADY / 3);
            streams[4].push({});
        }
        streams[4].end();
        await flush();
        expect(waits.at(-1)).toBe(999);
    });

    it('stops for good when the session is refused, and asks nothing more', async () => {
        const refused = stream();
        fake.streams.push(refused);
        const realtime = listener();
        realtime.start();
        await flush();

        refused.push({ disconnect: { code: 4501, reason: 'refused' } });
        await flush();
        await vi.advanceTimersByTimeAsync(10 * 60_000);

        expect(realtime.stopped).toBe(true);
        expect(fake.fetch).toHaveBeenCalledTimes(1);
        expect(events).toEqual(['realtime:stopped']); // once: what waits for a ring reads for itself again
        realtime.stop();
        expect(events).toEqual(['realtime:stopped']);
    });

    it('comes back after a disconnection that means later', async () => {
        const cut = stream();
        fake.streams.push(cut);
        listener().start();
        await flush();

        cut.push({ disconnect: { code: 3005, reason: 'expired' } });
        await flush();
        await vi.advanceTimersByTimeAsync(backoffCap(0));

        expect(fake.fetch).toHaveBeenCalledTimes(2);
    });

    it('comes back when the event server is busy or away, and stops when the address refuses', async () => {
        fake.streams.push({ status: 502 }, { status: 429 }, { status: 403 });
        const realtime = listener();
        realtime.start();
        await flush();
        await vi.advanceTimersByTimeAsync(backoffCap(0));
        await flush();
        await vi.advanceTimersByTimeAsync(backoffCap(1));
        await flush();
        await vi.advanceTimersByTimeAsync(10 * 60_000);

        expect(fake.fetch).toHaveBeenCalledTimes(3);
        expect(realtime.stopped).toBe(true);
        expect(events).toEqual(['realtime:stopped']);
    });

    it('starts only on a page that names a stream', () => {
        const named = { querySelector: () => ({ getAttribute: () => STREAM }) };
        const unnamed = { querySelector: () => null };
        const page = { href: 'https://app.example.test/app/chat', origin: 'https://app.example.test' };
        vi.stubGlobal('fetch', fake.fetch);

        expect(startRealtime(unnamed, page)).toBeNull();
        expect(fake.fetch).not.toHaveBeenCalled();
        expect(listening()).toBe(false);
        const realtime = startRealtime(named, page);
        expect(realtime).not.toBeNull();
        expect(listening()).toBe(true); // what the Chat's card asks before reading Portia on a timer (lot 5b)
        realtime.stop();
        expect(listening()).toBe(false);
        vi.unstubAllGlobals();
    });

    it('never opens a stream named on another origin than the page', async () => {
        vi.stubGlobal('fetch', fake.fetch);
        const local = { querySelector: () => ({ getAttribute: () => 'http://localhost:8000/connection/uni_sse' }) };
        const relative = { querySelector: () => ({ getAttribute: () => '/connection/uni_sse' }) };

        expect(startRealtime(local, { href: 'http://127.0.0.1:8000/app', origin: 'http://127.0.0.1:8000' })).toBeNull();
        expect(startRealtime(local, { href: 'https://localhost:8000/app', origin: 'https://localhost:8000' })).toBeNull();
        expect(startRealtime(local, { href: 'http://localhost/app', origin: 'http://localhost' })).toBeNull();
        await vi.advanceTimersByTimeAsync(10 * 60_000);
        expect(fake.fetch).not.toHaveBeenCalled();

        const same = startRealtime(relative, { href: 'http://127.0.0.1:8000/app', origin: 'http://127.0.0.1:8000' });
        expect(same).not.toBeNull();
        same.stop();
        expect(fake.requests[0].url).toBe('/connection/uni_sse');
        vi.unstubAllGlobals();
    });
});

describe('what the stream says', () => {
    it('reads the data of each event, across chunks, and ignores comments and other fields', () => {
        const events = new Events();
        expect(events.feed(': ping\n\nid: 1\ndata: {"connect"')).toEqual([]);
        expect(events.feed(':{}}\r\n\r\ndata: a\ndata: b\n\n')).toEqual(['{"connect":{}}', 'a\nb']);
    });

    it('treats an event longer than 64 KB as a lost connection', () => {
        expect(() => new Events().feed('data: ' + 'x'.repeat(65 * 1024))).toThrow();
    });

    it('classifies connections, signals and disconnections', () => {
        expect(classify('{"connect":{}}')).toEqual({ type: 'connected' });
        expect(classify('{"pub":{"data":{"t":"jobs"}}}')).toEqual({ type: 'signal', kind: 'jobs' });
        expect(classify('{"disconnect":{"code":4501}}')).toEqual({ type: 'disconnect', code: 4501 });
        expect(classify('{}')).toEqual({ type: 'nothing' });
        expect(classify('not json')).toEqual({ type: 'nothing' });
    });

    it('never comes back after a refusal, a wrong request or the connection limit', () => {
        expect([4500, 4501, 4999, 3500, 3504].every(isFinal)).toBe(true);
        expect([3001, 3004, 3005, 4001, 0].some(isFinal)).toBe(false);
    });

    it('waits 1, 2, 4 … 30 seconds at most', () => {
        expect([0, 1, 2, 3, 4, 5, 6, 40].map(backoffCap)).toEqual([1000, 2000, 4000, 8000, 16000, 30000, 30000, 30000]);
    });
});

describe('the layout names the stream', () => {
    const layout = readFileSync(new URL('../../resources/views/layouts/base.twig', import.meta.url), 'utf8');

    it('only when the event server is on, for a signed-in page not embedded in another', () => {
        const meta = layout.match(/\{% if ([^%]*) %\}\s*<meta name="avatawork-realtime-stream" content="\{\{ config\.realtime\.stream_url\|e\('html_attr'\) \}\}">\s*\{% endif %\}/);

        expect(meta).not.toBeNull();
        expect(meta[1]).toContain('config.realtime.enabled');
        expect(meta[1]).toContain('user is defined and user');
        expect(meta[1]).toContain('not embedded');
    });

    it('from the app entry', () => {
        const entry = readFileSync(new URL('../../resources/assets/js/app/index.js', import.meta.url), 'utf8');

        expect(entry).toMatch(/^startRealtime\(\);$/m);
    });
});
