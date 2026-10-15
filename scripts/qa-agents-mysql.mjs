import { randomBytes } from 'node:crypto';
import { spawn } from 'node:child_process';
import { mkdtemp, mkdir, copyFile, rm, writeFile, readFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { resolve, join, dirname, sep } from 'node:path';
import { fileURLToPath } from 'node:url';
const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const scratch = await mkdtemp(join(tmpdir(), 'avatawork-mysql-'));
const project = 'avatawork-test-' + randomBytes(6).toString('hex');
const compose = ['compose', '-p', project, '-f', 'deploy/agents-api/compose.mysql-test.yml'];
const environment = { ...process.env, AVATAWORK_TEST_MYSQL_ROOT_PASSWORD: randomBytes(32).toString('hex'), AVATAWORK_TEST_MYSQL_PASSWORD: randomBytes(32).toString('hex'),
  ENVIRONMENT: 'test', DEBUG: 'false', CACHE: 'true', DB_DRIVER: 'mysql', DB_HOST: '127.0.0.1', DB_NAME: 'avatawork_test', DB_USER: 'avatawork_test', DB_UNIX_SOCKET: '', DB_CHARSET: 'utf8mb4', COMPOSE_PROGRESS: 'plain',
  AVATAWORK_E2E_RELEASE_AUTHENTICATED: '1', AVATAWORK_E2E_RUNTIME_ROOT: join(scratch, 'runtime'), AVATAWORK_E2E_REGISTRY_ROOT: scratch,
  AGENT_WORK_PROFILE: '', PRIVATE_STORAGE_DRIVER: 'local', JWT_TOKEN: randomBytes(32).toString('hex'),
  BYOK_KEK_KEYRING: JSON.stringify({ 1: randomBytes(32).toString('base64') }), BYOK_KEK_CURRENT_VERSION: '1',
  AUDIT_LOG_HMAC_KEYS: JSON.stringify({ 1: randomBytes(32).toString('base64') }), AUDIT_LOG_HMAC_CURRENT_VERSION: '1',
  AVATAWORK_MYSQL_QUALIFICATION: '1' };
environment.DB_PASSWORD = environment.AVATAWORK_TEST_MYSQL_PASSWORD;
function run(command, args, capture = false, input = null) {
  return new Promise((resolveRun, reject) => {
    const child = spawn(command, args, { cwd: root, env: environment, stdio: [input === null ? 'ignore' : 'pipe', 'pipe', 'pipe'] });
    let out = ''; let err = '';
    child.stdout.on('data', chunk => { out += chunk; if (!capture) process.stdout.write(chunk); });
    child.stderr.on('data', chunk => { err += chunk; if (!capture) process.stderr.write(chunk); });
    child.on('error', reject);
    child.on('close', code => code === 0 ? resolveRun(out.trim()) : reject(new Error(`${command} exited ${code}: ${capture ? err : 'see report'}`)));
    if (input !== null) child.stdin.end(input);
  });
}
try {
  await mkdir(join(scratch, 'runtime'), { recursive: true }); await mkdir(join(scratch, 'config/registry'), { recursive: true });
  await copyFile(join(root, 'config/registry/base.json'), join(scratch, 'config/registry/base.json'));
  await run('docker', [...compose, 'up', '-d', '--wait', '--wait-timeout', '180']);
  const address = await run('docker', [...compose, 'port', 'mysql', '3306'], true);
  if (!/^127\.0\.0\.1:\d+$/.test(address)) throw new Error('Unexpected test database binding');
  environment.DB_PORT = address.split(':')[1];
  if (process.argv.includes('--authenticated')) {
    await run(process.execPath, ['scripts/run-release-authenticated-e2e.mjs']);
  } else {
    await run(process.env.PHP_BINARY || 'php', ['-d', 'variables_order=EGPCS', '-d', 'zend.exception_ignore_args=1', 'scripts/qa-agents-mysql.php']);
  }
  const privateRoot = join(scratch, 'runtime', 'private', 'uploads');
  await mkdir(join(privateRoot, 'missions'), { recursive: true });
  const proof = `private-backup-proof-${project}`;
  await writeFile(join(privateRoot, 'missions', 'restore-proof.txt'), proof, { mode: 0o600 });
  const dump = await run('docker', [...compose, 'exec', '-T', 'mysql', 'sh', '-c',
    'MYSQL_PWD="$MYSQL_PASSWORD" exec mysqldump -uavatawork_test --single-transaction --routines --triggers --skip-comments avatawork_test'], true);
  const dumpPath = join(scratch, 'database.sql');
  await writeFile(dumpPath, dump + '\n', { mode: 0o600 });
  const bundlePath = join(scratch, 'joint-backup');
  const restoredPath = join(scratch, 'joint-restore');
  await run(process.env.PHP_BINARY || 'php', ['bin/missions-backup.php', `--sql-dump=${dumpPath}`, `--private=${privateRoot}`, `--bundle=${bundlePath}`, '--writers-paused']);
  await run(process.env.PHP_BINARY || 'php', ['bin/missions-backup.php', `--bundle=${bundlePath}`, `--restore-to=${restoredPath}`]);
  if ((await readFile(join(restoredPath, 'private', 'missions', 'restore-proof.txt'), 'utf8')) !== proof) throw new Error('Private file restore mismatch');
  await run('docker', [...compose, 'exec', '-T', 'mysql', 'sh', '-c',
    'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" exec mysql -uroot -e "CREATE DATABASE avatawork_restore CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"']);
  await run('docker', [...compose, 'exec', '-T', 'mysql', 'sh', '-c',
    'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" exec mysql -uroot avatawork_restore'], true, await readFile(join(restoredPath, 'database.sql')));
  const sourceCount = await run('docker', [...compose, 'exec', '-T', 'mysql', 'sh', '-c',
    'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" exec mysql -N -B -uroot avatawork_test -e "SELECT COUNT(*) FROM agent_work_record"'], true);
  const restoredCount = await run('docker', [...compose, 'exec', '-T', 'mysql', 'sh', '-c',
    'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" exec mysql -N -B -uroot avatawork_restore -e "SELECT COUNT(*) FROM agent_work_record"'], true);
  if (sourceCount !== restoredCount || Number(sourceCount) < 1) throw new Error('MySQL restored record count mismatch');
  console.log(`Joint MySQL/private restore: ${sourceCount} AgentWork records and 1 private-file checksum verified.`);
} finally {
  await run('docker', [...compose, 'down', '--volumes', '--remove-orphans']);
  if (!resolve(scratch).startsWith(resolve(tmpdir()) + sep)) throw new Error('Unexpected scratch location');
  await rm(scratch, { recursive: true, force: true });
}
