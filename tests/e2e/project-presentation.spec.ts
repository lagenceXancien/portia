import { expect, test, type Page } from '@playwright/test';

const api = async (page: Page, baseURL: string | undefined, method: 'post' | 'put', url: string, data: object) => {
  const csrf = decodeURIComponent((await page.context().cookies()).find(c => c.name === 'csrf')?.value ?? '');
  const response = await page.request[method](url, { headers: { Origin: baseURL ?? '', 'X-CSRF-Token': csrf }, data });
  expect(response.ok(), await response.text()).toBe(true);
  return response.json();
};

// Présentation de projet (Yves, 22/11): « Créer → Présentation », a goal, and the presentation is in the project.
test('A project is presented from « Créer », and the presentation shows among its creations', async ({ page, baseURL }) => {
  const errors: string[] = [];
  page.on('pageerror', (error) => errors.push(error.message));

  await page.goto('/app/work-folders');
  await api(page, baseURL, 'put', '/api/account', { language: 'fr-FR' });
  const stamp = Date.now();
  const project = await api(page, baseURL, 'post', '/api/work-folders', { name: `Promo présentée ${stamp}`, type: 'project' });

  await page.goto(`/app/work-folders/${project.id}`);
  // The menu opens once Alpine holds the page (20/12): click again until its entry shows, as the other tests do.
  const entry = page.getByRole('menuitem', { name: 'Présentation' });
  await expect(async () => {
    if (!(await entry.isVisible())) await page.getByTestId('project-create').getByRole('button', { name: 'Créer' }).click();
    await expect(entry).toBeVisible({ timeout: 2_000 });
  }).toPass({ timeout: 30_000 });
  await entry.click();
  await expect(page.getByTestId('presentation-start')).toBeVisible();
  await expect(page.getByRole('heading', { name: 'Nouvelle présentation' })).toBeVisible();
  for (const goal of ['update', 'showcase', 'proposal', 'blank']) {
    await expect(page.getByTestId(`presentation-goal-${goal}`)).toBeVisible();
  }
  await page.screenshot({ path: 'test-results/project-presentation/1-choisir-le-but.png' });

  // A blank page asks nothing of the AI: the presentation opens at once, titled after the project.
  await page.getByTestId('presentation-goal-blank').click();
  await page.waitForURL(/\/app\/presentations\/[0-9a-f-]{36}$/);
  await expect(page.getByText(new RegExp(`Pr[eé]sentation · Promo présentée ${stamp}`)).first()).toBeVisible();
  await page.screenshot({ path: 'test-results/project-presentation/2-presentation.png' });

  // Back in the project, it is one of its creations, and opens again.
  await page.goto(`/app/work-folders/${project.id}`);
  const card = page.getByText(new RegExp(`Pr[eé]sentation · Promo présentée ${stamp}`)).first();
  await expect(card).toBeVisible();
  await card.click();
  await page.waitForURL(/\/app\/presentations\/[0-9a-f-]{36}$/);

  // Only these goals are known.
  const csrf = decodeURIComponent((await page.context().cookies()).find(c => c.name === 'csrf')?.value ?? '');
  const refused = await page.request.post(`/api/work-folders/${project.id}/presentations`, {
    headers: { Origin: baseURL ?? '', 'X-CSRF-Token': csrf }, data: { goal: 'pitch' },
  });
  expect(refused.status()).toBe(400);
  expect(errors).toEqual([]);
});
