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

  // « Add a folder » opens an explorer in Portia, served by the computer (simulated here): its places, then a
  // folder's subfolders, then « Authorize this folder », which reaches the computer as a confirmed add_folder.
  // The bench serves one request at a time: the computer's long poll only goes once the page's request is in.
  const asked = () => page.waitForResponse(r => /\/api\/companion\/devices\/[^/]+\/requests$/.test(r.url()) && r.request().method() === 'POST');
  const computer = async (kind: string, output: object, trigger: () => Promise<unknown>) => {
    const request = asked();
    await trigger();
    await request;
    const next = await page.request.get('/api/companion/actions/next', { headers: auth });
    expect(next.status()).toBe(200);
    const action = await next.json();
    expect(action.kind).toBe(kind);
    const done = await page.request.post(`/api/companion/actions/${action.id}/result`, { headers: auth, data: { status: 'done', output } });
    expect(done.status()).toBe(200);
    return action;
  };
  const explorer = page.getByTestId('companion-explorer');
  await computer('browse', { path: null, parent: null, entries: [{ label: 'Documents', path: 'C:\\Users\\test\\Documents', kind: 'folder' }] },
    () => device.getByTestId('companion-add-folder').click());
  await expect(explorer).toBeVisible();
  const into = await computer('browse', { path: 'C:\\Users\\test\\Documents', parent: null, entries: [{ name: 'Devis', path: 'C:\\Users\\test\\Documents\\Devis', kind: 'folder' }] },
    () => explorer.getByTestId('companion-explorer-entry').filter({ hasText: 'Documents' }).click());
  expect(into.params.path).toBe('C:\\Users\\test\\Documents');
  await computer('browse', { path: 'C:\\Users\\test\\Documents\\Devis', parent: 'C:\\Users\\test\\Documents', entries: [] },
    () => explorer.getByTestId('companion-explorer-entry').filter({ hasText: 'Devis' }).click());
  await page.request.post('/api/companion/hello', {
    headers: auth,
    data: { name: 'PC de test', version: '0.4.0', folders: [
      { path: 'C:\\Users\\test\\Clients', label: 'Clients' },
      { path: 'C:\\Users\\test\\Documents\\Devis', label: 'Devis' },
    ], rules: [{ path: 'C:\\Users\\test\\Clients', label: 'Clients' }] },
  });
  const added = await computer('add_folder', { path: 'C:\\Users\\test\\Documents\\Devis', label: 'Devis' },
    () => explorer.getByTestId('companion-explorer-add').click());
  expect(added.params).toEqual({ path: 'C:\\Users\\test\\Documents\\Devis', confirmed: true });
  await expect(explorer).toBeHidden({ timeout: 30_000 });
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

  // 24/11: a computer folder is filed in a project, once it is authorized on the computer, and only its owner sees it.
  const write = { Origin: baseURL ?? '', 'X-CSRF-Token': csrfToken };
  const project = await (await page.request.post('/api/work-folders', { headers: write, data: { name: `Projet ordinateur ${Date.now()}`, type: 'project' } })).json();
  const local = `/api/companion/projects/${project.id}/local-folders`;
  const notYet = await page.request.post(local, { headers: write, data: { device_id: deviceId, path: 'C:\\Users\\test\\Factures' } });
  expect(notYet.status(), 'a folder the computer has not authorized is not filed').toBe(422);
  const filed = await page.request.post(local, { headers: write, data: { device_id: deviceId, path: 'C:\\Users\\test\\Documents\\Devis\\2026' } });
  expect(filed.status(), 'a subfolder of an authorized folder is filed').toBe(201);
  expect(await filed.json()).toMatchObject({ label: '2026', device_name: 'PC de test', available: true });
  const again = await page.request.post(local, { headers: write, data: { device_id: deviceId, path: 'c:\\users\\test\\documents\\devis\\2026\\' } });
  expect(again.status(), 'the same folder is filed once').toBe(200);
  expect((await (await page.request.get(local)).json()).data).toHaveLength(1);
  const unfiled = await page.request.delete(`${local}/${(await filed.json()).id}`, { headers: write });
  expect(unfiled.status()).toBe(204);
  expect((await (await page.request.get(local)).json()).data).toEqual([]);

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
