import { createHash } from 'node:crypto';

import { expect, test, type Page, type Request } from '@playwright/test';

/**
 * Ticket A2 (#228), recette 02/11, « C'est fini quand » : a new generation
 * made from Remix without touching anything sends the same settings and the
 * same files as the original. Image: three references, one of them from the
 * Library. Video: key frames, then a source video.
 *
 * Nothing is paid for: the generation endpoints answer from here, as in
 * studio-batch.spec.ts, and hand back what the server would have stored (every
 * field sent, and each file kept with its zone and position, the store's order
 * being no promise). The Library items are stubs too; their files are served
 * from here, so the bytes of each request can be compared.
 *
 * Runs against a bench with a signed-in workspace whose plan grants the models:
 *   AVATAWORK_E2E_STUDIO_REMIX=1 AVATAWORK_E2E_BASE_URL=http://localhost:8000 \
 *   AVATAWORK_E2E_EMAIL=... AVATAWORK_E2E_PASSWORD=... \
 *   npx playwright test tests/e2e/studio-remix-full.spec.ts
 * (or with AVATAWORK_E2E_STORAGE_STATE / a project storageState already signed in).
 * A bench in HMR mode (HMR=1) needs its Vite server up, or the studio never
 * starts. Sign-ins are limited to 5 per 5 minutes: on repeated runs, sign in
 * once and pass the saved state through AVATAWORK_E2E_STORAGE_STATE.
 */

const PROMPT_IMAGE = 'A glass perfume bottle on black sand, remix check';
const PROMPT_VIDEO = 'The camera slowly circles the bottle, remix check';
const PROMPT_EDIT = 'Make the sky stormy, remix check';

const ID = (n: number) => `00000000-0000-4000-8000-${(0xa2000 + n).toString(16).padStart(12, '0')}`;
const LIBRARY_IMAGE_ID = ID(1);
const LIBRARY_FRAME_ID = ID(2);
const LIBRARY_VIDEO_ID = ID(3);

/** Files served from the page's own origin, never the network. */
const FILES_PATH = '/__e2e-remix-full/';

type Part = { name: string; value?: string; filename?: string; type?: string; data: Buffer };

/** The parts of a multipart body, in the order sent. */
function multipart(request: Request): Part[] {
    const boundary = /boundary=(?:"([^"]+)"|([^;]+))/i.exec(request.headers()['content-type'] || '');
    const body = request.postDataBuffer();
    if (!boundary || !body) {
        throw new Error(`not a multipart request: ${request.headers()['content-type']}`);
    }

    const marker = Buffer.from(`--${boundary[1] || boundary[2]}`);
    const parts: Part[] = [];
    let at = body.indexOf(marker);
    while (at !== -1) {
        const start = at + marker.length;
        if (body.subarray(start, start + 2).toString() === '--') break;
        const next = body.indexOf(marker, start);
        const chunk = body.subarray(start + 2, next === -1 ? body.length : next - 2);
        const split = chunk.indexOf('\r\n\r\n');
        const head = chunk.subarray(0, split).toString();
        const data = chunk.subarray(split + 4);
        const name = /name="([^"]*)"/.exec(head)?.[1] ?? '';
        const filename = /filename="([^"]*)"/.exec(head)?.[1];
        const type = /content-type:\s*([^\r\n]+)/i.exec(head)?.[1];
        parts.push(filename === undefined
            ? { name, value: data.toString(), data }
            : { name, filename, type, data });
        at = next;
    }

    return parts;
}

const sha = (data: Buffer) => createHash('sha256').update(data).digest('hex').slice(0, 16);

/** The settings sent, name → values, whatever their order in the body. */
function settings(parts: Part[], fileFields: string[]) {
    const out: Record<string, string[]> = {};
    for (const part of parts) {
        if (part.filename !== undefined || fileFields.includes(part.name)) continue;
        (out[part.name] = out[part.name] || []).push(part.value as string);
    }

    return Object.fromEntries(Object.entries(out).sort(([a], [b]) => a.localeCompare(b)));
}

/** What the server keeps as the recipe: every field sent, lists under their bare name. */
function storedParams(parts: Part[]) {
    const params: Record<string, unknown> = {};
    for (const part of parts) {
        if (part.filename !== undefined) continue;
        if (part.name.endsWith('[]')) {
            const key = part.name.slice(0, -2);
            params[key] = [...((params[key] as string[]) || []), part.value];
        } else {
            params[part.name] = part.value;
        }
    }

    return params;
}

/** Finds the page's own studio, not an island embedded in it. */
const FINDER = `window.__studio = (kind) => {
    for (const el of document.querySelectorAll('[x-data]')) {
        if (el.closest('[data-studio-island],[data-doc-studio-island]')) continue;
        const d = window.Alpine && Alpine.$data(el);
        if (!d || typeof d.actionRemix !== 'function' || typeof d.referenceSlots !== 'function') continue;
        if ((kind === 'video') === Array.isArray(d.frameItems)) return d;
    }
    return null;
}`;

