// End-to-end check of the companion against the mock server.
//
//   cargo build --manifest-path src-tauri/Cargo.toml   (debug build)
//   node dev/e2e.mjs
//
// Uses debug-only switches of the app:
//   PORTIA_COMPANION_DATA_DIR    settings and activity in a temp folder
//   PORTIA_COMPANION_AUTO_PAIR=1 starts pairing at launch, without opening the browser
//   PORTIA_COMPANION_AUTO_APPROVE=1 approves every gated action without asking Portia
//   PORTIA_COMPANION_PICK_STUB=<file>  folder picker replaced by the file's content (empty = cancel)
//   PORTIA_COMPANION_STUB_REVEAL=1     « reveal » checks the path but opens no Explorer
// None of them has any effect in a release build (debug builds also use their
// own identifier, so they never meet an installed Portia).
//
// Phase 1 runs with AUTO_APPROVE. Phase 2 restarts the app without it: every
// gated action waits for a decision set on the mock (/dev/decision), as Portia
// would. Phase 2 includes one 120 s timeout, so the run takes about 4 minutes.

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
// Not under %TEMP%: that is inside AppData, which can never be added (0.4 hard rule).
const fixtureRoot = process.env.E2E_ROOT || "C:\\tmp";
fs.mkdirSync(fixtureRoot, { recursive: true });
const tmp = fs.mkdtempSync(path.join(fixtureRoot, "portia-e2e-"));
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
const pickFile = path.join(tmp, "pick.txt");
function startApp(autoApprove) {
  const env = {
    ...process.env,
    PORTIA_COMPANION_DATA_DIR: dataDir,
    PORTIA_COMPANION_AUTO_PAIR: "1",
    PORTIA_COMPANION_PICK_STUB: pickFile,
    PORTIA_COMPANION_STUB_REVEAL: "1",
  };
  delete env.PORTIA_COMPANION_AUTO_APPROVE;
  if (autoApprove) env.PORTIA_COMPANION_AUTO_APPROVE = "1";
  const child = spawn(exe, [], { env, stdio: ["ignore", "ignore", "pipe"] });
  child.stderr.on("data", (d) => appLog.push(d.toString()));
  return child;
}
let app = startApp(true);
const config = () => JSON.parse(fs.readFileSync(path.join(dataDir, "config.json"), "utf8"));
const activityOf = (id) => JSON.parse(fs.readFileSync(path.join(dataDir, "activity.json"), "utf8")).find((a) => a.action_id === id);

