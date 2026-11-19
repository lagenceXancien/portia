import { expect, test, type Page } from '@playwright/test';

/**
 * "Surprise me" and "Enhance" live in a bar under the prompt, not in it
 * (recette 10/11, G2): a click next to the last word only puts the caret there,
 * and a deliberate replacement is undone by Ctrl+Z or by "Undo".
 *
 * /api/ai/prompts is intercepted: no provider is called. The scenario needs the
 * prompt composer enabled on the bench (features.prompt_composer).
 */
const sizes = [
    { name: '1366x768', width: 1366, height: 768 },
    { name: '375x812', width: 375, height: 812 },
];

for (const size of sizes) {
    test.describe(`prompt tools ${size.name}`, () => {
        test.use({ viewport: { width: size.width, height: size.height } });

        async function open(page: Page) {
            const calls: string[] = [];
            await page.route('**/api/ai/prompts', async (route) => {
                calls.push(route.request().postData() ?? '');
                await route.fulfill({
                    status: 200,
                    contentType: 'application/json',
                    body: JSON.stringify({ prompt: 'A red fox crossing a snowy field at dawn' }),
                });
            });

            await page.goto('/app/imagine', { waitUntil: 'domcontentloaded' });
            const input = page.locator('form x-composer-input').first();
            await expect(input).toHaveAttribute('data-idle', '', { timeout: 30_000 });

            return { calls, input };
        }

        test('a click next to the text calls nothing; Ctrl+Z and Undo restore', async ({ page }) => {
            const { calls, input } = await open(page);
            const enhance = page.locator('[data-prompt-enhance]');
            test.skip((await enhance.count()) === 0, 'the prompt composer is off on this bench');

            const textbox = input.getByRole('textbox');
            await textbox.fill('a red fox');
            await page.waitForTimeout(2000);

            // Just right of the last word, on the text's own line.
            const box = (await textbox.boundingBox())!;
            await page.mouse.click(box.x + box.width - 4, box.y + 10);
            expect(calls).toHaveLength(0);
            await expect(input).toHaveJSProperty('value', 'a red fox');

            // The bar is under the text, never over it.
            const bar = (await enhance.boundingBox())!;
            expect(bar.y).toBeGreaterThanOrEqual(box.y + box.height + 8 - 1);

            await page.screenshot({ path: `test-results/prompt-tools-${size.name}.png` });

            // A deliberate click, then one Ctrl+Z.
            await enhance.click();
            await expect(input).toHaveJSProperty('value', 'A red fox crossing a snowy field at dawn');
            expect(calls).toHaveLength(1);
            await textbox.focus();
            await page.keyboard.press('ControlOrMeta+z');
            await expect(input).toHaveJSProperty('value', 'a red fox');

            // And the Undo link does the same.
            await enhance.click();
            await expect(input).toHaveJSProperty('value', 'A red fox crossing a snowy field at dawn');
            await page.locator('[data-prompt-undo]').click();
            await expect(input).toHaveJSProperty('value', 'a red fox');
            await expect(page.locator('[data-prompt-undo]')).toBeHidden();
        });
    });
}
