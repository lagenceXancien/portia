import { expect, test, type Page } from '@playwright/test';

/**
 * #444 (recette 10/11, feedback 12): Seedance 2.5 in the Edit tool of the
 * Video studio. The bench has no fal credit, so the generation endpoint
 * answers from here; what matters is what the studio shows — one « Vidéo à
 * modifier » zone, neither format nor duration — and what it sends: the
 * Seedance 2.5 model with the source video in the edit zone.
 */
async function studio(page: Page) {
    await page.goto('/app/video', { waitUntil: 'domcontentloaded' });
    await expect(page.locator('form [contenteditable]').first()).toBeVisible({ timeout: 20_000 });
    await page.waitForTimeout(800);
}

/** The Alpine data of the Video studio. */
const data = `Alpine.$data(document.querySelector('form [contenteditable]').closest('[x-data]'))`;

const SOURCE_ID = '11111111-1111-4111-8111-111111111111';
const CREATION_ID = '00000000-0000-4000-8000-000000000444';

test.describe('Seedance 2.5 edits a video', () => {
    test.skip(process.env.AVATAWORK_E2E_SHOWCASE !== '1', 'showcase bench only');

    test('Modifier offers Seedance 2.5 with one zone, and sends the source video to it', async ({ page }) => {
        const errors: string[] = [];
        page.on('pageerror', error => errors.push(error.message));

        const sent: string[] = [];
        await page.route('**/api/ai/videos', async route => {
            sent.push(route.request().postData() || '');
            await route.fulfill({
                status: 200,
                contentType: 'application/json',
                body: JSON.stringify({
                    id: CREATION_ID, object: 'video', state: 1, params: { prompt: 'Turn the sky to dusk' },
                    output_file: null, cover_image: null, created_at: new Date().toISOString(),
                }),
            });
        });
        await page.route(`**/api/library/videos/${CREATION_ID}`, route => route.fulfill({
            status: 200,
            contentType: 'application/json',
            body: JSON.stringify({
                id: CREATION_ID, object: 'video', state: 3, params: { prompt: 'Turn the sky to dusk' }, meta: {},
                input_files: [], output_file: null, cover_image: null, created_at: new Date().toISOString(),
            }),
        }));
        await page.route(`**/api/generation-feedback/${CREATION_ID}`, route => route.fulfill({
            status: 200, contentType: 'application/json', body: JSON.stringify({ feedback: null }),
        }));

        await page.setViewportSize({ width: 1440, height: 900 });
        await studio(page);

        // The Edit tool lists Seedance 2.5, beside Kling.
        const editModels = await page.evaluate(`${data}.adapters.filter(a => ${data}.adapterMatchesWorkflow(a, 'video.edit')).map(a => a.model.key)`) as string[];
        expect(editModels).toContain('bytedance/seedance-2.5');
        expect(editModels.some(key => key.includes('kling-video/o1'))).toBe(true);

        // The bench's plan grants every model it enables (the runner enables Kling O1 Pro and Seedance 2.5).
        expect(await page.evaluate(`${data}.grantedWorkflowAdapters('video.edit').map(a => a.model.key)`)).toContain('bytedance/seedance-2.5');

        await page.evaluate(`${data}.selectWorkflow('video.edit')`);
        await page.evaluate(`${data}.selectModel('bytedance/seedance-2.5', { keepWorkflow: true })`);
        await page.waitForTimeout(300);
        expect(await page.evaluate(`${data}.workflow`)).toBe('video.edit');
        expect(await page.evaluate(`${data}.adapter?.model?.key`)).toBe('bytedance/seedance-2.5');

        // One zone, « Vidéo à modifier », required; neither format nor duration, no reference images.
        const shown = await page.evaluate(`(() => {
            const config = ${data}.activeModelConfig();
            return {
                inputs: (config.media_inputs || []).map(input => input.key),
                params: (config.params || []).map(param => param.key),
                frames: config.frames || null,
                slots: ${data}.referenceSlots().map(slot => ({ key: slot.key, label: slot.label, required: slot.required })),
            };
        })()`) as { inputs: string[]; params: string[]; frames: unknown; slots: Array<{ key: string; label: string; required: boolean }> };
        expect(shown.inputs).toEqual(['video']);
        expect(shown.params).not.toContain('aspect_ratio');
        expect(shown.params).not.toContain('duration');
        expect(shown.frames).toBeNull();
        expect(shown.slots).toEqual([{ key: 'media:video', label: 'Vidéo à modifier', required: true }]);

        // The source video, as the Edit action of an open creation sets it; it lands in the edit zone.
        await page.evaluate(`${data}.sourceVideo = { id: '${SOURCE_ID}', url: 'https://cdn.test/source.mp4', poster: null, title: 'Source video', origin: 'generated' }`);
        expect(await page.evaluate(`${data}.sourceVideo?.id`)).toBe(SOURCE_ID);
        expect(await page.evaluate(`${data}.sourceVideoTarget()`)).toBe('media:video');
        await expect(page.getByText('Source video').first()).toBeVisible();

        // Typed until the studio holds it: on a busy machine the box may still be settling.
        await expect(async () => {
            if (await page.evaluate(`${data}.prompt`) !== 'Turn the sky to dusk') {
                await page.evaluate(`${data}.prompt = null`);
                await page.locator('form [contenteditable]').first().click();
                await page.keyboard.type('Turn the sky to dusk');
            }
            expect(await page.evaluate(`${data}.prompt`)).toBe('Turn the sky to dusk');
        }).toPass({ timeout: 20_000 });

        await page.evaluate(`${data}.submit()`);
        await expect.poll(() => sent.length, { timeout: 20_000 }).toBe(1);

        const body = sent[0];
        expect(body).toMatch(/name="model"\r\n\r\nbytedance\/seedance-2\.5\r\n/);
        expect(body).toMatch(new RegExp(`name="source_video_id"\\r\\n\\r\\n${SOURCE_ID}\\r\\n`));
        expect(body).toMatch(/name="source_video_target"\r\n\r\nmedia:video\r\n/);
        expect(body).not.toMatch(/name="duration"/);
        expect(body).not.toMatch(/name="aspect_ratio"/);
        expect(errors).toEqual([]);
    });
    /**
     * #440 (recette 02/11, feedback 5): a video and 2 images loaded in « Modifier » with Kling O1 Pro
     * follow to « Créer » with Seedance 2.5, are sent from there, and are back in their zones.
     */
    test('tool switch: the video and the images follow to Créer, are sent, and come back to Modifier', async ({ page }) => {
        const errors: string[] = [];
        page.on('pageerror', error => errors.push(error.message));

        const sent: string[] = [];
        await page.route('**/api/ai/videos', async route => {
            sent.push(route.request().postDataBuffer()?.toString('latin1') || '');
            await route.fulfill({
                status: 200,
                contentType: 'application/json',
                body: JSON.stringify({
                    id: CREATION_ID, object: 'video', state: 1, params: { prompt: 'Make the sky stormy' },
                    output_file: null, cover_image: null, created_at: new Date().toISOString(),
                }),
            });
        });
        await page.route(`**/api/library/videos/${CREATION_ID}`, route => route.fulfill({
            status: 200,
            contentType: 'application/json',
            body: JSON.stringify({
                id: CREATION_ID, object: 'video', state: 3, params: { prompt: 'Make the sky stormy' }, meta: {},
                input_files: [], output_file: null, cover_image: null, created_at: new Date().toISOString(),
            }),
        }));
        await page.route(`**/api/generation-feedback/${CREATION_ID}`, route => route.fulfill({
            status: 200, contentType: 'application/json', body: JSON.stringify({ feedback: null }),
        }));

        await page.setViewportSize({ width: 1440, height: 900 });
        await studio(page);

        const use = async (workflow: string, key: string) => {
            await page.evaluate(`${data}.selectWorkflow('${workflow}')`);
            await page.evaluate(`${data}.selectModel('${key}', { keepWorkflow: true })`);
            await page.waitForTimeout(300);
            expect(await page.evaluate(`${data}.workflow`)).toBe(workflow);
            expect(await page.evaluate(`${data}.adapter?.model?.key`)).toBe(key);
        };
        const zones = () => page.evaluate(`${data}.referenceSlots().filter(slot => slot.items.length).map(slot => ({
            key: slot.key, sent: slot.items.filter(item => !item.held).map(item => item.name), held: slot.items.filter(item => item.held).length,
        }))`);
        const submit = async () => {
            await expect.poll(() => page.evaluate(`${data}.isProcessing`), { timeout: 20_000 }).toBe(false);
            const before = sent.length;
            await page.evaluate(`${data}.submit()`);
            await expect.poll(() => sent.length, { timeout: 20_000 }).toBe(before + 1);

            return sent[before];
        };
        /** The file names a multipart field carries, in order. */
        const files = (body: string, field: string) => [...body.matchAll(/name="([^"]+)"; filename="([^"]*)"/g)]
            .filter(match => match[1] === field)
            .map(match => match[2]);

        await use('video.edit', 'fal-ai/kling-video/o1/image-to-video');

        // Loaded the way a user does: through the zones' file fields.
        await page.setInputFiles('[id="reference-input-media:video"]', { name: 'clip.mp4', mimeType: 'video/mp4', buffer: Buffer.from('video') });
        await page.setInputFiles('[id="reference-input-media:references_v2v"]', [
            { name: 'a.png', mimeType: 'image/png', buffer: Buffer.from('a') },
            { name: 'b.png', mimeType: 'image/png', buffer: Buffer.from('b') },
        ]);
        await expect(async () => {
            if (await page.evaluate(`${data}.prompt`) !== 'Make the sky stormy') {
                await page.evaluate(`${data}.prompt = null`);
                await page.locator('form [contenteditable]').first().click();
                await page.keyboard.type('Make the sky stormy');
            }
            expect(await page.evaluate(`${data}.prompt`)).toBe('Make the sky stormy');
        }).toPass({ timeout: 20_000 });
        expect(await zones()).toEqual([
            { key: 'media:video', sent: ['clip.mp4'], held: 0 },
            { key: 'media:references_v2v', sent: ['a.png', 'b.png'], held: 0 },
        ]);

        // « Créer » with Seedance 2.5: the images are key frames, the video a reference video.
        await use('video.create', 'bytedance/seedance-2.5');
        expect(await zones()).toEqual([
            { key: 'frames', sent: ['a.png', 'b.png'], held: 0 },
            { key: 'media:reference_videos', sent: ['clip.mp4'], held: 0 },
        ]);
        expect(await page.evaluate(`${data}.referenceMovedNotices()`)).toEqual([
            '2 images are used in “Images de référence”.',
            '1 video is used in “Vidéos de référence”.',
        ]);
        expect(await page.evaluate(`${data}.referenceMissingZoneNotices()`)).toEqual([]);
        expect(await page.evaluate(`${data}.prompt`)).toBe('Make the sky stormy');

        const create = await submit();
        expect(create).toMatch(/name="model"\r\n\r\nbytedance\/seedance-2\.5\r\n/);
        expect(create).toMatch(/name="prompt"\r\n\r\nMake the sky stormy\r\n/);
        expect(files(create, 'frames[]')).toEqual(['a.png', 'b.png']);
        expect(files(create, 'media_reference_videos[]')).toEqual(['clip.mp4']);
        expect(files(create, 'media_video[]')).toEqual([]);
        expect(create).not.toMatch(/name="source_video_id"/);

        // Back in « Modifier »: everything is in its first place, and sent from there.
        await use('video.edit', 'fal-ai/kling-video/o1/image-to-video');
        expect(await zones()).toEqual([
            { key: 'media:video', sent: ['clip.mp4'], held: 0 },
            { key: 'media:references_v2v', sent: ['a.png', 'b.png'], held: 0 },
        ]);
        expect(await page.evaluate(`${data}.frameItems.length`)).toBe(0);
        expect(await page.evaluate(`${data}.prompt`)).toBe('Make the sky stormy');

        const edit = await submit();
        expect(edit).toMatch(/name="model"\r\n\r\nfal-ai\/kling-video\/o1\/image-to-video\r\n/);
        expect(edit).toMatch(/name="prompt"\r\n\r\nMake the sky stormy\r\n/);
        expect(files(edit, 'media_video[]')).toEqual(['clip.mp4']);
        expect(files(edit, 'media_references_v2v[]')).toEqual(['a.png', 'b.png']);
        expect(files(edit, 'frames[]')).toEqual([]);
        expect(errors).toEqual([]);
    });

    /**
     * #440, independent check: what the user sees in the options panel after the move (the sentences,
     * no reorder arrow on a moved image, « Not sent » past the limit) and the price, which counts a
     * clip moved to H3 Max's reference videos as it counts the same clip loaded there.
     */
    test('tool switch: the panel says what moved, shows no dead arrow, and the price counts the moved clip', async ({ page }) => {
        const errors: string[] = [];
        page.on('pageerror', error => errors.push(error.message));
        await page.route('**/api/ai/videos', route => route.fulfill({ status: 500, body: '{}' }));

        await page.setViewportSize({ width: 1440, height: 900 });
        await studio(page);
        // The built bundle of this checkout, not a dev server's.
        const scripts = await page.evaluate(() => [...document.scripts].map(script => script.src).filter(Boolean)) as string[];
        console.log(`#440 scripts: ${scripts.join(' ')}`);
        expect(scripts.some(src => src.includes(':5173'))).toBe(false);

        const use = async (workflow: string, key: string) => {
            await page.evaluate(`${data}.selectWorkflow('${workflow}')`);
            await page.evaluate(`${data}.selectModel('${key}', { keepWorkflow: true })`);
            await page.waitForTimeout(300);
            expect(await page.evaluate(`${data}.adapter?.model?.key`)).toBe(key);
        };
        const panel = page.getByTestId('studio-options-body');
        const sentences = () => panel.locator('p').allTextContents().then(texts => texts.map(text => text.trim()).filter(Boolean));
        const price = () => page.evaluate(`${data}.generationEstimate()`) as Promise<number>;

        await use('video.edit', 'fal-ai/kling-video/o1/image-to-video');
        await page.setInputFiles('[id="reference-input-media:video"]', { name: 'clip.mp4', mimeType: 'video/mp4', buffer: Buffer.from('video') });
        await page.setInputFiles('[id="reference-input-media:references_v2v"]', ['a', 'b', 'c', 'd'].map(name => (
            { name: `${name}.png`, mimeType: 'image/png', buffer: Buffer.from(name) })));
        const editPrice = await price();

        await use('video.create', 'bytedance/seedance-2.5');
        const createPrice = await price();
        expect(await sentences()).toEqual(expect.arrayContaining([
            expect.stringMatching(/^4 images (are used in|sont utilisées dans) /),
            expect.stringMatching(/^1 (video is used in|vidéo est utilisée dans) /),
        ]));
        // Only moved images in the key frames: no arrow to show.
        expect(await panel.locator('[aria-label="Move back"], [aria-label="Move forward"]').count()).toBe(0);

        // Kling O1 Pro's Créer takes 2 key frames: the other 2 are « Not sent ».
        await use('video.create', 'fal-ai/kling-video/o1/image-to-video');
        expect(await page.evaluate(`${data}.framesSlot().items.map(item => item.held ? 'held' : 'sent')`)).toEqual(['sent', 'sent', 'held', 'held']);
        expect(await panel.locator('[role="note"]').count()).toBe(2);
        expect(await sentences()).toEqual(expect.arrayContaining([expect.stringMatching(/^2 images (are used in|sont utilisées dans) /)]));

        const adapters = await page.evaluate(`${data}.adapters.map(adapter => adapter.model.key)`) as string[];
        // Where the bench plan has H3 Max (the vitest check covers it with the card's figures).
        let h3: Record<string, number> | null = null;
        if (adapters.includes('minimax/h3-max')) {
            await use('video.create', 'minimax/h3-max');
            const moved = await price();
            await page.evaluate(`${data}.media = { reference_videos: [${data}.media.video[0]] }`);
            await page.waitForTimeout(200);
            const loadedThere = await price();
            expect(moved).toBeCloseTo(loadedThere, 6);
            h3 = { moved, loadedThere };
        }

        console.log(`#440 prices: edit ${editPrice}, create ${createPrice}, h3-max ${JSON.stringify(h3)}`);
        expect(errors).toEqual([]);
    });
});
