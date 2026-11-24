// End-to-end check of the companion against the mock server.
//
//   cargo build --manifest-path src-tauri/Cargo.toml   (debug build)
//   node dev/e2e.mjs
//
// Uses debug-only switches of the app:
//   PORTIA_COMPANION_DATA_DIR    settings and activity in a temp folder
//   PORTIA_COMPANION_AUTO_PAIR=1 starts pairing at launch, without opening the browser
//   PORTIA_COMPANION_AUTO_APPROVE=1 answers "Autoriser" to every approval
// None of them has any effect in a release build.

import { spawn, execFileSync } from "node:child_process";
import fs from "node:fs";
import os from "node:os";
import path from "node:path";
import { fileURLToPath } from "node:url";

const here = path.dirname(fileURLToPath(import.meta.url));
const root = path.resolve(here, "..");
const exe = path.join(root, "src-tauri", "target", "debug", "portia-companion.exe");
const PORT = 18787;
const base = `http://127.0.0.1:${PORT}`;
const CRED = "device-token.com.avatawork.portia.companion.dev";

let failures = 0;
const ok = (cond, label, extra = "") => {
  console.log(`${cond ? "PASS" : "FAIL"}  ${label}${extra ? "  " + extra : ""}`);
  if (!cond) failures++;
};
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
const get = async (p) => (await fetch(base + p)).json();
const post = async (p, body) =>
  (await fetch(base + p, { method: "POST", headers: { "content-type": "application/json" }, body: JSON.stringify(body || {}) })).json();
async function until(fn, ms = 20000) {
  const end = Date.now() + ms;
  while (Date.now() < end) {
    const v = await fn();
    if (v) return v;
    await sleep(250);
  }
  return null;
}
const credentialExists = () => {
  try {
    return execFileSync("cmdkey", ["/list:" + CRED], { encoding: "utf8" }).split(/\r?\n/).some((l) => /^\s+\S.*:\s/.test(l) && l.trim().endsWith(CRED));
  } catch {
    return false;
  }
};

// ---------------------------------------------------------------- fixture
const tmp = fs.mkdtempSync(path.join(os.tmpdir(), "portia-e2e-"));
const allowed = path.join(tmp, "Clients");
const outside = path.join(tmp, "Secret");
fs.mkdirSync(path.join(allowed, "Dossier A"), { recursive: true });
fs.mkdirSync(outside);
fs.writeFileSync(path.join(allowed, "note.txt"), "Bonjour, ceci est une note accentuée : é à ü.\n");
fs.writeFileSync(path.join(allowed, "image.bin"), Buffer.from([0x89, 0x50, 0x00, 0x01]));
fs.writeFileSync(path.join(allowed, "deja.txt"), "ancien");
fs.writeFileSync(path.join(outside, "secret.txt"), "ne pas lire");
execFileSync("cmd", ["/C", "mklink", "/J", path.join(allowed, "Raccourci"), outside]);
const dataDir = path.join(tmp, "data");
fs.mkdirSync(dataDir);
fs.writeFileSync(
  path.join(dataDir, "config.json"),
  JSON.stringify({ server_url: base, folders: [{ path: allowed, label: "Clients" }] })
);
try {
  execFileSync("cmdkey", ["/delete:" + CRED], { stdio: "ignore" });
} catch {}

// ---------------------------------------------------------------- start
const mock = spawn(process.execPath, [path.join(here, "mock-server.mjs")], {
  env: { ...process.env, PORT: String(PORT), HOLD_MS: "4000" },
  stdio: ["ignore", "pipe", "inherit"],
});
const mockLog = [];
mock.stdout.on("data", (d) => mockLog.push(d.toString()));
await sleep(600);

const appLog = [];
const app = spawn(exe, [], {
  env: {
    ...process.env,
    PORTIA_COMPANION_DATA_DIR: dataDir,
    PORTIA_COMPANION_AUTO_PAIR: "1",
    PORTIA_COMPANION_AUTO_APPROVE: "1",
  },
  stdio: ["ignore", "ignore", "pipe"],
});
app.stderr.on("data", (d) => appLog.push(d.toString()));

