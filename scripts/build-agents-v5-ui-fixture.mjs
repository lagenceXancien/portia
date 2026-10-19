// Builds static visual fixtures. Browser inspection is performed separately.
import { build } from 'esbuild';
import { readFileSync, writeFileSync, mkdirSync, copyFileSync } from 'node:fs';
import { execFileSync } from 'node:child_process';
import path from 'node:path';
const root = process.cwd(); const output = path.join(root, 'var/reports/agents-v5-ui');
mkdirSync(path.join(output, 'assets'), { recursive: true });
execFileSync(process.env.PHP_BINARY || 'C:/xampp/php/php.exe', ['tests/Fixtures/agents-v5-ui.php']);
await build({ entryPoints: ['tests/Fixtures/agents-v5-ui.js'], bundle: true, outfile: path.join(output, 'fixture.js'), format: 'iife', loader: { '.css': 'empty' }, plugins: [{ name: 'fixture-locales', setup(b) { b.onLoad({ filter: /base[\\/]translate\.js$/ }, args => ({ contents: readFileSync(args.path, 'utf8').replace(/import\.meta\.glob\([\s\S]*?\);/, '({});'), loader: 'js' })); } }] });
const manifest = JSON.parse(readFileSync('public/.vite/manifest.json', 'utf8'));
const css = ['resources/assets/css/index.css', 'resources/assets/css/icons.css'].map(key => readFileSync(path.join('public', manifest[key].file), 'utf8')).join('\n');
writeFileSync(path.join(output, 'assets/fixture.css'), css);
for (const match of css.matchAll(/url\(["']?(?:\/assets\/)?([^"')]+)["']?\)/g)) {
 const file = path.basename(match[1].split('?')[0]); if (file.startsWith('data:') || !/\.(woff2?|ttf)$/.test(file)) continue;
 copyFileSync(path.join('public/assets', file), path.join(output, 'assets', file));
}
console.log('Static fixture ready in ' + output);
