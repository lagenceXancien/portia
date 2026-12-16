import { mkdir } from 'node:fs/promises';
import path from 'node:path';

import { expect, test, type Page } from '@playwright/test';

/**
 * #439: the Studios have no Réglages pane any more. Every setting is reached
 * from the prompt bar: the essential pickers as chips (format, resolution,
 * duration...), the rest behind a labelled « More options ». A browser from
 * before, with the pane and the workshop mode remembered, opens the plain
 * studio; the result keeps the whole column.
 *
 * The generation endpoint answers from here: the bench has no provider, and
 * what matters is that the choices made in the bar are the ones sent.
 */
const outputDir = path.join('test-results', 'studio-settings-pane');

/** The Alpine data of the studio in front. */
const data = `Alpine.$data(document.querySelector('form [contenteditable]').closest('[x-data]'))`;

const viewports = [
    { name: 'desktop', width: 1280, height: 800 },
    { name: 'phone', width: 390, height: 844 },
];

async function openStudio(page: Page, url: string) {
    await page.goto(url, { waitUntil: 'domcontentloaded' });
    await expect(page.locator('form [contenteditable]').first()).toBeVisible({ timeout: 20_000 });
    await page.waitForTimeout(800);
}

/** The pane and the workshop mode, as a browser remembered them before #439. */
async function rememberTheOldPane(page: Page) {
    await page.addInitScript(() => {
        localStorage.setItem('sidebar', 'settings');
        localStorage.setItem('studio.atelier', '1');
    });
}

async function expectNoPane(page: Page) {
    await expect(page.locator('[data-pane="settings"]')).toHaveCount(0);
    expect(await page.evaluate(() => 'sidebar' in document.documentElement.dataset), 'the right panel stays closed').toBe(false);
    expect(await page.evaluate(() => document.getElementById('sidebar')?.dataset.key ?? null)).toBeNull();
    expect(await page.evaluate(`${data}.activeTab`), 'no Créations tab forced open').toBeNull();

    // The head bar has no settings button any more: no « Studio tools » menu, no Réglages, no Workshop mode.
    await expect(page.getByTestId('studio-tools')).toHaveCount(0);
    await expect(page.getByRole('menuitemcheckbox', { name: /Workshop mode|Setup|Réglages|Mode atelier/ })).toHaveCount(0);
}

/** The chips of the bar, by the key of the setting each one changes. */
async function chips(page: Page) {
    const keys = await page.evaluate(`${data}.quickParamsList.map(f => f.key)`) as string[];
    const result: Record<string, ReturnType<Page['locator']>> = {};
    for (const key of keys) {
        const label = await page.evaluate(`${data}.paramName(${data}.quickParamsList.find(f => f.key === ${JSON.stringify(key)}))`) as string;
        result[key] = page.locator(`form button[aria-label="${label}"]`);
    }
    return result;
}

/**
 * Visible where the page opened: no vertical scroll needed to reach it, and
 * on screen sideways too unless `sideways` is false. On a phone the chips are
 * one row that scrolls sideways (vague 3, lot 6; new-portia: the parameters
 * scroll sideways rather than grow the field): the pickers are a swipe away,
 * never behind a pane. Measured on the bench at 390 px: the format chip starts
 * past the edge, after the +, the project, the tool and the model.
 */
async function expectInView(page: Page, locator: ReturnType<Page['locator']>, { width, height }: { width: number, height: number }, what: string, sideways = true) {
    await expect(locator, what).toBeVisible();
    expect(await page.evaluate(() => window.scrollY), 'the page did not scroll').toBe(0);
    const box = await locator.boundingBox();
    expect(box, what).toBeTruthy();
    expect(box!.y, `${what} is above the fold`).toBeGreaterThanOrEqual(0);
    expect(box!.y + box!.height, `${what} is above the fold`).toBeLessThanOrEqual(height);
    if (sideways) {
        expect(box!.x, `${what} is on screen`).toBeGreaterThanOrEqual(0);
        expect(box!.x + box!.width, `${what} is on screen`).toBeLessThanOrEqual(width);
    }
}

/** The first choice of a chip, picked from its menu; returns the value sent. */
async function pickFirst(page: Page, key: string, chip: ReturnType<Page['locator']>) {
    const option = await page.evaluate(`${data}.paramOptions(${data}.quickParamsList.find(f => f.key === ${JSON.stringify(key)}))[0]`) as { value: string | number, label: string };
    await chip.click();
    await page.locator('.menu[data-open="true"]').getByRole('button', { name: option.label, exact: true }).click();
    await page.keyboard.press('Escape');
    await page.mouse.click(5, 5);
    await expect.poll(() => page.evaluate(`${data}.params[${JSON.stringify(key)}]`)).toBe(option.value);
    return String(option.value);
}

