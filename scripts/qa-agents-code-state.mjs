import { execFileSync } from 'node:child_process';
import { createHash } from 'node:crypto';
import { readFile, writeFile, mkdir } from 'node:fs/promises';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const git = (...args) => execFileSync('git', args, { cwd: root, encoding: 'utf8', stdio: ['ignore', 'pipe', 'ignore'] });
const paths = [...new Set(git('ls-files', '-z', '--modified', '--others', '--exclude-standard').split('\0'))]
  .filter(path => path && path !== 'scripts/install-temporal-local-supervisor.ps1' && !path.startsWith('var/reports/'))
  .sort();
const files = [];
for (const path of paths) {
  try {
    const content = await readFile(resolve(root, path));
    files.push({ path, sha256: createHash('sha256').update(content).digest('hex') });
  } catch (error) {
    if (error.code !== 'ENOENT') throw error;
    files.push({ path, deleted: true });
  }
}
const report = { base_commit: git('rev-parse', 'HEAD').trim(), recorded_at_utc: new Date().toISOString(),
  note: 'Working tree changes, not a production qualification. Excludes the unrelated supervisor script and generated reports.',
  change_set_sha256: createHash('sha256').update(JSON.stringify(files)).digest('hex'), files };
await mkdir(resolve(root, 'var/reports'), { recursive: true });
await writeFile(resolve(root, 'var/reports/agents-api-code-state.json'), JSON.stringify(report, null, 2) + '\n');
console.log(JSON.stringify({ files: files.length, change_set_sha256: report.change_set_sha256 }));
