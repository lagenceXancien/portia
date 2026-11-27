import { mkdir } from 'node:fs/promises';
import path from 'node:path';

import { expect, test, type Page } from '@playwright/test';

/**
 * #648: the bar's « + » is one menu in two sections, after the Chat's « + »:
 * « Add » (the reference zones, from the device or the library) and « For this
 * creation » (the project, its style, the rendering style). The folder chip
 * and the Style chip have left the row, which holds the « + », the pile, the
 * tool, the model, the pickers, the count and the options on one line.
 *
 * The generation endpoint answers from here: the bench has no provider.
 */
const outputDir = path.join('test-results', 'studio-plus-menu');

/** The Alpine data of the studio in front. */
const data = `Alpine.$data(document.querySelector('form [contenteditable]').closest('[x-data]'))`;

// A 1×1 PNG, the reference added from the device.
const PIXEL = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==', 'base64');

async function openStudio(page: Page, url: string) {
    await page.goto(url, { waitUntil: 'domcontentloaded' });
    await expect(page.locator('form [contenteditable]').first()).toBeVisible({ timeout: 20_000 });
    await page.waitForTimeout(800);
}

/** The bar's own form, not the first form of the page (the search field). */
const bar = (page: Page) => page.locator('form:has([contenteditable])').first();

/** The chips of the row, left to right, as the user sees them. */
async function rowItems(page: Page) {
    const form = bar(page);
    // The tool is a row of tabs above the box since #439 (main, 27/11): not an item of the row.
    // #652: the pickers are one summary chip and its panel; the row is the « + », the model, the chip, the send.
    return [
        form.getByTestId('studio-plus-button'),
        form.locator('button:has(x-avatar)').first(),
        form.getByTestId('studio-settings-chip'),
        form.getByTestId('studio-send'),
    ];
}

