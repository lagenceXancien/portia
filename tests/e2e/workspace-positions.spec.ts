import { expect, test, type Page } from '@playwright/test';

const setLanguage = async (page: Page, baseURL: string | undefined, language: string) => {
  const csrf = decodeURIComponent((await page.context().cookies()).find(c => c.name === 'csrf')?.value ?? '');
  const response = await page.request.put('/api/account', {
    headers: { Origin: baseURL ?? '', 'X-CSRF-Token': csrf },
    data: { language },
  });
  expect(response.ok()).toBe(true);
};

// Trou n°3 : le propriétaire nomme les postes, en donne un à chaque membre et ouvre chaque Agent.
test('The owner names a position, gives it to a member and opens an Agent to it', async ({ page, baseURL }) => {
  const errors: string[] = [];
  page.on('pageerror', (error) => errors.push(error.message));
  page.on('console', (message) => { if (message.type() === 'error') errors.push(message.text()); });

  await page.goto('/app/workspace');
  await setLanguage(page, baseURL, 'fr-FR');
  await page.reload();

  const positions = page.locator('section', { has: page.getByRole('heading', { name: 'Postes', exact: true }) });
  await expect(positions).toBeVisible();
  await expect(positions.getByText('Aucun poste pour l’instant.')).toBeVisible();

  await positions.getByRole('button', { name: 'Ajouter un poste' }).click();
  await positions.getByLabel('Nom du poste').fill('Média planneur');
  await positions.getByLabel('Description').fill('Achète les espaces publicitaires des clients.');
  const saved = page.waitForResponse((r) => r.url().endsWith('/api/missions/agent-access') && r.request().method() === 'POST');
  await positions.getByRole('button', { name: 'Ajouter', exact: true }).click();
  expect((await saved).ok()).toBe(true);
  await expect(positions.getByText('Média planneur')).toBeVisible();
  await expect(positions.getByText('Achète les espaces publicitaires des clients.')).toBeVisible();

  // The member's position, chosen in the team list.
  const memberRow = page.locator('li', { hasText: 'member Validation' });
  const assigned = page.waitForResponse((r) => r.url().endsWith('/api/missions/agent-access') && r.request().method() === 'POST');
  await memberRow.locator('select').selectOption({ label: 'Média planneur' });
  const body = await (await assigned).json();
  expect(Object.values(body.members)).toEqual([body.positions[0].id]);
  await expect(positions.getByText('1 membre(s)')).toBeVisible();

  const agents = page.locator('section', { has: page.getByRole('heading', { name: 'Agents', exact: true }) });
  await expect(agents).toBeVisible();
  const firstAgent = agents.locator('li').first();
  if (await firstAgent.count()) {
    await expect(firstAgent.getByText('Caché pour tous les membres')).toBeVisible();
    await firstAgent.getByRole('button', { name: 'Choisir qui' }).click();
    await firstAgent.getByLabel('Média planneur').check();
    await expect(firstAgent.getByText('Ouvert à : Média planneur')).toBeVisible();
  }
  await page.screenshot({ path: 'test-results/workspace-positions/workspace.png', fullPage: true });

  // Reloaded, the page shows what was saved.
  await page.reload();
  await expect(positions.getByText('Média planneur')).toBeVisible();
  await expect(memberRow.locator('select')).toHaveValue(body.positions[0].id);
  expect(errors).toEqual([]);
});
