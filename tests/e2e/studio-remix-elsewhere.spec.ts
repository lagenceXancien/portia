import fs from 'node:fs';
import path from 'node:path';
import { expect, test, type Page, type Request, type Route } from '@playwright/test';

/**
 * Ticket A3 (#229), « C'est fini quand » : la recette du retour 1 passe depuis
 * la page de résultat, le fil des créations, l'éditeur de documents et la
 * Musique. From each of these places the generation is opened, Remix is
 * clicked, and the Studio's form holds the same prompt, model and references
 * in the same order (the Music Studio: prompt, model and settings, it has no
 * files). A video opened from the creations feed opens the Video Studio.
 * Then Generate, with nothing changed, sends the original request again: the
 * same prompt, model and setting, the same files in the same order in the same
 * field, and no library id in the form the server refuses (recette 02/11: one
 * of the three references and one key frame were picked from the library).
 *
 * Nothing is generated: the generations, their kept files and the document are
 * answered from here, the way studio-batch.spec.ts answers the generation
 * endpoint. The generation endpoints themselves are stubbed too, so a stray
 * click spends nothing. The models are the ones this stack has enabled, read
 * from the Studios at run time; a recipe whose model is not enabled is skipped
 * and says which.
 *
 * Gated like studio-batch: AVATAWORK_E2E_SHOWCASE=1 (the showcase bench), or
 * AVATAWORK_E2E_REMIX=1 against a running stack. Signed in by the storage state
 * of the project when there is one, otherwise with AVATAWORK_E2E_EMAIL and
 * AVATAWORK_E2E_PASSWORD through /api/auth/basic, once: the session is kept in
 * test-results/. On a stack with HMR on whose Vite server is too slow, set
 * AVATAWORK_E2E_ASSETS_SERVER to another one started from the same sources.
 * With Vite HMR on, the result-page tests need AVATAWORK_E2E_ASSETS_SERVER set.
 */

const IMAGE_ID = '00000000-0000-4000-8000-0000000a3001';
const VIDEO_ID = '00000000-0000-4000-8000-0000000a3002';
const MUSIC_ID = '00000000-0000-4000-8000-0000000a3003';
const DOCUMENT_ID = '00000000-0000-4000-8000-0000000a3004';
/** The library image the original picked as one of its references or key frames. */
const LIBRARY_PICK_ID = '00000000-0000-4000-8000-0000000a3005';

const IMAGE_PROMPT = 'A3 recipe: a glass perfume bottle on black sand, three references';
const VIDEO_PROMPT = 'A3 recipe: the bottle turns slowly, two key frames';
const MUSIC_PROMPT = 'A3 recipe: a slow piano theme over soft rain';
/** What the recipe asked to leave out: it comes back, and leaves again, with the prompt. */
const IMAGE_NEGATIVE = 'A3 recipe: no label, no reflection';
const VIDEO_NEGATIVE = 'A3 recipe: no camera shake';

const FLUX_3 = 'blackforestlabs/flux-3/text-to-image';
const REFERENCES = ['a3-ref-1.png', 'a3-ref-2.png', 'a3-ref-3.png'];
const FRAMES = ['a3-frame-1.png', 'a3-frame-2.png'];

/** The Studio of a full page: its x-data sits on the body. */
const page$ = `Alpine.$data(document.body)`;
/** The Studio a document hosts. */
const island$ = `Alpine.$data(document.querySelector('[data-doc-studio-island]'))`;

const gated = process.env.AVATAWORK_E2E_SHOWCASE === '1' || process.env.AVATAWORK_E2E_REMIX === '1';

/**
 * A stack running with HMR on loads its scripts from its Vite server. When that
 * one is too busy to serve a page in time, AVATAWORK_E2E_ASSETS_SERVER names
 * another, started from the same sources, and the page takes them from there.
 */
const ASSETS_SERVER = process.env.AVATAWORK_E2E_ASSETS_SERVER;
const ASSETS_FROM = process.env.AVATAWORK_E2E_ASSETS_FROM ?? 'http://127.0.0.1:5173';

async function assetsFromBench(page: Page) {
    if (!ASSETS_SERVER) return;
    await page.context().route(`${ASSETS_FROM}/**`, async route => {
        const url = ASSETS_SERVER.replace(/\/$/, '') + route.request().url().slice(ASSETS_FROM.length);
        await route.fulfill({ response: await route.fetch({ url }) });
    });
}

// A 1x1 PNG: the kept files only need to come back as files, by name.
const PNG = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==', 'base64');
const SVG = 'data:image/svg+xml,' + encodeURIComponent('<svg xmlns="http://www.w3.org/2000/svg" width="1024" height="1024"><rect width="1024" height="1024" fill="#8a9"/></svg>');

/** A short silent WAV, so the track's player has something real to decode. */
function wav(): Buffer {
    const rate = 8000;
    const samples = rate / 4;
    const buffer = Buffer.alloc(44 + samples * 2);
    buffer.write('RIFF', 0);
    buffer.writeUInt32LE(36 + samples * 2, 4);
    buffer.write('WAVEfmt ', 8);
    buffer.writeUInt32LE(16, 16);
    buffer.writeUInt16LE(1, 20);
    buffer.writeUInt16LE(1, 22);
    buffer.writeUInt32LE(rate, 24);
    buffer.writeUInt32LE(rate * 2, 28);
    buffer.writeUInt16LE(2, 32);
    buffer.writeUInt16LE(16, 34);
    buffer.write('data', 36);
    buffer.writeUInt32LE(samples * 2, 40);
    return buffer;
}

