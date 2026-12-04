// Load measurement of the event server: opens N listening connections the way a
// subscriber does (POST, server-sent events), then watches them for a while and
// prints one line per second. Whatever happens to the server meanwhile (restart
// of Centrifugo, of the workers, signals sent from the application) shows in
// those lines and in the summary. No dependency: node load.mjs --help.
//
// A subscriber that loses its connection comes back the way Portia Desktop
// must: after a random wait that doubles with each failure (1 s, 2 s, 4 s …
// 30 s at most), and never again once the server answered "refused" (4501).
import http from 'node:http';
import { parseArgs } from 'node:util';

const { values: options } = parseArgs({
    options: {
        url: { type: 'string', default: 'http://app:8080/connection/uni_sse' },
        api: { type: 'string', default: 'http://centrifugo:3701/api' },
        count: { type: 'string', default: '1000' },
        rate: { type: 'string', default: '200' },
        watch: { type: 'string', default: '60' },
        prefix: { type: 'string', default: 'load' },
        help: { type: 'boolean', default: false },
    },
});

if (options.help) {
    console.log(`node load.mjs [--count 1000] [--rate 200] [--watch 60] [--prefix load]
       [--url http://app:8080/connection/uni_sse] [--api http://centrifugo:3701/api]

  --count   connections to open, each as "Bearer bench-<prefix><n>" (channel device:<prefix><n>)
  --rate    connections opened per second
  --watch   seconds the connections are watched once they are all open
  --api     Centrifugo's server API, used to time one signal per connection when
            REALTIME_API_KEY is set (the application's own publish point is timed
            by signal.php)`);
    process.exit(0);
}

const COUNT = Number(options.count);
const RATE = Number(options.rate);
const WATCH = Number(options.watch);
const BACKOFF_BASE = 1000;
const BACKOFF_CAP = 30000;
const REFUSED = 4501;

const target = new URL(options.url);
const agent = new http.Agent({ keepAlive: false, maxSockets: Infinity });
const started = Date.now();

/** What happened, counted by name: HTTP statuses, disconnect codes, socket errors. */
const seen = new Map();
const count = (name) => seen.set(name, (seen.get(name) ?? 0) + 1);

const subscribers = Array.from({ length: COUNT }, (_, index) => ({
    name: `${options.prefix}${index}`,
    state: 'idle', // idle | opening | open | waiting | refused
    failures: 0,
    attempts: 0,
    opened: [], // ms each successful connection took
    signals: [], // arrival time of each signal
    droppedAt: null,
    recoveries: [], // ms from a drop to the next open connection
}));

function open(subscriber) {
    subscriber.state = 'opening';
    subscriber.attempts++;
    const asked = Date.now();
    let settled = false;

    const lost = (reason) => {
        if (settled) {
            return;
        }
        settled = true;
        count(reason);
        if (subscriber.state === 'open' && subscriber.droppedAt === null) {
            subscriber.droppedAt = Date.now();
        }
        if (reason === `disconnect ${REFUSED}`) {
            subscriber.state = 'refused';
            return;
        }
        const wait = Math.random() * Math.min(BACKOFF_CAP, BACKOFF_BASE * 2 ** subscriber.failures);
        subscriber.failures++;
        subscriber.state = 'waiting';
        setTimeout(() => open(subscriber), wait);
    };

    const request = http.request(
        {
            agent,
            method: 'POST',
            hostname: target.hostname,
            port: target.port,
            path: target.pathname,
            headers: { 'Content-Type': 'application/json', Authorization: `Bearer bench-${subscriber.name}` },
        },
        (response) => {
            if (response.statusCode !== 200) {
                response.resume();
                lost(`http ${response.statusCode}`);
                return;
            }
            let pending = '';
            response.setEncoding('utf8');
            response.on('data', (chunk) => {
                pending += chunk;
                const lines = pending.split('\n');
                pending = lines.pop();
                for (const line of lines) {
                    if (!line.startsWith('data: ')) {
                        continue;
                    }
                    const push = JSON.parse(line.slice(6));
                    if (push.connect) {
                        subscriber.state = 'open';
                        subscriber.failures = 0;
                        subscriber.opened.push(Date.now() - asked);
                        if (subscriber.droppedAt !== null) {
                            subscriber.recoveries.push(Date.now() - subscriber.droppedAt);
                            subscriber.droppedAt = null;
                        }
                    } else if (push.pub) {
                        subscriber.signals.push(Date.now());
                    } else if (push.disconnect) {
                        lost(`disconnect ${push.disconnect.code}`);
                        request.destroy();
                    }
                }
            });
            response.on('end', () => lost('stream ended'));
            response.on('error', (error) => lost(`stream ${error.code ?? error.message}`));
        },
    );
    request.on('error', (error) => lost(`socket ${error.code ?? error.message}`));
    request.end('{}');
}

