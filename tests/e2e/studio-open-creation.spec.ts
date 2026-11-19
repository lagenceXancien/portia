import { expect, test, type Page } from '@playwright/test';

/**
 * Recette 10/11 E1 (#437): the prompt bar stays up whatever the path between
 * the Image and the Video studio, and when a creation is open.
 *
 * Nothing is generated and the library is not needed: the creation is handed
 * to the studio directly (its own `select()`), and `/api/library/*` is
 * intercepted so no request reaches a real library. The Back to
 * `/app/video/<id>` serves the plain studio page for that address (the
 * bench has no such video), then opens the creation the way the page does.
 */
const CREATION = {
  id: 'e2e-video-1',
  title: 'Phare dans la tempête',
  state: 3,
  params: { prompt: 'a lighthouse in a storm' },
  output_file: { url: 'about:blank' },
};

const sizes = [
  { name: 'desktop', viewport: { width: 1366, height: 768 } },
  { name: 'mobile', viewport: { width: 375, height: 812 } },
];

const PROMPT = 'form [contenteditable]';

async function interceptLibrary(page: Page) {
  await page.route('**/api/library/**', route =>
    route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify(CREATION) }));
  await page.route('**/api/generation-feedback/**', route =>
    route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ feedback: null }) }));
}

async function expectBar(page: Page) {
  const prompt = page.locator(PROMPT).first();
  await expect(prompt).toBeVisible({ timeout: 20_000 });
  const box = await prompt.boundingBox();
  const viewport = page.viewportSize()!;
  expect(box).not.toBeNull();
  expect(box!.x + box!.width).toBeLessThanOrEqual(viewport.width + 1);
}

/** Open the creation in the studio on screen, as a click in Recents does. */
async function openCreation(page: Page) {
  await page.evaluate(creation => {
    const el = document.querySelector('form [contenteditable]')!.closest('[x-data]')!;
    (window as any).Alpine.$data(el).select(creation);
  }, CREATION);
  await expect(page.locator(PROMPT).first()).toBeVisible();
}

for (const size of sizes) {
  test.describe(`open creation keeps the prompt bar (${size.name})`, () => {
    test.skip(process.env.AVATAWORK_E2E_SHOWCASE !== '1', 'showcase bench only');

    test(`3 round trips Image and Video, then Back to /app/video/<id>`, async ({ page }) => {
      test.setTimeout(180_000);
      const errors: string[] = [];
      page.on('pageerror', error => errors.push(error.message));
      await page.setViewportSize(size.viewport);
      await interceptLibrary(page);

      for (let trip = 0; trip < 3; trip++) {
        await page.goto('/app/imagine', { waitUntil: 'domcontentloaded' });
        await expectBar(page);
        await openCreation(page);
        await expectBar(page);

        await page.goto('/app/video', { waitUntil: 'domcontentloaded' });
        await expectBar(page);
        await openCreation(page);
        await expect(page).toHaveURL(new RegExp(`/app/video/${CREATION.id}$`));
        await expectBar(page);
      }

      // Opened video, to Image, then Back: the video address and the bar.
      await page.route(`**/app/video/${CREATION.id}`, async route => {
        const plain = await route.fetch({ url: new URL('/app/video', page.url()).toString() });
        await route.fulfill({ response: plain });
      });
      await page.goto('/app/imagine', { waitUntil: 'domcontentloaded' });
      await expectBar(page);
      await page.goBack({ waitUntil: 'domcontentloaded' });
      await expect(page).toHaveURL(new RegExp(`/app/video/${CREATION.id}$`));
      await expectBar(page);
      await openCreation(page);
      await expectBar(page);

      expect(errors).toEqual([]);
    });
  });
}
