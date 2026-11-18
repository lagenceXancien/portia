import { expect, test, type Page } from '@playwright/test';

/**
 * Video Studio (18/11): leaving a video leaves no sound. The mp4 is a small
 * local stub (no generation, no provider); after each exit every video on the
 * page must be paused.
 */

const data = `Alpine.$data(document.querySelector('form [contenteditable]').closest('[x-data]'))`;

const allPaused = (page: Page) => page.evaluate(() => [...document.querySelectorAll('video')].every(v => v.paused));

async function openResult(page: Page) {
    await page.route('**/stub-result.mp4', route => route.fulfill({ status: 200, contentType: 'video/mp4', body: Buffer.alloc(2048) }));
    await page.goto('/app/video', { waitUntil: 'domcontentloaded' });
    await expect(page.locator('form [contenteditable]').first()).toBeVisible({ timeout: 20_000 });
    await page.evaluate(`${data}.preview = { id: 'v1', object: 'video', state: 3, params: {}, meta: {}, input_files: [], output_files: [], output_file: { url: '/stub-result.mp4' } }`);
    await expect(page.locator('video[data-creation-player]')).toBeVisible();
    // Playing, whatever the browser's autoplay policy decided.
    await page.evaluate(() => { (document.querySelector('video[data-creation-player]') as HTMLVideoElement).play().catch(() => {}); });
}

test.describe('video studio: no sound left behind', () => {
    for (const exit of ['cross', 'Escape', 'background'] as const) {
        test(`the viewer closed with ${exit}`, async ({ page }) => {
            await openResult(page);
            await page.getByRole('button', { name: 'Open in full size' }).click();
            expect(await allPaused(page)).toBe(true);

            if (exit === 'Escape') {
                await page.keyboard.press('Escape');
            } else if (exit === 'cross') {
                await page.locator('preview-element').locator('[data-close], .close').first().click();
            } else {
                await page.mouse.click(5, 5);
            }

            expect(await allPaused(page)).toBe(true);
        });
    }

    for (const tab of ['Creations', 'Templates', 'Community']) {
        test(`the ${tab} tab`, async ({ page }) => {
            await openResult(page);
            await page.getByRole('button', { name: tab }).first().click();
            expect(await allPaused(page)).toBe(true);
        });
    }
});