const states = () => {
    const totals = { idle: 0, opening: 0, open: 0, waiting: 0, refused: 0 };
    for (const subscriber of subscribers) {
        totals[subscriber.state]++;
    }
    return totals;
};

const seconds = () => ((Date.now() - started) / 1000).toFixed(1);
const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

function spread(values) {
    if (values.length === 0) {
        return null;
    }
    const sorted = [...values].sort((a, b) => a - b);
    const at = (share) => sorted[Math.min(sorted.length - 1, Math.floor(sorted.length * share))];
    return { n: sorted.length, median: at(0.5), p95: at(0.95), p99: at(0.99), max: sorted.at(-1) };
}

const line = () => {
    const totals = states();
    const signals = subscribers.reduce((sum, subscriber) => sum + subscriber.signals.length, 0);
    console.log(
        `t=${seconds()}s open=${totals.open} opening=${totals.opening} waiting=${totals.waiting} ` +
            `refused=${totals.refused} signals=${signals} seen=${JSON.stringify(Object.fromEntries(seen))}`,
    );
};

/** One signal per open connection through Centrifugo's own API: how long a signal takes to arrive. */
async function timeSignals() {
    const key = process.env.REALTIME_API_KEY ?? '';
    if (key === '') {
        return null;
    }
    const delays = [];
    let lost = 0;
    const queue = subscribers.filter((subscriber) => subscriber.state === 'open');
    const one = async (subscriber) => {
        const before = subscriber.signals.length;
        const sent = Date.now();
        const answer = await fetch(`${options.api}/publish`, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-API-Key': key },
            body: JSON.stringify({ channel: `device:${subscriber.name}`, data: { t: 'jobs' } }),
        });
        await answer.arrayBuffer();
        for (let waited = 0; waited < 5000 && subscriber.signals.length === before; waited += 2) {
            await sleep(2);
        }
        if (subscriber.signals.length === before) {
            lost++;
        } else {
            delays.push(subscriber.signals[before] - sent);
        }
    };
    await Promise.all(
        Array.from({ length: 20 }, async () => {
            for (let subscriber = queue.pop(); subscriber; subscriber = queue.pop()) {
                await one(subscriber);
            }
        }),
    );
    return { ...spread(delays), lost };
}

console.log(`opening ${COUNT} connections at ${RATE}/s on ${options.url}`);
const ticker = setInterval(line, 1000);

for (let index = 0; index < COUNT; index++) {
    open(subscribers[index]);
    if ((index + 1) % RATE === 0) {
        await sleep(1000);
    }
}
for (let waited = 0; waited < 120 && states().open + states().refused < COUNT; waited++) {
    await sleep(1000);
}
const allOpenAfter = seconds();
const first = {
    all_open_after_s: Number(allOpenAfter),
    states: states(),
    connect_ms: spread(subscribers.flatMap((subscriber) => subscriber.opened)),
    seen: Object.fromEntries(seen),
};
console.log(`READY ${JSON.stringify(first)}`);

const signalDelays = await timeSignals();
console.log(`SIGNALS ${JSON.stringify(signalDelays)}`);

console.log(`WATCHING ${WATCH}s`);
await sleep(WATCH * 1000);
clearInterval(ticker);

console.log(
    `SUMMARY ${JSON.stringify(
        {
            connections: COUNT,
            opening: first,
            signal_delay_ms: signalDelays,
            end_states: states(),
            signals_received: subscribers.reduce((sum, subscriber) => sum + subscriber.signals.length, 0),
            subscribers_dropped: subscribers.filter((subscriber) => subscriber.recoveries.length > 0 || subscriber.droppedAt !== null).length,
            still_dropped: subscribers.filter((subscriber) => subscriber.droppedAt !== null).length,
            recovery_ms: spread(subscribers.flatMap((subscriber) => subscriber.recoveries)),
            attempts: spread(subscribers.map((subscriber) => subscriber.attempts)),
            seen: Object.fromEntries(seen),
        },
        null,
        1,
    )}`,
);
process.exit(0);
