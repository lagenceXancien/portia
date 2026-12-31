import { expect, test } from '@playwright/test';

/**
 * Video Studio, #447 (owner's decision of 27/11: no Replace button, it is automatic).
 *
 * Seedance 2.5, eight images, the prompt cites @image3.
 *  - A file dropped on the 3rd thumbnail replaces it: the request has it in 3rd
 *    place, the 7 others have not moved, the prompt still says @image3.
 *  - The same on the composer's cards (#450): a file dropped on the 5th card
 *    replaces it, the row keeps its 8 cards and the card shows the new picture.
 *  - Removing the 3rd keeps the numbers of the others (@Image4 stays @Image4);
 *    a prompt that cites @image3 is held back while the number is free; the next
 *    file added takes @Image3 and the request has it in 3rd place.
 *
 * The generation endpoint answers from here: no provider is called.
 */
const data = `Alpine.$data(document.querySelector('form [contenteditable]').closest('[x-data]'))`;
const PROMPT = 'The dog from @image3 meets @image8';
const NAMES = ['a.png', 'b.png', 'c.png', 'd.png', 'e.png', 'f.png', 'g.png', 'h.png'];
const PIXEL = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8DwHwAFBQIAX8jx0gAAAABJRU5ErkJggg==', 'base64');

test('Seedance 2.5: a drop replaces the 3rd image, on a card too, a freed number is taken by the next one', async ({ page }) => {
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
        studio.workflow = 'video.create';
        studio.selectModel(adapter.model.key);
        return true;
    })()`);
    expect(selected, 'Seedance 2.5 must be enabled on the bench').toBe(true);

    await page.locator('input[type="file"][id="reference-input-frames"]').setInputFiles(
        NAMES.map(name => ({ name, mimeType: 'image/png', buffer: PIXEL })),
    );
    const names = () => page.evaluate(`${data}.referenceSlots().find(slot => slot.key === 'frames').items.map(item => item.name)`) as Promise<string[]>;
    const tags = () => page.evaluate(`${data}.referenceItems().map(entry => ${data}.referenceItemLabel(entry))`) as Promise<string[]>;
    await expect.poll(names).toEqual(NAMES);

    const editor = page.locator('form [contenteditable]').first();
    await editor.click();
    await page.keyboard.type(PROMPT);
    await expect.poll(() => page.evaluate(`${data}.prompt`)).toBe(PROMPT);

    // 1. A file dropped on the 3rd thumbnail of the options pane.
    await page.evaluate(`modal.open('options')`);
    const thumbs = page.locator('modal-element[name="options"] div.w-28.h-36');
    await expect(thumbs).toHaveCount(8);
    const transfer = await page.evaluateHandle(() => {
        const dt = new DataTransfer();
        dt.items.add(new File(['n'], 'new.png', { type: 'image/png' }));
        return dt;
    });
    await thumbs.nth(2).dispatchEvent('drop', { dataTransfer: transfer });
    await expect.poll(names).toEqual(['a.png', 'b.png', 'new.png', 'd.png', 'e.png', 'f.png', 'g.png', 'h.png']);
    expect((await tags())[2]).toBe('@Image3');
    await page.evaluate(`modal.close()`);

    // 1b. A file dropped on the 5th card of the composer: replaced in place, not added as a 9th.
    const cards = page.locator('form [data-reference-card]');
    await expect(cards).toHaveCount(8);
    const fifth = await cards.nth(4).elementHandle();
    const cardTransfer = await page.evaluateHandle(() => {
        const dt = new DataTransfer();
        dt.items.add(new File(['c'], 'card.png', { type: 'image/png' }));
        return dt;
    });
    // On the picture, as a pointer would land: the card around it takes the drop.
    await cards.nth(4).locator('img').dispatchEvent('drop', { dataTransfer: cardTransfer });
    await expect.poll(names).toEqual(['a.png', 'b.png', 'new.png', 'd.png', 'card.png', 'f.png', 'g.png', 'h.png']);
    await expect(cards).toHaveCount(8);
    expect(await tags()).toEqual(['@Image1', '@Image2', '@Image3', '@Image4', '@Image5', '@Image6', '@Image7', '@Image8']);
    await expect(cards.nth(4).locator('[data-reference-tag]')).toHaveText('@Image5');
    // The card is drawn again for the new file: the old element has left the page.
    expect(await fifth!.evaluate(el => el.isConnected)).toBe(false);

    await page.evaluate(`${data}.submit(document.querySelector('form'))`);
    await expect.poll(() => sent.length).toBe(1);
    expect(sent[0].frames).toEqual(['a.png', 'b.png', 'new.png', 'd.png', 'card.png', 'f.png', 'g.png', 'h.png']);
    expect(sent[0].prompt).toBe(PROMPT);

    // 2. The 3rd removed: the others keep their number, the prompt that cites @image3 is held back.
    await page.evaluate(`${data}.isProcessing = false`);
    await page.evaluate(`modal.open('options')`);
    await thumbs.nth(2).hover();
    await thumbs.nth(2).getByRole('button', { name: /Remove|Retirer|Supprimer/ }).click();
    await expect(thumbs).toHaveCount(7);
    expect(await tags()).toEqual(['@Image1', '@Image2', '@Image4', '@Image5', '@Image6', '@Image7', '@Image8']);
    await page.evaluate(`modal.close()`);

    await page.evaluate(`${data}.submit(document.querySelector('form'))`);
    await page.waitForTimeout(500);
    expect(sent.length, 'nothing is sent while @image3 is free and cited').toBe(1);

    // 3. The next file added takes @Image3.
    await page.locator('input[type="file"][id="reference-input-frames"]').setInputFiles(
        [{ name: 'again.png', mimeType: 'image/png', buffer: PIXEL }],
    );
    await expect.poll(names).toEqual(['a.png', 'b.png', 'again.png', 'd.png', 'card.png', 'f.png', 'g.png', 'h.png']);
    expect((await tags())[2]).toBe('@Image3');

    await page.evaluate(`${data}.submit(document.querySelector('form'))`);
    await expect.poll(() => sent.length).toBe(2);
    expect(sent[1].frames).toEqual(['a.png', 'b.png', 'again.png', 'd.png', 'card.png', 'f.png', 'g.png', 'h.png']);
    expect(sent[1].prompt).toBe(PROMPT);
    expect(errors).toEqual([]);
});