type Setting = { key: string, value: unknown } | null;
/** `tool`: the tab of the Studio the model belongs to (Create, Edit…), where a Remix leaves the Studio. */
type Recipe = { model: string, setting: Setting, tool?: string | null };

function keptFile(name: string, slot: string, position: number) {
    return { url: `/e2e-remix/${name}`, meta: { slot, position, name, mime: 'image/png' } };
}

function imageItem(recipe: Recipe) {
    return {
        id: IMAGE_ID, object: 'image', state: 3, model: recipe.model, progress: null, title: null,
        params: {
            prompt: IMAGE_PROMPT, negative_prompt: IMAGE_NEGATIVE, ...(recipe.setting ? { [recipe.setting.key]: recipe.setting.value } : {}),
            // One of the three was picked from the library: the server kept its
            // file with the others, and its id in the recipe.
            source_image_ids: [LIBRARY_PICK_ID], source_image_targets: ['images'],
        },
        meta: {},
        // Kept out of order on purpose: Remix puts them back by meta.position.
        input_files: [keptFile(REFERENCES[2], 'images', 2), keptFile(REFERENCES[0], 'images', 0), keptFile(REFERENCES[1], 'images', 1)],
        output_file: { url: SVG, width: 1024, height: 1024 }, output_files: [],
        created_at: new Date().toISOString(),
    };
}

function videoItem(recipe: Recipe) {
    return {
        id: VIDEO_ID, object: 'video', state: 3, model: recipe.model, progress: null, title: null,
        params: {
            prompt: VIDEO_PROMPT, negative_prompt: VIDEO_NEGATIVE, ...(recipe.setting ? { [recipe.setting.key]: recipe.setting.value } : {}),
            // The first key frame was picked from the library.
            frame_library_item_ids: [LIBRARY_PICK_ID], frame_library_item_positions: [0],
        },
        meta: {},
        input_files: [keptFile(FRAMES[1], 'frames', 1), keptFile(FRAMES[0], 'frames', 0)],
        output_file: { url: '/e2e-remix/a3-video.mp4', width: 1280, height: 720 }, output_files: [],
        cover_image: null,
        created_at: new Date().toISOString(),
    };
}

function musicItem(recipe: Recipe) {
    return {
        id: MUSIC_ID, object: 'composition', state: 3, model: recipe.model, progress: null, title: 'A3 recipe',
        params: { prompt: MUSIC_PROMPT, ...(recipe.setting ? { [recipe.setting.key]: recipe.setting.value } : {}) },
        meta: {}, input_files: [], lyrics: null, cover_image: null, preset: null,
        output_file: { url: '/e2e-remix/a3-track.wav' },
        created_at: new Date().toISOString(),
    };
}

/**
 * The session the bench signed in with, kept between tests and runs: the login
 * is rate limited (5 tries in 5 minutes per account and address), and other
 * benches sign the same account in.
 */
const SESSION_FILE = path.join('test-results', 'studio-remix-elsewhere', 'session.json');

/** Signed in already (a storage state), or with the bench's credentials. */
async function signIn(page: Page) {
    if (fs.existsSync(SESSION_FILE)) {
        try {
            await page.context().addCookies(JSON.parse(fs.readFileSync(SESSION_FILE, 'utf8')).cookies);
        } catch {
            // A broken file: signed in again below.
        }
    }
    const account = await page.request.get('/api/account', { failOnStatusCode: false });
    if (account.ok()) return;

    const email = process.env.AVATAWORK_E2E_EMAIL;
    const password = process.env.AVATAWORK_E2E_PASSWORD;
    if (!email || !password) {
        throw new Error(
            'Not signed in on ' + (process.env.AVATAWORK_E2E_BASE_URL ?? 'the base URL')
            + ': set AVATAWORK_E2E_EMAIL and AVATAWORK_E2E_PASSWORD (a member of a workspace with the Image, Video, Music and Documents features on),'
            + ' or AVATAWORK_E2E_STORAGE_STATE with the release-authenticated project.',
        );
    }

    const response = await page.request.post('/api/auth/basic', {
        headers: { Origin: process.env.AVATAWORK_E2E_BASE_URL ?? '' },
        data: { email, password, locale: 'fr-FR' },
    });
    expect(response.status(), `POST /api/auth/basic signs the bench user in (retry after ${response.headers()['retry-after'] ?? '?'} s)`).toBe(200);
    expect((await response.json()).authenticated).toBe(true);
    fs.mkdirSync(path.dirname(SESSION_FILE), { recursive: true });
    fs.writeFileSync(SESSION_FILE, JSON.stringify(await page.context().storageState()));
}

/**
 * The stubs every scenario needs: no generation reaches a provider, the
 * fixtures answer the library, their kept files are served from here.
 */
