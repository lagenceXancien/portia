import { expect, test } from '@playwright/test';

/**
 * Video Studio, #442: with Seedance 2.5 a reference video is cited @video1.
 * The tag is styled in the prompt, the thumbnail reads "@Video1", and the
 * request carries the video and the prompt.
 *
 * The generation endpoint answers from here: the bench calls no provider, and
 * the server-side rewrite (@video1 -> @Video1, video_urls) is covered by
 * FalAiPayloadBuilderTest.
 */
const data = `Alpine.$data(document.querySelector('form [contenteditable]').closest('[x-data]'))`;

test('Seedance 2.5: @video1 is a tag, the thumbnail reads @Video1, the request has both', async ({ page }) => {
    const errors: string[] = [];
    page.on('pageerror', error => errors.push(error.message));

    let sent: string | null = null;
    await page.route('**/api/ai/videos', async route => {
        sent = route.request().postData() || '';
        await route.fulfill({
            status: 200,
            contentType: 'application/json',
            body: JSON.stringify({
                id: '00000000-0000-4000-8000-000000000001', object: 'video', state: 1,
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
        studio.workflow = 'all';
        studio.selectModel(adapter.model.key);
        return true;
    })()`);
    expect(selected, 'Seedance 2.5 must be enabled on the bench').toBe(true);

    await page.evaluate(`(() => {
        const studio = ${data};
        studio.media = { reference_videos: [new File(['v'], 'dance.mp4', { type: 'video/mp4' })] };
    })()`);

    await expect.poll(() => page.evaluate(`${data}.tagPattern()`)).toContain('video');
    // The options pane is collapsed here, so its thumbnail label is in the page but not shown.
    await expect(page.getByText('@Video1', { exact: true }).first()).toHaveText('@Video1');

    const editor = page.locator('form [contenteditable]').first();
    await editor.click();
    await page.keyboard.type('The pose of @video1 ');
    // The tag is styled as a tag, not left as plain text.
    await expect(editor.locator('.composer-tag').filter({ hasText: '@video1' }).first()).toBeVisible();

    await page.evaluate(`${data}.submit(document.querySelector('form'))`);
    await expect.poll(() => sent).not.toBeNull();
    expect(sent).toContain('name="media_reference_videos[]"');
    expect(sent).toContain('dance.mp4');
    expect(sent).toMatch(/@video1/i);
    expect(errors).toEqual([]);
});
