import { expect, test, type APIRequestContext, type Browser } from '@playwright/test';

// Microsoft dans l'admin (22/10) : la carte dans Fournisseurs d'identité, et
// les interrupteurs de la page Microsoft, enregistrés tels quels. Couper la
// connexion retire le bouton de la page de connexion dès la requête suivante.
const email = process.env.AVATAWORK_E2E_EMAIL ?? '';
const password = process.env.AVATAWORK_E2E_PASSWORD ?? '';
const origin = process.env.AVATAWORK_E2E_BASE_URL ?? '';
const ssoAppId = '11111111-1111-4111-8111-111111111111';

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

test('Microsoft switches are saved as shown and the sign-in button follows', async ({ browser, baseURL }) => {
  test.skip(!email || !password, 'The bench credentials were not generated.');

  const admin = await signIn(browser, baseURL, `administrator-${email}`);
  const headers = { Origin: origin, 'X-CSRF-Token': await csrf(admin.request) };
  const page = await admin.newPage();
  const ssoSwitch = page.locator('input[type="checkbox"][name="microsoft[sso][is_enabled]"]');
  const loginSwitch = page.locator('input[type="checkbox"][name="microsoft[sso][login_v2_enabled]"]');
  const graphSwitch = page.locator('input[type="checkbox"][name="microsoft[graph][is_enabled]"]');
  const saveMicrosoft = async () => {
    const saved = page.waitForResponse((response) =>
      response.url().includes('/admin/api/options') && response.request().method() === 'POST');
    // The page reloads itself 350 ms after a save: wait for it, or a following goto is aborted.
    const reloaded = page.waitForEvent('load');
    await page.locator('#microsoft-settings-form button[type="submit"]').click();
    expect((await saved).status()).toBe(204);
    await reloaded;
  };

  // Everything off to start with: the page says so, the card too.
  await admin.request.post('/admin/api/options', {
    headers,
    data: { microsoft: { sso: { is_enabled: '0', client_id: '' }, graph: { is_enabled: '0' } } },
  });
  await page.goto('/admin/settings/identity-providers');
  const card = page.locator('a[href="admin/settings/microsoft"]');
  await expect(card).toContainText('Microsoft Entra');
  await expect(card).toContainText(/disabled|désactivé/i);
  await page.goto('/admin/settings/microsoft');
  await expect(page.locator('span.badge').filter({ hasText: /^\s*Disabled\s*$|Désactivé/ })).toBeVisible();
  await expect(ssoSwitch).not.toBeChecked();
  await expect(loginSwitch).toBeDisabled();
  // Nothing is required while everything is off.
  await expect(page.locator('#microsoft-sso-client-id')).not.toHaveAttribute('required', /.*/);

  // Sign-in on, with its button: only the sign-in app is required.
  await ssoSwitch.check({ force: true });
  await expect(loginSwitch).toBeEnabled();
  await loginSwitch.check({ force: true });
  await expect(page.locator('#microsoft-sso-client-id')).toHaveAttribute('required', /.*/);
  await expect(page.locator('#microsoft-delegated-client-id')).not.toHaveAttribute('required', /.*/);
  await page.fill('#microsoft-sso-client-id', ssoAppId);
  await saveMicrosoft();

  // The public sign-in page shows the Microsoft button on the very next request.
  const visitor = await browser.newContext({ baseURL, storageState: { cookies: [], origins: [] } });
  const login = await visitor.newPage();
  await login.goto('/login');
  await expect(login.locator('a[href="/oauth/start/microsoft"]')).toBeVisible();

  // The page, in light and in dark, for the pull request. The admin scrolls
  // inside a pane, so a full-page capture needs a window tall enough.
  await page.setViewportSize({ width: 1280, height: 2400 });
  await page.goto('/admin/settings/microsoft');
  await expect(ssoSwitch).toBeChecked();
  await expect(loginSwitch).toBeChecked();
  await expect(graphSwitch).not.toBeChecked();
  await page.screenshot({ path: 'test-results/microsoft-switches/microsoft-clair.png', fullPage: true });
  await page.emulateMedia({ colorScheme: 'dark' });
  await page.reload();
  // Alpine sets the switches after the page loads: wait for them before the capture.
  await expect(ssoSwitch).toBeChecked();
  await page.screenshot({ path: 'test-results/microsoft-switches/microsoft-sombre.png', fullPage: true });
  await page.emulateMedia({ colorScheme: 'light' });
  await page.goto('/admin/settings/identity-providers');
  await expect(card).toContainText(/enabled|activé/i);
  await page.screenshot({ path: 'test-results/microsoft-switches/fournisseurs.png', fullPage: true });
  await page.setViewportSize({ width: 1280, height: 720 });

  // Sign-in off again: the button goes, SharePoint stays off, nothing comes back on.
  await page.goto('/admin/settings/microsoft');
  await ssoSwitch.uncheck({ force: true });
  await expect(loginSwitch).toBeDisabled();
  await expect(loginSwitch).not.toBeChecked();
  await saveMicrosoft();
  await page.goto('/admin/settings/microsoft');
  await expect(ssoSwitch).not.toBeChecked();
  await expect(loginSwitch).not.toBeChecked();
  await expect(graphSwitch).not.toBeChecked();
  await expect(page.locator('#microsoft-sso-client-id')).toHaveValue(ssoAppId);
  await login.reload();
  await expect(login.locator('a[href="/oauth/start/microsoft"]')).toHaveCount(0);

  await visitor.close();
  await admin.close();
});