async function stubbed(page: Page, fixtures: { images?: object[], videos?: object[], compositions?: object[] }): Promise<Sent[]> {
    const sent: Sent[] = [];
    const refuse = (route: Route) => {
        sent.push(multipart(route.request()));
        return route.fulfill({
            status: 503, contentType: 'application/json', body: JSON.stringify({ message: 'No generation on the A3 bench' }),
        });
    };
    // Anything written to the AI API, whatever the endpoint: nothing reaches a provider.
    await page.route('**/api/ai/**', route => (route.request().method() === 'GET' ? route.continue() : refuse(route)));
    for (const endpoint of ['**/api/ai/images', '**/api/ai/videos', '**/api/ai/compositions', '**/api/ai/**/fal/**', '**/api/ai/**/xai/**']) {
        await page.route(endpoint, refuse);
    }

    await page.route('**/e2e-remix/**', route => {
        const name = new URL(route.request().url()).pathname.split('/').pop() || '';
        if (name.endsWith('.wav')) return route.fulfill({ status: 200, contentType: 'audio/wav', body: wav() });
        if (name.endsWith('.mp4')) return route.fulfill({ status: 404, body: '' });
        return route.fulfill({ status: 200, contentType: 'image/png', body: PNG });
    });

    // The library: the fixtures by id, and the feeds listing only them.
    await page.route(/\/api\/library\/(images|videos|compositions)(\/[^/?]+)?(\?.*)?$/, async (route: Route) => {
        if (route.request().method() !== 'GET') return route.continue();
        const [, kind, id] = new URL(route.request().url()).pathname.match(/\/api\/library\/(images|videos|compositions)(?:\/([^/]+))?$/) || [];
        const list = (fixtures as Record<string, object[] | undefined>)[kind] || [];
        if (!id) {
            return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ object: 'list', data: list }) });
        }
        const item = list.find(entry => (entry as { id: string }).id === id)
            ?? Object.values(fixtures).flat().find(entry => (entry as { id: string }).id === id);
        if (!item) return route.continue();
        return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify(item) });
    });

    await page.route('**/api/generation-feedback/**', route => route.fulfill({
        status: 200, contentType: 'application/json', body: JSON.stringify({ feedback: null }),
    }));

    return sent;
}

/** A generation request as sent: its fields, and the names of its files, by field. */
type Sent = { path: string, fields: Record<string, string[]>, files: Record<string, string[]> };

function multipart(request: Request): Sent {
    const sent: Sent = { path: new URL(request.url()).pathname, fields: {}, files: {} };
    // The Music Studio sends JSON: its fields read as a form's would.
    if ((request.headers()['content-type'] || '').includes('application/json')) {
        const json = (request.postDataJSON() || {}) as Record<string, unknown>;
        for (const [name, value] of Object.entries(json)) {
            sent.fields[name] = [typeof value === 'object' ? JSON.stringify(value) : String(value)];
        }
        return sent;
    }
    const boundary = (request.headers()['content-type'] || '').match(/boundary=(?:"([^"]+)"|([^;]+))/);
    const body = request.postDataBuffer()?.toString('latin1') || '';
    if (!boundary) return sent;

    for (const part of body.split(`--${boundary[1] || boundary[2]}`)) {
        const head = part.indexOf('\r\n\r\n');
        if (head < 0) continue;
        const headers = part.slice(0, head);
        const name = headers.match(/name="([^"]*)"/)?.[1];
        if (!name) continue;
        const filename = headers.match(/filename="([^"]*)"/)?.[1];
        if (filename !== undefined) {
            (sent.files[name] ??= []).push(filename);
        } else {
            (sent.fields[name] ??= []).push(Buffer.from(part.slice(head + 4).replace(/\r\n$/, ''), 'latin1').toString('utf8'));
        }
    }

    return sent;
}

/**
 * Generate, with nothing changed since Remix: one request, the original's.
 * The balance is raised in the page only, so the button is not held back by
 * the bench's credits; the request itself is answered by stubbed().
 */
async function generateAgain(page: Page, root: string, sent: Sent[], path: string) {
    sent.length = 0;
    await page.evaluate(`(() => { const workspace = Alpine.store('workspace'); if (workspace) workspace.total_credit_count = 1000000; })()`);
    const button = page.locator(`${root} form button[type="submit"].size-8:visible`).first();
    await expect(button, 'Generate can be clicked after Remix').toBeEnabled({ timeout: 20_000 });
    await button.click();
    const generations = () => sent.filter(request => request.path === path);
    await expect.poll(() => generations().length, { message: `Generate sends one request to ${path}`, timeout: 20_000 }).toBe(1);
    return generations()[0];
}

function expectSameSetting(request: Sent, recipe: Recipe) {
    const setting = recipe.setting;
    if (!setting) return;
    const value = typeof setting.value === 'object' ? JSON.stringify(setting.value) : String(setting.value);
    expect(request.fields[setting.key], `the same ${setting.key} is sent`).toEqual([value]);
}

async function expectImageSentAgain(page: Page, root: string, sent: Sent[], recipe: Recipe) {
    const request = await generateAgain(page, root, sent, '/api/ai/images');
    expect(request.fields.prompt, 'the same prompt is sent').toEqual([IMAGE_PROMPT]);
    expect(request.fields.negative_prompt, 'the same negative prompt is sent').toEqual([IMAGE_NEGATIVE]);
    expect(request.fields.model, 'the same model is sent').toEqual([recipe.model]);
    expectSameSetting(request, recipe);
    expect(request.files['images[]'], 'the three references are sent as references, in the order sent').toEqual(REFERENCES);
    // The library pick came back as its kept file. Its id sent again, as the
    // one JSON string the recipe holds, is refused by the server.
    expect(Object.keys(request.fields).filter(key => key.startsWith('source_image')), 'no library id sent again').toEqual([]);
}

