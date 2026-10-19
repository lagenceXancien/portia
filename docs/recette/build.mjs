// Assemble un cahier : node docs/recette/build.mjs chat
// Entrées : template.html, <module>.json, <module>.shots.json (facultatif : clé de capture -> url d'asset)
import { readFileSync, writeFileSync, existsSync, mkdirSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const dir = dirname(fileURLToPath(import.meta.url));
const mod = process.argv[2];
if (!mod) throw new Error('usage: node build.mjs <module>');
const json = (f, d) => (existsSync(join(dir, f)) ? readFileSync(join(dir, f), 'utf8') : d);
const safe = (s) => JSON.stringify(JSON.parse(s)).replace(/</g, '\\u003c');
const title = JSON.parse(json(`${mod}.json`)).title;
const out = readFileSync(join(dir, 'template.html'), 'utf8')
  .replace('<title>Recette Avatawork</title>', () => `<title>Recette ${title}</title>`)
  .replace('/*__MODULE__*/', () => safe(json(`${mod}.json`)))
  .replace('/*__SHOTS__*/', () => safe(json(`${mod}.shots.json`, '{}')));
mkdirSync(join(dir, 'dist'), { recursive: true });
writeFileSync(join(dir, 'dist', `${mod}.html`), out);
console.log(`dist/${mod}.html`, out.length, 'octets');