try {
  // ------------------------------------------------------------ pairing
  const hello = await until(async () => (await get("/dev/state")).hellos[0]);
  ok(!!hello, "pairing approved and hello sent");
  ok(credentialExists(), "token stored in Windows Credential Manager");
  if (hello) {
    const b = hello.body;
    ok(b.platform === "windows" && b.version === "0.7.0" && !!b.name, "hello carries name, platform, version", b.name);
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

  // import_file (PR 3): checked against the folders and the cap, then sent whole to its own route
  fs.writeFileSync(path.join(allowed, "Devis.pdf"), Buffer.alloc(300000, 7));
  const asked = { name: "Devis.pdf", target: "document", work_folder_id: "p1" };
  const imported = await run("import_file", { ...asked, path: path.join(allowed, "Devis.pdf"), max_bytes: 10485760 }, "import_file sends the file", (r) => r.status === "done" && r.output.id === "mock-doc");
  const sent = (await get("/dev/files"))[imported?.id];
  ok(sent?.name === "Devis.pdf" && sent?.bytes === 300000, "import_file: the file's own bytes, past the 300 KB of a result", JSON.stringify(sent));
  const heavy = await run("import_file", { ...asked, path: path.join(allowed, "Devis.pdf"), max_bytes: 1000 }, "import_file over its cap refused", (r) =>
    r.status === "failed" && r.error.startsWith("Ce fichier est trop volumineux"));
  ok(!(await get("/dev/files"))[heavy?.id], "import_file over its cap sends nothing");
  const away = await run("import_file", { ...asked, name: "secret.txt", path: path.join(outside, "secret.txt"), max_bytes: 10485760 }, "import_file outside refused", (r) =>
    r.status === "failed" && r.error === notAllowed);
  ok(!(await get("/dev/files"))[away?.id], "import_file outside sends nothing");

  // activity file written
  const activity = JSON.parse(fs.readFileSync(path.join(dataDir, "activity.json"), "utf8"));
  ok(activity.length > 10 && activity[0].status, "activity.json kept", `${activity.length} entries`);
  const overwrite = activity.find((a) => a.kind === "write_file" && a.status === "done" && a.undo && !a.undo.created);
  ok(!!overwrite && fs.existsSync(path.join(dataDir, "backups", overwrite.action_id)), "overwrite kept a backup of the previous content");

  // =========================================== phase 2: decisions come from Portia
  app.kill();
  await sleep(1500);
  const devis = path.join(tmp, "Devis");
  fs.mkdirSync(devis);
  fs.writeFileSync(path.join(devis, "devis.md"), "v1");
  fs.writeFileSync(path.join(devis, "plan.txt"), "plan");
  const realClients = fs.realpathSync.native(allowed);
  const realDevis = fs.realpathSync.native(devis);
  fs.writeFileSync(path.join(dataDir, "config.json"), JSON.stringify({ ...config(), folders: [{ path: realClients, label: "Clients" }] }));
  const hellosBefore = (await get("/dev/state")).hellos.length;
  app = startApp(false); // still linked: the token is in the Credential Manager
  await until(async () => (await get("/dev/state")).hellos.length > hellosBefore);
  const lastHello = async () => (await get("/dev/state")).hellos.at(-1).body;
  const polls = async (id) => (await get("/dev/state")).decision_polls[id] || 0;
  const decide = (decision) => async (id) => post("/dev/decision", { id, decision });
  const conv = (id) => ({ id, title: "Préparer le devis" });
  const refusedInPortia = "La personne a refusé dans Portia.";

  // pick_folder: the only way to add a folder
  fs.writeFileSync(pickFile, "");
  await run("pick_folder", {}, "pick_folder cancelled", (r) => r.status === "refused" && r.error === "Aucun dossier choisi.");
  fs.writeFileSync(pickFile, devis);
  await run("pick_folder", {}, "pick_folder adds the chosen folder", (r) =>
    r.status === "done" && r.output.label === "Devis" && r.output.path.toLowerCase() === realDevis.toLowerCase());
  ok(config().folders.some((f) => f.label === "Devis"), "folder saved in config");
  ok((await lastHello()).folders.some((f) => f.label === "Devis"), "hello sent with the new folder");
  await run("pick_folder", {}, "pick_folder on an authorized folder fails", (r) => r.status === "failed" && r.error === "Ce dossier est déjà autorisé.");
  fs.writeFileSync(pickFile, path.join(devis, "plan.txt"));
  await run("pick_folder", {}, "pick_folder on a file fails", (r) => r.status === "failed");

  // write_file: the four decisions
  const summary = "Mettre à jour le devis du client, sans toucher au reste";
  const wA = await run("write_file", { path: path.join(devis, "devis.md"), content: "v2", overwrite: true, summary }, "write: approved in Portia",
    (r) => r.status === "done" && fs.readFileSync(path.join(devis, "devis.md"), "utf8") === "v2", { conversation: conv("c-1"), during: decide("approved") });
  ok(activityOf(wA.id)?.note === "Autorisé dans Portia" && activityOf(wA.id)?.summary === summary, "activity: « Autorisé dans Portia » + summary");
  ok((await polls(wA.id)) > 0, "the app asked Portia for the decision");
  await run("write_file", { path: path.join(devis, "non.md"), content: "x", overwrite: false }, "write: refused in Portia",
    (r) => r.status === "refused" && r.error === refusedInPortia && !fs.existsSync(path.join(devis, "non.md")), { during: decide("refused") });
  const wB = await run("write_file", { path: path.join(allowed, "Regles", "regle.md"), content: "créé", overwrite: false }, "write: always_folder",
    (r) => r.status === "done", { during: decide("always_folder") });
  ok((config().write_rules || []).some((p) => p.toLowerCase() === realClients.toLowerCase()), "write rule saved for the folder");
  const helloRules = (await lastHello()).rules || [];
  ok(helloRules.length === 1 && helloRules[0].label === "Clients", "hello carries the rules", JSON.stringify(helloRules));
  const wC = await run("write_file", { path: path.join(allowed, "Profond", "auto.md"), content: "x", overwrite: false }, "write covered by the rule: no wait",
    (r) => r.status === "done");
  ok((await polls(wC.id)) === 0 && activityOf(wC.id)?.note === "Autorisé (règle)", "no decision asked, « Autorisé (règle) »");
  const wD = await run("write_file", { path: path.join(devis, "chat.md"), content: "x", overwrite: false }, "write: conversation_hour = plain approval",
    (r) => r.status === "done", { conversation: conv("c-9"), during: decide("conversation_hour") });
  ok((config().write_rules || []).length === 1, "no rule added by conversation_hour on a write");

  // run_command: the four decisions
  await run("run_command", { command: "Write-Output un", cwd: devis }, "command: approved", (r) => r.status === "done" && r.output.stdout.includes("un"), { during: decide("approved") });
  await run("run_command", { command: "Write-Output non", cwd: devis }, "command: refused", (r) => r.status === "refused" && r.error === refusedInPortia, { during: decide("refused") });
  await run("run_command", { command: "Write-Output af", cwd: devis }, "command: always_folder = plain approval", (r) => r.status === "done", { during: decide("always_folder") });
  ok((config().write_rules || []).length === 1, "no rule added by always_folder on a command");
  await run("run_command", { command: "Write-Output h1", cwd: devis }, "command: conversation_hour", (r) => r.status === "done", { conversation: conv("c-1"), during: decide("conversation_hour") });
  const k2 = await run("run_command", { command: "Write-Output h2", cwd: devis }, "same conversation: command runs with no wait", (r) => r.status === "done", { conversation: conv("c-1") });
  ok((await polls(k2.id)) === 0 && activityOf(k2.id)?.note === "Autorisé (règle)", "no decision asked, « Autorisé (règle) »");
  await run("run_command", { command: "Write-Output sansid", cwd: devis }, "conversation_hour without conversation id = plain approval",
    (r) => r.status === "done", { conversation: { title: "Sans id" }, during: decide("conversation_hour") });
  const k4 = await run("run_command", { command: "Write-Output sansid2", cwd: devis }, "…so the next one still needs a decision",
    (r) => r.status === "refused", { conversation: { title: "Sans id" }, during: decide("refused") });
  ok((await polls(k4.id)) > 0, "decision asked again");

  // ---------------------------------------------- explorer of this PC + add_folder (0.4)
  const realTmp = fs.realpathSync.native(tmp);
  const projets = path.join(tmp, "Projets");
  for (const d of ["Projets\\B dossier", "Projets\\a dossier", "Projets\\Caché", "Attente", "Refus", "Accord"]) fs.mkdirSync(path.join(tmp, d), { recursive: true });
  execFileSync("attrib", ["+h", path.join(projets, "Caché")]);
  execFileSync("cmd", ["/C", "mklink", "/J", path.join(projets, "Lien"), "C:\\Windows"]); // junction into a forbidden folder
  const home = os.homedir();
  const places = (await lastHello()).places || [];
  ok(places.some((p) => p.label === "Documents") && places.some((p) => p.path.toLowerCase() === fs.realpathSync.native(home).toLowerCase()),
    "hello carries the known places", places.map((p) => p.label).join(", "));
  await run("browse", {}, "browse at the roots: places then drives, no system drive root", (r) =>
    r.status === "done" && r.output.path === null && r.output.parent === null &&
    r.output.entries[0].kind === "place" && r.output.entries.some((e) => e.name === "Documents") &&
    !r.output.entries.some((e) => e.path.toLowerCase() === "c:\\") && r.output.entries.filter((e) => e.kind === "drive").every((e) => /^[A-Z]:\\$/.test(e.path)));
  await run("browse", { path: projets }, "browse a folder: subfolders sorted, hidden and junction skipped", (r) =>
    r.status === "done" && JSON.stringify(r.output.entries.map((e) => e.name)) === JSON.stringify(["a dossier", "B dossier"]) &&
    r.output.entries.every((e) => e.kind === "folder") && r.output.parent.toLowerCase() === realTmp.toLowerCase() && r.output.truncated === false);
  for (const [p, label] of [["C:\\Windows", "Windows"], ["C:\\Program Files", "Program Files"], [path.join(home, "AppData"), "AppData"], ["C:\\", "system drive root"], [path.join(projets, "Lien"), "junction to C:\\Windows"]]) {
    await run("browse", { path: p }, `browse refused: ${label}`, (r) => r.status === "failed" && r.error === "Ce dossier ne peut pas être ouvert.");
  }
  await run("browse", { path: "C:\\Users" }, "browse C:\\Users lists only this profile", (r) =>
    r.status === "done" && r.output.entries.length === 1 && r.output.entries[0].path.toLowerCase() === fs.realpathSync.native(home).toLowerCase());

  const a1 = await run("add_folder", { path: path.join(projets, "a dossier"), confirmed: true }, "add_folder confirmed: added at once",
    (r) => r.status === "done" && r.output.label === "a dossier");
  ok((await polls(a1.id)) === 0 && (await lastHello()).folders.some((f) => f.label === "a dossier"), "no decision asked, hello sent");
  await run("add_folder", { path: path.join(tmp, "Accord"), summary: "Autoriser le dossier Accord" }, "add_folder approved in Portia",
    (r) => r.status === "done" && config().folders.some((f) => f.label === "Accord"), { during: decide("approved") });
  await run("add_folder", { path: path.join(tmp, "Refus") }, "add_folder refused in Portia",
    (r) => r.status === "refused" && r.error === refusedInPortia && !config().folders.some((f) => f.label === "Refus"), { during: decide("refused") });
  for (const [p, label] of [["C:\\Windows", "Windows"], ["C:\\Program Files (x86)", "Program Files (x86)"], [path.join(home, "AppData", "Roaming"), "AppData"], ["C:\\", "drive root"], ["C:\\Users", "C:\\Users"], [path.join(projets, "Lien"), "junction to C:\\Windows"]]) {
    const r = await run("add_folder", { path: p, confirmed: true }, `add_folder forbidden: ${label}`, (r) => r.status === "failed" && r.error.startsWith("Ce dossier ne peut pas être ajouté"));
    if (r) ok((await polls(r.id)) === 0, `…without asking Portia (${label})`);
  }
  await run("add_folder", { path: path.join(projets, "a dossier"), confirmed: true }, "add_folder twice: already authorized", (r) => r.status === "failed" && r.error === "Ce dossier est déjà autorisé.");
  await run("add_folder", { path: path.join(allowed, "Dossier A"), confirmed: true }, "add_folder inside an authorized folder: already authorized", (r) => r.status === "failed" && r.error === "Ce dossier est déjà autorisé.");

  // nobody answers
  const t0 = Date.now();
  await run("add_folder", { path: path.join(tmp, "Attente") }, "add_folder with no decision for 120 s: refused",
    (r) => r.status === "refused" && r.error === "Personne n'a répondu dans Portia." && Date.now() - t0 >= 118000 && !config().folders.some((f) => f.label === "Attente"),
    { during: async () => { console.log("      (waiting 120 s…)"); await sleep(119000); } });

  // undo
  await run("undo", { action_id: wA.id }, "undo restores the previous content", (r) =>
    r.status === "done" && r.output.restored === true && fs.readFileSync(path.join(devis, "devis.md"), "utf8") === "v1");
  ok(activityOf(wA.id)?.undone === true, "row marked undone");
  await run("undo", { action_id: wA.id }, "undo twice fails", (r) => r.status === "failed");
  await run("undo", { action_id: wB.id }, "undo deletes a created file", (r) =>
    r.status === "done" && r.output.deleted === true && !fs.existsSync(path.join(allowed, "Regles", "regle.md")));
  fs.writeFileSync(path.join(devis, "chat.md"), "changé à la main");
  await run("undo", { action_id: wD.id }, "undo refused after a change", (r) =>
    r.status === "failed" && r.error.includes("modifié") && fs.readFileSync(path.join(devis, "chat.md"), "utf8") === "changé à la main");
  await run("undo", { action_id: "inconnu" }, "undo of an unknown action fails", (r) => r.status === "failed");

  // reveal (stubbed: no Explorer window)
  await run("reveal", { path: path.join(devis, "devis.md") }, "reveal inside an authorized folder", (r) => r.status === "done");
  await run("reveal", { path: path.join(outside, "secret.txt") }, "reveal outside refused", (r) => r.status === "failed" && r.error === notAllowed);

  // remove_rule, remove_folder
  await run("remove_rule", { path: allowed }, "remove_rule", (r) => r.status === "done" && r.output.removed === true);
  ok((config().write_rules || []).length === 0 && ((await lastHello()).rules || []).length === 0, "rule gone from config and hello");
  await run("remove_rule", { path: allowed }, "remove_rule again: removed false", (r) => r.status === "done" && r.output.removed === false);
  await run("write_file", { path: path.join(devis, "regle2.md"), content: "x", overwrite: false }, "always_folder on Devis", (r) => r.status === "done", { during: decide("always_folder") });
  await run("remove_folder", { path: realDevis.toUpperCase() }, "remove_folder (any case)", (r) => r.status === "done" && r.output.removed === true);
  ok(!config().folders.some((f) => f.label === "Devis") && (config().write_rules || []).length === 0, "folder and its rule removed");
  ok(!(await lastHello()).folders.some((f) => f.label === "Devis"), "hello sent without the folder");
  await run("read_file", { path: path.join(devis, "devis.md") }, "removed folder is no longer reachable", (r) => r.status === "failed" && r.error === notAllowed);
  await run("remove_folder", { path: realDevis }, "remove_folder again: removed false", (r) => r.status === "done" && r.output.removed === false);

  // ------------------------------------------------------------- 401
  await post("/dev/revoke");
  const gone = await until(async () => !credentialExists(), 15000);
  ok(!!gone, "401 deletes the token (Credential Manager entry gone)");
  const nextPolls = (await get("/dev/state")).next_polls;
  await sleep(6000);
  ok((await get("/dev/state")).next_polls === nextPolls, "no more polling after 401");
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