/**
 * A send clears the open item (`preview = null`) while the header and the
 * Details pane still show it through x-modelable: their bindings run once more
 * on a null item before their x-if drops them, and an x-for inside them runs on
 * a torn-down element. Not Remix's doing: any send from an open item does it,
 * on main too. Kept apart, logged, and allowed only at the second send.
 */
const SEND_TEARDOWN = 'sent again after Remix';
const isSendTeardown = (step: string, message: string) => step === SEND_TEARDOWN
    && (/^Cannot read properties of null \(reading '\w+'\)$/.test(message)
        || message === "Cannot read properties of undefined (reading 'forEach')");

/** The page's errors, each with the step it happened in. */
function watchErrors(page: Page) {
    const errors: string[] = [];
    const teardown: string[] = [];
    let current = 'setup';
    // An Alpine error names the expression it ran: kept, so a report says which binding threw.
    page.on('pageerror', error => {
        const expression = /\[Alpine\] (.*?) \(eval at/.exec(error.stack || '')?.[1];
        const line = `${current}: ${error.message}${expression ? ` [${expression.slice(0, 80)}]` : ''}`;
        (isSendTeardown(current, error.message) ? teardown : errors).push(line);
    });
    return {
        errors,
        step: (name: string) => { current = name; },
        teardown: () => {
            if (teardown.length) console.log(`${teardown.length} errors of the closed item's header and Details at the send (not Remix): ${teardown.slice(0, 3).join(' | ')}`);
        },
    };
}

/**
 * The references the composer's pile shows, in order, as the colour each
 * thumbnail draws: what the user sees, not the state behind it.
 */
async function pileShown(page: Page) {
    return page.evaluate(async () => {
        const form = document.querySelector('form [contenteditable]')?.closest('form');
        const thumbs = [...(form?.querySelectorAll('img') || [])]
            .filter(img => img.parentElement?.classList.contains('rounded-[inherit]') && img.offsetParent !== null);
        const colours: string[] = [];
        for (const img of thumbs) {
            await img.decode().catch(() => undefined);
            const canvas = document.createElement('canvas');
            canvas.width = canvas.height = 1;
            const context = canvas.getContext('2d')!;
            context.drawImage(img, 0, 0, 1, 1);
            const [r, g, b] = context.getImageData(0, 0, 1, 1).data;
            colours.push(`#${[r, g, b].map(v => v.toString(16).padStart(2, '0')).join('')}`);
        }
        return colours;
    });
}

/**
 * Nothing paid leaves the page: any write to /api/ai/* that no stub below
 * answers is refused here and fails the test. Set before the first page.
 */
async function guardPaidCalls(page: Page) {
    const blocked: string[] = [];
    await page.context().route(/\/api\/ai\//, async route => {
        const request = route.request();
        if (request.method() === 'GET') return route.fallback();
        blocked.push(`${request.method()} ${new URL(request.url()).pathname}`);
        await route.fulfill({ status: 418, contentType: 'application/json', body: '{"message":"stub: no paid call"}' });
    });
    return blocked;
}

async function signIn(page: Page, baseURL: string | undefined) {
    if ((await page.context().cookies()).some(cookie => cookie.name === 'user')) return;

    // The step this spec stops at on a bench without an account.
    await page.goto('/app/imagine', { waitUntil: 'domcontentloaded' });
    if (!new URL(page.url()).pathname.startsWith('/login')) return;

    const email = process.env.AVATAWORK_E2E_EMAIL;
    const password = process.env.AVATAWORK_E2E_PASSWORD;
    test.skip(!email || !password,
        `reached the login page (${page.url()}): set AVATAWORK_E2E_EMAIL and AVATAWORK_E2E_PASSWORD `
        + '(an account of the bench whose plan grants the models), or AVATAWORK_E2E_STORAGE_STATE with a signed-in state');

    const response = await page.request.post('/api/auth/basic', {
        headers: { Origin: baseURL ?? '' },
        data: { email, password, locale: 'fr-FR' },
    });
    expect(response.status(), 'sign-in through /api/auth/basic').toBe(200);
    expect((await response.json()).authenticated).toBe(true);
}

async function openStudio(page: Page, kind: 'image' | 'video') {
    await page.goto(kind === 'image' ? '/app/imagine' : '/app/video', { waitUntil: 'domcontentloaded' });
    await expect(page.locator('form [contenteditable]').first()).toBeVisible({ timeout: 20_000 });
    await page.evaluate(FINDER);
    await expect.poll(() => page.evaluate(`!!__studio('${kind}')`), { timeout: 10_000 }).toBe(true);
    await page.waitForTimeout(800);
}

