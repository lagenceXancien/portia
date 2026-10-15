// Construit la version web des cahiers (serveur de recette) : node docs/recette/web/build-web.mjs
// Sortie : docs/recette/web/dist/ (index.html, <module>.html, shots/, api.php), à copier dans /var/www/cahiers/.
import { readFileSync, writeFileSync, mkdirSync, readdirSync, copyFileSync, rmSync, existsSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { execFileSync } from 'node:child_process';

const web = dirname(fileURLToPath(import.meta.url));
const rec = join(web, '..');
const out = join(web, 'dist');
const cfg = JSON.parse(readFileSync(join(rec, 'hub.config.json'), 'utf8'));
rmSync(out, { recursive: true, force: true });
mkdirSync(join(out, 'shots'), { recursive: true });

const page = (title, body) => `<!doctype html>
<html lang="fr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
<meta name="robots" content="noindex,nofollow"><title>${title}</title>
<script>window.CAHIER_API='api.php'</script></head><body>
${body}
</body></html>
`;

const shots = readdirSync(join(rec, 'shots'));
const tpl = readFileSync(join(rec, 'template.html'), 'utf8');
for (const { id } of cfg.modules) {
  const mod = JSON.parse(readFileSync(join(rec, `${id}.json`), 'utf8'));
  const map = {};
  for (const f of shots) {
    const m = f.match(new RegExp(`^${id}-([0-9.]+)\\.jpg$`));
    if (m) { map[m[1]] = `shots/${f}`; copyFileSync(join(rec, 'shots', f), join(out, 'shots', f)); }
  }
  const html = tpl
    .replace('/*__MODULE__*/', () => JSON.stringify(mod).replace(/</g, '\\u003c'))
    .replace('/*__SHOTS__*/', () => JSON.stringify(map))
    .replace(/<title>[^<]*<\/title>/, '');
  writeFileSync(join(out, `${id}.html`), page(`${mod.title} · Recette Portia`, html));
  console.log(id, Object.keys(map).length, 'captures');
}

execFileSync(process.execPath, [join(rec, 'hub.mjs')], { env: { ...process.env, CAHIER_WEB: '1' }, stdio: 'inherit' });
const hub = readFileSync(join(rec, 'dist', 'hub.html'), 'utf8').replace(/<title>[^<]*<\/title>/, '');
writeFileSync(join(out, 'index.html'), page('Recette Portia', hub));
copyFileSync(join(web, 'api.php'), join(out, 'api.php'));
if (!existsSync(join(out, 'index.html'))) throw new Error('index manquant');
console.log('ok', out);