test.describe.serial('studio plus menu', () => {
    test.skip(process.env.AVATAWORK_E2E_SHOWCASE !== '1', 'showcase bench only');

    test.beforeAll(async () => {
        await mkdir(outputDir, { recursive: true });
    });

    test('Image at 1280 px: one line, the « + » frames the creation, a reference added from it is sent', async ({ page }) => {
        const errors: string[] = [];
        page.on('pageerror', error => errors.push(error.message));
        const sent: string[] = [];
        await page.route('**/api/ai/images', async route => {
            sent.push(route.request().postData() || '');
            await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({
                id: '00000000-0000-4000-8000-000000000001', object: 'image', state: 1, params: {}, output_file: null, output_files: [], created_at: new Date().toISOString(),
            }) });
        });
        await page.route('**/api/library/images/00000000-0000-4000-8000-*', route => route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({
            id: '00000000-0000-4000-8000-000000000001', object: 'image', state: 2, params: {}, meta: {}, input_files: [], output_file: null, output_files: [], created_at: new Date().toISOString(),
        }) }));
        await page.route('**/api/generation-feedback/*', route => route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ feedback: null }) }));

        await page.setViewportSize({ width: 1280, height: 800 });
        await openStudio(page, '/app/imagine');

        // No folder chip, no project-style switch, no Style chip in the row any more.
        await expect(bar(page).getByTestId('studio-project-open')).toHaveCount(0);
        await expect(bar(page).getByTestId('studio-project-chip')).toHaveCount(0);
        await expect(bar(page).getByTestId('studio-style-chip')).toHaveCount(0);
        await expect(bar(page).getByRole('button', { name: 'Style', exact: true })).toHaveCount(0);

        // One line: every item of the row shares the same top.
        const tops: number[] = [];
        for (const item of await rowItems(page)) {
            await expect(item).toBeVisible();
            tops.push(Math.round((await item.boundingBox())!.y));
        }
        expect(tops.length).toBe(4);
        expect(Math.max(...tops) - Math.min(...tops), `one line: ${tops.join(', ')}`).toBeLessThanOrEqual(4);
        await page.screenshot({ path: path.join(outputDir, '01-row-desktop.png') });

        // The settings: plain text reading « Options » while nothing is chosen, a panel anchored on the bar (#652).
        const settings = bar(page).getByTestId('studio-settings-chip');
        const panel = page.getByTestId('studio-settings-panel');
        const firstKey = await page.evaluate(`${data}.quickParamsList[0].key`) as string;
        const firstName = await page.evaluate(`${data}.paramName(${data}.quickParamsList[0])`) as string;
        await expect(settings.locator('[data-settings-part]')).toHaveCount(0);
        await expect(settings.locator('[data-settings-empty]')).toHaveText('Options');
        await expect(panel).toBeHidden();
        await settings.click();
        await expect(panel).toBeVisible();
        await expect(panel.getByText('Number of times')).toBeVisible();
        await expect(panel.getByText(firstName, { exact: true }).first()).toBeVisible();
        await expect(bar(page).getByTestId('studio-more-options')).toHaveCount(0);
        await page.screenshot({ path: path.join(outputDir, '01a-settings-panel-desktop.png') });

        // The longest value of the first picker, chosen in the panel: the chip reads it in short, the row still
        // holds one line, the panel stays until Escape.
        const longest = await page.evaluate(`${data}.paramOptions(${data}.quickParamsList[0]).slice().sort((a, b) => b.label.length - a.label.length)[0]`) as { value: string | number, label: string };
        await panel.getByRole('button', { name: longest.label, exact: true }).click();
        await expect.poll(() => page.evaluate(`${data}.params[${JSON.stringify(firstKey)}]`)).toBe(longest.value);
        await expect(panel).toBeVisible();
        await page.keyboard.press('Escape');
        await expect(panel).toBeHidden();
        await expect(settings.locator('[data-settings-empty]')).toBeHidden();
        const chipText = (await settings.locator(`[data-settings-part="${firstKey}"]`).textContent() || '').trim();
        expect(chipText.length, `short value in the chip: « ${chipText} »`).toBeLessThanOrEqual(longest.label.length);
        const topsAfter: number[] = [];
        for (const item of await rowItems(page)) {
            topsAfter.push(Math.round((await item.boundingBox())!.y));
        }
        expect(Math.max(...topsAfter) - Math.min(...topsAfter), `still one line with « ${longest.label} »: ${topsAfter.join(', ')}`).toBeLessThanOrEqual(4);
        // The cost is not in the row (it rides on the send button's tooltip with the credits left).
        await expect(bar(page).getByTestId('studio-cost-shortfall')).toHaveCount(0);
        // The sentence sits in the attribute through the JS escaper (  for a space).
        expect(await bar(page).getByTestId('studio-send').getAttribute('x-tooltip')).toMatch(/Estimated.{1,8}cost/);
        await page.screenshot({ path: path.join(outputDir, '01b-row-long-value-desktop.png') });
        await page.evaluate(`delete ${data}.params[${JSON.stringify(firstKey)}]`);

        // The « + »: a menu, two sections, the rows of the creation.
        const plus = bar(page).getByTestId('studio-plus-button');
        await plus.click();
        const menu = page.getByTestId('studio-plus-menu');
        await expect(menu).toBeVisible();
        await expect(menu.getByText('Add', { exact: true })).toBeVisible();
        await expect(menu.getByText('For this creation', { exact: true })).toBeVisible();
        await expect(menu.locator('[data-plus-add]').first()).toBeVisible();
        await expect(menu.getByTestId('studio-plus-project')).toContainText('No project');
        await page.screenshot({ path: path.join(outputDir, '02-menu-desktop.png') });

        // Project: its window opens from the menu.
        await menu.getByTestId('studio-plus-project').click();
        const projectModal = page.locator('modal-element[name="studio-project"]');
        await expect(projectModal).toHaveClass(/open/);
        await page.keyboard.press('Escape');
        await expect(projectModal).not.toHaveClass(/open/);

        // Style: its window opens from the menu where the workspace offers styles; no row otherwise.
        await plus.click();
        const styleRow = menu.getByTestId('studio-plus-style');
        const stylesOn = await page.evaluate(`${data}.stylesEnabled()`) as boolean;
        if (stylesOn) {
            await expect(styleRow).toBeVisible();
            await styleRow.click();
            const stylesModal = page.locator('modal-element[name="styles"]');
            await expect(stylesModal).toHaveClass(/open/);
            await page.keyboard.press('Escape');
            await plus.click();
        } else {
            await expect(styleRow).toHaveCount(0);
        }

        // A reference: the zone's row opens the picker window on its Library tab; its Upload tab opens the zone's
        // file field; the pile shows the file and the request carries it.
        const slotKey = await page.evaluate(`${data}.plusAddActions().find(a => a.supportsLibrary).slot.key`) as string;
        await menu.locator(`[data-plus-add="${slotKey}"]`).click();
        await expect(menu).toBeHidden();
        const picker = page.locator('modal-element[name="reference-library"]');
        await expect(picker).toHaveClass(/open/);
        await expect(picker.getByTestId('reference-picker-tab-library')).toHaveAttribute('aria-selected', 'true');
        await expect(picker.getByText('Use this image')).toBeVisible();
        await page.screenshot({ path: path.join(outputDir, `04-picker-library-desktop.png`) });

        const card = picker.locator('form.modal');
        const sizeOnLibrary = await card.boundingBox();
        await picker.getByTestId('reference-picker-tab-upload').click();
        await expect(picker.getByTestId('reference-picker-drop')).toBeVisible();
        await expect(picker.getByText('Use this image')).toBeHidden();
        // The window keeps its size from one tab to the other: nothing jumps.
        const sizeOnUpload = await card.boundingBox();
        expect(Math.abs(sizeOnUpload!.height - sizeOnLibrary!.height), 'same height on both tabs').toBeLessThanOrEqual(1);
        expect(Math.abs(sizeOnUpload!.y - sizeOnLibrary!.y), 'same place on both tabs').toBeLessThanOrEqual(1);
        await page.screenshot({ path: path.join(outputDir, `05-picker-upload-desktop.png`) });
        const chooser = page.waitForEvent('filechooser');
        await picker.getByTestId('reference-picker-drop').click();
        await (await chooser).setFiles({ name: 'pixel.png', mimeType: 'image/png', buffer: PIXEL });
        await expect(picker).not.toHaveClass(/open/);
        await expect.poll(() => page.evaluate(`${data}.referenceItems().length`)).toBe(1);

        await expect(async () => {
            if (await page.evaluate(`${data}.prompt`) !== 'A perfume bottle on black sand') {
                await page.evaluate(`${data}.prompt = null`);
                await page.locator('form [contenteditable]').first().click();
                await page.keyboard.type('A perfume bottle on black sand');
            }
            expect(await page.evaluate(`${data}.prompt`)).toBe('A perfume bottle on black sand');
        }).toPass({ timeout: 20_000 });
        await page.evaluate(`Alpine.store('workspace').total_credit_count = 1000000`);
        await bar(page).locator('button[type="submit"].size-8').click();
        await expect.poll(() => sent.length, { timeout: 20_000 }).toBe(1);
        expect(sent[0]).toContain('filename="pixel.png"');

        expect(errors).toEqual([]);
    });

    test('Image at 390 px: the « + » and its menu stay on screen', async ({ page }) => {
        const errors: string[] = [];
        page.on('pageerror', error => errors.push(error.message));
        await page.setViewportSize({ width: 390, height: 844 });
        await openStudio(page, '/app/imagine');

        const plus = bar(page).getByTestId('studio-plus-button');
        await expect(plus).toBeVisible();
        const box = (await plus.boundingBox())!;
        expect(box.x).toBeGreaterThanOrEqual(0);
        expect(box.x + box.width).toBeLessThanOrEqual(390);

        await plus.click();
        const menu = page.getByTestId('studio-plus-menu');
        await expect(menu).toBeVisible();
        const menuBox = (await menu.boundingBox())!;
        expect(menuBox.x).toBeGreaterThanOrEqual(0);
        expect(menuBox.x + menuBox.width).toBeLessThanOrEqual(390);
        expect(menuBox.y).toBeGreaterThanOrEqual(0);
        await expect(menu.getByText('For this creation', { exact: true })).toBeVisible();
        await page.screenshot({ path: path.join(outputDir, '03-menu-phone.png') });

        expect(errors).toEqual([]);
    });
});
