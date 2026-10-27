import { expect, test, type APIRequestContext, type Browser } from '@playwright/test';

// AX Brain et SharePoint, lot 5 : les fichiers en direct dans le dossier.
// Sur le banc, aucun dossier n'est relié à SharePoint : l'onglet Documents
// d'un dossier reste celui des pages, et l'API de liaison répond « aucune ».
const email = process.env.AVATAWORK_E2E_EMAIL ?? '';
const password = process.env.AVATAWORK_E2E_PASSWORD ?? '';
const origin = process.env.AVATAWORK_E2E_BASE_URL ?? '';

const signIn = async (browser: Browser, baseURL: string | undefined, account: string) => {
  const context = await browser.newContext({ baseURL, storageState: { cookies: [], origins: [] } });
  const response = await context.request.post('/api/auth/basic', {
    headers: { Origin: origin },
    data: { email: account, password, locale: 'fr-FR' },
  });
  expect(response.status()).toBe(200);

  return context;
};

const csrf = async (request: APIRequestContext) => {
  const state = await request.storageState();

  return decodeURIComponent(state.cookies.find(({ name }) => name === 'csrf')?.value ?? '');
};

test('A folder without a SharePoint binding keeps its Documents tab as it was', async ({ browser, baseURL }) => {
  test.skip(!email || !password, 'The bench credentials were not generated.');

  const owner = await signIn(browser, baseURL, email);
  const ownerHeaders = { Origin: origin, 'X-CSRF-Token': await csrf(owner.request) };
  const created = await owner.request.post('/api/workspaces', { headers: ownerHeaders, data: { name: 'AX Brain files e2e' } });
  expect(created.status()).toBe(201);
  const workspace = (await created.json()).id as string;
  expect((await owner.request.put('/api/account/workspace', { headers: ownerHeaders, data: { id: workspace } })).status()).toBe(200);
  const folder = await owner.request.post('/api/work-folders', { headers: ownerHeaders, data: { name: 'Orange', type: 'client' } });
  expect(folder.status()).toBe(201);
  const folderId = (await folder.json()).id as string;

  // The binding API: no SharePoint folder behind this one (422 when the platform does not allow knowledge at all).
  const binding = await owner.request.get(`/api/workspaces/${workspace}/microsoft/work-folders/${folderId}/binding`, { headers: ownerHeaders });
  expect([200, 422]).toContain(binding.status());
  if (binding.status() === 200) {
    expect((await binding.json()).binding).toBeNull();
  }

  const page = await owner.newPage();
  await page.goto(`/app/work-folders/${folderId}`);
  await page.getByRole('button', { name: /^Documents/ }).click();
  await expect(page.getByText(/Pages written in this folder|Pages écrites dans ce dossier/)).toBeVisible();
  await expect(page.getByText('SharePoint', { exact: true })).toHaveCount(0);
  await page.screenshot({ path: 'test-results/ax-brain/dossier-documents.png' });

  await owner.close();
});
