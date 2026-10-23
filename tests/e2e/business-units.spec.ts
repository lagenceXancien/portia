import { expect, test, type Page } from '@playwright/test';

const setLanguage = async (page: Page, baseURL: string | undefined, language: string) => {
  const csrf = decodeURIComponent((await page.context().cookies()).find(c => c.name === 'csrf')?.value ?? '');
  const response = await page.request.put('/api/account', {
    headers: { Origin: baseURL ?? '', 'X-CSRF-Token': csrf },
    data: { language },
  });
  expect(response.ok()).toBe(true);
};

// Trou n°7 : espace → BU → clients → dossiers ; une BU n'est vue que de ses membres.
test('The owner creates a business unit, files a client in it and moves another one there', async ({ page, baseURL }) => {
  const errors: string[] = [];
  page.on('pageerror', (error) => errors.push(error.message));
  await page.goto('/app/work-folders');
  await setLanguage(page, baseURL, 'fr-FR');
  await page.reload();
  const form = page.locator('form', { has: page.locator('#work-folder-name') });
  const create = async (type: string, name: string, unit?: string) => {
    await page.getByRole('button', { name: 'Nouveau dossier' }).first().click();
    await form.locator(`input[name="work-folder-type"][value="${type}"]`).check({ force: true });
    await form.locator('#work-folder-name').fill(name);
    if (unit) {
      await expect(form.getByText('Dans la BU')).toBeVisible();
      await form.locator('#work-folder-unit').selectOption({ label: unit }, { force: true });
    }
    const created = page.waitForResponse((r) => r.url().endsWith('/api/work-folders') && r.request().method() === 'POST');
    await form.getByRole('button', { name: 'Créer', exact: true }).click();
    const response = await created;
    expect(response.ok()).toBe(true);
    // A client opens its own page right away: its id is read from the new address.
    const id = type === 'business_unit'
      ? (await response.json()).id
      : (await page.waitForURL(/\/app\/work-folders\/[0-9a-f-]{36}/), page.url().match(/[0-9a-f-]{36}/)![0]);
    return (await page.request.get(`/api/work-folders/${id}`)).json();
  };

  // The « BU » choice, then its members are chosen right away in « Qui a accès ».
  await page.getByRole('button', { name: 'Nouveau dossier' }).first().click();
  await expect(form.getByText('Une activité de l’agence. Seuls ses membres la voient.')).toBeVisible();
  await page.screenshot({ path: 'test-results/business-units/1-type-bu.png' });
  await page.keyboard.press('Escape');
  const unit = await create('business_unit', 'BU Enosis');
  await expect(page.getByRole('heading', { name: 'Qui a accès' })).toBeVisible();
  await page.screenshot({ path: 'test-results/business-units/2-partage-de-la-bu.png' });
  await page.keyboard.press('Escape');

  // A client created straight into the business unit.
  await page.goto('/app/work-folders');
  const acme = await create('client', 'Acme', 'BU Enosis');
  expect(acme.parent?.id).toBe(unit.id);

  // An existing client moved into the business unit: the only destinations are the top and the BU.
  await page.goto('/app/work-folders');
  const beta = await create('client', 'Beta');
  await page.goto('/app/work-folders');
  const row = page.locator('li', { hasText: 'Beta' }).first();
  await row.getByRole('button', { name: 'Actions' }).click();
  await row.getByRole('button', { name: 'Déplacer…' }).click();
  const destination = page.locator('#work-folder-move-destination, form select').filter({ has: page.locator('option', { hasText: 'BU Enosis' }) }).first();
  await expect(destination.locator('option')).toHaveText(['Tout en haut, non classé', 'BU Enosis']);
  await destination.selectOption({ label: 'BU Enosis' }, { force: true });
  const moved = page.waitForResponse((r) => r.url().endsWith(`/api/access/work_folder/${beta.id}/move`));
  await page.getByRole('button', { name: 'Déplacer', exact: true }).click();
  expect((await moved).ok()).toBe(true);
  expect((await (await page.request.get(`/api/work-folders/${beta.id}`)).json()).parent?.id).toBe(unit.id);

  // The tree: the business unit on top with its own icon, its two clients inside.
  await page.goto('/app/work-folders');
  const unitRow = page.locator('li', { hasText: 'BU Enosis' }).first();
  await unitRow.getByRole('button', { name: 'Déplier' }).first().click();
  await expect(unitRow.getByText('BU · 2 clients')).toBeVisible();
  await expect(page.locator('li', { hasText: 'Acme' }).first()).toBeVisible();
  await expect(page.locator('li', { hasText: 'Beta' }).first()).toBeVisible();
  await page.screenshot({ path: 'test-results/business-units/3-arbre.png' });

  // A business unit stays at the top: the server refuses one inside a client.
  const csrf = decodeURIComponent((await page.context().cookies()).find(c => c.name === 'csrf')?.value ?? '');
  const refused = await page.request.post('/api/work-folders', {
    headers: { Origin: baseURL ?? '', 'X-CSRF-Token': csrf },
    data: { name: 'Nested BU', type: 'business_unit', parent_id: acme.id },
  });
  expect(refused.ok()).toBe(false);
  expect(errors).toEqual([]);
});
