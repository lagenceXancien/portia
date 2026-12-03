import { expect, test, type APIRequestContext, type Browser } from '@playwright/test';

// E-mails par Microsoft 365 (03/12) : l'admin choisit « Microsoft 365 », le
// champ du locataire apparaît, et le choix est enregistré avec lui.
const email = process.env.AVATAWORK_E2E_EMAIL ?? '';
const password = process.env.AVATAWORK_E2E_PASSWORD ?? '';
const origin = process.env.AVATAWORK_E2E_BASE_URL ?? '';
const tenant = '33333333-3333-4333-8333-333333333333';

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

test('Mail settings offer Microsoft 365 with its tenant field', async ({ browser, baseURL }, testInfo) => {
  test.skip(!email || !password, 'The bench credentials were not generated.');

  const admin = await signIn(browser, baseURL, `administrator-${email}`);
  const headers = { Origin: origin, 'X-CSRF-Token': await csrf(admin.request) };
  await admin.request.post('/admin/api/options', {
    headers,
    data: { mail: { transport: 'null', from: { address: 'noreply@example.com', name: 'Portia' } } },
  });

  const page = await admin.newPage();
  await page.goto('/admin/settings/mail');
  const transport = page.locator('select[name="mail[transport]"]');
  const tenantField = page.locator('input[name="mail[microsoft][tenant_id]"]');

  await expect(transport.locator('option[value="microsoft"]')).toHaveText(/Microsoft 365/);
  await expect(tenantField).toBeHidden();

  await transport.selectOption('microsoft');
  await expect(tenantField).toBeVisible();
  await expect(page.getByText('Mail.Send')).toBeVisible();
  await tenantField.fill(tenant);
  await page.screenshot({ path: testInfo.outputPath('mail-microsoft.png'), fullPage: true });

  const saved = page.waitForResponse((response) =>
    response.url().includes('/admin/api/options') && response.request().method() === 'POST');
  await page.locator('form button[type="submit"]').click();
  expect((await saved).status()).toBe(204);

  await page.goto('/admin/settings/mail');
  await expect(transport).toHaveValue('microsoft');
  await expect(tenantField).toBeVisible();
  await expect(tenantField).toHaveValue(tenant);

  await admin.request.post('/admin/api/options', { headers, data: { mail: { transport: 'null' } } });
  await admin.close();
});