async function expectVideoSentAgain(page: Page, root: string, sent: Sent[], recipe: Recipe, frames: string[]) {
    const request = await generateAgain(page, root, sent, '/api/ai/videos');
    expect(request.fields.prompt, 'the same prompt is sent').toEqual([VIDEO_PROMPT]);
    expect(request.fields.negative_prompt, 'the same negative prompt is sent').toEqual([VIDEO_NEGATIVE]);
    expect(request.fields.model, 'the same model is sent').toEqual([recipe.model]);
    expectSameSetting(request, recipe);
    expect(request.files['frames[]'], 'the key frames are sent as key frames, in the order sent').toEqual(frames);
    expect(Object.keys(request.fields).filter(key => key.startsWith('frame_library_item')), 'no library id sent again').toEqual([]);
}

const decode = (value: string) => value
    .replace(/&#x([0-9a-f]+);/gi, (_, hex) => String.fromCodePoint(parseInt(hex, 16)))
    .replace(/&#(\d+);/g, (_, dec) => String.fromCodePoint(parseInt(dec, 10)))
    .replace(/&quot;/g, '"').replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/&amp;/g, '&');
const encode = (value: string) => value
    .replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/</g, '&lt;').replace(/>/g, '&gt;');

/**
 * The result page of a generation the bench's database does not hold: the
 * Studio's own page, served by the stack, with the generation where the server
 * puts it (the `image`, `video` or `composition` argument of the x-data, null
 * on an empty Studio).
 */
async function resultPage(page: Page, studio: 'imagine' | 'video' | 'composer', item: { id: string }) {
    await page.route(`**/app/${studio}/${item.id}`, async route => {
        const origin = new URL(route.request().url()).origin;
        const response = await route.fetch({ url: `${origin}/app/${studio}` });
        const html = await response.text();
        const body = html.match(/<body\b[^>]*?\sx-data="([^"]*)"/);
        if (!body) throw new Error(`/app/${studio} has no x-data on its body (signed out?)`);
        const xdata = decode(body[1]);
        // services or adapters, then the generation: `null` on its own line.
        const slot = xdata.match(/(\r?\n)null(,?\r?\n)/);
        if (!slot) throw new Error(`/app/${studio}: the generation argument of the x-data was not found`);
        const filled = xdata.replace(slot[0], `${slot[1]}${JSON.stringify(item)}${slot[2]}`);
        await route.fulfill({
            response,
            body: html.replace(body[1], () => encode(filled)),
            headers: Object.fromEntries(Object.entries({ ...response.headers(), 'content-type': 'text/html; charset=utf-8' })
                .filter(([name]) => !['content-length', 'content-encoding'].includes(name))),
        });
    });
}

async function openStudio(page: Page, path: string) {
    const response = await page.goto(path, { waitUntil: 'domcontentloaded', timeout: 90_000 });
    expect(response?.status(), `GET ${path} serves the Studio`).toBeLessThan(400);
    // A result page shows the generation, not the form: Remix opens it.
    await expect(page.locator('form [contenteditable], main button:has(i.ti-blend-mode)').first()).toBeVisible({ timeout: 60_000 });
    await page.waitForFunction(`!!window.Alpine && !!${page$}?.adapters`, null, { timeout: 30_000 });
}

/**
 * The model a recipe is made with, read from the Studio, and one of its settings. The pick is told the
 * model the Studio stands on when it opens: a recipe made with that one would read as restored by a
 * Remix that leaves the model alone (#441).
 */
async function pickRecipe(page: Page, scope: string, pick: string): Promise<Recipe | null> {
    return page.evaluate(`(() => {
        const studio = ${scope};
        const granted = studio.adapters.filter(adapter => adapter.model?.granted);
        const adapter = (${pick})(granted, studio.adapter?.model?.key);
        if (!adapter) return null;
        const config = adapter.model.config || {};
        const fields = [...(config.params || []), ...(config.json_params || [])];
        const field = fields.find(f => studio.paramOptions(f).length >= 2);
        const options = field ? studio.paramOptions(field) : [];
        return {
            model: adapter.model.key,
            tool: studio.findWorkflowForAdapter?.(adapter) || null,
            // The last option: not the default, so it can only come from the recipe.
            setting: field ? { key: field.key, value: options[options.length - 1].value } : null,
        };
    })()`) as Promise<Recipe | null>;
}

// Another model than the Studio's own first, when the stack has one.
const pickImage = `(granted, standing) => {
    const able = granted.filter(a => (a.model.config?.images?.limit || 0) >= 3);
    const others = able.filter(a => a.model.key !== standing);
    return others.find(a => a.model.key === ${JSON.stringify(FLUX_3)}) || others[0]
        || able.find(a => a.model.key === ${JSON.stringify(FLUX_3)}) || able[0];
}`;
const pickVideo = `(granted, standing) => {
    const frames = a => a.model.config?.frames?.limit || 0;
    const others = granted.filter(a => a.model.key !== standing);
    return others.find(a => frames(a) >= 2) || others.find(a => frames(a) >= 1)
        || granted.find(a => frames(a) >= 2) || granted.find(a => frames(a) >= 1);
}`;
const pickMusic = `granted => granted.find(a => (a.model.config?.params || []).some(f => (f.options || []).length >= 2)) || granted[0]`;

