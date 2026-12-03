import { expect, test } from '@playwright/test';

/**
 * #450: hovering a reference in the composer shows it enlarged with its name;
 * a click opens the viewer on the whole set, the arrows page through it.
 * Nothing is generated.
 */
const data = `Alpine.$data(document.querySelector('form [contenteditable]').closest('[x-data]'))`;

test('Image Studio: hovering a reference shows the preview and its name, a click pages through all', async ({ page }) => {
    const errors: string[] = [];
    page.on('pageerror', error => errors.push(error.message));

    await page.goto('/app/imagine', { waitUntil: 'domcontentloaded' });
    await expect(page.locator('form [contenteditable]').first()).toBeVisible({ timeout: 20_000 });
    await page.waitForTimeout(800);

    // A model that takes several images.
    const key = await page.evaluate(`(() => {
        const studio = ${data};
        const adapter = studio.adapters.find(item => (studio.activeModelConfig(item, studio.findWorkflowForAdapter(item) || studio.workflow) || {}).images?.limit > 1);
        if (!adapter) { return null; }
        studio.workflow = 'all';
        studio.selectModel(adapter.model.key);
        return adapter.model.key;
    })()`);
    expect(key, 'a multi-image model must be enabled on the bench').not.toBeNull();

    const png = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8DwHwAFBQIAX8jx0gAAAABJRU5ErkJggg==';
    await page.evaluate(`(() => {
        const bytes = Uint8Array.from(atob('${png}'), c => c.charCodeAt(0));
        const make = name => new File([bytes], name, { type: 'image/png' });
        const studio = ${data};
        studio.images = [make('logo.png'), make('product.png'), make('pack.png')];
        studio.attachmentsExpanded = false;
    })()`);

    const card = page.locator('[data-reference-hover]');
    const thumbs = page.locator('button[aria-label^="Reference · "], button[aria-label*=" · "]');

    // The folded pile: its card goes when a click unfolds it, though the pile leaves with no mouseleave.
    const pile = page.locator('button:has(> span > span > img[src^="blob:"])');
    await pile.hover();
    await expect(card).toContainText('.png');
    await page.mouse.down();
    await page.mouse.up();
    await expect(thumbs).toHaveCount(3);
    await page.waitForTimeout(400);
    await page.mouse.move(5, 5);
    await expect(card).toHaveCount(0);

    await thumbs.nth(1).hover();
    await expect(card).toBeVisible();
    await expect(card).toContainText('product.png');
    const box = await card.locator('img').boundingBox();
    expect(box?.width ?? 0).toBeGreaterThanOrEqual(200);

    await page.keyboard.press('Escape');
    await expect(card).toHaveCount(0);

    await thumbs.nth(0).click();
    const viewer = page.locator('x-preview .title');
    await expect(viewer).toHaveText('logo.png');
    await page.keyboard.press('ArrowRight');
    await expect(viewer).toHaveText('product.png');
    await page.keyboard.press('ArrowRight');
    await expect(viewer).toHaveText('pack.png');

    expect(errors).toEqual([]);
});
