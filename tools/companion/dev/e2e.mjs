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
//
// Phase 1 runs with AUTO_APPROVE. Phase 2 restarts the app without it and
// presses the real buttons of the window through Windows UI Automation
// (dev/click.ps1): Autoriser, Toujours pour ce dossier, Pour cette
// conversation (1 h), Refuser, Annuler, Retirer. Windows will pop up.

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
function startApp(autoApprove) {
  const env = { ...process.env, PORTIA_COMPANION_DATA_DIR: dataDir, PORTIA_COMPANION_AUTO_PAIR: "1" };
  delete env.PORTIA_COMPANION_AUTO_APPROVE;
  if (autoApprove) env.PORTIA_COMPANION_AUTO_APPROVE = "1";
  const child = spawn(exe, [], { env, stdio: ["ignore", "ignore", "pipe"] });
  child.stderr.on("data", (d) => appLog.push(d.toString()));
  return child;
}
let app = startApp(true);

// Presses a button of the Portia window by its accessible name.
function click(name, timeoutMs = 8000) {
  try {
    execFileSync("powershell", ["-NoProfile", "-ExecutionPolicy", "Bypass", "-File", path.join(here, "click.ps1"),
      "-ProcessId", String(app.pid), "-Name", name, "-TimeoutMs", String(timeoutMs)], { encoding: "utf8" });
    return true;
  } catch {
    return false;
  }
}
const config = () => JSON.parse(fs.readFileSync(path.join(dataDir, "config.json"), "utf8"));
const activityOf = (id) => JSON.parse(fs.readFileSync(path.join(dataDir, "activity.json"), "utf8")).find((a) => a.action_id === id);