/** Small PNGs of distinct colours, drawn by the page itself. */
async function pngs(page: Page, colours: string[]) {
    const encoded = await page.evaluate((list: string[]) => list.map(colour => {
        const canvas = document.createElement('canvas');
        canvas.width = 64;
        canvas.height = 64;
        const context = canvas.getContext('2d')!;
        context.fillStyle = colour;
        context.fillRect(0, 0, 64, 64);
        return canvas.toDataURL('image/png').split(',')[1];
    }), colours);

    return encoded.map(data => Buffer.from(data, 'base64'));
}

/** Serves the stub files, and counts who asked for what. */
async function serveFiles(page: Page, files: Map<string, { data: Buffer; type: string }>) {
    await page.route(`**${FILES_PATH}**`, async route => {
        const name = decodeURIComponent(new URL(route.request().url()).pathname.slice(FILES_PATH.length));
        const file = files.get(name);
        await route.fulfill(file
            ? { status: 200, contentType: file.type, body: file.data }
            : { status: 404, body: 'unknown stub file' });
    });
}

function libraryItem(id: string, object: 'image' | 'video', url: string, title: string) {
    return {
        id, object, state: 3, title, model: null, params: { prompt: title }, meta: {}, input_files: [],
        output_file: { url, width: 64, height: 64 }, output_files: [], cover_image: null,
        created_at: new Date().toISOString(),
    };
}

/**
 * The Library: a list for the picker and each item by id. The generations
 * made here are in it too, once done, so a Remix can open them.
 */
async function stubLibrary(page: Page, items: Map<string, any>) {
    await page.route(/\/api\/library\/(images|videos)(\?[^/]*)?$/, async route => {
        if (route.request().method() !== 'GET') return route.fallback();
        const kind = /\/api\/library\/(images|videos)/.exec(route.request().url())![1];
        const data = [...items.values()].filter(item => `${item.object}s` === kind && !item.generated);
        await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ object: 'list', data }) });
    });
    await page.route(/\/api\/library\/(images|videos)\/00000000-0000-4000-8000-0000000a2[0-9a-f]{3}$/, async route => {
        const id = new URL(route.request().url()).pathname.split('/').pop() as string;
        const item = items.get(id);
        await route.fulfill(item
            ? { status: 200, contentType: 'application/json', body: JSON.stringify(item) }
            : { status: 404, contentType: 'application/json', body: '{"message":"stub: unknown item"}' });
    });
    await page.route('**/api/generation-feedback/**', route => route.fulfill({
        status: 200, contentType: 'application/json', body: JSON.stringify({ feedback: null }),
    }));
}

/**
 * The generation endpoint: every request is recorded and answered with the
 * generation the server would store, its kept files listed out of order.
 */
async function stubGeneration(
    page: Page,
    endpoint: 'images' | 'videos',
    items: Map<string, any>,
    files: Map<string, { data: Buffer; type: string }>,
    keep: (parts: Part[]) => Array<{ slot: string; name: string; data: Buffer; type: string }>,
) {
    const sent: Request[] = [];
    // The ones the bench forbids: a real provider call, an upload to one.
    await page.route(/\/api\/ai\/(images|videos|compositions)(\?.*)?$/, async route => {
        const request = route.request();
        if (request.method() !== 'POST' || !request.url().includes(`/api/ai/${endpoint}`)) {
            return route.fulfill({ status: 418, contentType: 'application/json', body: '{"message":"stub: unexpected generation"}' });
        }

        sent.push(request);
        const parts = multipart(request);
        console.log(`request ${sent.length} to /api/ai/${endpoint}: ${parts.map(part => part.filename !== undefined ? `${part.name}<file ${part.filename}>` : `${part.name}=${part.value}`).join(' & ')}`);
        const id = ID(0x100 + sent.length);
        const object = endpoint === 'images' ? 'image' : 'video';
        const kept = keep(parts).map((file, position) => {
            const name = `${id}-${position}.bin`;
            files.set(name, { data: file.data, type: file.type });
            return {
                url: `${FILES_PATH}${name}`,
                meta: { slot: file.slot, position, name: file.name, mime: file.type },
            };
        }).reverse();

        const generation = {
            id, object, state: 1, model: parts.find(part => part.name === 'model')?.value ?? null, progress: null,
            title: null, params: storedParams(parts), meta: {}, input_files: kept,
            output_file: null, output_files: [], cover_image: null, created_at: new Date().toISOString(),
        };
        items.set(id, {
            ...generation, state: 3, generated: true,
            output_file: { url: `${FILES_PATH}result.png`, width: 64, height: 64 },
        });
        await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify(generation) });
    });

    return sent;
}

