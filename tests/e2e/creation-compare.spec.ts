import { mkdir } from 'node:fs/promises';
import path from 'node:path';

import { expect, test, type Page } from '@playwright/test';

/**
 * #451 Compare: two creations of the Créations feed side by side. Opened from a batch row's
 * « Compare », or from two ticked tiles; ← → move both sides together, Tab changes the active
 * side, Escape closes.
 *
 * The creations list answers from here: the bench has no image provider and the feed only needs
 * finished takes with a picture.
 */
const outputDir = path.join('test-results', 'creation-compare');

// The second take of the batch is a portrait: two pictures of different shapes only share a height if the view fixes it.
const shape = (hue: number) => (hue === 120 ? { width: 480, height: 640 } : { width: 640, height: 480 });

const picture = (hue: number) => 'data:image/svg+xml,' + encodeURIComponent(
    `<svg xmlns="http://www.w3.org/2000/svg" width="${shape(hue).width}" height="${shape(hue).height}"><rect width="${shape(hue).width}" height="${shape(hue).height}" fill="hsl(${hue},50%,50%)"/></svg>`,
);

/** Three takes of one batch, then a creation of its own: the feed's order, newest first. */
const creations = [
    { id: '00000000-0000-4000-8000-0000000000e1', hue: 300, minute: 4, batch: null },
    { id: '00000000-0000-4000-8000-0000000000b3', hue: 200, minute: 3, batch: 'compare-batch' },
    { id: '00000000-0000-4000-8000-0000000000b2', hue: 120, minute: 2, batch: 'compare-batch' },
    { id: '00000000-0000-4000-8000-0000000000b1', hue: 30, minute: 1, batch: 'compare-batch' },
].map(({ id, hue, minute, batch }) => ({
    id,
    object: 'image',
    state: 3,
    model: 'acme/studio/brightfield',
    title: `take ${id.slice(-2)}`,
    params: { prompt: `a bottle ${id.slice(-2)}`, aspect_ratio: '4:3', ...(batch ? { batch } : {}) },
    meta: {},
    input_files: [],
    output_file: { id: `file-${id.slice(-2)}`, url: picture(hue), ...shape(hue) },
    output_files: [],
    created_at: `2026-11-27T10:0${minute}:00Z`,
}));

async function openFeed(page: Page) {
    await page.route(/\/api\/library\/images(\?|$)/, route => route.fulfill({
        status: 200, contentType: 'application/json', body: JSON.stringify({ object: 'list', data: creations, has_more: false }),
    }));

    await page.setViewportSize({ width: 1440, height: 900 });
    await page.goto('/app/imagine', { waitUntil: 'domcontentloaded' });
    await expect(page.locator('form [contenteditable]').first()).toBeVisible({ timeout: 20_000 });
    await page.waitForTimeout(800);
    await page.evaluate(`Alpine.$data(document.querySelector('form [contenteditable]').closest('[x-data]')).selectTab('creations')`);
    await expect(page.locator('article')).toHaveCount(2, { timeout: 20_000 });
}

const sources = (page: Page) => page.getByRole('dialog', { name: 'Compare' }).locator('img').evaluateAll(images => images.map(img => img.getAttribute('src')));

