import { expect, test, type APIRequestContext, type Browser } from '@playwright/test';

// AX Brain et SharePoint, lot 3 : l'écran « Associer l'arborescence ». Sur le
// banc, aucune organisation Microsoft n'est connectée : la page s'ouvre pour
// le propriétaire, dit qu'aucune bibliothèque n'est lisible, et l'API refuse
// proprement une bibliothèque inconnue et un choix mal formé.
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

test('The tree screen opens for the owner and refuses what it cannot read', async ({ browser, baseURL }) => {
  test.skip(!email || !password, 'The bench credentials were not generated.');

  const owner = await signIn(browser, baseURL, email);
  const ownerHeaders = { Origin: origin, 'X-CSRF-Token': await csrf(owner.request) };
  const created = await owner.request.post('/api/workspaces', { headers: ownerHeaders, data: { name: 'AX Brain tree e2e' } });
  expect(created.status()).toBe(201);
  const workspace = (await created.json()).id as string;
  const moved = await owner.request.put('/api/account/workspace', { headers: ownerHeaders, data: { id: workspace } });
  expect(moved.status()).toBe(200);

  const page = await owner.newPage();
  await page.goto('/app/workspace/ax-brain/tree?drive=019f50c7-4ab7-713a-8f0f-5938eed88493');
  await expect(page.getByRole('heading', { name: /Associate the folder tree|Associer l'arborescence/ })).toBeVisible();
  // The bench has no knowledge service: the page says the platform does not allow it.
  // With the platform on and no Microsoft organization, it says there is no library to read.
  const platformOff = await page.getByRole('heading', { name: /Not available on this platform|Indisponible sur cette plateforme/ }).count() > 0;
  if (!platformOff) {
    await expect(page.getByText(/No library to read yet|Aucune bibliothèque à lire/)).toBeVisible();
  }
  await page.setViewportSize({ width: 1280, height: 1000 });
  await page.screenshot({ path: 'test-results/ax-brain/arborescence-clair.png', fullPage: true });

  // The API: an unknown library is not found (422 when the platform does not allow knowledge at all);
  // a malformed choice is refused before SharePoint is asked.
  const unknown = await owner.request.get(`/api/workspaces/${workspace}/microsoft/drives/019f50c7-4ab7-713a-8f0f-5938eed88493/tree`, { headers: ownerHeaders });
  expect([404, 422]).toContain(unknown.status());
  const malformed = await owner.request.post(`/api/workspaces/${workspace}/microsoft/drives/019f50c7-4ab7-713a-8f0f-5938eed88493/tree/preview`, {
    headers: ownerHeaders,
    data: { levels: ['department'] },
  });
  expect([404, 422]).toContain(malformed.status());

  await owner.close();
});
