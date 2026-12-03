import fs from 'node:fs';
import path from 'node:path';

import { expect, test, type Page } from '@playwright/test';

/**
 * #449, recette 10/11 feedback 13: a downloaded creation is named by the
 * server (`project_title_date_rank.ext`), whatever the button, instead of an
 * identifier, `video.mp4` or a bare title.
 *
 * The showcase bench seeds a finished batch of two images (« Affiche du
 * banc ») and a finished video (« Chien du banc ») with their files: nothing
 * is generated. The buttons are clicked as a person would, and the name is
 * the one the browser suggests for the file it receives.
 */

type Item = { id: string; title: string; output_file: { id: string; url: string; download_url?: string; download_name?: string }; output_files?: Item['output_file'][] };

async function creation(page: Page, kind: 'images' | 'videos', title: string): Promise<Item> {
    const response = await page.request.get(`/api/library/${kind}`, { params: { limit: 50 } });
    expect(response.ok()).toBe(true);
    const body = await response.json();
    const item = (body.data as Item[]).find(entry => entry.title === title);
    expect(item, `${title} is seeded on the showcase bench`).toBeTruthy();

    return item!;
}

/** The file the browser received, its suggested name and its size. */
async function received(page: Page, click: () => Promise<void>) {
    const [download] = await Promise.all([page.waitForEvent('download'), click()]);
    const file = await download.path();

    return { name: download.suggestedFilename(), url: download.url(), size: fs.statSync(file!).size };
}

test.describe('download names (#449)', () => {
    test.skip(process.env.AVATAWORK_E2E_SHOWCASE !== '1', 'showcase bench only');

    test('the Image Studio downloads the picture on screen under its server name', async ({ page }) => {
        const errors: string[] = [];
        page.on('pageerror', error => errors.push(error.message));
        const item = await creation(page, 'images', 'Affiche du banc');
        const second = item.output_files![1];
        expect(second.download_name).toMatch(/^[^_]+_Affiche-du-banc_\d{4}-\d{2}-\d{2}_2\.png$/);

        await page.goto(`/app/imagine/${item.id}`, { waitUntil: 'domcontentloaded' });
        // The second picture of the batch, then the head bar's « … » menu.
        await page.locator('button[aria-label="Image 2"]').click({ timeout: 20_000 });
        await page.locator('button:has(> i.ti-dots)').first().click();
        const file = await received(page, () => page.locator('.menu[data-open] a:has(i.ti-download)').first().click());

        expect(file.name).toBe(second.download_name);
        expect(new URL(file.url).pathname).toBe(`/api/library/images/${item.id}/files/${second.id}/content`);
        expect(file.size).toBeGreaterThan(0);
        console.log(`Image Studio, image 2 of 2: ${file.name}`);
        expect(errors).toEqual([]);
    });

    test('the Video Studio downloads the video from its visible button and its menu, the player offers none', async ({ page }) => {
        const errors: string[] = [];
        page.on('pageerror', error => errors.push(error.message));
        const item = await creation(page, 'videos', 'Chien du banc');
        expect(item.output_file.download_name).toMatch(/^[^_]+_Chien-du-banc_\d{4}-\d{2}-\d{2}\.webm$/);
        const bytes = fs.statSync(path.resolve('tests/Fixtures/media/clip.webm')).size;

        await page.goto(`/app/video/${item.id}`, { waitUntil: 'domcontentloaded' });
        await expect(page.locator('video[data-creation-player]')).toHaveAttribute('controlslist', 'nodownload', { timeout: 20_000 });

        const visible = await received(page, () => page.locator('[data-testid="creation-download"]').click());
        expect(visible.name).toBe(item.output_file.download_name);
        expect(new URL(visible.url).pathname).toBe(item.output_file.download_url);
        expect(visible.size).toBe(bytes);

        await page.locator('button:has(> i.ti-dots)').first().click();
        const menu = await received(page, () => page.locator('.menu[data-open] a:has(i.ti-download)').first().click());
        expect(menu.name).toBe(item.output_file.download_name);

        console.log(`Video Studio, visible button: ${visible.name}; head menu: ${menu.name}`);
        expect(errors).toEqual([]);
    });
});
