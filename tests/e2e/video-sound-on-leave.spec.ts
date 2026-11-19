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
const playingVideos = (page: Page) => page.evaluate(() => [...document.querySelectorAll('video')].filter(v => !v.paused).map(v => v.outerHTML.slice(0, 160) + ' muted=' + v.muted + ' in=' + (v.closest('x-preview') ? 'viewer' : v.parentElement?.className.slice(0, 40))));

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
    // The bench holds no template and no shared creation, so the two tabs are
    // absent; a studio that has some shows both.
    await page.evaluate(`Object.assign(${data}, { templateCount: 3, communityAvailable: true })`);
    // The 2.5 s clip is a few pixels tall: the arrows sit over its full-size
    // button, which a real generation (hundreds of pixels) never allows. Give
    // the player the size of a real one.
    await page.addStyleTag({ content: 'video[data-creation-player] { min-width: 640px; min-height: 360px; }' });
    await page.evaluate(`${data}.preview = { id: 'v1', /* the viewer needs a title: a real generation has its prompt */ object: 'video', state: 3, params: { prompt: 'A short clip' }, meta: {}, input_files: [], output_files: [], output_file: { url: '/stub-result.webm' } }`);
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
            expect(await playingVideos(page)).toEqual([]);
        });
    }

    for (const tab of ['Creations', 'Templates', 'Community']) {
        test(`the ${tab} tab`, async ({ page }) => {
            await openResult(page);
            await page.getByRole('button', { name: tab, exact: true }).first().click();

            expect(await playingVideos(page)).toEqual([]);
        });
    }
});
