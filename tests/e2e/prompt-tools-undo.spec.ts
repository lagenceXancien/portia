import { expect, test, type Page } from '@playwright/test';

/**
 * "Surprise me" and "Enhance" live in a row under the prompt, not in it
 * (recette 10/11, G2): a click next to the last word only puts the caret there,
 * and a deliberate replacement is undone by Ctrl+Z or by "Undo", which goes as
 * soon as the prompt moves on.
 *
 * /api/ai/prompts is intercepted: no provider is called. The bench may have the
 * prompt composer off, so each test switches the features on through the admin
 * options and puts back what it found afterwards (the showcase bench account is an admin, so
 * the spec joins the showcase pass only); nothing here
 * depends on the showcase bootstrap. Selectors are data attributes, the bench
 * signs in fr-FR.
 */
const screens = [
    { name: '1366x768', width: 1366, height: 768 },
    { name: '375x812', width: 375, height: 812 },
];

const PROMPT = 'a red fox in the snow';
const ENHANCED = 'A red fox crossing fresh snow at dawn, soft light, shallow depth of field';

/** The Alpine data of the Image studio, around the composer. */
const data = `Alpine.$data(document.querySelector('form [contenteditable]').closest('[x-data]'))`;

async function promptComposerFeatures(page: Page, baseURL: string | undefined, enabled: { surprise: boolean; enhance: boolean }) {
    const csrf = decodeURIComponent((await page.context().cookies()).find(c => c.name === 'csrf')?.value ?? '');
    const response = await page.request.post('/admin/api/options', {
        headers: { Origin: baseURL ?? '', 'X-CSRF-Token': csrf },
        data: { features: { prompt_composer: { surprise_enabled: enabled.surprise, enhance_enabled: enabled.enhance } } },
    });
    expect(response.ok(), await response.text()).toBe(true);
}