try {
  // ------------------------------------------------------------ pairing
  const hello = await until(async () => (await get("/dev/state")).hellos[0]);
  ok(!!hello, "pairing approved and hello sent");
  ok(credentialExists(), "token stored in Windows Credential Manager");
  if (hello) {
    const b = hello.body;
    ok(b.platform === "windows" && b.version === "0.2.0" && !!b.name, "hello carries name, platform, version", b.name);
    ok(b.folders.length === 1 && b.folders[0].label === "Clients", "hello carries the authorized folder", b.folders[0]?.path);
  }

  // Pushes an action; `during(id)` runs while it waits (clicks, web decisions).
  async function run(kind, params, label, check, { conversation = { title: "Essai e2e" }, during } = {}) {
    const { id } = await post("/dev/push", { kind, params, conversation });
    if (during) await during(id);
    const r = await until(async () => (await get("/dev/results"))[id], kind === "run_command" ? 140000 : 20000);
    if (!r) return ok(false, label, "no result");
    r.id = id;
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
  const overwrite = activity.find((a) => a.kind === "write_file" && a.status === "done" && a.undo && !a.undo.created);
  ok(!!overwrite && fs.existsSync(path.join(dataDir, "backups", overwrite.action_id)), "overwrite kept a backup of the previous content");

  // =========================================== phase 2: real clicks, no auto-approve
  app.kill();
  await sleep(1500);
  const devis = path.join(tmp, "Devis");
  fs.mkdirSync(devis);
  fs.writeFileSync(path.join(devis, "devis.md"), "v1");
  const realClients = fs.realpathSync.native(allowed);
  const realDevis = fs.realpathSync.native(devis);
  fs.writeFileSync(path.join(dataDir, "config.json"), JSON.stringify({
    ...config(),
    folders: [{ path: realClients, label: "Clients" }, { path: realDevis, label: "Devis" }],
  }));
  app = startApp(false); // still linked: the token is in the Credential Manager
  await until(async () => (await get("/dev/state")).hellos.length >= 2);
  const conv = (id) => ({ id, title: "Préparer le devis" });
  const summary = "Mettre à jour le devis du client, sans toucher au reste";

  // A. click « Autoriser » on an overwrite, with a summary
  const wA = await run("write_file", { path: path.join(devis, "devis.md"), content: "v2", overwrite: true, summary }, "write: click « Autoriser » (real button)",
    (r) => r.status === "done" && fs.readFileSync(path.join(devis, "devis.md"), "utf8") === "v2",
    { conversation: conv("c-1"), during: async () => ok(click("Autoriser"), "approval card shows and « Autoriser » is pressed") });
  ok(activityOf(wA.id)?.summary === summary, "activity row keeps the summary");

  // B. « Toujours pour ce dossier » stores a rule for Clients
  await run("write_file", { path: path.join(allowed, "Regles", "regle.md"), content: "créé", overwrite: false }, "write: « Toujours pour ce dossier »",
    (r) => r.status === "done", { during: async () => ok(click("Toujours pour ce dossier"), "third choice offered and pressed") });
  ok(config().write_rules?.some((r) => r.toLowerCase() === realClients.toLowerCase()), "rule saved in config", JSON.stringify(config().write_rules));
  const wB = Object.entries(await get("/dev/results")).find(([, r]) => r.output?.path?.endsWith("regle.md"));

  // C. the rule covers the subtree: no dialog
  const wC = await run("write_file", { path: path.join(allowed, "Profond", "Encore", "auto.md"), content: "x", overwrite: false }, "write covered by the rule runs with no dialog",
    (r) => r.status === "done");
  ok(activityOf(wC.id)?.note === "Autorisé (règle)", "activity says « Autorisé (règle) »");
  // …but not another folder
  await run("write_file", { path: path.join(devis, "autre.md"), content: "x", overwrite: false }, "rule does not cover another folder (refused on the PC)",
    (r) => r.status === "refused" && r.error === "La personne a refusé sur son ordinateur." && !fs.existsSync(path.join(devis, "autre.md")),
    { during: async () => ok(click("Refuser"), "« Refuser » pressed") });

  // D. approval from the Chat
  const wD = await run("write_file", { path: path.join(devis, "chat.md"), content: "depuis le Chat", overwrite: false }, "write approved from the Chat",
    (r) => r.status === "done" && fs.existsSync(path.join(devis, "chat.md")),
    { during: async (id) => { await sleep(2000); await post("/dev/decision", { id, decision: "approved" }); } });
  ok(activityOf(wD.id)?.note === "Autorisé depuis le Chat", "activity says « Autorisé depuis le Chat »");
  await run("write_file", { path: path.join(devis, "non.md"), content: "x", overwrite: false }, "write refused from the Chat",
    (r) => r.status === "refused" && r.error === "La personne a refusé sur son ordinateur." && !fs.existsSync(path.join(devis, "non.md")),
    { during: async (id) => post("/dev/decision", { id, decision: "refused" }) });

  // E. commands: conversation grant, and web decisions ignored
  await run("run_command", { command: "Write-Output un", cwd: devis, summary: "Afficher un mot" }, "command: « Pour cette conversation (1 h) »",
    (r) => r.status === "done" && r.output.stdout.includes("un"),
    { conversation: conv("c-1"), during: async () => ok(click("Pour cette conversation (1 h)"), "conversation choice offered and pressed") });
  const k2 = await run("run_command", { command: "Write-Output deux", cwd: devis }, "same conversation: command runs with no dialog",
    (r) => r.status === "done" && r.output.stdout.includes("deux"), { conversation: conv("c-1") });
  ok(activityOf(k2.id)?.note === "Autorisé (règle)", "command row says « Autorisé (règle) »");
  await run("run_command", { command: "Write-Output trois", cwd: devis }, "web « approved » is ignored for a command: it waits for the PC",
    (r) => r.status === "refused",
    { conversation: conv("c-2"), during: async (id) => {
      await post("/dev/decision", { id, decision: "approved" });
      await sleep(6000);
      const s = await get("/dev/state");
      ok(!(await get("/dev/results"))[id], "no result after 6 s despite the web approval");
      ok(!s.decision_polls[id], "the app never asked the server for a command decision");
      ok(click("Refuser"), "decided on the PC instead");
    } });
  await run("run_command", { command: "Write-Output quatre", cwd: devis }, "no conversation id: no third choice",
    (r) => r.status === "refused",
    { conversation: { title: "Sans id" }, during: async () => {
      ok(!click("Pour cette conversation (1 h)", 2500), "« Pour cette conversation » absent");
      click("Refuser");
    } });

  // F. undo
  ok(click("Annuler l’écriture de devis.md") && (await until(async () => fs.readFileSync(path.join(devis, "devis.md"), "utf8") === "v1", 5000)), "undo restores the previous content");
  ok((await until(async () => activityOf(wA.id)?.undone, 3000)) === true, "row marked « Annulé »");
  ok(click("Annuler l’écriture de regle.md") && (await until(async () => !fs.existsSync(path.join(allowed, "Regles", "regle.md")), 5000)), "undo deletes a created file", wB?.[0]);
  fs.writeFileSync(path.join(devis, "chat.md"), "changé à la main");
  ok(click("Annuler l’écriture de chat.md"), "undo pressed on a changed file");
  await sleep(1500);
  ok(fs.readFileSync(path.join(devis, "chat.md"), "utf8") === "changé à la main" && !activityOf(wD.id)?.undone, "undo refused after a change: file left as is");

  // G. removing a folder removes its rule
  ok(click("Retirer le dossier Clients"), "« Retirer » the Clients folder");
  ok(await until(async () => (config().write_rules || []).length === 0, 5000), "its rule is gone with it");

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
