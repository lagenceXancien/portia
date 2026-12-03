import { expect, test } from '@playwright/test';

/**
 * Video Studio, #447 (owner's decisions of 30/11): the references are put in
 * order on the composer's cards, and the prompt's tags follow their picture.
 *
 * Seedance 2.5, eight images, the prompt cites @image5, @image2 and @image8.
 *  - The 5th card dragged with the pointer onto the 2nd takes its place: the
 *    three in between shift by one, the prompt is rewritten in the field.
 *  - With the keyboard: Tab onto a card shows its arrows, Enter on « Move
 *    forward » steps it one place, the focus stays on that card's arrow.
 *  - A file dropped on a card still replaces it, and moves nothing.
 *  - After the drag the field has forgotten its undo history: Ctrl+Z does not
 *    bring the old numbers back under the new order; what is typed after the
 *    move is still undone. The caret is where it was left, not at the start.
 *  - The request has the files in the order of the cards and the rewritten prompt.
 *
 * The generation endpoint answers from here: no provider is called.
 */
const data = `Alpine.$data(document.querySelector('form [contenteditable]').closest('[x-data]'))`;
const PROMPT = 'The dog from @image5 meets @image2 under @image8';
const NAMES = ['a.png', 'b.png', 'c.png', 'd.png', 'e.png', 'f.png', 'g.png', 'h.png'];
const PIXEL = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8DwHwAFBQIAX8jx0gAAAABJRU5ErkJggg==', 'base64');
const shots = process.env.AVATAWORK_E2E_REORDER_SHOTS;

