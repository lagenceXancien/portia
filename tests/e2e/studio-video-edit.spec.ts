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
     * #440 (recette 02/11, feedback 5): a video and 2 images loaded with Kling O1 Pro follow a change of
     * model to Seedance 2.5: the images to its key frames, the video still to edit (never a reference
     * video, #689). They are sent from there, and are back in their zones with Kling O1 Pro.
     */
    test('model change: the images follow to the key frames of Seedance 2.5, the video stays to edit, and all come back', async ({ page }) => {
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

        /** The model, as the model picker sets it: no tool any more. Waited for, not timed. */
        const use = async (key: string) => {
            await page.evaluate(`${data}.selectModel('${key}')`);
            await expect.poll(() => page.evaluate(`${data}.adapter?.model?.key`)).toBe(key);
            await expect.poll(() => page.evaluate(`${data}.workflow`)).toBe('all');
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

        await use('fal-ai/kling-video/o1/image-to-video');

        // Loaded the way a user does: through the zones' file fields.
        await page.setInputFiles('[id="reference-input-media:video"]', { name: 'clip.mp4', mimeType: 'video/mp4', buffer: Buffer.from('video') });
        await page.setInputFiles('[id="reference-input-media:references"]', [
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
            { key: 'media:references', sent: ['a.png', 'b.png'], held: 0 },
            { key: 'media:video', sent: ['clip.mp4'], held: 0 },
        ]);

        // Seedance 2.5: the images are key frames, the video is still the video to edit.
        await use('bytedance/seedance-2.5');
        await expect.poll(zones).toEqual([
            { key: 'frames', sent: ['a.png', 'b.png'], held: 0 },
            { key: 'media:video', sent: ['clip.mp4'], held: 0 },
        ]);
        await expect.poll(() => page.evaluate(`${data}.referenceMovedNotices()`)).toEqual(['2 images are used in “Images de référence”.']);
        expect(await page.evaluate(`${data}.referenceMissingZoneNotices()`)).toEqual([]);
        expect(await page.evaluate(`${data}.prompt`)).toBe('Make the sky stormy');

        const create = await submit();
        expect(create).toMatch(/name="model"\r\n\r\nbytedance\/seedance-2\.5\r\n/);
        expect(create).toMatch(/name="prompt"\r\n\r\nMake the sky stormy\r\n/);
        expect(files(create, 'frames[]')).toEqual(['a.png', 'b.png']);
        expect(files(create, 'media_video[]')).toEqual(['clip.mp4']);
        expect(files(create, 'media_reference_videos[]')).toEqual([]);
        expect(create).not.toMatch(/name="source_video_id"/);

        // Back to Kling O1 Pro: everything is in its first place, and sent from there.
        await use('fal-ai/kling-video/o1/image-to-video');
        await expect.poll(zones).toEqual([
            { key: 'media:references', sent: ['a.png', 'b.png'], held: 0 },
            { key: 'media:video', sent: ['clip.mp4'], held: 0 },
        ]);
        expect(await page.evaluate(`${data}.frameItems.length`)).toBe(0);
        expect(await page.evaluate(`${data}.prompt`)).toBe('Make the sky stormy');

        const edit = await submit();
        expect(edit).toMatch(/name="model"\r\n\r\nfal-ai\/kling-video\/o1\/image-to-video\r\n/);
        expect(edit).toMatch(/name="prompt"\r\n\r\nMake the sky stormy\r\n/);
        expect(files(edit, 'media_video[]')).toEqual(['clip.mp4']);
        expect(files(edit, 'media_references[]')).toEqual(['a.png', 'b.png']);
        expect(files(edit, 'frames[]')).toEqual([]);
        expect(errors).toEqual([]);
    });

    /**
     * #440, what the user sees in the options panel after a change of model: the sentences, no reorder
     * arrow on a moved image, « Not sent » past the limit, and the notice where no zone of the kind exists.
     */
    test('model change: the panel says what moved, shows no dead arrow, and holds what finds no zone', async ({ page }) => {
        const errors: string[] = [];
        page.on('pageerror', error => errors.push(error.message));
        await page.route('**/api/ai/videos', route => route.fulfill({ status: 500, body: '{}' }));

        await page.setViewportSize({ width: 1440, height: 900 });
        await studio(page);
        // The built bundle of this checkout, not a dev server's.
        const scripts = await page.evaluate(() => [...document.scripts].map(script => script.src).filter(Boolean)) as string[];
        expect(scripts.some(src => src.includes(':5173'))).toBe(false);

        /** The model, as the model picker sets it. Waited for, not timed; so is the panel below. */
        const use = async (key: string) => {
            await page.evaluate(`${data}.selectModel('${key}')`);
            await expect.poll(() => page.evaluate(`${data}.adapter?.model?.key`)).toBe(key);
        };
        const panel = page.getByTestId('studio-options-body');
        const sentences = () => panel.locator('p').allTextContents().then(texts => texts.map(text => text.trim()).filter(Boolean));
        const states = (key: string) => page.evaluate(`${data}.referenceSlots().find(slot => slot.key === '${key}')?.items.map(item => item.held ? 'held' : 'sent')`);

        // Two reference videos on Seedance 2.5: Kling O1 Pro has no reference video, and a reference video
        // never becomes its video to edit (decision of 01/12): both are held with the notice.
        await use('bytedance/seedance-2.5');
        await page.setInputFiles('[id="reference-input-media:reference_videos"]', ['one', 'two'].map(name => (
            { name: `${name}.mp4`, mimeType: 'video/mp4', buffer: Buffer.from(name) })));
        await use('fal-ai/kling-video/o1/image-to-video');
        // The notice first: once it shows, the change is drawn, and what must stay absent can be read.
        await expect.poll(sentences).toEqual(expect.arrayContaining([expect.stringMatching(/^2 (videos will not be sent with this model|vidéos ne seront pas envoyées avec ce modèle)\.$/)]));
        expect(await states('media:video')).toEqual([]);
        expect(await sentences()).not.toEqual(expect.arrayContaining([expect.stringMatching(/vid(eo|éo)s? (is used|are used|est utilisée|sont utilisées) /)]));

        // Four reference images on Kling O1 Pro: Seedance 2.5 takes them as key frames, with no arrow to show.
        await page.setInputFiles('[id="reference-input-media:references"]', ['a', 'b', 'c', 'd'].map(name => (
            { name: `${name}.png`, mimeType: 'image/png', buffer: Buffer.from(name) })));
        await use('bytedance/seedance-2.5');
        await expect.poll(() => states('frames')).toEqual(['sent', 'sent', 'sent', 'sent']);
        await expect.poll(sentences).toEqual(expect.arrayContaining([expect.stringMatching(/^4 images (are used in|sont utilisées dans) /)]));
        // On the moved images only: the two reference videos are the zone's own, and a zone the prompt
        // cites by number (@video1) can be put in order (#447).
        await expect(panel.locator('div.w-28:has(img)').locator('[aria-label="Move back"], [aria-label="Move forward"]')).toHaveCount(0);

        // LatentSync has no image zone: the 4 images stay held with the missing-zone notice.
        const adapters = await page.evaluate(`${data}.adapters.map(adapter => adapter.model.key)`) as string[];
        expect(adapters).toContain('fal-ai/latentsync');
        await use('fal-ai/latentsync');
        await expect.poll(() => page.evaluate(`${data}.referencePlan().frames`)).toBeUndefined();
        await expect.poll(sentences).toEqual(expect.arrayContaining([expect.stringMatching(/^4 images (will not be sent with this model|ne seront pas envoyées avec ce modèle)\.$/)]));
        expect(await sentences()).not.toEqual(expect.arrayContaining([expect.stringMatching(/images (are used in|sont utilisées dans)/)]));
        expect(errors).toEqual([]);
    });

    test('Seedance 2.5 holds the reference videos while a video to edit is there, and sends the edit alone', async ({ page }) => {
        // #706: fal's edit takes one video in `video_urls`; a reference video beside it was uploaded, then overwritten.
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
        await page.evaluate(`${data}.selectModel('bytedance/seedance-2.5')`);
        await page.waitForTimeout(300);
        expect(await page.evaluate(`${data}.adapter?.model?.key`)).toBe('bytedance/seedance-2.5');

        // Both zones are offered without a tool: the files go in through their own fields, as a pick does.
        const mp4 = (name: string) => ({ name, mimeType: 'video/mp4', buffer: Buffer.from('not decoded here') });
        await page.locator('[id="reference-input-media:reference_videos"]').setInputFiles(mp4('dance.mp4'));
        const held = page.locator('[role="note"][aria-label*="Vidéo à modifier"]');
        await expect(held).toHaveCount(0);

        await page.locator('[id="reference-input-media:video"]').setInputFiles(mp4('clip.mp4'));
        await expect.poll(() => held.count(), { timeout: 10_000 }).toBeGreaterThan(0);
        expect(await page.evaluate(`${data}.referencePlan()['media:reference_videos'].held.map(item => item.name)`)).toEqual(['dance.mp4']);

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
        expect(body).toMatch(/name="media_video\[\]"; filename="clip\.mp4"/);
        expect(body).not.toMatch(/name="media_reference_videos\[\]"/);
        // Kept, not dropped: it goes again once the video to edit is removed.
        expect(await page.evaluate(`${data}.media.reference_videos.map(file => file.name)`)).toEqual(['dance.mp4']);
        await page.evaluate(`${data}.media = { ...${data}.media, video: [] }`);
        await expect.poll(() => held.count(), { timeout: 10_000 }).toBe(0);
        expect(errors).toEqual([]);
    });
});