try {
  // ------------------------------------------------------------ pairing
  const hello = await until(async () => (await get("/dev/state")).hellos[0]);
  ok(!!hello, "pairing approved and hello sent");
  ok(credentialExists(), "token stored in Windows Credential Manager");
  if (hello) {
    const b = hello.body;
    ok(b.platform === "windows" && b.version === "0.1.0" && !!b.name, "hello carries name, platform, version", b.name);
    ok(b.folders.length === 1 && b.folders[0].label === "Clients", "hello carries the authorized folder", b.folders[0]?.path);
  }

  async function run(kind, params, label, check) {
    const { id } = await post("/dev/push", { kind, params, conversation: { title: "Essai e2e" } });
    const r = await until(async () => (await get("/dev/results"))[id], kind === "run_command" ? 140000 : 20000);
    if (!r) return ok(false, label, "no result");
    let pass = false;
    try {
      pass = check(r);
    } catch {}
    ok(pass, label, JSON.stringify({ ...r, output: r.output ? "…" : undefined }).slice(0, 220));
    return r;
  }
  const notAllowed = "Ce dossier n'est pas autorisé sur cet ordinateur. Ajoutez-le dans l'application Portia.";

  // -------------------------------------------------------- read actions
  await run("list_folder", { path: allowed }, "list_folder inside", (r) =>
    r.status === "done" && r.output.entries[0].kind === "folder" && r.output.entries.some((e) => e.name === "note.txt") && r.output.truncated === false && !!r.output.entries[0].modified);
  await run("read_file", { path: path.join(allowed, "note.txt") }, "read_file inside (UTF-8)", (r) =>
    r.status === "done" && r.output.content.includes("accentuée : é à ü") && r.output.truncated === false && r.output.size > 0);
  await run("read_file", { path: path.join(allowed, "image.bin") }, "read_file binary refused", (r) =>
    r.status === "failed" && r.error === "Ce fichier n'est pas un texte lisible.");
  await run("list_folder", { path: outside }, "list_folder outside refused", (r) => r.status === "failed" && r.error === notAllowed);
  await run("read_file", { path: path.join(outside, "secret.txt") }, "read_file outside refused", (r) => r.status === "failed" && r.error === notAllowed);
  await run("read_file", { path: allowed + "\\..\\Secret\\secret.txt" }, "read_file via .. refused", (r) => r.status === "failed" && r.error === notAllowed);
  await run("read_file", { path: path.join(allowed, "Raccourci", "secret.txt") }, "read_file via junction refused", (r) => r.status === "failed" && r.error === notAllowed);
  await run("read_file", { path: path.join(allowed, "NOTE.TXT").toUpperCase() }, "read_file case-insensitive", (r) => r.status === "done");
  await run("frobnicate", {}, "unknown kind fails", (r) => r.status === "failed");

  // ------------------------------------------------- approval-gated actions
  const target = path.join(allowed, "Nouveau", "Sous", "compte-rendu.md");
  await run("write_file", { path: target, content: "# Compte rendu\nÉté 2026\n", overwrite: false }, "write_file creates folders and file", (r) =>
    r.status === "done" && r.output.created === true && fs.readFileSync(target, "utf8") === "# Compte rendu\nÉté 2026\n");
  await run("write_file", { path: path.join(allowed, "deja.txt"), content: "x", overwrite: false }, "write_file no overwrite fails", (r) =>
    r.status === "failed" && fs.readFileSync(path.join(allowed, "deja.txt"), "utf8") === "ancien");
  await run("write_file", { path: path.join(allowed, "deja.txt"), content: "nouveau", overwrite: true }, "write_file overwrite", (r) =>
    r.status === "done" && r.output.created === false && fs.readFileSync(path.join(allowed, "deja.txt"), "utf8") === "nouveau");
  await run("write_file", { path: path.join(outside, "pirate.txt"), content: "x", overwrite: true }, "write_file outside refused", (r) =>
    r.status === "failed" && r.error === notAllowed && !fs.existsSync(path.join(outside, "pirate.txt")));
  await run("write_file", { path: path.join(allowed, "Raccourci", "pirate.txt"), content: "x", overwrite: true }, "write_file via junction refused", (r) =>
    r.status === "failed" && !fs.existsSync(path.join(outside, "pirate.txt")));

  await run("run_command", { command: 'Write-Output "Été $((Get-Location).Path)"; Write-Error "oups"; exit 3', cwd: allowed }, "run_command UTF-8, cwd, stderr, exit code", (r) =>
    r.status === "done" && r.output.exit_code === 3 && r.output.stdout.includes("Été") && r.output.stdout.toLowerCase().includes(fs.realpathSync.native(allowed).toLowerCase()) && r.output.stderr.includes("oups") && r.output.timed_out === false);
  await run("run_command", { command: "1..30000 | ForEach-Object { 'ligne numero ' + $_ }", cwd: allowed }, "run_command stdout capped at 64 KB", (r) =>
    r.status === "done" && Buffer.byteLength(r.output.stdout) <= 65536 && r.output.exit_code === 0);
  await run("run_command", { command: "Get-ChildItem", cwd: outside }, "run_command cwd outside refused", (r) => r.status === "failed" && r.error === notAllowed);
  if (process.env.E2E_TIMEOUT === "1") {
    await run("run_command", { command: "Start-Sleep -Seconds 600", cwd: allowed }, "run_command killed after 120 s", (r) =>
      r.status === "done" && r.output.timed_out === true && r.output.duration_ms < 135000);
  }

  // big file: body stays under 300 KB
  fs.writeFileSync(path.join(allowed, "gros.txt"), '"\\'.repeat(200000));
  await run("read_file", { path: path.join(allowed, "gros.txt") }, "read_file body under 300 KB", (r) =>
    r.status === "done" && r.bytes <= 300000 && r.output.truncated === true);

  // activity file written
  const activity = JSON.parse(fs.readFileSync(path.join(dataDir, "activity.json"), "utf8"));
  ok(activity.length > 10 && activity[0].status, "activity.json kept", `${activity.length} entries`);

  // ------------------------------------------------------------- 401
  await post("/dev/revoke");
  const gone = await until(async () => !credentialExists(), 15000);
  ok(!!gone, "401 deletes the token (Credential Manager entry gone)");
  const polls = (await get("/dev/state")).next_polls;
  await sleep(6000);
  ok((await get("/dev/state")).next_polls === polls, "no more polling after 401");
  ok(appLog.join("").includes("401"), "app logged the revocation");
} finally {
  app.kill();
  mock.kill();
  try {
    execFileSync("cmdkey", ["/delete:" + CRED], { stdio: "ignore" });
  } catch {}
  fs.writeFileSync(path.join(tmp, "app.log"), appLog.join(""));
  fs.writeFileSync(path.join(tmp, "mock.log"), mockLog.join(""));
  console.log(`\nLogs: ${tmp}`);
  console.log(failures ? `${failures} FAILED` : "ALL PASSED");
  process.exit(failures ? 1 : 0);
}
