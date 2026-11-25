import { expect, test } from '@playwright/test';

/**
 * The end of a generation (recette 10/11, G6): with the permission granted and
 * the tab hidden, a finished image raises a browser notification, even with
 * the Créations tab closed, and the tab title says it is ready.
 *
 * Generation and tracking answer from here (no provider on the bench), the
 * permission is a stub, and the hidden tab is simulated.
 */
test.describe('generation notice', () => {
    test('a finished image notifies a hidden tab', async ({ page }) => {
        await page.addInitScript(() => {
            const calls: string[] = [];
            const tags: string[] = [];
            (window as any).__tags = tags;
            (window as any).__notices = calls;
            class FakeNotification {
                static permission = 'granted';
                static requestPermission = () => Promise.resolve('granted');
                onclick: null | (() => void) = null;
                constructor(title: string, options?: { tag?: string }) { calls.push(title); tags.push(options?.tag ?? ''); }
                close() {}
            }
            (window as any).Notification = FakeNotification;
            Object.defineProperty(document, 'visibilityState', { get: () => 'hidden', configurable: true });
        });

        const id = '00000000-0000-4000-8000-000000000001';
        // Every answer says the generation started a minute ago.
        const startedAt = Math.floor(Date.now() / 1000) - 65;
        await page.route('**/api/ai/images', route => route.fulfill({
            status: 200,
            contentType: 'application/json',
            body: JSON.stringify({
                id, object: 'image', state: 1, params: { prompt: 'bottle' },
                output_file: null, output_files: [], created_at: startedAt,
            }),
        }));
        // Every read says "running" until the Créations tab is closed: the
        // feed's own follow stops with it and no preview is open, so only the
        // page's watcher is left to see the end.
        let tabClosed = false;
        await page.route(`**/api/library/images/${id}`, route => route.fulfill({
            status: 200,
            contentType: 'application/json',
            body: JSON.stringify({
                id, object: 'image', state: tabClosed ? 3 : 2, params: { prompt: 'bottle' }, meta: {}, input_files: [],
                output_file: null, output_files: [], created_at: startedAt,
            }),
        }));

        await page.goto('/app/imagine', { waitUntil: 'domcontentloaded' });
        const originalTitle = await page.title();
        const box = page.locator('form [contenteditable]').first();
        await expect(box).toBeVisible({ timeout: 20_000 });
        await page.waitForTimeout(800);
        const data = `Alpine.$data(document.querySelector('form [contenteditable]').closest('[x-data]'))`;

        // Typed until the studio holds it: on a busy machine the box may still be settling.
        await expect(async () => {
            if (await page.evaluate(`${data}.prompt`) !== 'A perfume bottle on black sand') {
                await page.evaluate(`${data}.prompt = null`);
                await box.click();
                await page.keyboard.type('A perfume bottle on black sand');
            }
            expect(await page.evaluate(`${data}.prompt`)).toBe('A perfume bottle on black sand');
        }).toPass({ timeout: 20_000 });
        await page.evaluate(`Alpine.store('workspace').total_credit_count = 1000000`);
        // The box folds away once a creation opens: keep the studio's data by hand.
        await page.evaluate(`window.__studio = ${data}`);
        const studio = 'window.__studio';
        await page.locator('form button[type="submit"].size-8').click();

        await expect.poll(() => page.evaluate(`${studio}.activeTab`)).toBe('creations');
        expect(await page.evaluate(() => (window as any).__notices)).toEqual([]);

        // Open, the running creation shows the time since its start (m:ss,
        // whatever the language): over a minute, not a clock started at zero.
        const running = {
            id, object: 'image', state: 2, params: { prompt: 'bottle' }, meta: {}, input_files: [],
            output_file: null, output_files: [], created_at: startedAt,
        };
        await page.evaluate(`${studio}.select(${JSON.stringify(running)})`);
        await expect(page.locator('p.tabular-nums', { hasText: /\b[1-9]\d*:\d{2}\b/ })).toBeVisible({ timeout: 10_000 });

        // Closed again: no preview follows the item any more, only the watcher.
        await page.evaluate(`${studio}.preview = null`);
        await page.evaluate(`${studio}.closeTab()`);
        tabClosed = true;

        // The watcher polls every 10 s, whichever tab is open.
        await expect.poll(
            () => page.evaluate(() => (window as any).__notices.length),
            { timeout: 40_000 },
        ).toBe(1);
        expect(await page.evaluate(() => (window as any).__tags)).toEqual([`generation-${id}`]);
        await expect.poll(() => page.title()).not.toBe(originalTitle);
    });
});
