import { expect, test, type APIRequestContext, type Browser } from '@playwright/test';

// « Ranger dans SharePoint » (24/11). Sur le banc, aucune bibliothèque
// SharePoint n'est connectée, et la plateforme peut même ne pas ouvrir la
// connaissance de l'espace (422) : la liste, le parcours, l'envoi et le
// dossier par défaut d'un projet répondent proprement, jamais par une
// erreur serveur.
const email = process.env.AVATAWORK_E2E_EMAIL ?? '';
const password = process.env.AVATAWORK_E2E_PASSWORD ?? '';
const origin = process.env.AVATAWORK_E2E_BASE_URL ?? '';
const unknown = '019f50c7-4ab7-713a-8f0f-5938eed88493';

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

test('Filing into SharePoint answers cleanly when no library is connected', async ({ browser, baseURL }) => {
  test.skip(!email || !password, 'The bench credentials were not generated.');

  const owner = await signIn(browser, baseURL, email);
  const headers = { Origin: origin, 'X-CSRF-Token': await csrf(owner.request) };
  const originalWorkspace = ((await (await owner.request.get('/api/account')).json()).workspace?.id ?? '') as string;
  try {
    const created = await owner.request.post('/api/workspaces', { headers, data: { name: 'AX Brain filing e2e' } });
    expect(created.status()).toBe(201);
    const workspace = (await created.json()).id as string;
    expect((await owner.request.put('/api/account/workspace', { headers, data: { id: workspace } })).status()).toBe(200);
    const project = await owner.request.post('/api/work-folders', { headers, data: { name: 'Tabaski 2026', type: 'project' } });
    expect(project.status()).toBe(201);
    const projectId = (await project.json()).id as string;
    const base = `/api/workspaces/${workspace}/microsoft`;

    // The libraries: none yet, and no default for the project.
    const filing = await owner.request.get(`${base}/filing?work_folder_id=${projectId}`, { headers });
    expect([200, 422]).toContain(filing.status());
    const open = filing.status() === 200;
    if (open) {
      const destinations = await filing.json();
      expect(destinations.libraries).toEqual([]);
      expect(destinations.default).toBeNull();
    }

    // Browsing an unknown library is not found.
    expect((await owner.request.get(`${base}/filing/drives/${unknown}/folders`, { headers })).status()).toBe(open ? 404 : 422);

    // A default folder in an unknown library is refused; forgetting one that is not set is fine.
    const setDefault = await owner.request.put(`${base}/work-folders/${projectId}/filing-default`, {
      headers,
      data: { drive_id: unknown, folder_item_id: 'item', display_path: 'CREA / Orange' },
    });
    expect(setDefault.status()).toBe(422);
    expect((await owner.request.delete(`${base}/work-folders/${projectId}/filing-default`, { headers })).status()).toBe(open ? 204 : 422);

    // Filing an unknown item is not found, never a server error.
    const send = await owner.request.post(`${base}/library/${unknown}/file`, {
      headers,
      data: { drive_id: unknown, folder_item_id: 'item', idempotency_key: 'e2e-filing-first-attempt' },
    });
    expect([404, 409, 422]).toContain(send.status());
  } finally {
    if (originalWorkspace !== '') {
      await owner.request.put('/api/account/workspace', { headers, data: { id: originalWorkspace } });
    }
    await owner.close();
  }
});
