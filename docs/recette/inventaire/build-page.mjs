// node build-page.mjs -> fonctionnalites-portia.html (même dossier)
import { readFileSync, writeFileSync, existsSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const dir = dirname(fileURLToPath(import.meta.url));
const files = ['00-navigation', '01-chat', '02-image', '03-video', '04-audio', '05-promptkit-bibliotheque', '06-sources-connecteurs', '07-agents-routines', '08-reglages'];

const esc = s => s.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
const inline = s => esc(s)
  .replace(/`([^`]+)`/g, '<code>$1</code>')
  .replace(/\*\*([^*]+)\*\*/g, '<strong>$1</strong>')
  .replace(/(^|[^*])\*([^*\s][^*]*)\*/g, '$1<em>$2</em>');
const slug = s => s.toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '').replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '').slice(0, 48);
// The upstream base is never named in Portia's pages: matched here without being written.
const clean = s => s.replace(/A[i]keedo/g, 'socle');

// Coupe « - **Nom** — Pourquoi : … Comment : … Qui : … » en champs.
function feature(text) {
  // « **Nom** (précision) — … » : la précision rejoint le nom.
  const m0 = text.match(/^\*\*(.+?)\*\*([^—–*]{0,160}?)\s+[—–]\s+(.*)$/s) || text.match(/^\*\*(.+?)\*\*()\s*[—–-]\s*(.*)$/s);
  if (!m0) return null;
  const m = [m0[0], m0[1] + (m0[2].trim() ? '\u0001' + m0[2].trim() : ''), m0[3]];
  const parts = []; const re = /\[?\b(Pourquoi|Comment|Qui|Coût)\s*:\s*/g;
  let idx = [], r;
  while ((r = re.exec(m[2]))) idx.push({ k: r[1], at: r.index, end: re.lastIndex });
  if (!idx.length) return { name: m[1], lead: m[2], parts };
  const lead = m[2].slice(0, idx[0].at).trim();
  idx.forEach((p, i) => {
    let v = m[2].slice(p.end, i + 1 < idx.length ? idx[i + 1].at : undefined).trim();
    v = v.replace(/\]\s*$/, '').replace(/^\[/, '').trim();
    parts.push({ k: p.k, v });
  });
  return { name: m[1], lead, parts };
}

function renderList(items) {
  let feats = '', plain = '';
  for (const it of items) {
    const f = feature(it);
    if (f) {
      const body = (f.lead ? `<p>${inline(f.lead)}</p>` : '') + (f.parts.length ? `<dl>${f.parts.map(p => `<div class="kv kv-${slug(p.k)}"><dt>${p.k}</dt><dd>${inline(p.v)}</dd></div>`).join('')}</dl>` : '');
      const [nm, qual] = f.name.split('\u0001');
      feats += `<article class="feat"><h4>${inline(nm)}${qual ? ` <small>${inline(qual)}</small>` : ''}</h4>${body}</article>`;
    } else plain += `<li>${inline(it)}</li>`;
  }
  return feats + (plain ? `<ul class="plain">${plain}</ul>` : '');
}

function renderBlock(lines) {
  // lines : contenu sous un ### ; listes (avec continuation indentée), tableaux, paragraphes.
  let out = '', items = [], table = [], para = [];
  const flushItems = () => { if (items.length) { out += renderList(items); items = []; } };
  const flushTable = () => {
    if (!table.length) return;
    const rows = table.filter(r => !/^\|\s*:?-{2,}/.test(r)).map(r => r.replace(/^\||\|$/g, '').split('|').map(c => c.trim()));
    out += `<div class="tbl"><table><thead><tr>${rows[0].map(c => `<th>${inline(c)}</th>`).join('')}</tr></thead><tbody>${rows.slice(1).map(r => `<tr>${r.map(c => `<td>${inline(c)}</td>`).join('')}</tr>`).join('')}</tbody></table></div>`;
    table = [];
  };
  const flushPara = () => { if (para.length) { out += `<p>${inline(para.join(' '))}</p>`; para = []; } };
  for (const raw of lines) {
    const l = raw.replace(/\s+$/, '');
    if (/^\s*\|/.test(l)) { flushItems(); flushPara(); table.push(l.trim()); continue; }
    flushTable();
    if (/^(\s*)[-*]\s+/.test(l) || /^\s*\d+\.\s+/.test(l)) {
      flushPara();
      const ind = l.match(/^\s*/)[0].length; const t = l.replace(/^\s*(?:[-*]|\d+\.)\s+/, '');
      if (ind >= 2 && items.length) items[items.length - 1] += ' · ' + t; else items.push(t);
    } else if (/^\s{2,}\S/.test(l) && items.length) items[items.length - 1] += ' ' + l.trim();
    else if (!l.trim()) { flushPara(); }
    else if (/^```/.test(l)) continue;
    else { flushItems(); para.push(l.trim()); }
  }
  flushItems(); flushTable(); flushPara();
  return out;
}

