import { randomBytes } from 'node:crypto';
import { spawn } from 'node:child_process';
import { createServer } from 'node:net';
import { mkdtemp, mkdir, copyFile, readFile, writeFile, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { resolve, join, dirname, sep } from 'node:path';
import { fileURLToPath } from 'node:url';
const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const scratch = await mkdtemp(join(tmpdir(), 'avatawork-temporal-'));
const temporalExe = join(root, 'var/temporal/cli/temporal.exe'); const rrExe = join(root, '.rr/rr.exe');
const password = `T-${randomBytes(24).toString('base64url')}!7`; const email = `temporal-${Date.now()}@example.test`;
const environment = { ...process.env, ENVIRONMENT: 'test', DEBUG: 'false', CACHE: 'true', DB_DRIVER: 'sqlite', SQLITE_PATH: join(scratch, 'app.sqlite'),
  AVATAWORK_E2E_SQLITE_PATH: join(scratch, 'app.sqlite'), AVATAWORK_E2E_EMAIL: email, AVATAWORK_E2E_PASSWORD: password,
  AVATAWORK_E2E_PROVIDER_BASE_URL: 'http://127.0.0.1:1', AVATAWORK_E2E_PROVIDER_API_KEY: 'unused-local-provider',
  AVATAWORK_E2E_RELEASE_AUTHENTICATED: '1', AVATAWORK_E2E_DETERMINISTIC_AGENTS: '1', AVATAWORK_E2E_TEMPORAL_PAUSE_AFTER_FIRST: '1',
  AVATAWORK_E2E_RUNTIME_ROOT: join(scratch, 'runtime'), AVATAWORK_E2E_REGISTRY_ROOT: scratch, AGENT_WORK_PROFILE: join(scratch, 'mission-profile.json'),
  PRIVATE_STORAGE_DRIVER: 'local', ACCESS_POLICY_MODE: 'enforce', JWT_TOKEN: randomBytes(32).toString('base64url'),
  BYOK_KEK_KEYRING: JSON.stringify({ 1: randomBytes(32).toString('base64') }), BYOK_KEK_CURRENT_VERSION: '1',
  AUDIT_LOG_HMAC_KEYS: JSON.stringify({ 1: randomBytes(32).toString('base64') }), AUDIT_LOG_HMAC_CURRENT_VERSION: '1' };
let temporal; let worker; let workflowId; let fixture;
function run(command, args, capture = false, env = environment) { return new Promise((resolveRun, reject) => {
  const child = spawn(command, args, { cwd: root, env, stdio: ['ignore', 'pipe', 'pipe'] }); let out = ''; let err = '';
  child.stdout.on('data', chunk => { out += chunk; if (!capture) process.stdout.write(chunk); }); child.stderr.on('data', chunk => { err += chunk; if (!capture) process.stderr.write(chunk); });
  child.on('error', reject); child.on('close', code => code === 0 ? resolveRun(out.trim()) : reject(new Error(`${command} exited ${code}: ${err}`)));
}); }
function background(command, args) { const output = []; const child = spawn(command, args, { cwd: root, env: environment, stdio: ['ignore', 'pipe', 'pipe'] });
  child.stdout.on('data', chunk => output.push(String(chunk))); child.stderr.on('data', chunk => output.push(String(chunk))); child.output = output; return child; }
async function freePort() { return new Promise((resolvePort, reject) => { const server = createServer(); server.once('error', reject); server.listen(0, '127.0.0.1', () => { const a = server.address(); server.close(error => error ? reject(error) : resolvePort(a.port)); }); }); }
async function waitUntil(check, timeout, label) { const end = Date.now() + timeout; let last; while (Date.now() < end) { try { const value = await check(); if (value) return value; } catch (error) { last = error; } await new Promise(resolveWait => setTimeout(resolveWait, 250)); } throw new Error(`${label} timed out${last ? ': ' + last.message : ''}`); }
async function stop(child) {
  if (!child || child.exitCode !== null) return;
  if (process.platform === 'win32' && child.pid) {
    await new Promise(resolveStop => { const killer = spawn('taskkill', ['/PID', String(child.pid), '/T', '/F'], { stdio: 'ignore' }); killer.on('error', () => resolveStop()); killer.on('close', () => resolveStop()); });
  } else { child.kill(); }
  await Promise.race([new Promise(resolveExit => child.once('close', resolveExit)), new Promise(resolveWait => setTimeout(resolveWait, 5000))]);
  if (child.exitCode === null) child.kill('SIGKILL');
}
try {
  await mkdir(join(scratch, 'runtime'), { recursive: true }); await mkdir(join(scratch, 'config/registry'), { recursive: true });
  await copyFile(join(root, 'config/registry/base.json'), join(scratch, 'config/registry/base.json'));
  const registryPath = join(scratch, 'config/registry/base.json'); const registry = JSON.parse(await readFile(registryPath, 'utf8'));
  registry.directory[0].models.push({ key: 'avatawork-e2e-agent', name: 'Temporal simulated agent', type: 'llm', enabled: true }); await writeFile(registryPath, JSON.stringify(registry));
  const bootstrap = JSON.parse((await run(process.env.PHP_BINARY || 'php', ['-d', 'variables_order=EGPCS', 'scripts/bootstrap-release-e2e.php'], true)).split(/\r?\n/).at(-1));
  const profile = JSON.parse(await readFile(environment.AGENT_WORK_PROFILE, 'utf8')); profile.poll_seconds = 8; await writeFile(environment.AGENT_WORK_PROFILE, JSON.stringify(profile));
  fixture = JSON.parse((await run(process.env.PHP_BINARY || 'php', ['-d', 'variables_order=EGPCS', 'scripts/qa-mission-temporal.php', 'create', bootstrap.workspace_id, bootstrap.user_id], true)).split(/\r?\n/).at(-1));
  const port = await freePort(); environment.TEMPORAL_ADDRESS = `127.0.0.1:${port}`; environment.TEMPORAL_NAMESPACE = 'default'; environment.AGENT_WORK_TASK_QUEUE = 'avatawork-missions-v1';
  temporal = background(temporalExe, ['server', 'start-dev', '--ip', '127.0.0.1', '--port', String(port), '--headless', '--db-filename', join(scratch, 'temporal.sqlite'), '--disable-config-file']);
  await waitUntil(async () => { const result = await run(temporalExe, ['workflow', 'list', '--address', environment.TEMPORAL_ADDRESS, '--disable-config-file'], true); return result !== null; }, 30000, 'Temporal server');
  const rrConfig = join(scratch, 'rr.yaml'); await writeFile(rrConfig, `version: "3"\nserver:\n  command: "php -d variables_order=EGPCS bin/missions-temporal-worker.php"\n  relay: pipes\ntemporal:\n  address: "${environment.TEMPORAL_ADDRESS}"\n  namespace: "default"\n  activities:\n    num_workers: 1\nlogs:\n  mode: production\n  level: info\n`);
  worker = background(rrExe, ['serve', '-c', rrConfig, '-w', root]);
  await waitUntil(async () => (await run(temporalExe, ['task-queue', 'describe', '--address', environment.TEMPORAL_ADDRESS, '--task-queue', environment.AGENT_WORK_TASK_QUEUE, '--disable-config-file'], true)).includes('roadrunner'), 30000, 'Temporal worker poller');
  workflowId = 'agent-work-' + fixture.run_id;
  await run(temporalExe, ['workflow', 'start', '--address', environment.TEMPORAL_ADDRESS, '--workflow-id', workflowId,
    '--type', 'Avatawork.Missions.RunV1', '--task-queue', environment.AGENT_WORK_TASK_QUEUE, '--input', JSON.stringify(fixture.run_id), '--input', '8', '--disable-config-file'], true);
  let duplicateRejected = false;
  try {
    await run(temporalExe, ['workflow', 'start', '--address', environment.TEMPORAL_ADDRESS, '--workflow-id', workflowId, '--fail-existing',
      '--type', 'Avatawork.Missions.RunV1', '--task-queue', environment.AGENT_WORK_TASK_QUEUE, '--input', JSON.stringify(fixture.run_id), '--input', '8', '--disable-config-file'], true);
  } catch (error) { duplicateRejected = /already|exists|running/i.test(error.message); }
  if (!duplicateRejected) throw new Error('Duplicate workflow dispatch was not rejected');
  await waitUntil(async () => { const status = JSON.parse(await run(process.env.PHP_BINARY || 'php', ['-d', 'variables_order=EGPCS', 'scripts/qa-mission-temporal.php', 'status', fixture.mission_id], true)); return status.session_id && status.status === 'running' ? status : null; }, 30000, 'First workflow activity');
  // Stop between activities, after Temporal durably recorded the first result.
  // Killing an activity in flight intentionally waits for its start-to-close timeout.
  await waitUntil(async () => !(await run(temporalExe, ['workflow', 'describe', '--address', environment.TEMPORAL_ADDRESS,
    '--workflow-id', workflowId, '--disable-config-file'], true)).includes('Pending Activities: 1'), 30000, 'First activity acknowledgement');
  await stop(worker); worker = null;
  const interrupted = JSON.parse(await run(process.env.PHP_BINARY || 'php', ['-d', 'variables_order=EGPCS', 'scripts/qa-mission-temporal.php', 'status', fixture.mission_id], true)); if (interrupted.status !== 'running') throw new Error('Mission did not remain durable during worker stop');
  worker = background(rrExe, ['serve', '-c', rrConfig, '-w', root]);
  await waitUntil(async () => (await run(temporalExe, ['task-queue', 'describe', '--address', environment.TEMPORAL_ADDRESS, '--task-queue', environment.AGENT_WORK_TASK_QUEUE, '--disable-config-file'], true)).includes('roadrunner'), 30000, 'Restarted Temporal worker');
  const complete = await waitUntil(async () => { const status = JSON.parse(await run(process.env.PHP_BINARY || 'php', ['-d', 'variables_order=EGPCS', 'scripts/qa-mission-temporal.php', 'status', fixture.mission_id], true)); return status.status === 'succeeded' ? status : null; }, 60000, 'Workflow recovery');
  if (!(complete.charged_credits > 0 && complete.charged_credits <= 0.1)) throw new Error('Recovered mission settlement mismatch');
  console.log(JSON.stringify({ local_simulation: true, workflow_started_once: true, worker_restart_recovered: true, status: complete.status, charged_credits: complete.charged_credits }));
} catch (error) {
  if (fixture) { try { process.stderr.write('Mission status: ' + await run(process.env.PHP_BINARY || 'php', ['-d', 'variables_order=EGPCS', 'scripts/qa-mission-temporal.php', 'status', fixture.mission_id], true) + '\n'); } catch {} }
  if (workflowId && environment.TEMPORAL_ADDRESS) { try { process.stderr.write(await run(temporalExe, ['workflow', 'describe', '--address', environment.TEMPORAL_ADDRESS, '--workflow-id', workflowId, '--disable-config-file'], true) + '\n'); } catch {} }
  if (worker?.output) process.stderr.write(worker.output.join('')); if (temporal?.output) process.stderr.write(temporal.output.join('')); throw error;
}
finally { await stop(worker); await stop(temporal); if (!resolve(scratch).startsWith(resolve(tmpdir()) + sep)) throw new Error('Unexpected scratch location'); await rm(scratch, { recursive: true, force: true, maxRetries: 10, retryDelay: 500 }); }
