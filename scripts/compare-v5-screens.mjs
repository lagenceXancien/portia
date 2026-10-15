// Screenshot the same screens on the Portia V5 reference and on Avatawork,
// side by side, so the design gap can be looked at rather than argued.
//
//   node scripts/compare-v5-screens.mjs [filter]
//
// Expects two local servers (see docs/fusion-v5.md, "Comparaison visuelle"):
//   PORTIA_URL   (default http://127.0.0.1:8095)  pristine Portia V5 reference
//   AVATAWORK_URL (default http://127.0.0.1:8096)  Avatawork on a copy of the local DB
// and the throwaway accounts written by their seed scripts:
//   PORTIA_CREDENTIALS, AVATAWORK_CREDENTIALS (JSON files {email, password}).
// Output: AVATAWORK_COMPARE_DIR (default ../comparaison-v5)/<screen>/{portia,avatawork}[-dark].png
import { chromium } from '@playwright/test';
import { mkdir, readFile } from 'node:fs/promises';
import path from 'node:path';

const root = path.resolve(import.meta.dirname, '..');
const apps = {
    portia: {
        url: process.env.PORTIA_URL ?? 'http://127.0.0.1:8095',
        credentials: process.env.PORTIA_CREDENTIALS
            ?? path.resolve(root, '../Portia-v5-reference/var/reference-credentials.json'),
    },
    avatawork: {
        url: process.env.AVATAWORK_URL ?? 'http://127.0.0.1:8096',
        credentials: process.env.AVATAWORK_CREDENTIALS
            ?? path.resolve(root, 'var/compare-credentials.json'),
    },
};
const outDir = process.env.AVATAWORK_COMPARE_DIR ?? path.resolve(root, '../comparaison-v5');

// [screen, portia path, avatawork path]. null = the screen does not exist on that side.
const screens = [
    ['dashboard', '/app', '/app'],
    ['chat', '/app/chat', '/app/chat'],
    ['imagine', '/app/imagine', '/app/imagine'],
    ['video', '/app/video', '/app/video'],
    ['writer', '/app/writer', '/app/presets'],
    ['transcriber', '/app/transcriber', '/app/transcriber'],
    ['voiceover', '/app/voiceover', '/app/voiceover'],
    ['voice-isolator', '/app/voice-isolator', '/app/voice-isolator'],
    ['classifier', '/app/classifier', '/app/classifier'],
    ['library', '/app/library', '/app/library'],
    ['library-images', '/app/library/images', '/app/library/images'],
    ['assistants', '/app/assistants', '/app/assistants'],
    ['models', '/app/models', '/app/models'],
    ['settings', '/app/settings', '/app/settings'],
    ['settings-general', '/app/settings/general', '/app/settings/general'],
    ['settings-account', '/app/settings/account', '/app/settings/account'],
    ['settings-security', '/app/settings/security', '/app/settings/security'],
    ['workspace', '/app/workspace', '/app/workspace'],
    ['billing', '/app/billing', '/app/billing'],
    ['admin', '/admin', '/admin'],
    ['admin-settings', '/admin/settings', '/admin/settings'],
    ['admin-plans', '/admin/plans', '/admin/plans'],
    ['admin-users', '/admin/users', '/admin/users'],
    ['admin-presets', '/admin/presets', '/admin/presets'],
    // Avatawork-only screens: compared against the closest Portia pattern by eye.
    ['work-folders', null, '/app/work-folders'],
    ['coach', null, '/app/coach'],
    ['veille', null, '/app/veille'],
    ['visual-studio', null, '/app/visual-studio'],
    ['explore', null, '/app/explore'],
    ['sources', null, '/app/sources'],
    ['editor', null, '/app/editor'],
    ['composer', null, '/app/composer'],
    ['missions', null, '/app/missions'],
];

async function login(page, app) {
    const { email, password } = JSON.parse(await readFile(app.credentials, 'utf8'));
    await page.goto(`${app.url}/login`, { waitUntil: 'domcontentloaded', timeout: 180_000 });
    await page.fill('input[name="email"]', email);
    await page.fill('input[name="password"]', password);
    await Promise.all([
        page.waitForURL(url => !url.pathname.startsWith('/login'), { timeout: 180_000 }),
        page.click('button[type="submit"]'),
    ]);
}

const filter = process.argv[2] ? new RegExp(process.argv[2]) : null;
// Playwright's bundled Chromium never finishes an Avatawork screenshot on this
// machine; the installed Edge does.
const browser = await chromium.launch({ channel: process.env.COMPARE_BROWSER ?? 'msedge' });
const errors = [];

for (const [name, app] of Object.entries(apps)) {
    const context = await browser.newContext({ viewport: { width: 1440, height: 900 }, locale: 'fr-FR' });
    const page = await context.newPage();
    page.on('pageerror', e => errors.push(`${name} ${page.url()}: ${e.message}`));
    await login(page, app);

    for (const [screen, portiaPath, avataworkPath] of screens) {
        const target = name === 'portia' ? portiaPath : avataworkPath;
        if (!target || (filter && !filter.test(screen))) {
            continue;
        }
        const dir = path.join(outDir, screen);
        await mkdir(dir, { recursive: true });
        for (const scheme of ['light', 'dark']) {
            await page.emulateMedia({ colorScheme: scheme });
            try {
                await page.goto(`${app.url}${target}`, { waitUntil: 'networkidle', timeout: 180_000 });
            } catch {
                // networkidle never settles on streaming pages; the screenshot still tells.
            }
            await page.waitForTimeout(1_000);
            await page.screenshot({ path: path.join(dir, `${name}${scheme === 'dark' ? '-dark' : ''}.png`), timeout: 120_000 });
        }
        console.log(`${name.padEnd(9)} ${screen}`);
    }
    await context.close();
}

await browser.close();
if (errors.length) {
    console.log(`\n${errors.length} page errors:\n` + errors.join('\n'));
}