async function remix(page: Page) {
    const button = page.locator('main button:has(i.ti-blend-mode):visible').first();
    await expect(button, 'Remix is on the opened generation').toBeVisible({ timeout: 20_000 });
    await button.click();
}

/**
 * Before Remix, the Studio stands on another model than the recipe's: the model read after Remix, and
 * the one sent, can then only come from the creation (#441).
 */
async function expectAnotherModelStanding(page: Page, scope: string, recipe: Recipe) {
    const standing = await page.evaluate(`${scope}.adapter?.model?.key`);
    const granted = await page.evaluate(`${scope}.adapters.filter(a => a.model?.granted).map(a => a.model.key)`);
    expect(standing, `the creation's model is not the one the Studio opens on (enabled here: ${JSON.stringify(granted)}): enable a second model taking the same references`)
        .not.toBe(recipe.model);
}

async function expectImageRecipe(page: Page, scope: string, recipe: Recipe) {
    await expect.poll(() => page.evaluate(`${scope}.prompt`), { message: 'same prompt' }).toBe(IMAGE_PROMPT);
    await expect.poll(() => page.evaluate(`${scope}.negativePrompt`), { message: 'same negative prompt' }).toBe(IMAGE_NEGATIVE);
    await expect.poll(() => page.evaluate(`${scope}.adapter?.model?.key`), { message: 'same model' }).toBe(recipe.model);
    if (recipe.tool) expect(await page.evaluate(`${scope}.workflow`), 'in the tool of that model').toBe(recipe.tool);
    await expect.poll(() => page.evaluate(`${scope}.images.map(file => file.name)`), { message: 'the three references, in the order sent' })
        .toEqual(REFERENCES);
    const setting = recipe.setting;
    if (setting) {
        await expect.poll(() => page.evaluate(`${scope}.params[${JSON.stringify(setting.key)}]`), { message: `same ${setting.key}` })
            .toBe(setting.value);
    }
    expect(await page.evaluate(`${scope}.form`), 'the form is open').toBe(true);
}

async function expectVideoRecipe(page: Page, scope: string, recipe: Recipe, frames: string[]) {
    await expect.poll(() => page.evaluate(`${scope}.prompt`), { message: 'same prompt' }).toBe(VIDEO_PROMPT);
    await expect.poll(() => page.evaluate(`${scope}.negativePrompt`), { message: 'same negative prompt' }).toBe(VIDEO_NEGATIVE);
    await expect.poll(() => page.evaluate(`${scope}.adapter?.model?.key`), { message: 'same model' }).toBe(recipe.model);
    if (recipe.tool) expect(await page.evaluate(`${scope}.workflow`), 'in the tool of that model').toBe(recipe.tool);
    await expect.poll(() => page.evaluate(`${scope}.frameItems.map(entry => entry.file?.name)`), { message: 'the key frames, in the order sent' })
        .toEqual(frames);
    const setting = recipe.setting;
    if (setting) {
        await expect.poll(() => page.evaluate(`${scope}.params[${JSON.stringify(setting.key)}]`), { message: `same ${setting.key}` })
            .toBe(setting.value);
    }
    expect(await page.evaluate(`${scope}.form`), 'the form is open').toBe(true);
}

/** The recipe of the image, from the models this stack enabled. */
async function imageRecipe(page: Page): Promise<Recipe> {
    await openStudio(page, '/app/imagine');
    const recipe = await pickRecipe(page, page$, pickImage);
    test.skip(!recipe, `No image model taking 3 references is enabled on this stack (FLUX 3, ${FLUX_3}, preferred): enable one in the admin's models.`);
    return recipe!;
}

async function videoRecipe(page: Page): Promise<Recipe> {
    await openStudio(page, '/app/video');
    const recipe = await pickRecipe(page, page$, pickVideo);
    test.skip(!recipe, 'No video model taking key frames is enabled on this stack: enable one in the admin\'s models.');
    return recipe!;
}

/** The video recipe sends as many frames as the model takes, two at most. */
async function framesFor(page: Page, scope: string, recipe: Recipe) {
    const limit = await page.evaluate(`${scope}.adapters.find(a => a.model.key === ${JSON.stringify(recipe.model)})?.model.config?.frames?.limit || 1`) as number;
    return FRAMES.slice(0, Math.min(2, limit));
}

function videoItemFor(recipe: Recipe, frames: string[]) {
    const item = videoItem(recipe);
    item.input_files = item.input_files.filter(file => frames.includes(file.meta.name));
    return item;
}

/** A document of one paragraph and one media card, answered from here. */
function editorDocument(asset: { id: string, type: 'image' | 'video' }) {
    return {
        object: 'editor_document', id: DOCUMENT_ID, model: null, visibility: 0, cost: 0,
        created_at: new Date().toISOString(), updated_at: new Date().toISOString(),
        params: {}, title: 'A3 recipe', content: '', preset: null, user: null, work_folder: null,
        editor: {
            value: {
                time: Date.now(), version: '2.0.0',
                blocks: [
                    { id: 'a3-text', type: 'paragraph', data: { text: 'The media of this page, remixed.' } },
                    {
                        id: 'a3-media', type: 'avataworkAsset', data: {
                            asset_id: `library:${asset.id}`, library_item_id: asset.id, asset_type: asset.type,
                            title: 'A3 recipe', preview_url: asset.type === 'image' ? '/e2e-remix/a3-card.png' : '/e2e-remix/a3-video.mp4',
                        },
                    },
                ],
            },
            version: 1, authors: {}, updated_at: null,
        },
        review: { state: { comments: [], suggestions: [] }, version: 0, updated_at: null },
        access: { capabilities: { read: true, comment: true, edit: true, share: true } },
    };
}

