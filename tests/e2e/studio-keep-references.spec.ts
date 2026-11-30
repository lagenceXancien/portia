import { mkdir } from 'node:fs/promises';
import path from 'node:path';

import { expect, test, type Page } from '@playwright/test';

/**
 * Ticket A1 (#227), « C'est fini quand », point 4: the bench replays the
 * recette of retour 5 (02/11).
 *
 * A prompt and four references on FLUX 3; a switch to a model that takes only
 * one; back on FLUX 3. The prompt and the four references are intact, in the
 * same order. On the one-reference model the warning shows, the three held
 * thumbnails have the amber border and the « Non envoyée » label (owner
 * decisions of 10-11/11), and the request sent holds a single image. Back on
 * FLUX 3 the next request holds the four again, in order.
 *
 * Nothing is generated: the generation endpoints answer from here, as in
 * studio-batch.spec.ts. The references are local files picked in the
 * composer's file field; they only leave inside the stubbed request.
 *
 * Runs on the showcase bench (AVATAWORK_E2E_SHOWCASE=1, which enables FLUX 3
 * and Ideogram 4.5), or with AVATAWORK_E2E_STUDIO_REFERENCES=1 against a
 * running server (AVATAWORK_E2E_BASE_URL). It signs in with AVATAWORK_E2E_EMAIL
 * and AVATAWORK_E2E_PASSWORD, or uses the storage state of the project it runs in.
 */
const outputDir = path.join('test-results', 'studio-keep-references');

const FLUX_3 = 'blackforestlabs/flux-3/text-to-image';
const PROMPT = 'A perfume bottle on black sand, four references';
const NAMES = ['ref-1.png', 'ref-2.png', 'ref-3.png', 'ref-4.png'];
// One-reference image models, best first, from config/registry/base.json.
const ONE_REFERENCE = [
    'fal-ai/flux-pro/kontext',
    'fal-ai/flux-pro/kontext/max',
    'fal-ai/kling-image/v3/text-to-image',
    'ideogram/v4.5',
    'fal-ai/flux-pro/v1.1',
];

/** The Alpine data of the Image studio. */
const data = `Alpine.$data(document.querySelector('form [contenteditable]').closest('[x-data]'))`;

/** A 1x1 PNG, a different colour each so the four files differ. */
function png(index: number): Buffer {
    const pixels = [
        'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8DwHwAFBQIAX8jx0gAAAABJRU5ErkJggg==',
        'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==',
        'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==',
        'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8/5+hHgAHggJ/PchI7wAAAABJRU5ErkJggg==',
    ];

    return Buffer.from(pixels[index % pixels.length], 'base64');
}

type Adapter = { key: string; name: string; granted: boolean; limit: number | null };

async function adapters(page: Page): Promise<Adapter[]> {
    return page.evaluate(`${data}.adapters.map(a => {
        const config = ${data}.activeModelConfig(a, ${data}.findWorkflowForAdapter(a) || ${data}.workflow) || {};
        return {
            key: a.model.key,
            name: ${data}.adapterDisplayName(a),
            granted: a.model.granted !== false,
            limit: config.images ? (config.images.limit || 1) : null,
        };
    })`) as Promise<Adapter[]>;
}

/** Through the models window, as a user does; by the same call when the tool hides it. */
async function chooseModel(page: Page, model: Adapter) {
    await page.evaluate(`modal.open('models')`);
    const picker = page.locator('modal-element[name="models"]');
    await picker.getByRole('searchbox').fill(model.name);
    const box = picker.locator('button', { has: page.locator('[data-model-name]', { hasText: new RegExp(`^${model.name.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')}$`) }) }).first();
    if (await box.isVisible().catch(() => false)) {
        await box.click();
    } else {
        await page.evaluate(`${data}.chooseAdapter(${data}.findAdapter(${JSON.stringify(model.key)}))`);
    }
    await expect.poll(() => page.evaluate(`${data}.adapter?.model?.key`)).toBe(model.key);
    await page.waitForTimeout(300);
}

async function heldNames(page: Page): Promise<string[]> {
    return page.evaluate(`${data}.referenceZoneItems(${data}.referencePlan(), 'images').filter(i => i.held).map(i => i.name)`) as Promise<string[]>;
}

async function zoneNames(page: Page): Promise<string[]> {
    return page.evaluate(`(${data}.referenceZones().images || []).map(i => i.name)`) as Promise<string[]>;
}

