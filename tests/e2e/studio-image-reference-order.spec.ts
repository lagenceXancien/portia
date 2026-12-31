import { expect, test } from '@playwright/test';

/**
 * Image Studio, #447: one list of references, Library images and files mixed.
 *
 * Nano Banana Pro, four images. A file, then an image of the Library, then a
 * file: the cards show them in that order and the request says it
 * (`reference_order[]`). A file dropped on the Library image's card takes its
 * place: three files in the order shown, and no order is needed any more.
 *
 * The Library list and the generation endpoint answer from here: no provider is
 * called and nothing is read from the bench's Library.
 */
const data = `Alpine.$data(document.querySelector('form [contenteditable]').closest('[x-data]'))`;
const MODEL = 'fal-ai/nano-banana-pro';
const PIXEL_BASE64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8DwHwAFBQIAX8jx0gAAAABJRU5ErkJggg==';
const PIXEL = Buffer.from(PIXEL_BASE64, 'base64');
const PICK = '11111111-1111-4111-8111-111111111111';

type Sent = Array<[string, string]>;

/** The reference fields of a multipart request, in the order they were written; a file by its name. */
function referenceFields(body: string): Sent {
    const parts = [...body.matchAll(/name="([^"]+)"(?:; filename="([^"]*)")?\r\n(?:[^\r]+\r\n)*\r\n([^\r]*)/g)];

    return parts
        .filter(part => /^(images\[\]|media_.+\[\]|source_image_ids\[\]|source_image_targets\[\]|reference_order(\[\])?)$/.test(part[1]))
        .map(part => [part[1], part[2] ?? part[3]] as [string, string]);
}

test('Nano Banana Pro: a file, a Library image, a file leave in the order shown; a file dropped on the Library image takes its place', async ({ page }) => {
    const errors: string[] = [];
    page.on('pageerror', error => errors.push(error.message));

    await page.route(/\/api\/library\/images(\?.*)?$/, route => route.fulfill({
        status: 200,
        contentType: 'application/json',
        body: JSON.stringify({
            object: 'list',
            data: [{
                id: PICK, object: 'image', state: 3, title: 'From the Library', params: {},
                output_file: { id: '22222222-2222-4222-8222-222222222222', url: `data:image/png;base64,${PIXEL_BASE64}`, width: 1, height: 1 },
                output_files: [], created_at: new Date().toISOString(),
            }],
        }),
    }));

    const sent: Sent[] = [];
    await page.route('**/api/ai/images', async route => {
        sent.push(referenceFields((route.request().postDataBuffer() || Buffer.alloc(0)).toString('latin1')));
        await route.fulfill({
            status: 200,
            contentType: 'application/json',
            body: JSON.stringify({
                id: `00000000-0000-4000-8000-${String(sent.length).padStart(12, '0')}`, object: 'image', state: 1,
                params: {}, output_file: null, output_files: [], created_at: new Date().toISOString(),
            }),
        });
    });

    await page.goto('/app/imagine', { waitUntil: 'domcontentloaded' });
    await expect(page.locator('form [contenteditable]').first()).toBeVisible({ timeout: 20_000 });
    await page.waitForTimeout(800);

    const selected = await page.evaluate(`(() => {
        const studio = ${data};
        const adapter = studio.adapters.find(item => item.model.key === ${JSON.stringify(MODEL)});
        if (!adapter) { return false; }
        studio.selectModel(adapter.model.key);
        return true;
    })()`);
    expect(selected, 'Nano Banana Pro must be enabled on the bench').toBe(true);
    await expect.poll(() => page.evaluate(`${data}.referenceSlots().map(slot => [slot.key, slot.limit, slot.supportsLibrary])`))
        .toEqual([['images', 4, true]]);

    const field = page.locator('input[type="file"][id="reference-input-images"]');
    const cards = page.locator('form [data-reference-card]');
    const names = () => page.evaluate(`${data}.referenceItems().map(entry => entry.item.name)`) as Promise<string[]>;

    // A file, an image of the Library, a file.
    await field.setInputFiles([{ name: 'a.png', mimeType: 'image/png', buffer: PIXEL }]);
    await expect(cards).toHaveCount(1);

    await page.evaluate(`${data}.openReferenceLibrary(${data}.referenceSlots()[0])`);
    const picker = page.locator('modal-element[name="reference-library"]');
    await picker.getByRole('option').first().click();
    await picker.locator('button[type="submit"]').click();
    await expect(cards).toHaveCount(2);

    await field.setInputFiles([{ name: 'b.png', mimeType: 'image/png', buffer: PIXEL }]);
    await expect(cards).toHaveCount(3);

    expect(await names()).toEqual(['a.png', 'From the Library', 'b.png']);
    // On the page itself: the Library image is the card in the middle.
    await expect(cards.nth(1).locator('img')).toHaveAttribute('src', /^data:image\/png/);
    await expect(cards.nth(0).locator('img')).toHaveAttribute('src', /^blob:/);
    await expect(cards.nth(2).locator('img')).toHaveAttribute('src', /^blob:/);

    const editor = page.locator('form [contenteditable]').first();
    await editor.click();
    await page.keyboard.type('A bottle on black sand');
    await expect.poll(() => page.evaluate(`${data}.prompt`)).toBe('A bottle on black sand');

    await page.evaluate(`${data}.submit(document.querySelector('form'))`);
    await expect.poll(() => sent.length).toBe(1);
    expect(sent[0]).toEqual([
        ['images[]', 'a.png'],
        ['source_image_ids[]', PICK],
        ['source_image_targets[]', 'images'],
        ['images[]', 'b.png'],
        ['reference_order[]', 'images:file:0'],
        ['reference_order[]', 'images:library:0'],
        ['reference_order[]', 'images:file:1'],
    ]);

    // A file dropped on the Library image's card: it takes its place, in the middle.
    await page.evaluate(`${data}.isProcessing = false`);
    const transfer = await page.evaluateHandle(() => {
        const dt = new DataTransfer();
        dt.items.add(new File(['n'], 'new.png', { type: 'image/png' }));
        return dt;
    });
    await cards.nth(1).locator('img').dispatchEvent('drop', { dataTransfer: transfer });
    await expect.poll(names).toEqual(['a.png', 'new.png', 'b.png']);
    await expect(cards).toHaveCount(3);
    await expect(cards.nth(1).locator('img')).toHaveAttribute('src', /^blob:/);

    await page.evaluate(`${data}.submit(document.querySelector('form'))`);
    await expect.poll(() => sent.length).toBe(2);
    expect(sent[1]).toEqual([
        ['images[]', 'a.png'],
        ['images[]', 'new.png'],
        ['images[]', 'b.png'],
    ]);
    expect(errors).toEqual([]);
});