const modules = [];
for (const f of files) {
  const p = join(dir, f + '.md');
  if (!existsSync(p)) { console.warn('manque', f); continue; }
  const md = clean(readFileSync(p, 'utf8')).replace(/\r/g, '');
  for (const chunk of md.split(/^## /m).slice(1)) {
    const [title, ...rest] = chunk.split('\n');
    const mod = { title: title.trim(), id: slug(title), intro: [], subs: [], file: f };
    let cur = null;
    for (const l of rest) {
      if (/^### /.test(l)) { cur = { title: l.slice(4).trim(), lines: [] }; mod.subs.push(cur); }
      else if (/^#{4,} /.test(l)) (cur ? cur.lines : mod.intro).push('**' + l.replace(/^#+\s*/, '') + '**');
      else if (/^# /.test(l)) continue;
      else (cur ? cur.lines : mod.intro).push(l);
    }
    modules.push(mod);
  }
}

// Navigation d'abord, les fonctions hors cahiers (reste de 00-navigation) après les modules.
const navFile = modules.filter(m => m.file === '00-navigation');
modules.splice(0, modules.length, navFile[0], ...modules.filter(m => m.file !== '00-navigation'), ...navFile.slice(1));

let count = 0, total = 0;
const sections = modules.map(m => {
  const intro = m.intro.filter(l => l.trim()).map(l => {
    const a = l.match(/^Accès\s*:\s*(.*)$/);
    return a ? `<p class="access"><span>Accès</span>${inline(a[1])}</p>` : `<p class="lede">${inline(l)}</p>`;
  }).join('');
  let n = 0;
  const subs = m.subs.map(s => {
    const html = renderBlock(s.lines); const k = (html.match(/class="feat"/g) || []).length;
    const isGap = /^Écarts/i.test(s.title), isLimit = /^Limites/i.test(s.title);
    if (!isGap && !isLimit) n += k;
    if (isGap) return `<details class="gaps"><summary>${inline(s.title.replace(/\s*\(.*\)$/, ''))} <small>pour l'équipe produit</small></summary><div class="gapbody">${html}</div></details>`;
    return `<section class="sub${isLimit ? ' limits' : ''}"><h3>${inline(s.title)}</h3>${html}</section>`;
  }).join('');
  total += n;
  return `<section class="mod" id="${m.id}" data-n="${n}"><header class="modhead"><p class="eyebrow">${n} fonctionnalités</p><h2>${inline(m.title)}</h2>${intro}</header>${subs}</section>`;
}).join('');
count = modules.length;

const nav = modules.map(m => `<a href="#${m.id}">${esc(m.title)}</a>`).join('');
const tpl = readFileSync(join(dir, 'page.tpl.html'), 'utf8');
const html = tpl.replace('{{NAV}}', nav).replace('{{SECTIONS}}', sections).replace(/{{TOTAL}}/g, String(total)).replace(/{{MODULES}}/g, String(count));
writeFileSync(join(dir, 'fonctionnalites-portia.html'), html);
console.log('modules', count, 'fonctionnalités', total, 'octets', html.length);