test.describe('prompt tools', () => {
    // What the bench had before: the page renders a tool's button only when its feature is on.
    let original = { surprise: false, enhance: false };

    test.beforeEach(async ({ page, baseURL }) => {
        const html = await (await page.request.get('/app/imagine')).text();
        original = { surprise: html.includes('data-prompt-surprise'), enhance: html.includes('data-prompt-enhance') };
        await promptComposerFeatures(page, baseURL, { surprise: true, enhance: true });
    });

    test.afterEach(async ({ page, baseURL }) => {
        await promptComposerFeatures(page, baseURL, original);
    });

    for (const size of screens) {
        test.describe(size.name, () => {
            test.use({ viewport: { width: size.width, height: size.height } });

            async function open(page: Page) {
                const calls: string[] = [];
                await page.route('**/api/ai/prompts', async (route) => {
                    calls.push(route.request().postData() ?? '');
                    await route.fulfill({ json: { prompt: ENHANCED } });
                });

                await page.goto('/app/imagine', { waitUntil: 'domcontentloaded' });
                const field = page.locator('form x-composer-input').first();
                await expect(field).toHaveAttribute('data-idle', '', { timeout: 30_000 });
                const editable = field.locator('[contenteditable]');
                await expect(editable).toBeVisible();

                return {
                    calls,
                    field,
                    editable,
                    surprise: page.locator('[data-prompt-surprise]'),
                    enhance: page.locator('[data-prompt-enhance]'),
                    undo: page.locator('[data-prompt-undo]'),
                };
            }

            test('Surprise me fills the field, Undo empties it again and gives the focus back', async ({ page }) => {
                const { calls, field, editable, surprise, enhance, undo } = await open(page);

                await expect(surprise).toBeVisible();
                await expect(enhance).toBeHidden();
                await expect(undo).toBeHidden();

                // The row is under the text, never over it.
                const text = (await editable.boundingBox())!;
                const bar = (await surprise.boundingBox())!;
                expect(bar.y).toBeGreaterThanOrEqual(text.y + text.height - 1);

                await surprise.click();
                await expect(field).toHaveJSProperty('value', ENHANCED, { timeout: 10_000 });
                expect(calls).toHaveLength(1);
                await expect(undo).toBeVisible();
                await expect(surprise).toBeHidden();

                await undo.click();
                await expect(field).toHaveJSProperty('value', '');
                await expect(undo).toBeHidden();
                await expect(editable).toBeFocused();
            });

            test('a keystroke takes Undo away for good, even when the text is typed back', async ({ page }) => {
                const { field, editable, surprise, undo } = await open(page);

                await surprise.click();
                await expect(field).toHaveJSProperty('value', ENHANCED, { timeout: 10_000 });
                await expect(undo).toBeVisible();

                await editable.press('End');
                await page.keyboard.type('!');
                await expect(undo).toBeHidden();

                await page.keyboard.press('Backspace');
                await expect(field).toHaveJSProperty('value', ENHANCED);
                await expect(undo).toBeHidden();
            });

            test('a click next to the text calls nothing; Enhance then Ctrl+Z restores', async ({ page }) => {
                const { calls, field, editable, surprise, enhance } = await open(page);

                await editable.click();
                await page.keyboard.type(PROMPT);
                await expect(enhance).toBeVisible();
                await expect(surprise).toBeHidden();
                await page.waitForTimeout(1500);

                const line = (await editable.locator('p').first().boundingBox())!;
                await page.mouse.click(line.x + line.width + 4, line.y + line.height / 2);
                expect(calls).toHaveLength(0);
                await expect(field).toHaveJSProperty('value', PROMPT);

                await enhance.click();
                await expect(field).toHaveJSProperty('value', ENHANCED, { timeout: 10_000 });
                expect(calls).toHaveLength(1);
                await editable.press('ControlOrMeta+z');
                await expect(field).toHaveJSProperty('value', PROMPT);
            });

            // Only selectors that exist on main too (the field and its editable): run on code
            // from before the move, it fails on the behaviour, not on a missing hook.
            test('a click just right of the last word only puts the caret there', async ({ page }) => {
                const calls: string[] = [];
                await page.route('**/api/ai/prompts', async (route) => {
                    calls.push(route.request().postData() ?? '');
                    await route.fulfill({ json: { prompt: ENHANCED } });
                });
                await page.goto('/app/imagine', { waitUntil: 'domcontentloaded' });
                const field = page.locator('form x-composer-input').first();
                await expect(field).toHaveAttribute('data-idle', '', { timeout: 30_000 });
                const editable = field.locator('[contenteditable]');
                await editable.click();
                await page.keyboard.type(PROMPT);
                await page.waitForTimeout(1500);

                const box = (await editable.boundingBox())!;
                const line = (await editable.locator('p').first().boundingBox())!;
                await page.mouse.click(Math.min(line.x + line.width + 6, box.x + box.width - 2), line.y + line.height / 2);
                await page.waitForTimeout(1000);

                expect(calls).toHaveLength(0);
                await expect(field).toHaveJSProperty('value', PROMPT);
            });

            test('the tools stay visible, under the field, when the attachments are opened out', async ({ page }) => {
                const { editable, enhance } = await open(page);

                await editable.click();
                await page.keyboard.type(PROMPT);
                await expect(enhance).toBeVisible();

                // The studio's own state, as the stack of images sets it when clicked.
                await page.evaluate(`(() => { ${data}.attachmentsExpanded = true; })()`);
                await expect(page.locator('[data-prompt-tools]')).toBeVisible();
                await expect(enhance).toBeVisible();

                const text = (await editable.boundingBox())!;
                const button = (await enhance.boundingBox())!;
                expect(button.y).toBeGreaterThanOrEqual(text.y + text.height - 1);

                await page.screenshot({ path: `test-results/prompt-tools-expanded-${size.name}.png` });
            });
        });
    }
});