test('Seedance 2.5: a card dragged onto another, then moved with the keyboard; the prompt and the request follow', async ({ page }) => {
    const errors: string[] = [];
    page.on('pageerror', error => errors.push(error.message));

    const sent: Array<{ frames: string[]; prompt: string | null }> = [];
    await page.route('**/api/ai/videos', async route => {
        const body = (route.request().postDataBuffer() || Buffer.alloc(0)).toString('latin1');
        sent.push({
            frames: [...body.matchAll(/name="frames\[\]"; filename="([^"]*)"/g)].map(match => match[1]),
            prompt: body.match(/name="prompt"\r\n\r\n([^\r]*)/)?.[1] ?? null,
        });
        await route.fulfill({
            status: 200,
            contentType: 'application/json',
            body: JSON.stringify({
                id: `00000000-0000-4000-8000-${String(sent.length).padStart(12, '0')}`, object: 'video', state: 1,
                params: {}, output_file: null, output_files: [], created_at: new Date().toISOString(),
            }),
        });
    });

    await page.goto('/app/video', { waitUntil: 'domcontentloaded' });
    await expect(page.locator('form [contenteditable]').first()).toBeVisible({ timeout: 20_000 });
    await page.waitForTimeout(800);

    const selected = await page.evaluate(`(() => {
        const studio = ${data};
        const adapter = studio.adapters.find(item => item.model.key === 'bytedance/seedance-2.5');
        if (!adapter) { return false; }
        studio.selectModel(adapter.model.key);
        return true;
    })()`);
    expect(selected, 'Seedance 2.5 must be enabled on the bench').toBe(true);

    await page.locator('input[type="file"][id="reference-input-frames"]').setInputFiles(
        NAMES.map(name => ({ name, mimeType: 'image/png', buffer: PIXEL })),
    );
    const names = () => page.evaluate(`${data}.referenceSlots().find(slot => slot.key === 'frames').items.map(item => item.name)`) as Promise<string[]>;
    await expect.poll(names).toEqual(NAMES);

    const editor = page.locator('form [contenteditable]').first();
    await editor.click();
    await page.keyboard.type(PROMPT);
    await expect.poll(() => page.evaluate(`${data}.prompt`)).toBe(PROMPT);

    const cards = page.locator('form [data-reference-card]');
    const cardTags = () => cards.locator('[data-reference-tag]').allTextContents().then(all => all.map(text => text.trim()));
    await expect(cards).toHaveCount(8);

    // The caret is left inside the text, after « The », before the drag.
    await page.keyboard.press('Home');
    for (let step = 0; step < 3; step++) {
        await page.keyboard.press('ArrowRight');
    }

    // 1. The 5th card dragged with the pointer onto the 2nd.
    await cards.nth(4).scrollIntoViewIfNeeded();
    await cards.nth(4).dragTo(cards.nth(1));
    await expect.poll(names).toEqual(['a.png', 'e.png', 'b.png', 'c.png', 'd.png', 'f.png', 'g.png', 'h.png']);
    expect(await cardTags()).toEqual(['@Image1', '@Image2', '@Image3', '@Image4', '@Image5', '@Image6', '@Image7', '@Image8']);
    await expect.poll(() => page.evaluate(`${data}.prompt`)).toBe('The dog from @image2 meets @image3 under @image8');
    // What the user reads in the field, not only what the page holds.
    await expect(editor).toContainText('The dog from @image2 meets @image3 under @image8');
    await expect(cards).toHaveCount(8);
    expect(await page.evaluate(`${data}.referenceDrag`), 'the drag is over').toBeNull();
    if (shots) {
        await page.screenshot({ path: `${shots}/1-after-drag.png` });
    }

    // 1b. Back in the field, the way a click beside the text gets there: the
    // caret is where it was left, and what is typed now goes there.
    const MOVED = 'The dog from @image2 meets @image3 under @image8';
    await page.locator('form x-composer-input').first().evaluate((field: HTMLElement) => field.focus());
    await page.waitForTimeout(400);
    await page.keyboard.type('X');
    await expect.poll(() => page.evaluate(`${data}.prompt`)).toBe(`TheX${MOVED.slice(3)}`);
    // Ctrl+Z takes back what was typed after the move...
    await page.keyboard.press('Control+z');
    await expect.poll(() => page.evaluate(`${data}.prompt`)).toBe(MOVED);
    await expect(editor).toHaveText(MOVED);
    // ...and goes no further: the old numbers do not come back under the new order.
    await page.keyboard.press('Control+z');
    await page.keyboard.press('Control+z');
    await page.waitForTimeout(300);
    expect(await page.evaluate(`${data}.prompt`)).toBe(MOVED);
    await expect(editor).toHaveText(MOVED);
    expect(await names()).toEqual(['a.png', 'e.png', 'b.png', 'c.png', 'd.png', 'f.png', 'g.png', 'h.png']);

    // 2. With the keyboard: the 3rd card (b.png) one place forward.
    await cards.nth(2).locator('button').first().focus();
    await page.keyboard.press('Shift+Tab');
    await page.keyboard.press('Tab');
    const arrows = cards.nth(2).locator('[data-reference-move]');
    const shown = cards.nth(2).locator('[data-reference-moves]');
    await expect(shown, 'the arrows show once the keyboard is on the card').toHaveCSS('opacity', '1');
    await page.keyboard.press('Tab');
    // Seedance 2.5's images take a role (#443): the card's role menu comes before its arrows.
    const roleTrigger = cards.nth(2).locator('[data-reference-role-trigger]');
    if (await roleTrigger.count()) {
        await expect(roleTrigger).toBeFocused();
        await page.keyboard.press('Tab');
    }
    await expect(arrows.first()).toBeFocused();
    if (shots) {
        await page.screenshot({ path: `${shots}/2-keyboard-arrows.png` });
    }
    await page.keyboard.press('Enter');
    await expect.poll(names).toEqual(['a.png', 'b.png', 'e.png', 'c.png', 'd.png', 'f.png', 'g.png', 'h.png']);
    await expect.poll(() => page.evaluate(`${data}.prompt`)).toBe('The dog from @image3 meets @image2 under @image8');
    // The focus followed the card to its new place: the same key goes on.
    await expect(cards.nth(1).locator('[data-reference-move="-1"]')).toBeFocused();
    await page.keyboard.press('Enter');
    await expect.poll(names).toEqual(['b.png', 'a.png', 'e.png', 'c.png', 'd.png', 'f.png', 'g.png', 'h.png']);
    await expect.poll(() => page.evaluate(`${data}.prompt`)).toBe('The dog from @image3 meets @image1 under @image8');
    // At the head of the row only the way back is left.
    await expect(cards.nth(0).locator('[data-reference-move="1"]')).toBeFocused();

    // Away from the keyboard the arrows are not in the way.
    await editor.click();
    expect(await page.locator('form [data-reference-moves]').evaluateAll(all => all.map(el => getComputedStyle(el).opacity + getComputedStyle(el).pointerEvents))).toEqual(Array(8).fill('0none'));

    // 3. A file dropped on a card that can be dragged still replaces it.
    const transfer = await page.evaluateHandle(() => {
        const dt = new DataTransfer();
        dt.items.add(new File(['n'], 'new.png', { type: 'image/png' }));
        return dt;
    });
    await cards.nth(3).locator('img').dispatchEvent('drop', { dataTransfer: transfer });
    await expect.poll(names).toEqual(['b.png', 'a.png', 'e.png', 'new.png', 'd.png', 'f.png', 'g.png', 'h.png']);
    expect(await page.evaluate(`${data}.prompt`)).toBe('The dog from @image3 meets @image1 under @image8');

    await page.evaluate(`${data}.submit(document.querySelector('form'))`);
    await expect.poll(() => sent.length).toBe(1);
    expect(sent[0].frames).toEqual(['b.png', 'a.png', 'e.png', 'new.png', 'd.png', 'f.png', 'g.png', 'h.png']);
    expect(sent[0].prompt).toBe('The dog from @image3 meets @image1 under @image8');
    expect(errors).toEqual([]);
});
