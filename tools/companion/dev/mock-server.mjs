// Mock of the Portia companion protocol, for local testing only.
//
//   node dev/mock-server.mjs            (port 8787, or PORT=...)
//
// Protocol routes: see the companion brief. Extra test routes:
//   POST /dev/push     {kind, params, conversation?}  -> queues an action, returns {id}
//   GET  /dev/results                                  -> every result received, by action id
//   GET  /dev/files                                    -> every import file received, by action id (name, bytes)
//   GET  /dev/state                                    -> hellos, live tokens, counters
//   POST /dev/revoke                                   -> forgets every token (next call gets 401)
//   POST /dev/refuse-next-pairing                      -> the next pairing ends with 410 refused
//   POST /dev/decision {id, decision}                  -> decision given in Portia for an action:
//                                                         "approved" | "refused" | "always_folder" | "conversation_hour" | null
// Actions pushed keep params.summary and conversation {id, title} as given; any kind is
// accepted (browse, add_folder, pick_folder, remove_folder, remove_rule, undo, reveal…).
// GET /dev/state shows every hello (folders, rules, places).
// Pairings auto-approve on the third poll (two 202 answers first; APPROVE_AFTER=n to change).

import http from "node:http";
import { randomUUID, randomBytes } from "node:crypto";

const PORT = Number(process.env.PORT || 8787);
const HOLD_MS = Number(process.env.HOLD_MS || 25000);
const APPROVE_AFTER = Number(process.env.APPROVE_AFTER || 2); // pending answers before approval
const base = `http://127.0.0.1:${PORT}`;

const pairings = new Map();
const tokens = new Map(); // token -> device
const queue = [];
const waiters = new Set();
const results = {};
const files = {}; // action id -> { name, bytes } of the file an import sent
const hellos = [];
const decisions = {}; // action id -> null | approved | refused
const decisionPolls = {}; // action id -> GET /actions/{id} count
let refuseNext = false;
let nextPolls = 0;

const log = (...a) => console.log(new Date().toISOString().slice(11, 19), ...a);

function send(res, status, body) {
  if (body === undefined) {
    res.writeHead(status);
    return res.end();
  }
  const text = JSON.stringify(body);
  res.writeHead(status, { "content-type": "application/json; charset=utf-8" });
  res.end(text);
}

async function readJson(req) {
  const chunks = [];
  for await (const c of req) chunks.push(c);
  const raw = Buffer.concat(chunks);
  if (!raw.length) return {};
  try {
    return JSON.parse(raw.toString("utf8"));
  } catch {
    return null;
  }
}

function code() {
  const alphabet = "ABCDEFGHJKLMNPQRSTUVWXYZ23456789";
  const pick = () => alphabet[randomBytes(1)[0] % alphabet.length];
  return `${pick()}${pick()}${pick()}${pick()}-${pick()}${pick()}${pick()}${pick()}`;
}

function auth(req) {
  const h = req.headers.authorization || "";
  const token = h.startsWith("Bearer ") ? h.slice(7) : "";
  return tokens.get(token) ? token : null;
}

function wakeWaiter() {
  for (const w of waiters) {
    if (queue.length === 0) return;
    waiters.delete(w);
    w(queue.shift());
  }
}