async function stubbedDocument(page: Page, asset: { id: string, type: 'image' | 'video' }) {
    const doc = editorDocument(asset);
    await page.route(/\/api\/editor\/documents(\/.*)?(\?.*)?$/, async route => {
        const url = new URL(route.request().url());
        const method = route.request().method();
        const json = (body: unknown) => route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify(body) });
        // /app/editor creates its document: this one, not one in the stack's database.
        if (url.pathname === '/api/editor/documents' && method === 'POST') return json(doc);
        if (!url.pathname.startsWith(`/api/editor/documents/${DOCUMENT_ID}`)) return route.continue();
        if (url.pathname === `/api/editor/documents/${DOCUMENT_ID}`) return json(doc);
        return json({ data: [], sessions: [] });
    });
}

/** The card's « … » menu, then Remix: the Studio the page hosts opens on it. */
async function remixFromDocument(page: Page, kind: 'image' | 'video') {
    await page.goto('/app/editor', { waitUntil: 'domcontentloaded' });
    await expect.poll(() => new URL(page.url()).pathname, { timeout: 20_000 }).toBe(`/app/editor/${DOCUMENT_ID}`);
    const card = page.locator('.avata-presentation-asset').first();
    await expect(card, 'the media card is in the page').toBeVisible({ timeout: 20_000 });
    await card.hover();
    await card.locator('[data-asset-menu-toggle]').click();
    await card.locator('[data-asset-action="remix"]').click();
    await page.waitForFunction(`!!document.querySelector('[data-doc-studio-island]') && !!${island$}?.adapters?.length`, null, { timeout: 20_000 });
    expect(await page.evaluate(`!!document.querySelector('[data-doc-studio-island][x-data^="${kind === 'image' ? 'imagine' : 'video'}("]')`),
        `the ${kind === 'image' ? 'Image' : 'Video'} Studio opens in the page`).toBe(true);
}