async function typePrompt(page: Page, prompt: string) {
    await expect(async () => {
        if (await page.evaluate(`${data}.prompt`) !== prompt) {
            await page.evaluate(`${data}.prompt = null`);
            await page.locator('form [contenteditable]').first().click();
            await page.keyboard.type(prompt);
        }
        expect(await page.evaluate(`${data}.prompt`)).toBe(prompt);
    }).toPass({ timeout: 20_000 });
}

/** The box of an element once two readings 100 ms apart agree: past any transition. */
async function settledBox(page: Page, locator: ReturnType<Page['locator']>) {
    const round = (box: { x: number, y: number, width: number, height: number } | null) => box && {
        x: Math.round(box.x), y: Math.round(box.y), width: Math.round(box.width), height: Math.round(box.height),
    };
    let previous = round(await locator.boundingBox());
    for (let i = 0; i < 30; i++) {
        await page.waitForTimeout(100);
        const current = round(await locator.boundingBox());
        if (JSON.stringify(current) === JSON.stringify(previous)) {
            return current;
        }
        previous = current;
    }
    return previous;
}

/** One multipart field of the request the studio sent. */
const fieldOf = (body: string, name: string) => body.match(new RegExp(`name="${name}"\\r\\n\\r\\n([^\\r]+)`))?.[1] ?? null;

function stubGeneration(page: Page, kind: 'images' | 'videos', object: 'image' | 'video', sent: string[]) {
    return Promise.all([
        page.route(`**/api/ai/${kind}`, async route => {
            const body = route.request().postData() || '';
            sent.push(body);
            await route.fulfill({
                status: 200,
                contentType: 'application/json',
                body: JSON.stringify({
                    id: `00000000-0000-4000-8000-${String(sent.length).padStart(12, '0')}`,
                    object, state: 1, params: { prompt: fieldOf(body, 'prompt') },
                    output_file: null, output_files: [], created_at: new Date().toISOString(),
                }),
            });
        }),
        page.route(`**/api/library/${kind}/00000000-0000-4000-8000-*`, async route => {
            const id = new URL(route.request().url()).pathname.split('/')[4];
            await route.fulfill({
                status: 200,
                contentType: 'application/json',
                body: JSON.stringify({ id, object, state: 2, params: {}, meta: {}, input_files: [], output_file: null, output_files: [], created_at: new Date().toISOString() }),
            });
        }),
        page.route('**/api/generation-feedback/00000000-0000-4000-8000-*', route => route.fulfill({
            status: 200, contentType: 'application/json', body: JSON.stringify({ feedback: null }),
        })),
    ]);
}