test.describe.serial('studio compare', () => {
    test.skip(process.env.AVATAWORK_E2E_SHOWCASE !== '1', 'showcase bench only');

    test.beforeAll(async () => {
        await mkdir(outputDir, { recursive: true });
    });

    test('studio compare: two creations side by side, the arrows move both, Escape closes', async ({ page }) => {
        const errors: string[] = [];
        page.on('pageerror', error => errors.push(error.message));

        await openFeed(page);
        const dialog = page.getByRole('dialog', { name: 'Compare' });
        await expect(dialog).toBeHidden();

        // A batch row with three takes offers « Compare »; the single creation does not.
        const batch = page.locator('article').filter({ hasText: '3 creations' });
        await expect(batch).toHaveCount(1);
        await expect(page.locator('article').filter({ hasNotText: '3 creations' }).getByRole('button', { name: /Compare/ })).toHaveCount(0);
        const opener = batch.getByRole('button', { name: /Compare/ });
        await opener.click();

        // Two media side by side, the model and the settings under each.
        await expect(dialog).toBeVisible();
        await expect(dialog.locator('img')).toHaveCount(2);
        const sides = dialog.getByRole('group');
        await expect(sides).toHaveCount(2);
        await expect(sides.nth(0)).toContainText('Studio Brightfield');
        await expect(sides.nth(1)).toContainText('4:3');
        await expect(sides.nth(1)).toContainText('480 × 640');
        const first = await sources(page);
        expect(first).toEqual([picture(30), picture(120)]);
        const heights = await dialog.locator('img').evaluateAll(images => images.map(img => Math.round(img.getBoundingClientRect().height)));
        expect(heights[0]).toBe(heights[1]);
        await page.screenshot({ path: path.join(outputDir, '01-compare-desktop.png') });

        // → moves both sides; the pair keeps its distance and stops at the row's last take.
        await page.keyboard.press('ArrowRight');
        await expect.poll(() => sources(page)).toEqual([picture(120), picture(200)]);
        await page.keyboard.press('ArrowRight');
        await page.waitForTimeout(300);
        expect(await sources(page)).toEqual([picture(120), picture(200)]);
        await page.keyboard.press('ArrowLeft');
        await expect.poll(() => sources(page)).toEqual([picture(30), picture(120)]);

        // Tab changes the active side and keeps the focus in the view.
        await expect(sides.nth(0)).toHaveAttribute('aria-current', 'true');
        await page.keyboard.press('Tab');
        await expect(sides.nth(1)).toHaveAttribute('aria-current', 'true');
        await expect(sides.nth(0)).not.toHaveAttribute('aria-current', 'true');
        await expect(dialog).toBeFocused();

        // The arrows did not page the feed behind.
        expect(page.url()).toMatch(/\/app\/imagine\/?$/);

        // Escape closes and gives the focus back.
        await page.keyboard.press('Escape');
        await expect(dialog).toBeHidden();
        await expect(opener).toBeFocused();

        // Two ticked tiles, from two rows, open the same view.
        const tile = (id: string) => page.locator(`img[alt="a bottle ${id}"]`).locator('xpath=ancestor::div[contains(@class,"group")][1]');
        // Mid-screen: the studio's bar fades the foot of the window, over the tile's bottom corner.
        await tile('b1').evaluate(el => el.scrollIntoView({ block: 'center' }));
        // The first pick by keyboard alone: Tab from the tile reaches the pick, which shows on focus.
        const pickButton = tile('b1').getByRole('button', { name: 'Pick to compare' });
        await tile('b1').locator('button').first().focus();
        for (let presses = 0; presses < 6 && !(await pickButton.evaluate(el => el === document.activeElement)); presses++) {
            await page.keyboard.press('Tab');
        }
        await expect(pickButton).toBeFocused();
        await expect(pickButton).toHaveCSS('opacity', '1');
        await page.keyboard.press('Enter');
        await expect(pickButton).toHaveAttribute('aria-pressed', 'true');
        // The second with the pointer.
        await tile('e1').evaluate(el => el.scrollIntoView({ block: 'center' }));
        await tile('e1').hover();
        await tile('e1').getByRole('button', { name: 'Pick to compare' }).click();
        await expect(page.getByText('2 creations picked to compare')).toBeVisible();
        await page.screenshot({ path: path.join(outputDir, '02-picks-desktop.png') });
        await page.locator('div.sticky.top-14').getByRole('button', { name: /Compare/ }).click();
        await expect(dialog).toBeVisible();
        expect(await sources(page)).toEqual([picture(30), picture(300)]);

        await page.keyboard.press('Escape');
        await expect(dialog).toBeHidden();

        expect(errors).toEqual([]);
    });
});
