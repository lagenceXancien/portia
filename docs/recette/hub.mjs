// Assemble la page d'accueil : node docs/recette/hub.mjs
// Entrées : hub.config.json (modules, urls), <module>.json (étapes), snap/<module>/retours/*.json (retours lus avec ArtifactData out_dir),
//           snap/names.json facultatif ({ "<uid>": "Nom" }).
import { readFileSync, writeFileSync, existsSync, readdirSync, mkdirSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const dir = dirname(fileURLToPath(import.meta.url));
const read = (f) => JSON.parse(readFileSync(join(dir, f), 'utf8'));
const cfg = read('hub.config.json');
const names = existsSync(join(dir, 'snap/names.json')) ? read('snap/names.json') : {};
const rank = { block: 0, ko: 1 };
const sevRank = { bloquant: 0, 'gênant': 1, mineur: 2 };
const kos = [];

const modules = cfg.modules.map((m) => {
  const mod = read(`${m.id}.json`);
  const steps = mod.phases.flatMap((p) => p.steps);
  const title = Object.fromEntries(steps.map((s) => [s.id, s.title]));
  const stats = { testers: 0, ok: 0, remark: 0, ko: 0, block: 0 };
  const seen = new Set();
  const folder = join(dir, 'snap', m.id);
  const files = [];
  const walk = (d) => existsSync(d) && readdirSync(d, { withFileTypes: true }).forEach((e) => (e.isDirectory() ? walk(join(d, e.name)) : files.push(join(d, e.name))));
  walk(folder);
  for (const f of files.filter((f) => f.endsWith('.json'))) {
    const raw = JSON.parse(readFileSync(f, 'utf8'));
    const d = raw.data ?? raw; // out_dir écrit parfois l'enveloppe {id, data, version}
    if (!d.step || !title[d.step] || !d.uid || d.uid === 'probe') continue;
    seen.add(d.uid);
    if (d.status === 'ok' || d.status === 'remark' || d.status === 'ko' || d.status === 'block') stats[d.status]++;
    if (d.status === 'ko' || d.status === 'block') {
      kos.push({ module: mod.title, step: d.step, title: title[d.step], status: d.status, severity: d.severity || '', comment: d.comment || '', who: names[d.uid] || `Testeur ${[...seen].indexOf(d.uid) + 1}` });
    }
  }
  stats.testers = seen.size;
  const hours = Math.max(1, Math.round((steps.length * 4) / 60 * 2) / 2);
  return { id: m.id, title: mod.title, url: process.env.CAHIER_WEB ? `${m.id}.html` : m.url, titles: title, blurb: m.blurb, hook: mod.hook || m.blurb, cost: mod.cost || '', mins: steps.length * 3, phases: mod.phases.length, steps: steps.length, hours, stats };
});

kos.sort((a, b) => rank[a.status] - rank[b.status] || (sevRank[a.severity] ?? 3) - (sevRank[b.severity] ?? 3));
const data = { at: new Date().toISOString(), modules, kos };
const out = readFileSync(join(dir, 'hub.html'), 'utf8').replace('/*__DATA__*/', () => JSON.stringify(data).replace(/</g, '\\u003c'));
mkdirSync(join(dir, 'dist'), { recursive: true });
writeFileSync(join(dir, 'dist', 'hub.html'), out);
console.log('dist/hub.html', out.length, 'octets', modules.map((m) => `${m.id}:${m.stats.testers}t`).join(' '), kos.length, 'KO');
