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

/** The settings of the box's row, left to right: the « + » and the model sit on the line under the box (27/11). */
async function rowItems(page: Page) {
    const form = bar(page);
    const items = [
        form.getByRole('button', { name: 'Number of times' }),
        form.getByTestId('studio-more-options').or(form.locator('button:has(i.ti-settings)')).first(),
    ];
    const keys = await page.evaluate(`${data}.quickParamsList.map(f => f.key)`) as string[];
    for (const key of keys) {
        const label = await page.evaluate(`${data}.paramName(${data}.quickParamsList.find(f => f.key === ${JSON.stringify(key)}))`) as string;
        items.push(form.locator(`button[aria-label="${label}"]`));
    }
    return items;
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

        // The line under the box (27/11, after a chat composer's): the « + » and the project folder on the left,
        // the copyright in the middle, the model and its cost on the right; each once on the page.
        const line = page.getByTestId('studio-footer-line');
        const parts = [
            line.getByTestId('studio-plus-button'),
            line.getByTestId('studio-project-open'),
            line.getByTestId('studio-footer-copyright'),
            line.locator('button:has(x-avatar)'),
        ];
        const boxes = [];
        for (const part of parts) {
            await expect(part).toBeVisible();
            boxes.push((await part.boundingBox())!);
        }
        expect(boxes.map(b => Math.round(b.x)), 'left to right: « + », folder, copyright, model').toEqual([...boxes.map(b => Math.round(b.x))].sort((a, b) => a - b));
        const middles = boxes.map(b => b.y + b.height / 2);
        expect(Math.max(...middles) - Math.min(...middles), `one line: ${middles.join(', ')}`).toBeLessThanOrEqual(6);
        await expect(line).toContainText('All rights reserved.');
        const send = (await bar(page).locator('button[type="submit"].size-8').boundingBox())!;
        expect(Math.min(...boxes.map(b => b.y)), 'the line sits under the box').toBeGreaterThanOrEqual(send.y + send.height);
        await expect(page.getByTestId('studio-plus-button')).toHaveCount(1);
        await expect(bar(page).locator('button:has(x-avatar)')).toHaveCount(1);
        await expect(page.locator('footer')).toHaveCount(0);
        // Sizes (27/11): the prompt in 15 px, the line in 13 px, each icon of the line 24 × 24 with its box.
        const fontSize = (locator: ReturnType<Page['locator']>) => locator.evaluate(el => getComputedStyle(el).fontSize);
        expect(await fontSize(bar(page).locator('.composer-input-editable').first()), 'prompt').toBe('15px');
        expect(await fontSize(line.getByTestId('studio-footer-copyright')), 'copyright').toBe('13px');
        expect(await fontSize(line.locator('[data-studio-model] span').first()), 'model name').toBe('13px');
        const icons = [line.getByTestId('studio-plus-button'), line.getByTestId('studio-project-open'), line.locator('[data-studio-model] x-avatar')];
        if (await line.locator('[data-studio-cost]').count()) {
            icons.push(line.locator('[data-studio-cost] > i'));
            expect(await fontSize(line.locator('[data-studio-cost]')), 'cost').toBe('13px');
        }
        for (const icon of icons) {
            const size = (await icon.boundingBox())!;
            expect([Math.round(size.width), Math.round(size.height)], 'an icon of the line, box included').toEqual([24, 24]);
        }
        // Little room under the box's buttons: 8 px of padding and the border.
        const under = await bar(page).locator('.studio-box').evaluate(box => Math.round(box.getBoundingClientRect().bottom - box.querySelector('button[type="submit"]')!.getBoundingClientRect().bottom));
        expect(under, 'room under the send button').toBeLessThanOrEqual(9);
        // The same inside the box: the settings in 13 px, their icons 24 × 24.
        for (const chip of await rowItems(page)) {
            expect(await fontSize(chip.locator('span').first()), 'a setting of the box').toBe('13px');
            const size = (await chip.locator('i').first().boundingBox())!;
            expect([Math.round(size.width), Math.round(size.height)], 'the icon of a setting, box included').toEqual([24, 24]);
        }
        // No project-style switch, no Style chip any more: they live in the « + ».
        await expect(bar(page).getByTestId('studio-style-chip')).toHaveCount(0);
        await expect(bar(page).getByRole('button', { name: 'Style', exact: true })).toHaveCount(0);

        // One line: every item of the row shares the same top.
        const tops: number[] = [];
        for (const item of await rowItems(page)) {
            await expect(item).toBeVisible();
            tops.push(Math.round((await item.boundingBox())!.y));
        }
        expect(tops.length).toBeGreaterThanOrEqual(3);
        expect(Math.max(...tops) - Math.min(...tops), `one line: ${tops.join(', ')}`).toBeLessThanOrEqual(4);
        await page.screenshot({ path: path.join(outputDir, '01-row-desktop.png') });

        // The longest value of the first picker chosen: the row still holds one line (it scrolls sideways
        // rather than breaking), and the chosen value ends in an ellipsis at most.
        const firstKey = await page.evaluate(`${data}.quickParamsList[0].key`) as string;
        const longest = await page.evaluate(`${data}.paramOptions(${data}.quickParamsList[0]).slice().sort((a, b) => b.label.length - a.label.length)[0]`) as { value: string | number, label: string };
        const firstChip = bar(page).locator(`button[aria-label="${await page.evaluate(`${data}.paramName(${data}.quickParamsList[0])`)}"]`);
        await firstChip.click();
        await page.locator('.menu[data-open="true"]').getByRole('button', { name: longest.label, exact: true }).click();
        await page.keyboard.press('Escape');
        await page.mouse.click(5, 5);
        await expect.poll(() => page.evaluate(`${data}.params[${JSON.stringify(firstKey)}]`)).toBe(longest.value);
        const topsAfter: number[] = [];
        for (const item of await rowItems(page)) {
            topsAfter.push(Math.round((await item.boundingBox())!.y));
        }
        expect(Math.max(...topsAfter) - Math.min(...topsAfter), `still one line with « ${longest.label} »: ${topsAfter.join(', ')}`).toBeLessThanOrEqual(4);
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
        // On a phone the copyright steps aside; the « + », the folder and the model stay on the line.
        await expect(page.getByTestId('studio-footer-copyright')).toBeHidden();
        await expect(page.getByTestId('studio-footer-line').locator('button:has(x-avatar)')).toBeVisible();
        await page.screenshot({ path: path.join(outputDir, '03-menu-phone.png') });

        expect(errors).toEqual([]);
    });
});
