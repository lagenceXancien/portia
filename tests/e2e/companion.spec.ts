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

/**
 * 24/11, Yves: « les dossiers de l'ordinateur deviennent des dossiers de projet ». Played end to end on a project
 * page, the computer simulated: Create › Add › « A folder of my computer », the explorer, the chip in the project,
 * then its files opened in Portia.
 */
test('a folder of my computer is filed in a project and opened there', async ({ page, baseURL }) => {
  await page.goto('/app/settings/computers');
  const csrf = decodeURIComponent((await page.context().cookies()).find(c => c.name === 'csrf')?.value ?? '');
  const write = { Origin: baseURL ?? '', 'X-CSRF-Token': csrf };
  const documents = String.raw`C:\Users\test\Documents`;
  const devis = String.raw`C:\Users\test\Documents\Devis`;

  // Link a computer, as the app would.
  const pairing = await (await page.request.post('/api/companion/pairings', { data: { name: 'PC projet', platform: 'windows', version: '0.4.0' } })).json();
  expect((await page.request.post('/api/companion/pairings/decide', { headers: write, data: { code: pairing.code, approve: true } })).status()).toBe(200);
  const { token } = await (await page.request.post(`/api/companion/pairings/${pairing.id}/token`, { data: { secret: pairing.secret } })).json();
  const auth = { Authorization: `Bearer ${token}` };
  await page.request.post('/api/companion/hello', { headers: auth, data: {
    name: 'PC projet', version: '0.4.0',
    folders: [{ path: devis, label: 'Devis' }],
    places: [{ path: documents, label: 'Documents' }],
  } });

  const project = await (await page.request.post('/api/work-folders', { headers: write, data: { name: `Projet PC ${Date.now()}`, type: 'project' } })).json();
  await page.goto(`/app/work-folders/${project.id}`);

  // The bench serves one request at a time: the computer's long poll only goes once the page's request is in.
  const asked = () => page.waitForResponse(r => /\/api\/companion\/devices\/[^/]+\/requests$/.test(r.url()) && r.request().method() === 'POST');
  const computer = async (kind: string, status: string, result: object, trigger: () => Promise<unknown>) => {
    const request = asked();
    await trigger();
    await request;
    const action = await (await page.request.get('/api/companion/actions/next', { headers: auth })).json();
    expect(action.kind).toBe(kind);
    await page.request.post(`/api/companion/actions/${action.id}/result`, { headers: auth, data: { status, ...result } });
    return action;
  };

  // Create › Add › « A folder of my computer ». The menu opens once Alpine holds the page.
  const item = page.getByTestId('project-add-local-folder');
  const add = page.getByTestId('project-create-add');
  await expect(async () => {
    if (!(await add.isVisible())) await page.getByTestId('project-create').locator('button').first().click();
    await expect(add).toBeVisible({ timeout: 2_000 });
  }).toPass({ timeout: 30_000 });
  await add.click();
  await expect(item).toBeVisible();

  const explorer = page.getByTestId('companion-explorer');
  await computer('browse', 'done', { output: { path: null, parent: null, entries: [{ name: 'Documents', path: documents, kind: 'place' }] } },
    () => item.click());
  await expect(explorer).toBeVisible();
  await computer('browse', 'done', { output: { path: documents, parent: null, entries: [{ name: 'Devis', path: devis, kind: 'folder' }] } },
    () => explorer.getByTestId('companion-explorer-entry').filter({ hasText: 'Documents' }).click());
  await computer('browse', 'done', { output: { path: devis, parent: documents, entries: [] } },
    () => explorer.getByTestId('companion-explorer-entry').filter({ hasText: 'Devis' }).click());
  // Already authorized on the computer: it is filed all the same.
  const filed = page.waitForResponse(r => r.url().includes(`/api/companion/projects/${project.id}/local-folders`) && r.request().method() === 'POST');
  await computer('add_folder', 'failed', { error: 'Ce dossier est déjà autorisé.' },
    () => explorer.getByTestId('companion-explorer-add').click());
  expect((await filed).status()).toBeLessThan(300);
  await expect(explorer).toBeHidden();

  const chip = page.getByTestId('project-local-folder').filter({ hasText: 'Devis' });
  await expect(chip).toBeVisible({ timeout: 30_000 });
  await page.screenshot({ path: 'test-results/companion/projet-dossier-pc.png' });

  // Opened in Portia: its files, listed by the computer.
  const view = page.getByTestId('project-local-folder-view');
  await computer('list_folder', 'done', { output: { path: devis, truncated: false, entries: [
    { name: 'devis-2026.pdf', kind: 'file', size: 52000, modified: '2026-11-20T10:00:00Z' },
    { name: 'notes-chantier.txt', kind: 'file', size: 23, modified: '2026-12-16T10:00:00Z' },
  ] } }, () => chip.click());
  await expect(view).toBeVisible();
  await expect(view.getByTestId('project-local-entry').filter({ hasText: 'devis-2026.pdf' })).toBeVisible({ timeout: 30_000 });
  await page.screenshot({ path: 'test-results/companion/projet-dossier-pc-fichiers.png' });

  // « Importer » (PR 3): the computer is asked for the file and sends it; Portia files it in the project, once.
  const imported = page.waitForResponse(r => r.url().endsWith('/imports') && r.request().method() === 'POST');
  await view.getByTestId('project-local-entry').filter({ hasText: 'notes-chantier.txt' }).getByTestId('project-local-import').click();
  expect((await imported).status()).toBe(201);
  const action = await (await page.request.get('/api/companion/actions/next', { headers: auth })).json();
  expect(action.kind).toBe('import_file');
  expect(action.params.path).toBe(String.raw`C:\Users\test\Documents\Devis\notes-chantier.txt`);
  const file = { name: 'notes-chantier.txt', mimeType: 'application/octet-stream', buffer: Buffer.from('Livrer le devis lundi.\n') };
  expect((await page.request.post(`/api/companion/actions/${action.id}/file`, { headers: auth, multipart: { file } })).status()).toBe(201);
  expect((await page.request.post(`/api/companion/actions/${action.id}/file`, { headers: auth, multipart: { file } })).status()).toBe(409);
  await expect(page.getByText('« notes-chantier.txt »', { exact: false }).first()).toBeVisible({ timeout: 30_000 });
  await page.screenshot({ path: 'test-results/companion/projet-import-pc.png' });

  // « My computers » says where each folder is filed, and links to the project.
  await page.goto('/app/settings/computers');
  const device = page.getByTestId('companion-device').filter({ hasText: 'PC projet' });
  await expect(device.getByTestId('companion-folder-projects')).toContainText(project.name, { timeout: 60_000 });
  await page.screenshot({ path: 'test-results/companion/mes-ordinateurs-projets.png', fullPage: true });
});
