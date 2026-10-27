import { expect, test, type APIRequestContext, type Browser } from '@playwright/test';

// AX Brain et SharePoint, lot 6 : « Ranger dans SharePoint ». Sur le banc,
// aucun dossier n'est relié : l'API répond par un refus lisible, et un
// dossier créé sous un autre reste un dossier Portia ordinaire.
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

test('Filing refuses cleanly when nothing is bound, and folders still nest', async ({ browser, baseURL }) => {
  test.skip(!email || !password, 'The bench credentials were not generated.');

  const owner = await signIn(browser, baseURL, email);
  const headers = { Origin: origin, 'X-CSRF-Token': await csrf(owner.request) };
  const created = await owner.request.post('/api/workspaces', { headers, data: { name: 'AX Brain filing e2e' } });
  expect(created.status()).toBe(201);
  const workspace = (await created.json()).id as string;
  expect((await owner.request.put('/api/account/workspace', { headers, data: { id: workspace } })).status()).toBe(200);

  // A client, then a project under it: the creation answers as before, SharePoint untouched.
  const client = await owner.request.post('/api/work-folders', { headers, data: { name: 'Orange', type: 'client' } });
  expect(client.status()).toBe(201);
  const clientId = (await client.json()).id as string;
  const project = await owner.request.post('/api/work-folders', { headers, data: { name: 'Tabaski 2026', type: 'project', parent_id: clientId } });
  expect(project.status()).toBe(201);
  const body = await project.json();
  expect(body.name).toBe('Tabaski 2026');
  expect(body.sharepoint ?? null).toBeNull();

  // The filing targets: none yet (422 when the platform does not allow knowledge at all).
  const targets = await owner.request.get(`/api/workspaces/${workspace}/microsoft/filing-targets`, { headers });
  expect([200, 422]).toContain(targets.status());
  if (targets.status() === 200) {
    expect((await targets.json()).data).toEqual([]);
  }

  // Filing an unknown item is not found, never a server error.
  const filing = await owner.request.post(`/api/workspaces/${workspace}/microsoft/library/019f50c7-4ab7-713a-8f0f-5938eed88493/file`, {
    headers,
    data: { idempotency_key: 'e2e-filing-first-attempt' },
  });
  expect([404, 422]).toContain(filing.status());

  await owner.close();
});