async function typePrompt(page: Page, kind: 'image' | 'video', prompt: string) {
    await expect(async () => {
        if (await page.evaluate(`__studio('${kind}').prompt`) !== prompt) {
            await page.evaluate(`__studio('${kind}').prompt = null`);
            await page.locator('form [contenteditable]').first().click();
            await page.keyboard.type(prompt);
        }
        expect(await page.evaluate(`__studio('${kind}').prompt`)).toBe(prompt);
    }).toPass({ timeout: 20_000 });
}

/**
 * One setting moved off its default, so "the same options" means something:
 * the first choice field of the model, set to another of its values.
 */
async function moveOneSetting(page: Page, kind: 'image' | 'video') {
    return page.evaluate(`(() => {
        const d = __studio('${kind}');
        for (const field of d.visibleModelParams()) {
            const values = (d.paramOptions(field) || []).map(o => o.value).filter(v => v !== undefined && v !== null && v !== '');
            const other = values.find(v => String(v) !== String(d.params[field.key] ?? ''));
            if (other !== undefined && field.key !== 'num_images') {
                d.params[field.key] = other;
                return { key: field.key, value: other };
            }
        }
        return null;
    })()`) as Promise<{ key: string; value: unknown } | null>;
}

async function submit(page: Page, kind: 'image' | 'video') {
    await page.evaluate(`Alpine.store('workspace').total_credit_count = 1000000`);
    const button = page.locator('form button[type="submit"].size-8').first();
    const hint = await page.evaluate(`__studio('${kind}').submitHint?.() || ''`);
    await expect(button, `the send button is enabled (${hint})`).toBeEnabled();
    await button.click();
}

/** The opened generation, then its Remix button in the header. */
async function remix(page: Page, kind: 'image' | 'video', items: Map<string, any>, id: string) {
    await page.evaluate(`__studio('${kind}').select(${JSON.stringify(items.get(id))})`);
    await expect.poll(() => page.evaluate(`__studio('${kind}').preview?.id || null`)).toBe(id);
    const button = page.locator('main button:has(i.ti-blend-mode):visible').first();
    await expect(button, 'Remix is on screen').toBeVisible();
    await button.click();
    await expect.poll(() => page.evaluate(`__studio('${kind}').form`)).toBe(true);
}

/**
 * The same options in the form: every setting held before is back with its
 * value. A Remix also brings back what the recipe stored beside them and the
 * send writes anyway (the model, the frame mode): listed, and the requests
 * compared below say they change nothing.
 */
type Options = { params: Record<string, unknown>; shown: Array<[string, string]> };

/** The settings held, and each visible field as its chip or row reads it. */
async function optionsNow(page: Page, kind: 'image' | 'video') {
    return page.evaluate(`(() => {
        const d = __studio('${kind}');
        return {
            params: JSON.parse(JSON.stringify(d.params)),
            shown: d.visibleModelParams().map(field => [field.key, String(d.paramLabel(field))]),
        };
    })()`) as Promise<Options>;
}

/**
 * A setting as the form sends it: a multipart field is text, and the server
 * keeps the recipe as sent, so a Remix brings 0 back as "0". The page reads
 * both alike (isParamOptionActive compares loosely) and sends the same bytes.
 */
const asSent = (value: unknown) => (typeof value === 'number' || typeof value === 'boolean' ? String(value) : value);

async function sameOptions(page: Page, kind: 'image' | 'video', before: Options) {
    const now = await optionsNow(page, kind);
    const after = now.params;
    const echoed = Object.keys(after).filter(key => !(key in before.params));
    if (echoed.length) console.log(`${kind} settings echoed from the stored recipe: ${JSON.stringify(Object.fromEntries(echoed.map(key => [key, after[key]])))}`);
    expect.soft(echoed.filter(key => !['model', 'frame_type'].includes(key)), 'nothing else than the model and the frame mode comes back extra').toEqual([]);
    const retyped = Object.keys(before.params).filter(key => after[key] !== before.params[key] && asSent(after[key]) === asSent(before.params[key]));
    if (retyped.length) console.log(`${kind} settings back as text, as stored: ${JSON.stringify(Object.fromEntries(retyped.map(key => [key, [before.params[key], after[key]]])))}`);
    const sent = (params: Record<string, unknown>) => Object.fromEntries(Object.keys(before.params).map(key => [key, asSent(params[key])]));
    expect.soft(sent(after), 'the same options').toEqual(sent(before.params));
    expect.soft(now.shown, 'the same options on screen, field by field').toEqual(before.shown);
}

/** What the zones show, in order: name and where it comes from. */
const zonesShown = (kind: 'image' | 'video') => `__studio('${kind}').referenceSlots()
    .map(slot => ({ zone: slot.key, items: slot.items.map(item => ({ name: item.name, held: !!item.held })) }))
    .filter(slot => slot.items.length)`;

