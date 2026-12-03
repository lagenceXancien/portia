import { expect, test } from '@playwright/test';

/**
 * #450: the references of the composer are cards over the prompt, each drawn at
 * once with no pile to unfold. Hovering one shows it enlarged with its name; a
 * single click opens the viewer on the whole set, the arrows page through it;
 * the round « × » removes one. Nothing is generated.
 *
 * Owner's decisions of 29/11: a fade at the edge of the row says that cards are
 * hidden beyond it, and a held reference reads « Not sent » on its card and
 * gives its reason in the viewer, so a touch screen needs no hover.
 *
 * AVATAWORK_E2E_SHOTS_DIR, when set, receives the screenshots of the bar with 3
 * and with 9 references (Image and Video, desktop and phone), of a held card
 * and of the viewer opened on it.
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

                // A fade only where cards are hidden: none when all fit, at the end when the row overflows.
                const row = page.locator('[data-reference-cards]');
                const startFade = page.locator('[data-reference-fade="start"]');
                const endFade = page.locator('[data-reference-fade="end"]');
                const overflows = await row.evaluate(el => el.scrollWidth > el.clientWidth + 1);
                if (size.name === 'phone' && count === 9) {
                    expect(overflows, 'nine cards do not fit in 390 px').toBe(true);
                }
                if (count === 3) {
                    expect(overflows, 'three cards fit').toBe(false);
                }
                await expect(startFade).toBeHidden();
                await (overflows ? expect(endFade).toBeVisible() : expect(endFade).toBeHidden());

                const form = page.locator('form', { has: page.locator('[contenteditable]') }).first();
                if (shotsDir) {
                    await form.screenshot({ path: `${shotsDir}/${studioName}-${size.name}-${count}.png` });
                }

                if (overflows) {
                    // The fade is at the row's edge, over the cards' height, and a click goes through it to the card under it.
                    const rowBox = (await row.boundingBox())!;
                    const fadeBox = (await endFade.boundingBox())!;
                    expect(Math.abs(fadeBox.x + fadeBox.width - (rowBox.x + rowBox.width))).toBeLessThanOrEqual(1);
                    expect(fadeBox.width).toBeGreaterThanOrEqual(16);
                    expect(fadeBox.height).toBeGreaterThanOrEqual(60);
                    const under = await page.evaluate(([x, y]) => !!document.elementFromPoint(x, y)?.closest('[data-reference-fade]'), [fadeBox.x + fadeBox.width / 2, fadeBox.y + fadeBox.height / 2]);
                    expect(under, 'the fade does not take the pointer').toBe(false);

                    // Scrolled to the end: nothing more that way, and the start now hides cards.
                    await row.evaluate(el => { el.scrollLeft = el.scrollWidth; });
                    await expect(endFade).toBeHidden();
                    await expect(startFade).toBeVisible();
                    // The last card is whole, and its « × » is the top element where it is drawn.
                    const remove = cards.last().locator('[data-reference-remove]');
                    const removeBox = (await remove.boundingBox())!;
                    expect(await page.evaluate(([x, y]) => !!document.elementFromPoint(x, y)?.closest('[data-reference-remove]'), [removeBox.x + removeBox.width / 2, removeBox.y + removeBox.height / 2])).toBe(true);
                    if (shotsDir) {
                        await form.screenshot({ path: `${shotsDir}/${studioName}-${size.name}-${count}-scrolled-end.png` });
                    }

                    // Half way: both.
                    await row.evaluate(el => { el.scrollLeft = Math.round((el.scrollWidth - el.clientWidth) / 2); });
                    await expect(startFade).toBeVisible();
                    await expect(endFade).toBeVisible();
                    if (shotsDir) {
                        await form.screenshot({ path: `${shotsDir}/${studioName}-${size.name}-${count}-scrolled-middle.png` });
                    }

                    // A wider window where all fit takes the fades away; back to the size, back to the fade.
                    await page.setViewportSize({ width: 1600, height: size.height });
                    if (await row.evaluate(el => el.scrollWidth <= el.clientWidth + 1)) {
                        await expect(startFade).toBeHidden();
                        await expect(endFade).toBeHidden();
                    }
                    await page.setViewportSize({ width: size.width, height: size.height });
                    await row.evaluate(el => { el.scrollLeft = 0; });
                    await expect(endFade).toBeVisible();
                    await expect(startFade).toBeHidden();
                }
            }

            expect(errors).toEqual([]);
        });
    }
}

// A touch screen has no hover, and a tap opens the viewer: the held state and its reason must be readable there.
test.describe('on a touch screen', () => {
    test.use({ hasTouch: true, viewport: { width: 390, height: 844 } });

    for (const studioName of ['image', 'video']) {
        test(`${studioName} studio, touch: a held card reads « Not sent », a tap opens the viewer with the reason`, async ({ page }) => {
            const errors: string[] = [];
            page.on('pageerror', error => errors.push(error.message));

            if (studioName === 'image') {
                await openStudio(page, '/app/imagine');
                await pickImageModel(page);
                // One more than the model takes: the last is held.
                const limit = await page.evaluate(`${data}.referenceLimits().images`) as number;
                const names = Array.from({ length: limit + 1 }, (_, index) => `ref-${index + 1}.png`);
                await page.evaluate(`(async () => { ${data}.images = await ${files(names)}; })()`);
            } else {
                await openStudio(page, '/app/video');
                await pickSeedance(page);
                const names = Array.from({ length: 12 }, (_, index) => `ref-${index + 1}.png`);
                await page.evaluate(`(async () => {
                    const pictures = await ${files(names)};
                    ${data}.frameItems = pictures.map(file => ({ source: 'file', file }));
                })()`);
            }

            const held = page.locator('[data-reference-card].border-alert');
            await expect(held.first(), 'a reference past the limit is held').toBeAttached();
            const heldCount = await held.count();
            const target = held.last();
            await target.scrollIntoViewIfNeeded();

            // The words are written on the card, in view, inside its frame.
            const words = target.locator('[data-reference-held]');
            await expect(words).toBeVisible();
            await expect(words).toHaveText(/^(Non envoyée|Not sent)$/);
            const cardBox = (await target.boundingBox())!;
            const wordsBox = (await words.boundingBox())!;
            expect(wordsBox.x).toBeGreaterThanOrEqual(cardBox.x);
            expect(wordsBox.x + wordsBox.width).toBeLessThanOrEqual(cardBox.x + cardBox.width + 0.5);
            expect(await words.evaluate(el => el.scrollWidth <= el.clientWidth), 'the words are not cut').toBe(true);
            // A card that is sent has none.
            await expect(page.locator('[data-reference-card]:not(.border-alert) [data-reference-held]')).toHaveCount(0);
            await expect(page.locator('[data-reference-held]')).toHaveCount(heldCount);

            const form = page.locator('form', { has: page.locator('[contenteditable]') }).first();
            if (shotsDir) {
                await form.screenshot({ path: `${shotsDir}/${studioName}-phone-held-card.png` });
            }

            // No hover here: the tap, on the words themselves, opens the viewer, and the reason is with the picture.
            const reason = await page.evaluate(`(() => {
                const studio = ${data};
                const entry = studio.referenceItems().filter(found => found.item.held).at(-1);
                return studio.referenceHeldReason(entry.slot);
            })()`) as string;
            expect(reason.length).toBeGreaterThan(20);
            await page.touchscreen.tap(wordsBox.x + wordsBox.width / 2, wordsBox.y + wordsBox.height / 2);

            const viewer = page.locator('x-preview.open');
            await expect(viewer).toBeVisible();
            await expect(page.locator('[data-reference-hover]')).toHaveCount(0);
            const note = viewer.locator('.note');
            await expect(note).toBeVisible();
            await expect(note).toHaveText(reason);
            // The picture, its title, the reason and the actions all fit in the window.
            const noteBox = (await note.boundingBox())!;
            expect(noteBox.x).toBeGreaterThanOrEqual(0);
            expect(noteBox.x + noteBox.width).toBeLessThanOrEqual(390);
            const metaBox = (await viewer.locator('.meta').boundingBox())!;
            expect(metaBox.y + metaBox.height).toBeLessThanOrEqual(844);
            const pictureBox = (await viewer.locator('.media img').boundingBox())!;
            expect(pictureBox.y).toBeGreaterThanOrEqual(0);
            expect(pictureBox.y + pictureBox.height).toBeLessThanOrEqual(noteBox.y);
            if (shotsDir) {
                await page.screenshot({ path: `${shotsDir}/${studioName}-phone-viewer-held.png` });
            }

            // The next one (the set wraps to the first, which is sent) has no reason; back, it returns.
            await viewer.locator('.next').tap();
            await expect(note).toBeHidden();
            await expect(note).toHaveText('');
            await viewer.locator('.prev').tap();
            await expect(note).toBeVisible();
            await expect(note).toHaveText(reason);

            expect(errors).toEqual([]);
        });
    }
});

/** The bench user's language, through the account API (the way the page picks its locale: the user's language first). */
async function setLanguage(page, language: string) {
    const csrf = decodeURIComponent((await page.context().cookies()).find(cookie => cookie.name === 'csrf')?.value ?? '');
    const response = await page.request.post('/api/account', {
        headers: { Origin: process.env.AVATAWORK_E2E_BASE_URL ?? '', 'X-CSRF-Token': csrf },
        data: { language },
    });
    expect(response.status(), `the account takes the language ${language}`).toBe(200);
}

