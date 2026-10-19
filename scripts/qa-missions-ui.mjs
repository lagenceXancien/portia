// Isolated UI contract fixture; never calls the application database or providers.
import { chromium } from '@playwright/test';
import { build } from 'esbuild';
import { execFileSync } from 'node:child_process';
import { readFileSync, mkdirSync, writeFileSync } from 'node:fs';
import assert from 'node:assert/strict';
import path from 'node:path';
const directory = 'var/reports/missions-ui'; mkdirSync(directory, { recursive: true });
const html = execFileSync('php', ['scripts/render-missions-fixture.php'], { encoding: 'utf8' });
const js = await build({ stdin: { contents: "import Alpine from 'alpinejs'; import {MarkdownElement} from './resources/assets/js/base/markdown-element.js'; customElements.define('x-markdown', MarkdownElement); import {missionsView} from './resources/assets/js/app/missions.js'; window.Alpine=Alpine; Alpine.store('workspace',{id:'fixture-workspace'}); missionsView(); Alpine.start();", resolveDir: process.cwd() }, bundle: true, write: false, loader: { '.css': 'empty' }, format: 'iife', plugins: [{ name: 'fixture-locale', setup(build) { build.onLoad({ filter: /base[\\/]translate\.js$/ }, args => ({ contents: readFileSync(args.path, 'utf8').replace(/import\.meta\.glob\([\s\S]*?\);/, '({});'), loader: 'js' })); } }] });
const manifest = JSON.parse(readFileSync('public/.vite/manifest.json', 'utf8'));
const css = readFileSync(path.join('public', manifest['resources/assets/css/index.css'].file), 'utf8') + '\n' + readFileSync('resources/assets/css/icons.generated.css', 'utf8');
const browser = await chromium.launch({ headless: true });
const failures = []; const requests = []; let mission = null; let failOnce = true; let history = [];
try {
    const page = await browser.newPage({ viewport: { width: 1440, height: 1050 } });
    page.setDefaultTimeout(10000);
    page.on('pageerror', error => { failures.push(error.message); console.error('Browser:', error.message); });
    await page.route('http://127.0.0.1:17891/**', async route => {
        const request = route.request(); const url = new URL(request.url());
        if (url.pathname === '/fixture.js') return route.fulfill({ contentType: 'text/javascript', body: js.outputFiles[0].text });
        if (url.pathname === '/fixture.css') return route.fulfill({ contentType: 'text/css', body: css });
        if (!url.pathname.startsWith('/api/')) return route.fulfill({ contentType: 'text/html', body: html });
        assert.equal(request.headers()['x-workspace-id'], 'fixture-workspace');
        const respond = data => route.fulfill({ contentType: 'application/json', body: JSON.stringify(data) });
        if (url.pathname.endsWith('/events')) return route.fulfill({ status: 503, contentType: 'application/json', body: '{}' });
        if (url.pathname.endsWith('/catalogue')) return respond({ models: [{ id: 'qualified-fixture', tools: [] }] });
        if (url.pathname.includes('/workspaces/')) return respond({ users: [] });
        if (url.pathname.endsWith('/sources')) return respond({ data: [{ type: 'library_item', id: 'source', label: 'Bilan du trimestre.pdf' }], next_offset: null });
        if (url.pathname === '/api/missions' && request.method() === 'POST') {
            requests.push({ key: request.headers()['idempotency-key'], body: request.postDataJSON() });
            if (failOnce) { failOnce = false; return route.fulfill({ status: 503, contentType: 'application/json', body: '{}' }); }
            mission = { id: 'mission', prompt: requests.at(-1).body.prompt, status: 'running', execution_status: 'running', financial_status: 'reserved', credit_cap: 20, observed_credits: null, collaborators: [], items: [], artifacts: [], attempts: [], operations: [] };
            return respond(mission);
        }
        if (url.pathname.endsWith('/history')) return respond({ data: history, next_cursor: null });
        if (url.pathname === '/api/missions/mission') return respond(mission);
        return respond({ data: url.pathname === '/api/missions' && mission ? [mission] : [], next_offset: null });
    });
    await page.goto('http://127.0.0.1:17891/app/missions');
    await page.getByRole('heading', { name: 'Sur quoi travaillons-nous ?' }).waitFor();
    await page.screenshot({ path: directory + '/desktop-conversation.png', fullPage: true });
    await page.locator('#mission-prompt').fill('Préparer une synthèse du bilan trimestriel.');
    await page.getByRole('button', { name: 'Ajouter des documents', exact: true }).click();
    await page.getByLabel('Bilan du trimestre.pdf').check();
    await page.getByRole('button', { name: 'Fermer', exact: true }).click();
    await page.getByRole('button', { name: 'Envoyer', exact: true }).click();
    await page.locator('#mission-cap').fill('20');
    await page.getByLabel('J’accepte ce plafond et le lancement de cette mission.').check();
    await page.screenshot({ path: directory + '/desktop-budget.png', fullPage: true });
    await page.getByRole('button', { name: 'Lancer la mission', exact: true }).click();
    await page.getByRole('alert').waitFor({ state: 'visible' });
    assert.equal(await page.locator('#mission-prompt').inputValue(), 'Préparer une synthèse du bilan trimestriel.');
    await page.getByRole('button', { name: 'Lancer la mission', exact: true }).click();
    await page.getByRole('heading', { name: 'Préparer une synthèse du bilan trimestriel.' }).waitFor();
    assert.equal(requests.length, 2); assert.equal(requests[0].key, requests[1].key); assert.equal(requests[1].body.credit_cap, 20);
    assert.deepEqual(requests[1].body.sources, [{ type: 'library_item', id: 'source' }]);
    history = [{ id: 'question', role: 'instruction', text: mission.prompt, created_at: 1 }, { id: 'answer', role: 'assistant', text: '**Réponse sauvegardée**', created_at: 2 }];
    await page.getByText('Réponse sauvegardée', { exact: true }).waitFor();
    mission.operations = [{ id: 'approval', name: 'Publier la synthèse dans le dossier', status: 'waiting_approval', fingerprint: 'fixture', context: { account_label: 'Compte de démonstration', destination: 'Dossier du trimestre' }, arguments: { document: 'Synthèse du trimestre', contenu: 'Synthèse préparée à partir des documents sélectionnés.' } }];
    mission.status = 'waiting_approval'; mission.execution_status = 'waiting_approval';
    await page.getByText('Autoriser cette action ?', { exact: true }).waitFor();
    await page.getByRole('button', { name: 'Autoriser', exact: true }).waitFor();
    await page.screenshot({ path: directory + '/desktop-approval.png', fullPage: true });
    await page.setViewportSize({ width: 390, height: 844 });
    await page.screenshot({ path: directory + '/mobile-mission.png', fullPage: true });
    const overflow = await page.evaluate(() => document.documentElement.scrollWidth > innerWidth + 1);
    assert.equal(overflow, false, 'Horizontal overflow at mobile width'); assert.deepEqual(failures, []);
    writeFileSync(directory + '/report.json', JSON.stringify({ fixture: true, realProvider: false, checked: ['workspace_header', 'persistent_conversation_composer', 'source_selection', 'accepted_cap', 'lost_ack_retry_key', 'input_preservation', 'mobile_overflow', 'no_browser_errors'] }, null, 2));
    console.log('Missions UI fixture passed: desktop, mobile, budget consent, retry, workspace isolation header.');
} finally { await browser.close(); }
