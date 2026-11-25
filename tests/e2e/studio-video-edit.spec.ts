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
        await page.evaluate(`${data}.syncSourceVideoCompatibility()`);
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
});