// 30/11: « Non envoyée » is wider than the card's 62 px band, which cut it. The
// band takes a second line when its words need it and keeps one when they fit.
test('image studio: a held card shows its words whole, one line in English, two in French, desktop and 390 px', async ({ page }) => {
    const errors: string[] = [];
    page.on('pageerror', error => errors.push(error.message));

    const account = await page.request.get('/api/account');
    expect(account.status()).toBe(200);
    const original = (await account.json()).language;
    const restore = typeof original === 'string' ? original : (original?.value ?? 'en-US');

    const measure = async (size: { name: string, width: number, height: number }, language: string) => {
        await page.setViewportSize({ width: size.width, height: size.height });
        await openStudio(page, '/app/imagine');
        await pickImageModel(page);
        // One more than the model takes: the last is held.
        const limit = await page.evaluate(`${data}.referenceLimits().images`) as number;
        const names = Array.from({ length: limit + 1 }, (_, index) => `ref-${index + 1}.png`);
        await page.evaluate(`(async () => { ${data}.images = await ${files(names)}; })()`);

        const target = page.locator('[data-reference-card].border-alert').last();
        await target.scrollIntoViewIfNeeded();
        const words = target.locator('[data-reference-held]');
        await expect(words).toBeVisible();
        await expect(words).toHaveText(language === 'fr-FR' ? 'Non envoyée' : 'Not sent');

        const card = (await target.boundingBox())!;
        const box = (await words.boundingBox())!;
        const fit = await words.evaluate(el => ({
            wide: el.scrollWidth <= el.clientWidth,
            tall: el.scrollHeight <= el.clientHeight,
            lines: Math.round((el.clientHeight - parseFloat(getComputedStyle(el).paddingTop) - parseFloat(getComputedStyle(el).paddingBottom)) / parseFloat(getComputedStyle(el).lineHeight)),
        }));
        expect(fit.wide, `${language} ${size.name}: no word runs past the band`).toBe(true);
        expect(fit.tall, `${language} ${size.name}: no line is cut below`).toBe(true);
        expect(fit.lines, `${language} ${size.name}: lines on the band`).toBe(language === 'fr-FR' ? 2 : 1);
        // The card keeps its 64 px, and the band is inside it.
        expect(Math.round(card.height)).toBe(64);
        expect(box.x).toBeGreaterThanOrEqual(card.x - 0.5);
        expect(box.y).toBeGreaterThanOrEqual(card.y - 0.5);
        expect(box.x + box.width).toBeLessThanOrEqual(card.x + card.width + 0.5);
        expect(box.y + box.height).toBeLessThanOrEqual(card.y + card.height + 0.5);
        // The « × » keeps clear of it.
        await target.hover();
        const remove = (await target.locator('[data-reference-remove]').boundingBox())!;
        expect(remove.y + remove.height, 'the « × » is above the band').toBeLessThanOrEqual(box.y);

        if (shotsDir) {
            const form = page.locator('form', { has: page.locator('[contenteditable]') }).first();
            await form.screenshot({ path: `${shotsDir}/held-card-${language}-${size.name}.png` });
        }
    };

    try {
        for (const language of ['en-US', 'fr-FR']) {
            await setLanguage(page, language);
            for (const size of sizes) {
                await measure(size, language);
            }
        }
    } finally {
        await setLanguage(page, restore);
    }

    expect(errors).toEqual([]);
});
