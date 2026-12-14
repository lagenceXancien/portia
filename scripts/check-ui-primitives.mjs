// Enforces Avatawork / Portia Claude-like UI primitive rules at CI time:
// 1. Root scrollbar primitive in resources/assets/css/base.css: arrowless, floating pill caps, corner insets.
// 2. No inline [&::-webkit-scrollbar*] or [scrollbar-*] Tailwind hacks in Twig/JS.
// 3. Monospace token in css-variables.twig must resolve to a monospace font family.
// 4. Unified neutral charcoal primary CTA rule (--color-button-accent bound to --color-button).
// 5. No raw English date.toUTCString() native title= popups in time-element.js.
// 6. Operational provider-balance topbar alert stays confined to admin (never in /app).
import fs from 'node:fs';
import path from 'node:path';

const root = path.resolve(import.meta.dirname, '..');
const baseCssPath = path.join(root, 'resources/assets/css/base.css');
const cssVarsPath = path.join(root, 'resources/views/snippets/css-variables.twig');
const timeElementPath = path.join(root, 'resources/assets/js/base/time-element.js');
const topbarPath = path.join(root, 'resources/views/sections/topbar.twig');

const errors = [];

const baseCss = fs.readFileSync(baseCssPath, 'utf8');
const requiredBaseCss = [
    ['*::-webkit-scrollbar-button', 'Root scrollbar primitive must declare *::-webkit-scrollbar-button'],
    ['display: none', 'Root scrollbar primitive must hide browser arrow buttons (display: none)'],
    ['background-clip: content-box', 'Root scrollbar thumb must float inside borders via background-clip: content-box'],
    ['border-radius: 9999px', 'Root scrollbar thumb must use pill caps (border-radius: 9999px)'],
    ['.rounded-lg::-webkit-scrollbar-track', 'Root scrollbar must inset tracks inside rounded-lg boxes'],
    ['.rounded-xl::-webkit-scrollbar-track', 'Root scrollbar must inset tracks inside rounded-xl boxes'],
    ['.rounded-2xl::-webkit-scrollbar-track', 'Root scrollbar must inset tracks inside rounded-2xl boxes'],
];
for (const [needle, message] of requiredBaseCss) {
    if (!baseCss.includes(needle)) {
        errors.push(`resources/assets/css/base.css: ${message}`);
    }
}
if (baseCss.includes('::-webkit-scrollbar-button:single-button')) {
    errors.push('resources/assets/css/base.css: native arrow scrollbar rule (::-webkit-scrollbar-button:single-button) is forbidden');
}

const cssVars = fs.readFileSync(cssVarsPath, 'utf8');
if (!/--font-family-mono:\s*[^;\n]*monospace/.test(cssVars)) {
    errors.push('resources/views/snippets/css-variables.twig: --font-family-mono must resolve to a monospace font stack');
}
if (!/--color-button-accent:\s*var\(--color-button\)/.test(cssVars)) {
    errors.push('resources/views/snippets/css-variables.twig: --color-button-accent must alias var(--color-button) to keep one unified primary CTA');
}

const timeJs = fs.readFileSync(timeElementPath, 'utf8');
if (/setAttribute\(['"]title['"],\s*date\.toUTCString\(\)/.test(timeJs)) {
    errors.push('resources/assets/js/base/time-element.js: replace native title=date.toUTCString() with a localized custom tooltip');
}

const topbarTwig = fs.readFileSync(topbarPath, 'utf8');
if (/provider_down/.test(topbarTwig) && !/view_namespace\s*==\s*['"]admin['"]/.test(topbarTwig)) {
    errors.push('resources/views/sections/topbar.twig: provider-balance alert must be gated to view_namespace == "admin"');
}

function walkFiles(dir, extRe) {
    const out = [];
    if (!fs.existsSync(dir)) return out;
    for (const entry of fs.readdirSync(dir, { withFileTypes: true })) {
        const full = path.join(dir, entry.name);
        if (entry.isDirectory()) {
            out.push(...walkFiles(full, extRe));
        } else if (extRe.test(entry.name)) {
            out.push(full);
        }
    }
    return out;
}

const scanTargets = [
    ...walkFiles(path.join(root, 'resources/views'), /\.twig$/),
    ...walkFiles(path.join(root, 'resources/assets/js'), /\.js$/),
];
for (const file of scanTargets) {
    const rel = path.relative(root, file).replace(/\\/g, '/');
    const lines = fs.readFileSync(file, 'utf8').split(/\r?\n/);
    lines.forEach((line, idx) => {
        if (/\[scrollbar-|\[&::-webkit-scrollbar/.test(line)) {
            errors.push(`${rel}:${idx + 1}: ad-hoc inline scrollbar override detected — use .scrollbar, .scrollbar-hairline, or .no-scrollbar`);
        }
    });
}

if (errors.length > 0) {
    console.error(`check-ui-primitives: ${errors.length} écart(s) détecté(s) :\n${errors.join('\n')}`);
    process.exit(1);
}

console.log('check-ui-primitives: toutes les primitives UI Claude-like sont conformes');