test.describe.serial('studio settings pane removed', () => {
    test.skip(process.env.AVATAWORK_E2E_SHOWCASE !== '1', 'showcase bench only');

    test.beforeAll(async () => {
        await mkdir(outputDir, { recursive: true });
    });

    test('Image: no pane, the pickers in the bar, their choices in the request, at 1280 and 390 px', async ({ page }) => {
        const errors: string[] = [];
        page.on('pageerror', error => errors.push(error.message));
        await rememberTheOldPane(page);
        const sent: string[] = [];
        await stubGeneration(page, 'images', 'image', sent);

        for (const { name, width, height } of viewports) {
            await page.setViewportSize({ width, height });
            await openStudio(page, '/app/imagine');
            await expectNoPane(page);

            // The bench's image model offers a format and a resolution: both in the bar, nothing to open.
            const bar = await chips(page);
            expect(Object.keys(bar), 'the essential pickers').toEqual(['aspect_ratio', 'resolution']);
            for (const [index, [key, chip]] of Object.entries(bar).entries()) {
                await expectInView(page, chip, { width, height }, `the ${key} chip (${name})`, name === 'desktop');
            }

            // The rest sits behind a labelled « More options », also in the bar (a swipe away on a phone).
            const more = page.getByTestId('studio-more-options');
            await expectInView(page, more, { width, height }, `More options (${name})`, name === 'desktop');
            await expect(more, 'a labelled chip, not a bare gear').toHaveText(/More options|Plus d.options/);
            await more.click();
            await expect(page.getByText('Number of times').first()).toBeVisible();
            // The window's head stays put while its list scrolls: the cross is where it was.
            const head = page.getByTestId('studio-options-head');
            // Measured once the window's opening animation (a slight scale) has settled.
            const headBefore = await settledBox(page, head);
            const body = page.getByTestId('studio-options-body');
            await body.evaluate(node => { node.scrollTop = node.scrollHeight; });
            await page.waitForTimeout(200);
            expect(await body.evaluate(node => node.scrollTop), 'the list is long enough to scroll').toBeGreaterThan(0);
            expect(await settledBox(page, head), 'the head did not move').toEqual(headBefore);
            await expect(head.getByRole('button').last(), 'the cross is still on screen').toBeInViewport();
            await page.screenshot({ path: path.join(outputDir, `02-more-options-${name}.png`) });
            await page.keyboard.press('Escape');
            await expect(page.getByText('Number of times').first()).toBeHidden();

            // The freed column: the box spans the content, the right panel is off screen.
            // The studio's box, not the first form of the page (the search field of the left bar).
            const form = await page.locator('form:has([contenteditable])').first().boundingBox();
            expect(form!.width, 'the bar uses the column').toBeGreaterThan(width * 0.55);
            const aside = await page.locator('#sidebar').boundingBox();
            expect(!aside || aside.x >= width - 1, 'the right panel is not on screen').toBe(true);
            await page.screenshot({ path: path.join(outputDir, `01-studio-${name}.png`) });

            // Choose from the bar, send: the request carries the choices.
            const chosen: Record<string, string> = {};
            for (const [key, chip] of Object.entries(bar)) {
                chosen[key] = await pickFirst(page, key, chip);
            }
            await typePrompt(page, 'A perfume bottle on black sand');
            await page.evaluate(`Alpine.store('workspace').total_credit_count = 1000000`);
            const before = sent.length;
            await page.locator('form button[type="submit"].size-8').click();
            await expect.poll(() => sent.length, { timeout: 20_000 }).toBe(before + 1);
            for (const [key, value] of Object.entries(chosen)) {
                expect(fieldOf(sent[before], key), `${key} sent (${name})`).toBe(value);
            }
        }

        expect(errors).toEqual([]);
    });

    test('Video: resolution, format and duration in the bar, at 1280 and 390 px', async ({ page }) => {
        const errors: string[] = [];
        page.on('pageerror', error => errors.push(error.message));
        await rememberTheOldPane(page);
        const sent: string[] = [];
        await stubGeneration(page, 'videos', 'video', sent);

        for (const { name, width, height } of viewports) {
            await page.setViewportSize({ width, height });
            await openStudio(page, '/app/video');
            await expectNoPane(page);

            // Seedance 2.5 (enabled on the bench): text to video, so nothing but the prompt is required, and it
            // declares the three settings.
            await page.evaluate(`${data}.selectModel('bytedance/seedance-2.5')`);
            await expect.poll(() => page.evaluate(`${data}.adapter?.model?.key`)).toBe('bytedance/seedance-2.5');
            await page.waitForTimeout(300);

            // Every one of resolution, format and duration the model declares with choices is a chip, in that
            // order, and nothing else is.
            const expected = await page.evaluate(`
                ['resolution', 'aspect_ratio', 'duration']
                    .map(key => ${data}.paramsList.find(f => f.key === key))
                    .filter(f => f && ${data}.paramOptions(f).length > 0)
                    .map(f => f.key)
            `) as string[];
            expect(expected, 'Seedance 2.5 declares the three').toEqual(['resolution', 'aspect_ratio', 'duration']);
            await page.screenshot({ path: path.join(outputDir, `03-video-${name}.png`) });
            const bar = await chips(page);
            expect(Object.keys(bar)).toEqual(expected);
            for (const [index, [key, chip]] of Object.entries(bar).entries()) {
                await expectInView(page, chip, { width, height }, `the ${key} chip (${name})`, name === 'desktop');
            }
            await expectInView(page, page.getByTestId('studio-more-options'), { width, height }, `More options (${name})`, name === 'desktop');

            const chosen: Record<string, string> = {};
            for (const [key, chip] of Object.entries(bar)) {
                chosen[key] = await pickFirst(page, key, chip);
            }
            await typePrompt(page, 'Colored circles slowly floating');
            await page.evaluate(`Alpine.store('workspace').total_credit_count = 1000000`);
            const before = sent.length;
            const submit = page.locator('form button[type="submit"].size-8');
            await expect(submit, 'a prompt is all Seedance needs').toBeEnabled();
            await submit.click();
            await expect.poll(() => sent.length, { timeout: 20_000 }).toBe(before + 1);
            for (const [key, value] of Object.entries(chosen)) {
                expect(fieldOf(sent[before], key), `${key} sent (${name})`).toBe(value);
            }
        }

        expect(errors).toEqual([]);
    });
});
