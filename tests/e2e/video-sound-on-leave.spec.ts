import path from 'node:path';

import { expect, test, type Page } from '@playwright/test';

/**
 * Video Studio (18/11): leaving a video leaves no sound. The result is a real
 * 2.5 s clip with an audio track (the repo's media fixture), served locally:
 * no generation, no provider. Each exit starts from a video that really plays,
 * and ends with every video on the page paused.
 */

const clip = path.resolve('tests/Fixtures/media/clip.webm');
const data = `Alpine.$data(document.querySelector('form [contenteditable]').closest('[x-data]'))`;

const playing = (page: Page, selector: string) => page.evaluate(
    s => { const v = document.querySelector(s) as HTMLVideoElement | null; return !!v && !v.paused && !v.ended; },
    selector,
);
const allPaused = (page: Page) => page.evaluate(() => [...document.querySelectorAll('video')].every(v => v.paused));

async function startPlaying(page: Page, selector: string) {
    await page.locator(selector).waitFor({ state: 'visible' });
    await page.evaluate(async s => {
        const v = document.querySelector(s) as HTMLVideoElement;
        v.loop = true;
        await v.play();
    }, selector);
    await expect.poll(() => playing(page, selector)).toBe(true);
}

async function openResult(page: Page) {
    await page.route('**/stub-result.webm', route => route.fulfill({ status: 200, contentType: 'video/webm', path: clip }));
    await page.goto('/app/video', { waitUntil: 'domcontentloaded' });
    await expect(page.locator('form [contenteditable]').first()).toBeVisible({ timeout: 20_000 });
    await page.evaluate(`${data}.preview = { id: 'v1', object: 'video', state: 3, params: {}, meta: {}, input_files: [], output_files: [], output_file: { url: '/stub-result.webm' } }`);
    await startPlaying(page, 'video[data-creation-player]');
}

test.describe('video studio: no sound left behind', () => {
    test.skip(process.env.AVATAWORK_E2E_SHOWCASE !== '1', 'showcase bench only');

    for (const exit of ['cross', 'Escape', 'background'] as const) {
        test(`the viewer closed with ${exit}`, async ({ page }) => {
            await openResult(page);
            await page.getByRole('button', { name: 'Open in full size' }).click();
            await expect(page.locator('x-preview.open')).toBeVisible();
            // The page player is silent behind the viewer; play the viewer's own.
            expect(await playing(page, 'video[data-creation-player]')).toBe(false);
            await startPlaying(page, 'x-preview video');

            if (exit === 'Escape') {
                await page.keyboard.press('Escape');
            } else if (exit === 'cross') {
                await page.locator('x-preview .close').click();
            } else {
                await page.locator('x-preview .backdrop').click({ position: { x: 5, y: 5 } });
            }

            await expect(page.locator('x-preview.open')).toHaveCount(0);
            expect(await allPaused(page)).toBe(true);
        });
    }

    for (const tab of ['Creations', 'Templates', 'Community']) {
        test(`the ${tab} tab`, async ({ page }) => {
            await openResult(page);
            const button = page.getByRole('button', { name: tab, exact: true }).first();
            test.skip(await button.count() === 0, `no ${tab} tab on this bench`);

            await button.click();

            expect(await allPaused(page)).toBe(true);
        });
    }
});