const server = http.createServer(async (req, res) => {
  const url = new URL(req.url, base);
  const p = url.pathname;
  const m = (re) => p.match(re);
  let match;

  // ---------------------------------------------------------------- pairing
  if (req.method === "POST" && p === "/api/companion/pairings") {
    const body = await readJson(req);
    if (!body || !body.name || body.platform !== "windows" || !body.version) return send(res, 422, { error: "bad body" });
    const id = randomUUID();
    const p0 = { id, code: code(), secret: randomBytes(24).toString("hex"), polls: 0, refuse: refuseNext, device: body };
    refuseNext = false;
    pairings.set(id, p0);
    log("PAIRING created", p0.code, JSON.stringify(body));
    return send(res, 201, { id, code: p0.code, secret: p0.secret, verify_url: `${base}/verify/${p0.code}`, expires_in: 600, interval: 1 });
  }
  if (req.method === "POST" && (match = m(/^\/api\/companion\/pairings\/([^/]+)\/token$/))) {
    const pr = pairings.get(match[1]);
    const body = await readJson(req);
    if (!pr || !body || body.secret !== pr.secret) return send(res, 410, { status: "expired" });
    pr.polls++;
    log("PAIRING poll", pr.code, "#" + pr.polls);
    if (pr.polls <= APPROVE_AFTER) return send(res, 202, { status: "pending" });
    pairings.delete(pr.id);
    if (pr.refuse) return send(res, 410, { status: "refused" });
    const token = "dev_" + randomBytes(24).toString("hex");
    const device = { id: randomUUID(), name: pr.device.name };
    tokens.set(token, device);
    log("PAIRING approved", pr.code, "device", device.id);
    return send(res, 200, { status: "approved", token, device, account: { name: "Yves S." } });
  }
  if (req.method === "GET" && p.startsWith("/verify/")) {
    res.writeHead(200, { "content-type": "text/html; charset=utf-8" });
    return res.end(`<p>Mock : le code ${p.slice(8)} sera approuvé automatiquement.</p>`);
  }

  // -------------------------------------------------------------- dev tools
  if (req.method === "POST" && p === "/dev/push") {
    const body = (await readJson(req)) || {};
    const action = {
      id: randomUUID(),
      kind: body.kind,
      params: body.params || {},
      asked_at: new Date().toISOString(),
      conversation: body.conversation || { title: "Conversation de test" },
    };
    queue.push(action);
    log("PUSH", action.id, action.kind, JSON.stringify(action.params).slice(0, 200));
    wakeWaiter();
    return send(res, 200, { id: action.id });
  }
  if (req.method === "POST" && p === "/dev/decision") {
    const body = (await readJson(req)) || {};
    decisions[body.id] = body.decision ?? null;
    log("DECISION", body.id, body.decision);
    return send(res, 200, { ok: true });
  }
  if (req.method === "GET" && p === "/dev/results") return send(res, 200, results);
  if (req.method === "GET" && p === "/dev/files") return send(res, 200, files);
  if (req.method === "GET" && p === "/dev/state")
    return send(res, 200, { hellos, tokens: tokens.size, queue: queue.length, waiting: waiters.size, next_polls: nextPolls, decision_polls: decisionPolls });
  if (req.method === "POST" && p === "/dev/revoke") {
    tokens.clear();
    log("REVOKE all tokens");
    return send(res, 200, { ok: true });
  }
  if (req.method === "POST" && p === "/dev/refuse-next-pairing") {
    refuseNext = true;
    return send(res, 200, { ok: true });
  }

  // ------------------------------------------------------------ authorized
  if (p.startsWith("/api/companion/")) {
    const token = auth(req);
    if (!token) {
      log("401", req.method, p);
      return send(res, 401, { error: "unauthorized" });
    }
    if (req.method === "POST" && p === "/api/companion/hello") {
      const body = await readJson(req);
      hellos.push({ at: new Date().toISOString(), body });
      log("HELLO", JSON.stringify(body));
      return send(res, 200, { device: tokens.get(token), account: { name: "Yves S." } });
    }
    if (req.method === "GET" && p === "/api/companion/actions/next") {
      nextPolls++;
      if (queue.length) return send(res, 200, queue.shift());
      let done = false;
      const finish = (action) => {
        if (done) return;
        done = true;
        clearTimeout(timer);
        waiters.delete(finish);
        if (action) send(res, 200, action);
        else send(res, 204);
      };
      const timer = setTimeout(() => finish(null), HOLD_MS);
      req.on("close", () => {
        if (!done) {
          done = true;
          clearTimeout(timer);
          waiters.delete(finish);
        }
      });
      waiters.add(finish);
      return;
    }
    if (req.method === "GET" && (match = m(/^\/api\/companion\/actions\/([^/]+)$/))) {
      decisionPolls[match[1]] = (decisionPolls[match[1]] || 0) + 1;
      return send(res, 200, { decision: decisions[match[1]] ?? null });
    }
    if (req.method === "POST" && (match = m(/^\/api\/companion\/actions\/([^/]+)\/result$/))) {
      const raw = [];
      for await (const c of req) raw.push(c);
      const buf = Buffer.concat(raw);
      let body;
      try {
        body = JSON.parse(buf.toString("utf8"));
      } catch {
        return send(res, 422, { error: "bad json" });
      }
      results[match[1]] = { bytes: buf.length, ...body };
      const preview = JSON.stringify(body);
      log("RESULT", match[1], `${buf.length} B`, preview.length > 400 ? preview.slice(0, 400) + "…" : preview);
      return send(res, 200, { ok: true });
    }
    // PR 3: the file of an import, multipart. Portia files it and ends the action itself.
    if (req.method === "POST" && (match = m(/^\/api\/companion\/actions\/([^/]+)\/file$/))) {
      const raw = [];
      for await (const c of req) raw.push(c);
      const buf = Buffer.concat(raw);
      const head = buf.subarray(0, 1024).toString("utf8");
      const name = (head.match(/filename="([^"]*)"/) || [])[1] || "";
      const start = buf.indexOf("\r\n\r\n") + 4;
      const end = buf.lastIndexOf("\r\n--");
      files[match[1]] = { name, bytes: Math.max(0, end - start) };
      log("FILE", match[1], name, `${files[match[1]].bytes} B`);
      return send(res, 201, { target: "document", id: "mock-doc", name });
    }
    if (req.method === "DELETE" && p === "/api/companion/device") {
      tokens.delete(token);
      log("DEVICE deleted");
      return send(res, 204);
    }
  }
  send(res, 404, { error: "not found" });
});

server.listen(PORT, "127.0.0.1", () => log(`mock Portia on ${base} (hold ${HOLD_MS} ms)`));
