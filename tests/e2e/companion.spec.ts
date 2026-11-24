import { expect, test } from '@playwright/test';

/**
 * Portia on the person's computer (24/11): the app on the computer asks for a code, the person confirms it on
 * « My computers », and the app gets its token once. What the app itself does is tested in tools/companion.
 */
test('a computer is linked by its code, seen on the page, then unlinked', async ({ page, baseURL }) => {
  const created = await page.request.post('/api/companion/pairings', {
    data: { name: 'PC de test', platform: 'windows', version: '0.1.0' },
  });
  expect(created.status()).toBe(201);
  const pairing = await created.json();
  expect(pairing.code).toMatch(/^[A-Z2-9]{4}-[A-Z2-9]{4}$/);
  expect(pairing.verify_url).toContain(`/app/settings/computers?code=${pairing.code}`);

  const token = () => page.request.post(`/api/companion/pairings/${pairing.id}/token`, { data: { secret: pairing.secret } });
  expect((await token()).status()).toBe(202);

  await page.goto(`/app/settings/computers?code=${pairing.code}`);
  const card = page.getByTestId('companion-pairing');
  await expect(card).toBeVisible({ timeout: 60_000 });
  await expect(card).toContainText('PC de test');
  await expect(card).toContainText(pairing.code);
  await page.screenshot({ path: 'test-results/companion/confirmer-le-code.png' });
  await page.getByTestId('companion-approve').click();
  await expect(page.getByTestId('companion-decided')).toBeVisible();

  const approved = await token();
  expect(approved.status()).toBe(200);
  const { token: deviceToken, account } = await approved.json();
  expect(deviceToken).toMatch(/^pc_[0-9a-f]{64}$/);
  expect(account.name).not.toBe('');
  expect((await token()).status(), 'the token is given once').toBe(410);

  // The app says hello with its folders; the page shows the computer online with them.
  const auth = { Authorization: `Bearer ${deviceToken}` };
  const hello = await page.request.post('/api/companion/hello', {
    headers: auth,
    data: {
      name: 'PC de test', platform: 'windows', version: '0.3.0',
      folders: [{ path: 'C:\\Users\\test\\Clients', label: 'Clients' }],
      rules: [{ path: 'C:\\Users\\test\\Clients', label: 'Clients' }],
    },
  });
  expect(hello.status()).toBe(200);

  await page.reload();
  const device = page.getByTestId('companion-device').filter({ hasText: 'PC de test' });
  await expect(device).toBeVisible({ timeout: 60_000 });
  await expect(device.getByTestId('companion-folder')).toContainText('Clients');
  await expect(device.getByTestId('companion-rule')).toContainText('Clients');

  // « Add a folder » only opens the picker on the computer; the folder comes from the person's pick there.
  await device.getByTestId('companion-add-folder').click();
  await expect(device.getByTestId('companion-picking')).toBeVisible();
  const next = await page.request.get('/api/companion/actions/next', { headers: auth });
  expect(next.status()).toBe(200);
  const pick = await next.json();
  expect(pick.kind).toBe('pick_folder');
  await page.request.post('/api/companion/hello', {
    headers: auth,
    data: { name: 'PC de test', version: '0.3.0', folders: [
      { path: 'C:\\Users\\test\\Clients', label: 'Clients' },
      { path: 'C:\\Users\\test\\Devis', label: 'Devis' },
    ], rules: [{ path: 'C:\\Users\\test\\Clients', label: 'Clients' }] },
  });
  const picked = await page.request.post(`/api/companion/actions/${pick.id}/result`, {
    headers: auth, data: { status: 'done', output: { path: 'C:\\Users\\test\\Devis', label: 'Devis' } },
  });
  expect(picked.status()).toBe(200);
  await expect(device.getByTestId('companion-picking')).toBeHidden({ timeout: 30_000 });
  await expect(device.getByTestId('companion-folder').filter({ hasText: 'Devis' })).toBeVisible({ timeout: 30_000 });
  await page.screenshot({ path: 'test-results/companion/ordinateur-relie.png', fullPage: true });

  // Portia cannot ask the computer for anything else than its own requests.
  const csrfToken = decodeURIComponent((await page.context().cookies()).find(c => c.name === 'csrf')?.value ?? '');
  const deviceId = (await (await page.request.get('/api/companion/devices')).json()).data[0].id;
  const forged = await page.request.post(`/api/companion/devices/${deviceId}/requests`, {
    headers: { Origin: baseURL ?? '', 'X-CSRF-Token': csrfToken },
    data: { kind: 'run_command', params: { command: 'whoami', cwd: 'C:\\' } },
  });
  expect(forged.status()).toBe(422);

  // Lot 1 bis: nothing waits for an approval, and an unknown action cannot be decided from the Chat.
  const csrf = decodeURIComponent((await page.context().cookies()).find(c => c.name === 'csrf')?.value ?? '');
  const pending = await page.request.get('/api/companion/pending');
  expect(pending.status()).toBe(200);
  expect((await pending.json()).data).toEqual([]);
  const decide = await page.request.post('/api/companion/actions/00000000-0000-4000-8000-000000000000/decide', {
    headers: { Origin: baseURL ?? '', 'X-CSRF-Token': csrf },
    data: { approve: true },
  });
  expect(decide.status()).toBe(409);
  const decision = await page.request.get('/api/companion/actions/00000000-0000-4000-8000-000000000000', { headers: auth });
  expect((await decision.json()).decision).toBeNull();

  // Unlinked on the page, the token stops working at once.
  page.once('dialog', dialog => dialog.accept());
  await device.getByRole('button', { name: /Unlink|Délier/ }).click();
  await expect(device).toBeHidden();
  const after = await page.request.post('/api/companion/hello', { headers: auth, data: { folders: [] } });
  expect(after.status()).toBe(401);
});
