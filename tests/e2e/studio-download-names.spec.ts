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

    test('the second video of a Studio batch downloads with its rank, its cover with « cover » (#718)', async ({ page }) => {
        const errors: string[] = [];
        page.on('pageerror', error => errors.push(error.message));
        type Video = Item & { created_at: number | string; cover_image?: { download_url?: string; download_name?: string } | null };
        const response = await page.request.get('/api/library/videos', { params: { limit: 50 } });
        expect(response.ok()).toBe(true);
        // The bench seeds two videos of one batch (« 2 times »), the second with a cover.
        const lot = ((await response.json()).data as Video[]).filter(entry => entry.title === 'Chien du lot');
        expect(lot).toHaveLength(2);
        const [first, second] = lot.sort((a, b) => String(a.created_at).localeCompare(String(b.created_at)));
        expect(first.output_file.download_name).toMatch(/^[^_]+_Chien-du-lot_\d{4}-\d{2}-\d{2}_1\.webm$/);
        expect(second.output_file.download_name).toMatch(/^[^_]+_Chien-du-lot_\d{4}-\d{2}-\d{2}_2\.webm$/);

        await page.goto(`/app/video/${second.id}`, { waitUntil: 'domcontentloaded' });
        await expect(page.locator('[data-testid="creation-download"]')).toBeVisible({ timeout: 20_000 });
        const file = await received(page, () => page.locator('[data-testid="creation-download"]').click());
        expect(file.name).toBe(second.output_file.download_name);
        expect(new URL(file.url).pathname).toBe(`/api/library/videos/${second.id}/files/${second.output_file.id}/content`);
        expect(file.size).toBe(fs.statSync(path.resolve('tests/Fixtures/media/clip.webm')).size);

        // The cover comes through the same route, under the creation's name.
        const cover = second.cover_image!;
        expect(cover.download_name).toMatch(/^[^_]+_Chien-du-lot_\d{4}-\d{2}-\d{2}_cover\.png$/);
        const served = await page.request.get(cover.download_url!);
        expect(served.status()).toBe(200);
        expect(served.headers()['content-disposition']).toContain(`filename="${cover.download_name}"`);

        console.log(`Video Studio, video 2 of a batch: ${file.name}; its cover: ${cover.download_name}`);
        expect(errors).toEqual([]);
    });

    // Last: it renames a seeded creation, and gives it its title back.
    test('a creation renamed from its tile menu is downloaded under its new title', async ({ page, baseURL }) => {
        const errors: string[] = [];
        page.on('pageerror', error => errors.push(error.message));
        const item = await creation(page, 'images', 'Affiche du banc');
        const csrf = async () => decodeURIComponent((await page.context().cookies()).find(c => c.name === 'csrf')?.value ?? '');
        const rename = async (title: string) => page.request.post(`/api/library/${item.id}`, {
            headers: { Origin: baseURL ?? '', 'X-CSRF-Token': await csrf() }, data: { title },
        });

        try {
            await page.goto('/app/imagine', { waitUntil: 'domcontentloaded' });
            // The bench has no template, so no tab strip: the feed opens as its tab does.
            await expect(async () => {
                await page.evaluate(`Alpine.$data(document.body).selectTab('creations')`);
                await page.waitForFunction(`Alpine.$data(document.body)?.activeTab === 'creations'`, null, { timeout: 2_000 });
            }).toPass({ timeout: 60_000 });
            const tile = page.locator('article').filter({ hasText: 'Une affiche pour le banc' }).locator('.group').first();
            const openMenu = async () => {
                await tile.hover();
                await tile.locator('button:has(> i.ti-dots-vertical)').click();
            };

            await openMenu();
            await page.locator('.menu[data-open] button:has(i.ti-pencil)').click();
            const field = page.locator('#creation-rename-title');
            await expect(field).toHaveValue('Affiche du banc');
            await field.fill('Affiche finale');
            await field.press('Enter');
            // The window closes on the server's answer, which waits its turn behind the page's own requests.
            await expect(field).toHaveCount(0, { timeout: 20_000 });

            const renamed = await creation(page, 'images', 'Affiche finale');
            const first = renamed.output_files![0];
            expect(first.download_name).toMatch(/^[^_]+_Affiche-finale_\d{4}-\d{2}-\d{2}_1\.png$/);

            // The link already carries the new name, and the file comes under it.
            await openMenu();
            const link = page.locator('.menu[data-open] a:has(i.ti-download)').first();
            await expect(link).toHaveAttribute('download', first.download_name!);
            const file = await received(page, () => link.click());
            expect(file.name).toBe(first.download_name);
            expect(new URL(file.url).pathname).toBe(`/api/library/images/${item.id}/files/${first.id}/content`);
            console.log(`Renamed from the tile menu: ${file.name}`);

            // A blank title is refused by the server.
            expect((await rename('   ')).status()).toBe(400);
            expect(errors).toEqual([]);
        } finally {
            expect((await rename('Affiche du banc')).ok()).toBe(true);
        }
    });
});
