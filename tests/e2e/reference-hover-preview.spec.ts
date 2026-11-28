import { expect, test } from '@playwright/test';

/**
 * #450: the references of the composer are cards over the prompt, each drawn at
 * once with no pile to unfold. Hovering one shows it enlarged with its name; a
 * single click opens the viewer on the whole set, the arrows page through it;
 * the round « × » removes one. Nothing is generated.
 *
 * AVATAWORK_E2E_SHOTS_DIR, when set, receives the screenshots of the bar with 3
 * and with 9 references (Image and Video, desktop and phone).
 */
const data = `Alpine.$data(document.querySelector('form [contenteditable]').closest('[x-data]'))`;

const cardButtons = '[data-reference-card] > button:not([data-reference-remove])';

/** Small coloured pictures, one per name, so the screenshots tell the cards apart. */
const files = (names: string[]) => `(async () => {
    const make = (name, index) => new Promise(resolve => {
        const canvas = document.createElement('canvas');
        canvas.width = 240; canvas.height = 180;
        const context = canvas.getContext('2d');
        context.fillStyle = 'hsl(' + (index * 47) % 360 + ' 60% 55%)';
        context.fillRect(0, 0, 240, 180);
        context.fillStyle = 'rgba(255,255,255,.85)';
        context.beginPath(); context.arc(120, 90, 46, 0, Math.PI * 2); context.fill();
        canvas.toBlob(blob => resolve(new File([blob], name, { type: 'image/png' })), 'image/png');
    });
    return Promise.all(${JSON.stringify(names)}.map(make));
})()`;

async function openStudio(page, path: string) {
    await page.goto(path, { waitUntil: 'domcontentloaded' });
    await expect(page.locator('form [contenteditable]').first()).toBeVisible({ timeout: 20_000 });
    await page.waitForTimeout(800);
}

async function pickImageModel(page) {
    const key = await page.evaluate(`(() => {
        const studio = ${data};
        const adapter = studio.adapters.find(item => (studio.activeModelConfig(item, studio.findWorkflowForAdapter(item) || studio.workflow) || {}).images?.limit > 1);
        if (!adapter) { return null; }
        studio.workflow = 'all';
        studio.selectModel(adapter.model.key);
        return adapter.model.key;
    })()`);
    expect(key, 'a multi-image model must be enabled on the bench').not.toBeNull();
}

async function pickSeedance(page) {
    const selected = await page.evaluate(`(() => {
        const studio = ${data};
        const adapter = studio.adapters.find(item => item.model.key === 'bytedance/seedance-2.5');
        if (!adapter) { return false; }
        studio.workflow = 'all';
        studio.selectModel(adapter.model.key);
        return true;
    })()`);
    expect(selected, 'Seedance 2.5 must be enabled on the bench').toBe(true);
}

test('Image Studio: the references are cards at once, hovering shows the preview and the name, one click pages through all', async ({ page }) => {
    const errors: string[] = [];
    page.on('pageerror', error => errors.push(error.message));

    await openStudio(page, '/app/imagine');
    await pickImageModel(page);

    await page.evaluate(`(async () => { ${data}.images = await ${files(['logo.png', 'product.png', 'pack.png'])}; })()`);

    const card = page.locator('[data-reference-hover]');
    const cards = page.locator('[data-reference-card]');
    const buttons = page.locator(cardButtons);

    // Every reference is a card at once: no click, no pile, no counter.
    await expect(cards).toHaveCount(3);
    await expect(buttons).toHaveCount(3);
    await expect(page.locator('[data-reference-cards] img')).toHaveCount(3);
    await expect(page.locator('[data-reference-cards]')).not.toContainText('+');
    const row = (await page.locator('[data-reference-cards]').boundingBox())!;
    const field = (await page.locator('form [contenteditable]').first().boundingBox())!;
    expect(row.y + row.height, 'the cards sit above the prompt').toBeLessThanOrEqual(field.y);
    const size = (await cards.first().boundingBox())!;
    expect(size.width).toBeGreaterThanOrEqual(60);
    expect(size.height).toBeGreaterThanOrEqual(60);

    await buttons.nth(1).hover();
    await expect(card).toBeVisible();
    await expect(card).toContainText('product.png');
    const box = await card.locator('img').boundingBox();
    expect(box?.width ?? 0).toBeGreaterThanOrEqual(200);

    await page.keyboard.press('Escape');
    await expect(card).toHaveCount(0);

    // One click, on a card as drawn: the viewer opens on the first, the arrows go through the set.
    await buttons.nth(0).click();
    const viewer = page.locator('x-preview .title');
    await expect(viewer).toHaveText('logo.png');
    await page.keyboard.press('ArrowRight');
    await expect(viewer).toHaveText('product.png');
    await page.keyboard.press('ArrowRight');
    await expect(viewer).toHaveText('pack.png');
    await page.keyboard.press('Escape');

    // The « × » of the middle card removes that reference only.
    await cards.nth(1).hover();
    await cards.nth(1).locator('[data-reference-remove]').click();
    await expect(cards).toHaveCount(2);
    expect(await page.evaluate(`${data}.images.map(file => file.name)`)).toEqual(['logo.png', 'pack.png']);

    expect(errors).toEqual([]);
});

const shotsDir = process.env.AVATAWORK_E2E_SHOTS_DIR;
const sizes = [{ name: 'desktop', width: 1280, height: 800 }, { name: 'phone', width: 390, height: 844 }];

for (const studioName of ['image', 'video']) {
    for (const size of sizes) {
        test(`${studioName} studio, ${size.name}: the bar with 3 and with 9 references keeps the prompt in view`, async ({ page }) => {
            const errors: string[] = [];
            page.on('pageerror', error => errors.push(error.message));
            await page.setViewportSize({ width: size.width, height: size.height });

            if (studioName === 'image') {
                await openStudio(page, '/app/imagine');
                await pickImageModel(page);
            } else {
                await openStudio(page, '/app/video');
                await pickSeedance(page);
            }

            for (const count of [3, 9]) {
                const names = Array.from({ length: count }, (_, index) => `ref-${index + 1}.png`);
                if (studioName === 'image') {
                    await page.evaluate(`(async () => { ${data}.images = await ${files(names)}; })()`);
                } else {
                    // One of them is a clip, so the video mark shows beside the pictures.
                    await page.evaluate(`(async () => {
                        const pictures = await ${files(names.slice(1))};
                        ${data}.frameItems = pictures.map(file => ({ source: 'file', file }));
                        ${data}.media = { reference_videos: [new File(['v'], 'clip.mp4', { type: 'video/mp4' })] };
                    })()`);
                }

                const cards = page.locator('[data-reference-card]');
                await expect(cards).toHaveCount(count);
                await page.waitForTimeout(300);

                // The prompt is still on screen, nothing pushes the page sideways, the row keeps one line of cards.
                const field = (await page.locator('form [contenteditable]').first().boundingBox())!;
                expect(field.y + field.height, 'the prompt is inside the window').toBeLessThanOrEqual(size.height);
                expect(await page.evaluate('document.documentElement.scrollWidth <= window.innerWidth')).toBe(true);
                const first = (await cards.first().boundingBox())!;
                const last = (await cards.last().boundingBox())!;
                expect(last.y, 'one row of cards').toBeLessThanOrEqual(first.y + 1);

                if (shotsDir) {
                    await page.locator('form', { has: page.locator('[contenteditable]') }).first().screenshot({ path: `${shotsDir}/${studioName}-${size.name}-${count}.png` });
                }
            }

            expect(errors).toEqual([]);
        });
    }
}