test.describe.serial('studio keeps the references across a model switch (A1, #227)', () => {
    const gated = process.env.AVATAWORK_E2E_SHOWCASE === '1' || process.env.AVATAWORK_E2E_STUDIO_REFERENCES === '1';
    test.skip(!gated, 'showcase bench only, or set AVATAWORK_E2E_STUDIO_REFERENCES=1 and AVATAWORK_E2E_BASE_URL');

    test.beforeAll(async () => {
        await mkdir(outputDir, { recursive: true });
    });

    test('prompt + 4 references on FLUX 3, a 1-reference model, back on FLUX 3', async ({ page }) => {
        // Three model switches, two windows and two sends take about 35 s on a
        // local stack, past the 30 s of the public project.
        test.setTimeout(120_000);
        const errors: string[] = [];
        page.on('pageerror', error => errors.push(error.message));

        // Nothing paid leaves the browser. Registered first, so the routes below
        // take precedence: any other write to the AI or library API is stopped
        // here and fails the test at the end.
        const unexpected: string[] = [];
        await page.route(/\/api\/(ai|library)\//, async route => {
            if (route.request().method() === 'GET') {
                await route.fallback();
                return;
            }
            unexpected.push(`${route.request().method()} ${route.request().url()}`);
            await route.abort();
        });

        // Every generation endpoint answers from here.
        const sent: Array<{ images: string[]; files: string[]; ids: number; prompt: string | null }> = [];
        await page.route('**/api/ai/images', async route => {
            const body = (route.request().postDataBuffer() || Buffer.alloc(0)).toString('latin1');
            const images = [...body.matchAll(/name="images\[\]"; filename="([^"]*)"/g)].map(match => match[1]);
            // Every file part, whatever its field: a reference sent as media_*[] counts too.
            const files = [...body.matchAll(/; filename="([^"]*)"/g)].map(match => match[1]);
            const ids = [...body.matchAll(/name="source_image_ids\[\]"/g)].length;
            const prompt = body.match(/name="prompt"\r\n\r\n([^\r]*)/)?.[1] ?? null;
            sent.push({ images, files, ids, prompt });
            await route.fulfill({
                status: 200,
                contentType: 'application/json',
                body: JSON.stringify({
                    id: `00000000-0000-4000-8000-${String(sent.length).padStart(12, '0')}`,
                    object: 'image', state: 1, params: { prompt: PROMPT },
                    output_file: null, output_files: [], created_at: new Date().toISOString(),
                }),
            });
        });
        for (const endpoint of ['**/api/ai/videos', '**/api/ai/compositions']) {
            await page.route(endpoint, route => route.fulfill({ status: 503, contentType: 'application/json', body: '{"error":"stubbed by the bench"}' }));
        }
        await page.route(/https?:\/\/([^/]*\.)?(fal\.ai|fal\.run|x\.ai)\//, route => route.abort());
        await page.route('**/api/library/images/00000000-0000-4000-8000-*', async route => {
            const id = new URL(route.request().url()).pathname.split('/')[4];
            const picture = 'data:image/svg+xml,' + encodeURIComponent('<svg xmlns="http://www.w3.org/2000/svg" width="160" height="90"><rect width="160" height="90" fill="#8a9"/></svg>');
            await route.fulfill({
                status: 200,
                contentType: 'application/json',
                body: JSON.stringify({
                    id, object: 'image', state: 3, params: { prompt: PROMPT }, meta: {}, input_files: [],
                    output_file: { url: picture, width: 160, height: 90 }, output_files: [], created_at: new Date().toISOString(),
                }),
            });
        });
        await page.route('**/api/generation-feedback/00000000-0000-4000-8000-*', route => route.fulfill({
            status: 200, contentType: 'application/json', body: JSON.stringify({ feedback: null }),
        }));

        await page.setViewportSize({ width: 1440, height: 900 });

        // Sign in when the bench gives credentials; otherwise the storage state must.
        const email = process.env.AVATAWORK_E2E_EMAIL;
        const password = process.env.AVATAWORK_E2E_PASSWORD;
        // Already signed in by the bench's storage state: a second sign-in without its CSRF token is refused (403).
        const signedIn = (await page.request.get('/api/account')).status() === 200;
        if (email && password && !signedIn) {
            const response = await page.request.post('/api/auth/basic', {
                headers: { Origin: process.env.AVATAWORK_E2E_BASE_URL ?? '' },
                data: { email, password, locale: 'fr-FR' },
            });
            expect(response.status(), 'sign-in with AVATAWORK_E2E_EMAIL / AVATAWORK_E2E_PASSWORD').toBe(200);
        }

        await page.goto('/app/imagine', { waitUntil: 'domcontentloaded' });
        if (/\/login\b/.test(new URL(page.url()).pathname)) {
            await expect(page.locator('input[type="password"]').first()).toBeVisible();
            await page.screenshot({ path: path.join(outputDir, '00-login.png') });
            test.skip(true, 'Reached the login page: set AVATAWORK_E2E_EMAIL and AVATAWORK_E2E_PASSWORD (or AVATAWORK_E2E_STORAGE_STATE in a signed-in project) to go further.');
        }
        await expect(page.locator('form [contenteditable]').first()).toBeVisible({ timeout: 20_000 });
        await page.waitForTimeout(800);
        const composer = page.locator('form', { has: page.locator('[contenteditable]') });

        // The models this stack has: FLUX 3 and one that takes a single reference.
        const available = await adapters(page);
        const listed = available.map(a => `${a.name} (${a.key}, ${a.limit ?? 0} ref${a.granted ? '' : ', not granted'})`).join('; ');
        const flux = available.find(a => a.key === FLUX_3 && a.granted && (a.limit ?? 0) >= 4);
        test.skip(!flux, `FLUX 3 (${FLUX_3}) is not enabled and granted on this stack. Models: ${listed}`);
        const single = ONE_REFERENCE.map(key => available.find(a => a.key === key)).find(a => a && a.granted && a.limit === 1)
            ?? available.find(a => a.granted && a.limit === 1 && a.key !== FLUX_3);
        test.skip(!single, `No enabled and granted image model takes exactly one reference. Models: ${listed}`);
        console.log(`[studio-keep-references] FLUX 3 = ${flux!.name}; one-reference model = ${single!.name} (${single!.key})`);

        // 1. FLUX 3, the prompt, four references.
        await chooseModel(page, flux!);
        await expect(async () => {
            if (await page.evaluate(`${data}.prompt`) !== PROMPT) {
                await page.evaluate(`${data}.prompt = null`);
                await page.locator('form [contenteditable]').first().click();
                await page.keyboard.type(PROMPT);
            }
            expect(await page.evaluate(`${data}.prompt`)).toBe(PROMPT);
        }).toPass({ timeout: 20_000 });

        await page.locator('input[type="file"][id="reference-input-images"]').setInputFiles(
            NAMES.map((name, index) => ({ name, mimeType: 'image/png', buffer: png(index) })),
        );
        await expect.poll(() => zoneNames(page)).toEqual(NAMES);
        expect(await heldNames(page), 'FLUX 3 takes all four').toEqual([]);
        await page.screenshot({ path: path.join(outputDir, '01-flux3-four-references.png') });

        // 2. The model that takes one: nothing lost, three held.
        await chooseModel(page, single!);
        expect(await page.evaluate(`${data}.prompt`), 'prompt kept on the 1-reference model').toBe(PROMPT);
        expect(await zoneNames(page), 'four references kept, in order').toEqual(NAMES);
        expect(await page.evaluate(`${data}.referenceLimits().images`)).toBe(1);
        expect(await heldNames(page), 'the three past the limit are held').toEqual(NAMES.slice(1));
        await expect(page.getByText('The added images were removed')).toHaveCount(0);

        // The composer pile, expanded: amber border on the three held. Each held
        // one carries a « Non envoyée » note that only a screen reader reads
        // (sr-only); on screen, the thumbnail's own tooltip is the one box: its
        // caption, « Non envoyée », then the reason (owner's decision on #268).
        await page.evaluate(`${data}.attachmentsExpanded = true`);
        const pile = composer.locator('span.border-alert');
        await expect(pile).toHaveCount(3);
        const pileLabels = composer.locator('span[role="note"]');
        await expect(pileLabels).toHaveCount(3);
        for (let i = 0; i < 3; i++) {
            await expect(pileLabels.nth(i)).toHaveText(/^(Non envoyée|Not sent)$/);
            await expect(pileLabels.nth(i)).toHaveAttribute('aria-label', /(1 référence|1 reference)/);
            await expect(pileLabels.nth(i)).toHaveClass(/\bsr-only\b/);
        }
        await pile.nth(0).locator('button').first().hover();
        const rowTip = page.locator('.tippy-box .tippy-content').filter({ hasText: /(Non envoyée|Not sent)/ });
        await expect(rowTip).toHaveCount(1);
        expect((await rowTip.innerText()).split('\n'), 'one box: the caption, Not sent, the reason').toEqual([
            expect.stringMatching(/^(Référence|Reference)$/),
            expect.stringMatching(/^(Non envoyée|Not sent)$/),
            expect.stringMatching(/(1 référence|1 reference)/),
        ]);
        await page.mouse.move(0, 0);
        const pileThumbs = composer.locator('span.group.rounded-\\[0\\.625rem\\]');
        await expect(pileThumbs).toHaveCount(4);
        expect(await pileThumbs.evaluateAll(spans => spans.map(span => span.classList.contains('border-alert'))), 'the first is sent, the three after it held').toEqual([false, true, true, true]);
        const pileBorder = await pile.first().evaluate(el => getComputedStyle(el).borderTopColor);
        const plainBorder = await composer.locator('span.border-line.rounded-\\[0\\.625rem\\]').first().evaluate(el => getComputedStyle(el).borderTopColor);
        expect(pileBorder, 'the held border is not the plain one').not.toBe(plainBorder);
        await page.screenshot({ path: path.join(outputDir, '02-one-reference-pile.png') });

        // The options window: the warning, and the same marks on the thumbnails.
        await page.evaluate(`modal.open('options')`);
        const options = page.locator('modal-element[name="options"]');
        await expect(options.getByText(/^(Ce modèle accepte 1 référence : seule la première sera envoyée\.|This model accepts 1 reference: only the first will be sent\.)$/)).toBeVisible();
        const thumbs = options.locator('div.w-28.h-36');
        await expect(thumbs).toHaveCount(4);
        expect(await thumbs.locator('img').evaluateAll(imgs => imgs.map(img => img.getAttribute('alt'))), 'thumbnails in order').toEqual(NAMES);
        await expect(thumbs.nth(0)).not.toHaveClass(/border-alert/);
        for (let i = 1; i < 4; i++) {
            await expect(thumbs.nth(i)).toHaveClass(/border-alert/);
            await expect(thumbs.nth(i)).toHaveClass(/opacity-50/);
        }
        // One caption box per thumbnail: a held one reads its caption, then « Non envoyée » under it.
        const optionLabels = options.locator('span[role="note"]');
        await expect(optionLabels).toHaveCount(3);
        const captions = thumbs.locator('xpath=following-sibling::span[1]');
        await expect(captions).toHaveCount(4);
        expect((await captions.nth(0).innerText()).trim().split('\n')).toHaveLength(1);
        for (let i = 0; i < 3; i++) {
            await expect(optionLabels.nth(i)).toHaveText(/^(Non envoyée|Not sent)$/);
            expect((await captions.nth(i + 1).innerText()).trim().split('\n'), `held caption ${i + 1}: two lines in one box`).toEqual([
                (await captions.nth(0).innerText()).trim(),
                expect.stringMatching(/^(Non envoyée|Not sent)$/),
            ]);
        }
        // The reason shows from the middle of a held thumbnail, not only from its caption.
        await thumbs.nth(1).hover();
        await expect(page.locator('.tippy-box .tippy-content').filter({ hasText: /(1 référence|1 reference)/ })).toHaveCount(1);
        await page.mouse.move(0, 0);
        await page.screenshot({ path: path.join(outputDir, '03-one-reference-options.png') });
        await page.evaluate(`modal.close()`);

        // The request sent holds one image, the first.
        await page.evaluate(`Alpine.store('workspace').total_credit_count = 1000000`);
        await page.locator('form button[type="submit"].size-8').click();
        await expect.poll(() => sent.length, { timeout: 20_000 }).toBe(1);
        expect(sent[0].images, 'one image in the request, the first').toEqual([NAMES[0]]);
        expect(sent[0].files, 'no other file in the request').toEqual([NAMES[0]]);
        expect(sent[0].ids, 'no library reference sent').toBe(0);
        expect(sent[0].prompt).toBe(PROMPT);

        // 3. Back on FLUX 3: the prompt and the four references, in the same order.
        await chooseModel(page, flux!);
        expect(await page.evaluate(`${data}.prompt`), 'prompt intact on FLUX 3').toBe(PROMPT);
        await expect(page.locator('form [contenteditable]').first()).toContainText(PROMPT);
        expect(await zoneNames(page), 'four references intact, same order').toEqual(NAMES);
        expect(await heldNames(page), 'none held on FLUX 3').toEqual([]);
        await expect(composer.locator('span.border-alert')).toHaveCount(0);
        await expect(composer.locator('span[role="note"]')).toHaveCount(0);
        await page.evaluate(`modal.open('options')`);
        const back = page.locator('modal-element[name="options"] div.w-28.h-36');
        await expect(back).toHaveCount(4);
        expect(await back.locator('img').evaluateAll(imgs => imgs.map(img => img.getAttribute('alt'))), 'thumbnails in order on FLUX 3').toEqual(NAMES);
        await expect(page.locator('modal-element[name="options"] div.w-28.h-36.border-alert')).toHaveCount(0);
        await expect(page.locator('modal-element[name="options"]').getByText(/(seule la première sera envoyée|only the first will be sent)/)).toHaveCount(0);
        await page.screenshot({ path: path.join(outputDir, '04-back-on-flux3.png') });
        await page.evaluate(`modal.close()`);

        // And FLUX 3 sends the four again, in the same order.
        await page.locator('form button[type="submit"].size-8').click();
        await expect.poll(() => sent.length, { timeout: 20_000 }).toBe(2);
        expect(sent[1].images, 'the four references sent on FLUX 3, same order').toEqual(NAMES);
        expect(sent[1].files).toEqual(NAMES);
        expect(sent[1].prompt).toBe(PROMPT);

        expect(sent.length, 'only the two stubbed requests were sent').toBe(2);
        expect(unexpected, 'no other write reached the AI or library API').toEqual([]);
        expect(errors).toEqual([]);
    });
});
