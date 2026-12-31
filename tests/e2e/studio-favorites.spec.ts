import { expect, test, type Page } from '@playwright/test';

/**
 * #451: the member's own star on a creation in the Image Studio, against the
 * bench's database. Three finished images are seeded for the bench user by
 * scripts/bootstrap-release-e2e.php (none is generated): one is starred, the
 * "Favorites only" filter keeps it alone, it is still starred after a reload,
 * and unstarring it empties the filter again.
 */
const data = `Alpine.$data(document.querySelector('form [contenteditable]').closest('[x-data]'))`;

// A 1x1 picture for the seeded images, whose files do not exist: the tiles take their size from the picture.
const PICTURE = Buffer.from(
  'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==',
  'base64',
);

async function openFeed(page: Page) {
  await page.route('**/assets/e2e-favorite-*.png', route =>
    route.fulfill({ status: 200, contentType: 'image/png', body: PICTURE }));
  await page.goto('/app/imagine', { waitUntil: 'domcontentloaded', timeout: 90_000 });
  await expect(page.locator('form [contenteditable]').first()).toBeVisible({ timeout: 60_000 });
  // Before Alpine has started there is no studio to ask: try until the feed is the active tab.
  await expect(async () => {
    await page.evaluate(`${data}.selectTab('creations')`);
    await page.waitForFunction(`${data}.activeTab === 'creations'`, null, { timeout: 2_000 });
  }).toPass({ timeout: 60_000 });
  await expect(page.locator('article').filter({ hasText: 'Banc favoris C' })).toBeVisible({ timeout: 30_000 });
}

const row = (page: Page, suffix: string) => page.locator('article').filter({ hasText: `Banc favoris ${suffix}` });
const star = (page: Page, suffix: string) => row(page, suffix).getByTestId('creation-favorite');
const filter = (page: Page) => page.getByTestId('creations-favorites-filter');

/** The tile's star shows on hover; the click is the user's. */
async function clickStar(page: Page, suffix: string) {
  await row(page, suffix).locator('.group').first().hover();
  await star(page, suffix).click();
}

test.describe.serial('studio favorites', () => {
  test.skip(process.env.AVATAWORK_E2E_SHOWCASE !== '1', 'showcase bench only');

  test('a starred creation is kept after a reload, the filter shows only it, and unstarring empties it', async ({ page }) => {
    test.setTimeout(240_000);
    const errors: string[] = [];
    page.on('pageerror', error => errors.push(error.message));

    await page.setViewportSize({ width: 1366, height: 1000 });
    await openFeed(page);
    for (const suffix of ['A', 'B', 'C']) {
      await expect(star(page, suffix)).toHaveAttribute('aria-pressed', 'false');
    }

    // The star sends the expected request, and shows at once.
    const put = page.waitForRequest(request =>
      request.method() === 'PUT' && /\/api\/library\/images\/[0-9a-f-]{36}\/favorite$/.test(request.url()));
    const answer = page.waitForResponse(response =>
      response.request().method() === 'PUT' && response.url().endsWith('/favorite'));
    await clickStar(page, 'C');
    await put;
    expect((await answer).status()).toBe(200);
    expect((await (await answer).json()).is_favorite).toBe(true);
    await expect(star(page, 'C')).toHaveAttribute('aria-pressed', 'true');
    await expect(star(page, 'B')).toHaveAttribute('aria-pressed', 'false');
    await page.screenshot({ path: 'test-results/studio-favorites/01-starred.png' });

    // The filter keeps the starred creation alone.
    await expect(filter(page)).toHaveAttribute('aria-pressed', 'false');
    await filter(page).click();
    await expect(filter(page)).toHaveAttribute('aria-pressed', 'true');
    await expect(page.locator('article')).toHaveCount(1);
    await expect(row(page, 'C')).toBeVisible();

    // Reloaded: still starred, unfiltered, and the filter still lists it alone.
    await openFeed(page);
    await expect(star(page, 'C')).toHaveAttribute('aria-pressed', 'true');
    await expect(star(page, 'B')).toHaveAttribute('aria-pressed', 'false');
    await filter(page).click();
    await expect(page.locator('article')).toHaveCount(1);
    await expect(row(page, 'C')).toBeVisible();

    // Unstarred from the filtered feed: it leaves it, and stays unstarred after a reload.
    const remove = page.waitForRequest(request =>
      request.method() === 'DELETE' && request.url().endsWith('/favorite'));
    await clickStar(page, 'C');
    await remove;
    await expect(page.locator('article')).toHaveCount(0);
    await expect(page.getByText('Star a creation to find it here.')).toBeVisible();

    await openFeed(page);
    await expect(star(page, 'C')).toHaveAttribute('aria-pressed', 'false');
    await filter(page).click();
    await expect(page.locator('article')).toHaveCount(0);

    expect(errors).toEqual([]);
  });

  test('the creation menu and the open creation carry the star too', async ({ page }) => {
    test.setTimeout(240_000);
    await page.setViewportSize({ width: 1366, height: 1000 });
    await openFeed(page);

    // The menu entry.
    await row(page, 'C').locator('.group').first().hover();
    await row(page, 'C').getByRole('button', { name: 'Options' }).click();
    const answer = page.waitForResponse(response =>
      response.request().method() === 'PUT' && response.url().endsWith('/favorite'));
    await page.getByTestId('creation-menu-favorite').click();
    await expect(star(page, 'C')).toHaveAttribute('aria-pressed', 'true');

    // The head bar's star on the opened creation, the same value.
    await row(page, 'C').getByRole('button', { name: 'Banc favoris C' }).first().click();
    const head = page.getByTestId('creation-favorite-head');
    await expect(head).toHaveAttribute('aria-pressed', 'true');
    // A second click waits for the first one's answer, which the bench can be slow to give.
    await answer;
    await expect.poll(() => page.evaluate(`Object.keys(${data}._favoritesPending).length`)).toBe(0);
    await head.click();
    await expect(head).toHaveAttribute('aria-pressed', 'false');

    // Written once for every copy: the server agrees with the head bar after a reload.
    await openFeed(page);
    await expect(star(page, 'C')).toHaveAttribute('aria-pressed', 'false');
  });
});
