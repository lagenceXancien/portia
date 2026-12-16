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

/** The strip's real buttons, found by what they run, whatever the language. */
const tabButton = (page: Page, name: string) => page.locator(`button[\\@click="selectTab('${name}')"]`);

/** The "Open in full size" button, which follows the result player. */
const fullSize = 'video[data-creation-player] ~ button[\\@click="viewCreation()"]';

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
    for (const exit of ['cross', 'Escape', 'background'] as const) {
        test(`the viewer closed with ${exit}`, async ({ page }) => {
            const errors: string[] = [];
            page.on('pageerror', error => errors.push(error.message));
            await openResult(page);
            await page.locator(fullSize).click();
            // The viewer is a lazy chunk: on a cold single-threaded bench its first fetch queues behind
            // the studio's API calls and can take more than the default 5 s.
            await expect(page.locator('x-preview.open')).toBeVisible({ timeout: 20_000 });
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
            expect(errors).toEqual([]);
        });
    }

    for (const tab of ['creations', 'templates', 'community']) {
        test(`the ${tab} tab pauses the result, and closing it does not restart it`, async ({ page }) => {
            const errors: string[] = [];
            page.on('pageerror', error => errors.push(error.message));
            await openResult(page);
            await expect(tabButton(page, tab)).toBeVisible();
            await tabButton(page, tab).click();

            expect(await playingVideos(page)).toEqual([]);

            // The same button again closes the tab: the result is back, still paused.
            await tabButton(page, tab).click();
            await expect(page.locator('video[data-creation-player]')).toBeVisible();
            await page.waitForTimeout(500);
            expect(await playingVideos(page)).toEqual([]);
            expect(errors).toEqual([]);
        });
    }
});
