import { expect, test, type APIRequestContext, type Browser } from '@playwright/test';

// AX Brain et SharePoint, lot 1 : la page AX Brain › Réglages. Sur le banc,
// aucune organisation Microsoft n'est connectée : la page montre
// l'interrupteur de l'espace et l'étape de connexion. AX Brain coupé, la page
// Sources n'offre plus SharePoint.
const email = process.env.AVATAWORK_E2E_EMAIL ?? '';
const password = process.env.AVATAWORK_E2E_PASSWORD ?? '';
const origin = process.env.AVATAWORK_E2E_BASE_URL ?? '';

const signIn = async (browser: Browser, baseURL: string | undefined, account: string) => {
  // A blank context: the project's stored session would otherwise make the login a cookie request.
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

test('AX Brain settings gather the switch and the Microsoft setup', async ({ browser, baseURL }) => {
  test.skip(!email || !password, 'The bench credentials were not generated.');

  // The administration turns SharePoint on for the platform (lot 1 depends on PR #93's switch).
  const admin = await signIn(browser, baseURL, `administrator-${email}`);
  const saved = await admin.request.post('/admin/api/options', {
    headers: { Origin: origin, 'X-CSRF-Token': await csrf(admin.request) },
    data: {
      microsoft: {
        // SharePoint on asks for the three distinct apps, sign-in on or off.
        sso: { is_enabled: '0', client_id: '11111111-1111-4111-8111-111111111111' },
        graph: {
          is_enabled: '1',
          // Until PR #93 lands, the form still sends the callback URL itself.
          delegated: { client_id: '22222222-2222-4222-8222-222222222222', redirect_uri: 'https://portia.example.test/microsoft/graph/callback' },
          service: { client_id: '33333333-3333-4333-8333-333333333333' },
        },
      },
    },
  });
  expect(saved.status()).toBe(204);
  await admin.close();

  // AX Brain lives in shared workspaces: the owner creates one and moves into it.
  const owner = await signIn(browser, baseURL, email);
  const ownerHeaders = { Origin: origin, 'X-CSRF-Token': await csrf(owner.request) };
  const originalWorkspace = ((await (await owner.request.get('/api/account')).json()).workspace?.id ?? '') as string;
  try {
    const created = await owner.request.post('/api/workspaces', { headers: ownerHeaders, data: { name: 'AX Brain e2e' } });
    expect(created.status()).toBe(201);
    const workspace = (await created.json()).id as string;
    const moved = await owner.request.put('/api/account/workspace', { headers: ownerHeaders, data: { id: workspace } });
    expect(moved.status()).toBe(200);
    const page = await owner.newPage();
    const redirected = await page.goto('/app/workspace/microsoft?microsoft=connected');
    expect(redirected?.url()).toContain('/app/workspace/ax-brain');

    await page.goto('/app/workspace/ax-brain');
    await expect(page.getByRole('heading', { name: 'AX Brain', exact: true })).toBeVisible();
    // The bench has no knowledge service: the platform switch is off and the page says so.
    // With the platform on, the owner's switch and the Microsoft setup show instead.
    const platformOff = await page.getByRole('heading', { name: /Not available on this platform|Indisponible sur cette plateforme/ }).count() > 0;
    const toggle = page.locator('section').filter({ hasText: /AX Brain in this workspace|AX Brain dans cet espace/ }).locator('input[type="checkbox"]');
    await expect(toggle).toHaveCount(platformOff ? 0 : 1);
    if (!platformOff) {
      await expect(page.getByText(/Microsoft 365/).first()).toBeVisible();
    }
    await page.setViewportSize({ width: 1280, height: 1800 });
    await page.screenshot({ path: 'test-results/ax-brain/reglages-clair.png', fullPage: true });
    await page.emulateMedia({ colorScheme: 'dark' });
    await page.reload();
    await expect(page.getByRole('heading', { name: 'AX Brain', exact: true })).toBeVisible();
    await page.screenshot({ path: 'test-results/ax-brain/reglages-sombre.png', fullPage: true });
    await page.emulateMedia({ colorScheme: 'light' });
    await page.setViewportSize({ width: 1280, height: 720 });

    // AX Brain off: Sources no longer offers SharePoint, and says why.
    await owner.request.put(`/api/workspaces/${workspace}/rag`, { headers: ownerHeaders, data: { enabled: false } });
    await page.goto('/app/sources');
    await expect(page.getByText(/AX Brain is (turned off for this workspace|not available on this platform)|AX Brain (est coupé pour cet espace|n’est pas disponible)/)).toBeVisible();
    await expect(page.locator('modal-element[name="sharepoint-source-modal"]')).toHaveCount(0);
    await page.screenshot({ path: 'test-results/ax-brain/sources-coupe.png' });

    // On again: SharePoint is back as soon as the platform allows it.
    await owner.request.put(`/api/workspaces/${workspace}/rag`, { headers: ownerHeaders, data: { enabled: true } });
    await page.goto('/app/sources');
    await expect(page.locator('modal-element[name="sharepoint-source-modal"]')).toHaveCount(platformOff ? 0 : 1);
  } finally {
    if (originalWorkspace !== '') {
      await owner.request.put('/api/account/workspace', { headers: ownerHeaders, data: { id: originalWorkspace } });
    }
    await owner.close();
  }
});