test.describe('studio remix sends the original again', () => {
    test.skip(process.env.AVATAWORK_E2E_STUDIO_REMIX !== '1', 'set AVATAWORK_E2E_STUDIO_REMIX=1 on a bench (see the header)');
    // Two studio loads, two sends and a Remix: more than the default 30 s on a dev stack.
    test.describe.configure({ timeout: 120_000 });
    if (process.env.AVATAWORK_E2E_STORAGE_STATE) {
        test.use({ storageState: process.env.AVATAWORK_E2E_STORAGE_STATE });
    }

    test('image: three references, one from the Library, same request after Remix', async ({ page, baseURL }) => {
        const { errors, step, teardown } = watchErrors(page);
        const blocked = await guardPaidCalls(page);

        await signIn(page, baseURL);
        await openStudio(page, 'image');

        // FLUX 3 as in the ticket, or else a granted model taking 3 references, Library ones too.
        const model = await page.evaluate(`(() => {
            const d = __studio('image');
            const takes = a => {
                const config = d.activeModelConfig(a, d.findWorkflowForAdapter?.(a) || d.workflow) || {};
                return a?.model?.granted && (config.images?.limit || 0) >= 3 && !!a.model.config?.endpoint;
            };
            const granted = d.adapters.filter(takes);
            return (granted.find(a => a.model.key === 'blackforestlabs/flux-3/text-to-image') || granted[0])?.model.key || null;
        })()`) as string | null;
        test.skip(!model, 'no granted image model takes 3 references with Library picks (FLUX 3 expected): enable one for the bench workspace');
        console.log(`image model: ${model}`);

        const [red, green, blue, result] = await pngs(page, ['#c0392b', '#27ae60', '#2980b9', '#888888']);
        const files = new Map<string, { data: Buffer; type: string }>([
            ['library-blue.png', { data: blue, type: 'image/png' }],
            ['result.png', { data: result, type: 'image/png' }],
        ]);
        const items = new Map<string, any>([
            [LIBRARY_IMAGE_ID, libraryItem(LIBRARY_IMAGE_ID, 'image', `${FILES_PATH}library-blue.png`, 'Library blue')],
        ]);
        await serveFiles(page, files);
        await stubLibrary(page, items);

        // The Library pick travels by id; the server turns it into a file, first, then the uploads.
        const sent = await stubGeneration(page, 'images', items, files, parts => parts.flatMap(part => {
            if (part.name === 'source_image_ids[]') {
                return [{ slot: 'images', name: 'Library blue', data: blue, type: 'image/png' }];
            }
            if (part.name === 'images[]') {
                return [{ slot: 'images', name: part.filename!, data: part.data, type: part.type || 'image/png' }];
            }
            return [];
        }));

        await page.evaluate(`__studio('image').selectModel(${JSON.stringify(model)})`);
        await typePrompt(page, 'image', PROMPT_IMAGE);
        const moved = await moveOneSetting(page, 'image');
        console.log(`setting moved off its default: ${JSON.stringify(moved)}`);

        // Two files from the computer, through the zone's own file field.
        await page.locator('input[type="file"][id="reference-input-images"]').first().setInputFiles([
            { name: 'red.png', mimeType: 'image/png', buffer: red },
            { name: 'green.png', mimeType: 'image/png', buffer: green },
        ]);
        await expect.poll(() => page.evaluate(`__studio('image').images.length`)).toBe(2);

        // One from the Library, through the picker's own steps.
        await page.evaluate(`(() => {
            const d = __studio('image');
            d.openReferenceLibrary(d.referenceSlots().find(slot => slot.key === 'images'));
        })()`);
        await expect.poll(() => page.evaluate(`__studio('image').libraryPicker.items.length`)).toBeGreaterThan(0);
        await page.evaluate(`(() => {
            const d = __studio('image');
            d.toggleReferenceLibraryItem(d.libraryPicker.items.find(item => item.id === '${LIBRARY_IMAGE_ID}'));
            d.confirmReferenceLibrary();
        })()`);

        const shownBefore = await page.evaluate(zonesShown('image'));
        const optionsBefore = await optionsNow(page, 'image');
        expect(shownBefore, 'three references in the main zone, none held').toEqual([{
            zone: 'images',
            items: [
                { name: 'Library blue', held: false },
                { name: 'red.png', held: false },
                { name: 'green.png', held: false },
            ],
        }]);
        await expect.poll(() => pileShown(page), { message: 'the pile shows blue, red, green' })
            .toEqual(['#2980b9', '#c0392b', '#27ae60']);

        step('original sent');
        await submit(page, 'image');
        await expect.poll(() => sent.length, { timeout: 20_000 }).toBe(1);
        const original = multipart(sent[0]);

        step('opened then Remix');
        await remix(page, 'image', items, ID(0x101));
        // Everything back: the prompt, the model, the three references in order.
        await expect.poll(() => page.evaluate(`__studio('image').images.length`), { timeout: 20_000 }).toBe(3);
        expect(await page.evaluate(`__studio('image').prompt`)).toBe(PROMPT_IMAGE);
        await expect(page.locator('form [contenteditable]').first()).toContainText(PROMPT_IMAGE);
        expect(await page.evaluate(`__studio('image').adapter.model.key`)).toBe(model);
        expect(await page.evaluate(zonesShown('image')), 'the same three references, in the same order').toEqual(shownBefore);
        await expect.poll(() => pileShown(page), { message: 'the pile shows the same three, in order' })
            .toEqual(['#2980b9', '#c0392b', '#27ae60']);
        await sameOptions(page, 'image', optionsBefore);

        step('sent again after Remix');
        await submit(page, 'image');
        await expect.poll(() => sent.length, { timeout: 20_000 }).toBe(2);
        const again = multipart(sent[1]);

        // The same settings...
        const fileFields = ['images[]', 'source_image_ids[]', 'source_image_targets[]'];
        expect(settings(again, fileFields), 'the same settings').toEqual(settings(original, fileFields));
        expect(settings(again, fileFields).prompt).toEqual([PROMPT_IMAGE]);
        expect(settings(again, fileFields).model).toEqual([model]);
        if (moved) expect(settings(again, fileFields)[moved.key]).toEqual([String(moved.value)]);

        // ...and the same files, in the same order: the Library pick leaves as the file it became.
        const filesOf = (parts: Part[]) => parts.flatMap(part => {
            if (part.name === 'source_image_ids[]') return [sha(files.get('library-blue.png')!.data)];
            if (part.name === 'images[]') return [sha(part.data)];
            return [];
        });
        expect(filesOf(original)).toEqual([sha(blue), sha(red), sha(green)]);
        expect(filesOf(again), 'the same files in the same order').toEqual(filesOf(original));
        // Each sent once: no library id echoed from the stored recipe beside its file.
        expect(again.filter(part => part.name.startsWith('source_image_')).map(part => part.name)).toEqual([]);
        expect(again.filter(part => part.name === 'images[]')).toHaveLength(3);

        expect(blocked, 'no paid call left the page').toEqual([]);
        teardown();
        expect(errors).toEqual([]);
    });

    test('video: key frames, one from the Library, same request after Remix', async ({ page, baseURL }) => {
        const { errors, step, teardown } = watchErrors(page);
        const blocked = await guardPaidCalls(page);

        await signIn(page, baseURL);
        await openStudio(page, 'video');

        // FLUX 3 Max (start and end) as in the ticket's table, or else a granted model taking 2 frames.
        const model = await page.evaluate(`(() => {
            const d = __studio('video');
            const takes = a => {
                const config = d.activeModelConfig(a, d.findWorkflowForAdapter(a) || d.workflow) || {};
                return a?.model?.granted && (config.frames?.limit || 0) >= 2;
            };
            const granted = d.adapters.filter(takes);
            return (granted.find(a => a.model.key === 'blackforestlabs/flux-3-max') || granted[0])?.model.key || null;
        })()`) as string | null;
        test.skip(!model, 'no granted video model takes 2 key frames (FLUX 3 Max expected): enable one for the bench workspace');
        console.log(`video key-frame model: ${model}`);

        const [orange, purple, result] = await pngs(page, ['#e67e22', '#8e44ad', '#888888']);
        const files = new Map<string, { data: Buffer; type: string }>([
            ['library-purple.png', { data: purple, type: 'image/png' }],
            ['result.png', { data: result, type: 'image/png' }],
        ]);
        const items = new Map<string, any>([
            [LIBRARY_FRAME_ID, libraryItem(LIBRARY_FRAME_ID, 'image', `${FILES_PATH}library-purple.png`, 'Library purple')],
        ]);
        await serveFiles(page, files);
        await stubLibrary(page, items);

        // VideoApi: library frames at the positions sent, the uploads filling the rest in order.
        const sent = await stubGeneration(page, 'videos', items, files, parts => {
            const ids = parts.filter(part => part.name === 'frame_library_item_ids[]').map(part => part.value!);
            const at = parts.filter(part => part.name === 'frame_library_item_positions[]').map(part => Number(part.value));
            const uploads = parts.filter(part => part.name === 'frames[]');
            const total = ids.length + uploads.length;
            const frames: Array<{ slot: string; name: string; data: Buffer; type: string }> = [];
            for (let slot = 0, next = 0; slot < total; slot++) {
                const library = at.indexOf(slot);
                if (library !== -1) {
                    expect(ids[library]).toBe(LIBRARY_FRAME_ID);
                    frames.push({ slot: 'frames', name: 'Library purple', data: purple, type: 'image/png' });
                } else {
                    const upload = uploads[next++];
                    frames.push({ slot: 'frames', name: upload.filename!, data: upload.data, type: upload.type || 'image/png' });
                }
            }
            return frames;
        });

        await page.evaluate(`__studio('video').selectModel(${JSON.stringify(model)})`);
        await typePrompt(page, 'video', PROMPT_VIDEO);
        const moved = await moveOneSetting(page, 'video');
        console.log(`setting moved off its default: ${JSON.stringify(moved)}`);

        // The start frame from the computer, the end frame from the Library.
        await page.locator('input[type="file"][id="reference-input-frames"]').first().setInputFiles([
            { name: 'orange.png', mimeType: 'image/png', buffer: orange },
        ]);
        await expect.poll(() => page.evaluate(`__studio('video').frameItems.length`)).toBe(1);
        await page.evaluate(`__studio('video').openReferenceLibrary(__studio('video').framesSlot())`);
        await expect.poll(() => page.evaluate(`__studio('video').libraryPicker.items.length`)).toBeGreaterThan(0);
        await page.evaluate(`(() => {
            const d = __studio('video');
            d.toggleReferenceLibraryItem(d.libraryPicker.items.find(item => item.id === '${LIBRARY_FRAME_ID}'));
            d.confirmReferenceLibrary();
        })()`);

        const shownBefore = await page.evaluate(zonesShown('video'));
        const optionsBefore = await optionsNow(page, 'video');
        expect(shownBefore, 'two key frames, start then end, none held').toEqual([{
            zone: 'frames',
            items: [{ name: 'orange.png', held: false }, { name: 'Library purple', held: false }],
        }]);
        await expect.poll(() => pileShown(page), { message: 'the pile shows orange, then purple' })
            .toEqual(['#e67e22', '#8e44ad']);

        step('original sent');
        await submit(page, 'video');
        await expect.poll(() => sent.length, { timeout: 20_000 }).toBe(1);
        const original = multipart(sent[0]);

        step('opened then Remix');
        await remix(page, 'video', items, ID(0x101));
        await expect.poll(() => page.evaluate(`__studio('video').frameItems.length`), { timeout: 20_000 }).toBe(2);
        expect(await page.evaluate(`__studio('video').prompt`)).toBe(PROMPT_VIDEO);
        expect(await page.evaluate(`__studio('video').adapter.model.key`)).toBe(model);
        expect(await page.evaluate(zonesShown('video')), 'the same key frames, in the same order').toEqual(shownBefore);
        await expect.poll(() => pileShown(page), { message: 'the pile shows the same frames, in order' })
            .toEqual(['#e67e22', '#8e44ad']);
        await sameOptions(page, 'video', optionsBefore);

        step('sent again after Remix');
        await submit(page, 'video');
        await expect.poll(() => sent.length, { timeout: 20_000 }).toBe(2);
        const again = multipart(sent[1]);

        const fileFields = ['frames[]', 'frame_library_item_ids[]', 'frame_library_item_positions[]'];
        expect(settings(again, fileFields), 'the same settings').toEqual(settings(original, fileFields));
        expect(settings(again, fileFields).prompt).toEqual([PROMPT_VIDEO]);
        if (moved) expect(settings(again, fileFields)[moved.key]).toEqual([String(moved.value)]);

        // The frames in the order generated: the Library one at the position it was sent for.
        const framesOf = (parts: Part[]) => {
            const ids = parts.filter(part => part.name === 'frame_library_item_ids[]');
            const at = parts.filter(part => part.name === 'frame_library_item_positions[]').map(part => Number(part.value));
            const uploads = parts.filter(part => part.name === 'frames[]').map(part => sha(part.data));
            const out: string[] = [];
            for (let slot = 0, next = 0; slot < ids.length + uploads.length; slot++) {
                out.push(at.includes(slot) ? sha(purple) : uploads[next++]);
            }
            return out;
        };
        expect(framesOf(original)).toEqual([sha(orange), sha(purple)]);
        expect(framesOf(again), 'the same frames in the same order').toEqual(framesOf(original));
        expect(again.filter(part => part.name.startsWith('frame_library_item_')).map(part => part.name)).toEqual([]);

        expect(blocked, 'no paid call left the page').toEqual([]);
        teardown();
        expect(errors).toEqual([]);
    });

    // Edit first, as it takes a prompt; upscale has one tool only. Lip sync
    // and swap need a second file besides the video: left out.
    for (const tool of ['video.edit', 'video.upscale']) {
        test(`video: a source video from the Library (${tool}), same request after Remix`, async ({ page, baseURL }) => {
            const { errors, step, teardown } = watchErrors(page);
            const blocked = await guardPaidCalls(page);

            await signIn(page, baseURL);
            await openStudio(page, 'video');

            // A granted tool working on a video (edit first, as it takes a prompt), with a Library video zone.
            const pick = await page.evaluate(`(() => {
                const d = __studio('video');
                const tools = [${JSON.stringify(tool)}];
                const found = [];
                // A tool's models as the studio lists them, aliases included (Kling O1 edits through its parent).
                for (const workflow of tools) {
                    for (const a of d.grantedWorkflowAdapters(workflow)) {
                        const config = d.activeModelConfig(a, workflow) || {};
                        if ((config.media_inputs || []).some(input => d.isSourceVideoInput(input))) {
                            found.push({ key: a.model.key, workflow, prompt: config.prompt !== false });
                        }
                    }
                }
                found.sort((x, y) => tools.indexOf(x.workflow) - tools.indexOf(y.workflow));
                return found[0] || null;
            })()`) as { key: string; workflow: string; prompt: boolean } | null;
            test.skip(!pick, `no granted video model for ${tool} with a source video zone: enable one for the bench workspace`);
            console.log(`video source model: ${JSON.stringify(pick)}`);

            const [result] = await pngs(page, ['#888888']);
            const files = new Map<string, { data: Buffer; type: string }>([
                ['result.png', { data: result, type: 'image/png' }],
                ['library-source.mp4', { data: Buffer.from('not a real video, never sent'), type: 'video/mp4' }],
            ]);
            const items = new Map<string, any>([
                [LIBRARY_VIDEO_ID, libraryItem(LIBRARY_VIDEO_ID, 'video', `${FILES_PATH}library-source.mp4`, 'Library source video')],
            ]);
            await serveFiles(page, files);
            await stubLibrary(page, items);
            // The source leaves by id and is not kept as a file; the server records where it went.
            const sent = await stubGeneration(page, 'videos', items, files, () => []);

            await page.evaluate(`(() => {
                const d = __studio('video');
                d.selectWorkflow(${JSON.stringify(pick!.workflow)});
                d.selectModel(${JSON.stringify(pick!.key)}, { keepWorkflow: true });
            })()`);
            expect(await page.evaluate(`__studio('video').workflow`)).toBe(pick!.workflow);
            if (pick!.prompt) await typePrompt(page, 'video', PROMPT_EDIT);
            const moved = await moveOneSetting(page, 'video');
            console.log(`setting moved off its default: ${JSON.stringify(moved)}`);

            await page.evaluate(`(() => {
                const d = __studio('video');
                d.openReferenceLibrary(d.referenceSlots().find(slot => slot.supportsLibrary && slot.key.startsWith('media:')));
            })()`);
            await expect.poll(() => page.evaluate(`__studio('video').libraryPicker.items.length`)).toBeGreaterThan(0);
            await page.evaluate(`(() => {
                const d = __studio('video');
                d.toggleReferenceLibraryItem(d.libraryPicker.items.find(item => item.id === '${LIBRARY_VIDEO_ID}'));
                d.confirmReferenceLibrary();
            })()`);
            expect(await page.evaluate(`__studio('video').sourceVideo?.id`)).toBe(LIBRARY_VIDEO_ID);
            const optionsBefore = await optionsNow(page, 'video');

            step('original sent');
            await submit(page, 'video');
            await expect.poll(() => sent.length, { timeout: 20_000 }).toBe(1);
            const original = multipart(sent[0]);
            expect(original.find(part => part.name === 'source_video_id')?.value, 'the original sends the source by id').toBe(LIBRARY_VIDEO_ID);
            // What VideoApi adds to the recipe from the source, which a Remix must not echo.
            items.get(ID(0x101)).params.source_video_url = `${FILES_PATH}library-source.mp4`;

            step('opened then Remix');
            await remix(page, 'video', items, ID(0x101));
            await expect.poll(() => page.evaluate(`__studio('video').sourceVideo?.id || null`), { timeout: 20_000 }).toBe(LIBRARY_VIDEO_ID);
            // Soft: the requests compared below say what a wrong tool costs.
            expect.soft(await page.evaluate(`__studio('video').workflow`), 'the same tool').toBe(pick!.workflow);
            expect.soft(await page.evaluate(`__studio('video').adapter.model.key`), 'the same model').toBe(pick!.key);
            if (pick!.prompt) expect.soft(await page.evaluate(`__studio('video').prompt`), 'the same prompt').toBe(PROMPT_EDIT);
            await sameOptions(page, 'video', optionsBefore);

            step('sent again after Remix');
            await submit(page, 'video');
            await expect.poll(() => sent.length, { timeout: 20_000 }).toBe(2);
            const again = multipart(sent[1]);

            expect(settings(again, []), 'the same settings, the source by the same id').toEqual(settings(original, []));
            expect(again.filter(part => part.filename !== undefined).map(part => part.name), 'no file beside the source').toEqual(
                original.filter(part => part.filename !== undefined).map(part => part.name));
            expect(again.some(part => part.name === 'source_video_url')).toBe(false);
            if (moved) expect(settings(again, [])[moved.key]).toEqual([String(moved.value)]);

            expect(blocked, 'no paid call left the page').toEqual([]);
            teardown();
            expect(errors).toEqual([]);
        });
    }
});
