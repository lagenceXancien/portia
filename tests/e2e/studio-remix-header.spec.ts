import { mkdir } from 'node:fs/promises';
import path from 'node:path';

import { expect, test, type Page } from '@playwright/test';

/**
 * Recette 02/11: in the Image studio, Remix sits next to the title of an
 * image being generated and above a finished one, so it is on screen without
 * scrolling, on a laptop and on a phone. A click on it brings the prompt back.
 *
 * The opened creations are not in the bench's database: the studio is handed
 * them directly, and the endpoints it then calls answer from here.
 */
const outputDir = path.join('test-results', 'studio-remix-header');

const PROMPT = 'A lighthouse at dusk, remixed';
const FINISHED_ID = '00000000-0000-4000-8000-0000000009a1';
const IN_FLIGHT_ID = '00000000-0000-4000-8000-0000000009a2';

/** The Alpine data of the Image studio. */
const data = `Alpine.$data(document.querySelector('form [contenteditable]').closest('[x-data]'))`;

const picture = 'data:image/svg+xml,' + encodeURIComponent('<svg xmlns="http://www.w3.org/2000/svg" width="1024" height="1024"><rect width="1024" height="1024" fill="#8a9"/></svg>');

const viewports = [
    { name: 'laptop', width: 1366, height: 768 },
    { name: 'phone', width: 375, height: 812 },
];

const states = [
    { name: 'finished', id: FINISHED_ID, state: 3 },
    { name: 'in-flight', id: IN_FLIGHT_ID, state: 1 },
];

function image(id: string, state: number, model: string | null) {
    return {
        id, object: 'image', state, model, progress: null,
        params: { prompt: PROMPT }, meta: {}, input_files: [],
        output_file: state === 3 ? { url: picture, width: 1024, height: 1024 } : null,
        output_files: [], created_at: new Date().toISOString(),
    };
}

async function studio(page: Page) {
    await page.goto('/app/imagine', { waitUntil: 'domcontentloaded' });
    await expect(page.locator('form [contenteditable]').first()).toBeVisible({ timeout: 20_000 });
    await page.waitForTimeout(800);
}

test.describe('studio remix in the header', () => {
    test.skip(process.env.AVATAWORK_E2E_SHOWCASE !== '1', 'showcase bench only');

    test.beforeAll(async () => {
        await mkdir(outputDir, { recursive: true });
    });

    for (const viewport of viewports) {
        for (const opened of states) {
            test(`${opened.name} image at ${viewport.width}x${viewport.height}: Remix on screen, and it restores the prompt`, async ({ page }) => {
                const errors: string[] = [];
                page.on('pageerror', error => errors.push(error.message));

                let model: string | null = null;
                await page.route('**/api/library/images/00000000-0000-4000-8000-0000000009a*', async route => {
                    const id = new URL(route.request().url()).pathname.split('/').pop() as string;
                    await route.fulfill({
                        status: 200,
                        contentType: 'application/json',
                        body: JSON.stringify(image(id, id === IN_FLIGHT_ID ? 1 : 3, model)),
                    });
                });
                await page.route('**/api/generation-feedback/**', route => route.fulfill({
                    status: 200, contentType: 'application/json', body: JSON.stringify({ feedback: null }),
                }));

                await page.setViewportSize({ width: viewport.width, height: viewport.height });
                await studio(page);

                model = await page.evaluate(`${data}.adapter?.model?.key || null`) as string | null;
                expect(await page.evaluate(`${data}.prompt`)).not.toBe(PROMPT);

                await page.evaluate(`${data}.select(${JSON.stringify(image(opened.id, opened.state, model))})`);
                await expect.poll(() => page.evaluate(`${data}.preview?.id || null`)).toBe(opened.id);

                const remix = page.locator('main button:has(i.ti-blend-mode):visible');
                await expect(remix).toHaveCount(1);

                // Inside the viewport, with nothing scrolled.
                const box = await remix.boundingBox();
                expect(box, 'Remix is laid out').not.toBeNull();
                expect(box!.x).toBeGreaterThanOrEqual(0);
                expect(box!.y).toBeGreaterThanOrEqual(0);
                expect(box!.x + box!.width).toBeLessThanOrEqual(viewport.width);
                expect(box!.y + box!.height).toBeLessThanOrEqual(viewport.height);
                const scrolled = await page.evaluate(() => {
                    const scrollers = [document.scrollingElement, ...Array.from(document.querySelectorAll('main, main *'))];
                    return scrollers.some(el => el && (el as Element).scrollTop > 0);
                });
                expect(scrolled, 'nothing was scrolled to reach Remix').toBe(false);
                await page.screenshot({ path: path.join(outputDir, `${opened.name}-${viewport.name}.png`) });

                // A click is actionRemix: the recipe comes back in the form.
                await remix.click();
                await expect.poll(() => page.evaluate(`${data}.prompt`)).toBe(PROMPT);
                expect(await page.evaluate(`${data}.form`)).toBe(true);
                expect(new URL(page.url()).pathname).toBe('/app/imagine/');
                await expect(page.locator('form [contenteditable]').first()).toContainText(PROMPT);

                expect(errors).toEqual([]);
            });
        }
    }
});