test.describe('Remix from every place it is offered (A3, #229)', () => {
    test.skip(!gated, 'Set AVATAWORK_E2E_REMIX=1 (or AVATAWORK_E2E_SHOWCASE=1) with AVATAWORK_E2E_BASE_URL pointing at a running stack');
    // The public project carries no session: the one the variable names, when set.
    if (process.env.AVATAWORK_E2E_STORAGE_STATE) test.use({ storageState: process.env.AVATAWORK_E2E_STORAGE_STATE });

    // The local stack serves a Studio in tens of seconds on a cold cache.
    test.setTimeout(240_000);

    let errors: string[] = [];

    test.beforeEach(async ({ page }) => {
        errors = [];
        // Vite's HMR client, on a stack running with HMR on, when a navigation
        // drops its socket: the bench's dev server, not the page.
        page.on('pageerror', error => { if (error.message !== 'WebSocket closed without opened.') errors.push(error.message); });
        await page.setViewportSize({ width: 1440, height: 900 });
        await assetsFromBench(page);
        await signIn(page);
    });

    test.afterEach(async ({ page }, info) => {
        if (info.status !== 'passed') return;
        if (errors.length) await page.screenshot({ path: info.outputPath('script-errors.png') });
        expect(errors, 'no script error on the way').toEqual([]);
    });

    test('result page, Image: Remix brings back the prompt, the model, the settings and the 3 references in order', async ({ page }) => {
        const recipe = await imageRecipe(page);
        const item = imageItem(recipe);
        const sent = await stubbed(page, { images: [item] });
        await resultPage(page, 'imagine', item);

        await openStudio(page, `/app/imagine/${IMAGE_ID}`);
        await expect.poll(() => page.evaluate(`${page$}.preview?.id || null`)).toBe(IMAGE_ID);
        await expectAnotherModelStanding(page, page$, recipe);
        await remix(page);
        await expectImageRecipe(page, page$, recipe);
        expect(new URL(page.url()).pathname).toBe('/app/imagine/');
        await expectImageSentAgain(page, '', sent, recipe);
    });

    test('result page, Video: Remix brings back the prompt, the model, the settings and the key frames in order', async ({ page }) => {
        const recipe = await videoRecipe(page);
        const frames = await framesFor(page, page$, recipe);
        const item = videoItemFor(recipe, frames);
        const sent = await stubbed(page, { videos: [item] });
        await resultPage(page, 'video', item);

        await openStudio(page, `/app/video/${VIDEO_ID}`);
        await expect.poll(() => page.evaluate(`${page$}.preview?.id || null`)).toBe(VIDEO_ID);
        await expectAnotherModelStanding(page, page$, recipe);
        await remix(page);
        await expectVideoRecipe(page, page$, recipe, frames);
        expect(new URL(page.url()).pathname).toBe('/app/video/');
        await expectVideoSentAgain(page, '', sent, recipe, frames);
    });

    /**
     * The creations feed. The workshop mode left with the Réglages pane (#439), and the bench has no
     * template, so no tab strip (27a506bd): the feed opens as its tab does. What is tested is the remix.
     */
    async function openFeed(page) {
        // Before Alpine has started there is no studio to ask: try until the feed is the active tab.
        await expect(async () => {
            await page.evaluate(`${page$}.selectTab('creations')`);
            await page.waitForFunction(`${page$}?.activeTab === 'creations'`, null, { timeout: 2_000 });
        }).toPass({ timeout: 60_000 });
    }

    test('creations feed, Image: the image opened from the feed remixes like its result page', async ({ page }) => {
        const recipe = await imageRecipe(page);
        const item = imageItem(recipe);
        const sent = await stubbed(page, { images: [item] });

        await openStudio(page, '/app/imagine');
        await openFeed(page);
        const row = page.locator('article').filter({ hasText: IMAGE_PROMPT });
        await expect(row, 'the generation is in the feed').toHaveCount(1);
        // The row's title: its thumbnail is a button of the same name.
        await row.getByRole('button', { name: IMAGE_PROMPT }).first().click();
        await expect.poll(() => page.evaluate(`${page$}.preview?.id || null`)).toBe(IMAGE_ID);
        expect(new URL(page.url()).pathname).toBe(`/app/imagine/${IMAGE_ID}`);

        await expectAnotherModelStanding(page, page$, recipe);
        await remix(page);
        await expectImageRecipe(page, page$, recipe);
        await expectImageSentAgain(page, '', sent, recipe);
    });

    test('creations feed, Video: a video opened from the Image feed opens the Video Studio, and remixes there', async ({ page }) => {
        const recipe = await videoRecipe(page);
        const frames = await framesFor(page, page$, recipe);
        const item = videoItemFor(recipe, frames);
        // The feed lists it among the images: openCreation sends each kind to its own Studio.
        const sent = await stubbed(page, { images: [item], videos: [item] });
        await resultPage(page, 'video', item);

        await openStudio(page, '/app/imagine');
        await openFeed(page);
        const row = page.locator('article').filter({ hasText: VIDEO_PROMPT });
        await expect(row, 'the video is in the feed').toHaveCount(1);
        await row.getByRole('button', { name: VIDEO_PROMPT }).first().click();

        await expect.poll(() => new URL(page.url()).pathname, { timeout: 20_000, message: 'the Video Studio opens' }).toBe(`/app/video/${VIDEO_ID}`);
        await page.waitForFunction(`!!window.Alpine && ${page$}?.preview?.id === ${JSON.stringify(VIDEO_ID)}`, null, { timeout: 60_000 });
        expect(await page.evaluate(`Array.isArray(${page$}.frameItems)`), 'it is the Video Studio').toBe(true);

        await expectAnotherModelStanding(page, page$, recipe);
        await remix(page);
        await expectVideoRecipe(page, page$, recipe, frames);
        await expectVideoSentAgain(page, '', sent, recipe, frames);
    });

    // « L'historique vidéo » (#441): the Video Studio's own feed opens its video in place, with select().
    test('creations feed, Video Studio: a video opened from its own feed remixes in place', async ({ page }) => {
        const recipe = await videoRecipe(page);
        const frames = await framesFor(page, page$, recipe);
        const item = videoItemFor(recipe, frames);
        const sent = await stubbed(page, { videos: [item] });

        await openStudio(page, '/app/video');
        await openFeed(page);
        const row = page.locator('article').filter({ hasText: VIDEO_PROMPT });
        await expect(row, 'the video is in the feed').toHaveCount(1);
        await row.getByRole('button', { name: VIDEO_PROMPT }).first().click();
        await expect.poll(() => page.evaluate(`${page$}.preview?.id || null`)).toBe(VIDEO_ID);
        expect(new URL(page.url()).pathname).toBe(`/app/video/${VIDEO_ID}`);
        await expect(page.locator('form [contenteditable]').first(), 'the prompt bar is on the opened creation').toBeVisible({ timeout: 20_000 });

        await expectAnotherModelStanding(page, page$, recipe);
        await remix(page);
        await expectVideoRecipe(page, page$, recipe, frames);
        await expectVideoSentAgain(page, '', sent, recipe, frames);
    });

    /**
     * The Library (« la galerie », #441): its card is a link to the creation's own Studio page. The
     * Library page is the stack's own, listing only the fixture; the click is a real navigation.
     */
    async function openFromLibrary(page: Page, library: 'images' | 'videos', studio: 'imagine' | 'video', id: string) {
        const response = await page.goto(`/app/library/${library}`, { waitUntil: 'domcontentloaded', timeout: 90_000 });
        expect(response?.status(), `GET /app/library/${library} serves the Library`).toBeLessThan(400);
        const card = page.locator(`a[href="app/${studio}/${id}"]`);
        await expect(card, `the ${library} Library lists the creation as a link to its Studio`).toHaveCount(1, { timeout: 60_000 });
        await card.click();
        await expect.poll(() => new URL(page.url()).pathname, { timeout: 30_000, message: `the ${studio} Studio opens` }).toBe(`/app/${studio}/${id}`);
        // The card plays its video on hover, and the bench's video file is a stub no decoder reads: that
        // rejection is the Library's own, before the Studio loads. Any error in the Studio still fails.
        errors = errors.filter(message => message !== 'The element has no supported sources.');
        await page.waitForFunction(`!!window.Alpine && ${page$}?.preview?.id === ${JSON.stringify(id)}`, null, { timeout: 60_000 });
    }

    test('Library, Image: the image opened from the Library remixes like its result page', async ({ page }) => {
        const recipe = await imageRecipe(page);
        const item = imageItem(recipe);
        const sent = await stubbed(page, { images: [item] });
        await resultPage(page, 'imagine', item);

        await openFromLibrary(page, 'images', 'imagine', IMAGE_ID);
        expect(await page.evaluate(`Array.isArray(${page$}.images)`), 'it is the Image Studio').toBe(true);
        // #437: the prompt bar is on the opened creation, the Studio's form is there to remix into.
        await expect(page.locator('form [contenteditable]').first(), 'the prompt bar is on the opened creation').toBeVisible({ timeout: 20_000 });

        await expectAnotherModelStanding(page, page$, recipe);
        await remix(page);
        await expectImageRecipe(page, page$, recipe);
        expect(new URL(page.url()).pathname).toBe('/app/imagine/');
        await expectImageSentAgain(page, '', sent, recipe);
    });

    test('Library, Video: the video opened from the Library opens the Video Studio, and remixes there', async ({ page }) => {
        const recipe = await videoRecipe(page);
        const frames = await framesFor(page, page$, recipe);
        const item = videoItemFor(recipe, frames);
        const sent = await stubbed(page, { videos: [item] });
        await resultPage(page, 'video', item);

        await openFromLibrary(page, 'videos', 'video', VIDEO_ID);
        expect(await page.evaluate(`Array.isArray(${page$}.frameItems)`), 'it is the Video Studio').toBe(true);
        await expect(page.locator('form [contenteditable]').first(), 'the prompt bar is on the opened creation').toBeVisible({ timeout: 20_000 });

        await expectAnotherModelStanding(page, page$, recipe);
        await remix(page);
        await expectVideoRecipe(page, page$, recipe, frames);
        expect(new URL(page.url()).pathname).toBe('/app/video/');
        await expectVideoSentAgain(page, '', sent, recipe, frames);
    });

    test('document editor, image: Remix from the card\'s menu fills the Image Studio of the page', async ({ page }) => {
        const recipe = await imageRecipe(page);
        const item = imageItem(recipe);
        const sent = await stubbed(page, { images: [item] });
        await stubbedDocument(page, { id: IMAGE_ID, type: 'image' });

        await remixFromDocument(page, 'image');
        await expectImageRecipe(page, island$, recipe);
        // The box stays in the page: no Studio URL.
        expect(new URL(page.url()).pathname).toBe(`/app/editor/${DOCUMENT_ID}`);
        await expectImageSentAgain(page, '[data-doc-studio-island]', sent, recipe);
    });

    test('document editor, video: Remix from the card\'s menu fills the Video Studio of the page', async ({ page }) => {
        const recipe = await videoRecipe(page);
        const frames = await framesFor(page, page$, recipe);
        const item = videoItemFor(recipe, frames);
        const sent = await stubbed(page, { videos: [item] });
        await stubbedDocument(page, { id: VIDEO_ID, type: 'video' });

        await remixFromDocument(page, 'video');
        await expectVideoRecipe(page, island$, recipe, frames);
        expect(new URL(page.url()).pathname).toBe(`/app/editor/${DOCUMENT_ID}`);
        await expectVideoSentAgain(page, '[data-doc-studio-island]', sent, recipe, frames);
    });

    test('Music: Remix brings back the prompt, the model and the settings', async ({ page }) => {
        await openStudio(page, '/app/composer');
        const recipe = await pickRecipe(page, page$, pickMusic);
        test.skip(!recipe, 'No music model is enabled on this stack: enable one in the admin\'s models.');
        const item = musicItem(recipe!);
        const sent = await stubbed(page, { compositions: [item] });
        await resultPage(page, 'composer', item);

        await openStudio(page, `/app/composer/${MUSIC_ID}`);
        await expect.poll(() => page.evaluate(`${page$}.preview?.id || null`)).toBe(MUSIC_ID);
        // Another prompt in the box first: Remix has to put the recipe's back.
        await page.evaluate(`${page$}.prompt = 'something else'`);
        await remix(page);

        await expect.poll(() => page.evaluate(`${page$}.prompt`), { message: 'same prompt' }).toBe(MUSIC_PROMPT);
        await expect.poll(() => page.evaluate(`${page$}.adapter?.model?.key`), { message: 'same model' }).toBe(recipe!.model);
        const setting = recipe!.setting;
        if (setting) {
            await expect.poll(() => page.evaluate(`${page$}.params[${JSON.stringify(setting.key)}]`), { message: `same ${setting.key}` })
                .toBe(setting.value);
        }
        expect(await page.evaluate(`${page$}.form`), 'the form is open').toBe(true);
        expect(new URL(page.url()).pathname).toBe('/app/composer/');

        // The recipe again, as Image and Video: Generate sends the original's request.
        const request = await generateAgain(page, '', sent, '/api/ai/compositions');
        expect(request.fields.prompt, 'the same prompt is sent').toEqual([MUSIC_PROMPT]);
        expect(request.fields.model, 'the same model is sent').toEqual([recipe!.model]);
        expectSameSetting(request, recipe!);
    });
});
