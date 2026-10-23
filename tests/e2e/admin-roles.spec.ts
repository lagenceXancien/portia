import { expect, test, type APIRequestContext, type Browser } from '@playwright/test';

// Rôles admin personnalisés, lot 3 : un super administrateur crée un rôle,
// l'attribue à un nouveau compte ; ce compte ne voit dans l'admin que ce que
// le rôle ouvre, et une page hors du rôle lui répond 403.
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

test('A role given to a new account narrows its back-office', async ({ browser, baseURL }) => {
  test.skip(!email || !password, 'The bench credentials were not generated.');

  // The bench's administrator holds the system role.
  const admin = await signIn(browser, baseURL, `administrator-${email}`);
  const headers = { Origin: origin, 'X-CSRF-Token': await csrf(admin.request) };
  const suffix = Date.now().toString(36);

  const created = await admin.request.post('/admin/api/roles', {
    headers,
    data: {
      name: `Facturation e2e ${suffix}`,
      description: 'Plans et commandes',
      permissions: ['admin.dashboard.view', 'admin.plans.manage', 'admin.orders.view', 'admin.users.view'],
    },
  });
  expect(created.status()).toBe(201);
  const role = await created.json();

  const accountEmail = `role-${suffix}-${email}`;
  const account = await admin.request.post('/admin/api/users', {
    headers,
    data: {
      email: accountEmail,
      first_name: 'Rôle',
      last_name: 'Facturation',
      password,
      status: 1,
      admin_role_id: role.id,
    },
  });
  expect(account.status()).toBe(201);
  expect((await account.json()).admin_role.name).toBe(role.name);

  // The role is listed with its account.
  const listed = (await (await admin.request.get('/admin/api/roles')).json()).data;
  expect(listed.find((item: { id: string }) => item.id === role.id)?.accounts).toBe(1);

  // The Roles screens of the super administrator.
  const screens = await admin.newPage();
  await screens.goto('/admin/roles');
  await expect(screens.getByText(role.name)).toBeVisible();
  await screens.screenshot({ path: 'test-results/admin-roles/roles.png', fullPage: true });
  await screens.goto(`/admin/roles/${role.id}`);
  await expect(screens.locator('#role-name')).toHaveValue(role.name);
  // Dashboard, orders and users in View; plans in Manage, which checks View.
  await expect(screens.getByRole('checkbox', { checked: true })).toHaveCount(5);
  await screens.screenshot({ path: 'test-results/admin-roles/role.png', fullPage: true });

  // A role in use cannot be deleted.
  const refused = await admin.request.delete(`/admin/api/roles/${role.id}`, { headers });
  expect(refused.status()).toBe(409);
  expect((await refused.json()).code).toBe('role_in_use');

  // The back-office log names the assignment, its author and its account (lot 5).
  const log = await admin.request.get('/admin/api/audit?event=admin.role_assigned');
  expect(log.status()).toBe(200);
  const assignment = (await log.json()).data.find(
    (entry: { subject: { email: string } | null }) => entry.subject?.email === accountEmail,
  );
  expect(assignment?.details.new_role).toBe(role.name);
  expect(assignment?.actor?.email).toBe(`administrator-${email}`);
  const logPage = await admin.newPage();
  await logPage.goto('/admin/audit');
  await expect(logPage.getByText(accountEmail).first()).toBeVisible();
  await logPage.screenshot({ path: 'test-results/admin-roles/journal.png', fullPage: true });

  // The new account sees only its sections.
  const member = await signIn(browser, baseURL, accountEmail);
  const page = await member.newPage();
  await page.goto('/admin');
  const links = await page.locator('nav a[href^="/admin"]').evaluateAll(
    (anchors) => anchors.map((anchor) => anchor.getAttribute('href')),
  );
  expect(links).toContain('/admin/plans');
  expect(links).toContain('/admin/users');
  expect(links).not.toContain('/admin/agents');
  expect(links).not.toContain('/admin/settings');
  expect(links).not.toContain('/admin/roles');
  expect(links).not.toContain('/admin/audit');
  // Without admin.audit.view the log stays closed.
  expect((await member.request.get('/admin/api/audit')).status()).toBe(403);
  await page.screenshot({ path: 'test-results/admin-roles/menu-reduit.png' });
  // Read only on users: the dashboard shows the status without its switch.
  await expect(page.locator('input[name="status"]')).toHaveCount(0);

  // A page outside the role answers 403 with the page of the admin.
  const denied = await page.goto('/admin/settings');
  expect(denied?.status()).toBe(403);
  await expect(page.getByRole('heading', { name: 'Accès refusé' })).toBeVisible();

  // Read only on users: no save button on a user's page.
  await page.goto('/admin/users');
  await expect(page.getByRole('link', { name: 'Ajouter un utilisateur' })).toHaveCount(0);

  await member.close();
  await admin.close();
});
