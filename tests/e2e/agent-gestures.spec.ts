import { expect, test, type Page } from '@playwright/test';

const api = async (page: Page, baseURL: string | undefined, method: 'post' | 'put' | 'patch', url: string, data: object) => {
  const csrf = decodeURIComponent((await page.context().cookies()).find(c => c.name === 'csrf')?.value ?? '');
  const response = await page.request[method](url, { headers: { Origin: baseURL ?? '', 'X-CSRF-Token': csrf }, data });
  expect(response.ok(), await response.text()).toBe(true);
  return response.json();
};

// An approval an Agent asked for is answered from « My tasks » like a process's, by the person asked, once.
test('An approval asked by an Agent is answered from My tasks', async ({ page, baseURL }) => {
  const errors: string[] = [];
  page.on('pageerror', (error) => errors.push(error.message));

  await page.goto('/app/tasks');
  await api(page, baseURL, 'put', '/api/account', { language: 'fr-FR' });
  const me = await (await page.request.get('/api/account')).json();
  const stamp = Date.now();
  const client = await api(page, baseURL, 'post', '/api/work-folders', { name: `Prospect Agent ${stamp}`, type: 'client' });
  const project = await api(page, baseURL, 'post', '/api/work-folders', { name: `Agent Prospects ${stamp}`, type: 'project', parent_id: client.id });
  const subject = `Valider le devis ${stamp}`;
  const task = await api(page, baseURL, 'post', `/api/work-folders/${project.id}/tasks`, {
    title: subject, assignee_id: me.id,
    metadata: { agent_mission: `e2e-${stamp}`, process_kind: 'approval', process_name: 'Agent Prospects' },
  });

  // Lot 4: no one closes it or gives it to someone else by hand; only Approve or Refuse.
  const csrfToken = decodeURIComponent((await page.context().cookies()).find(c => c.name === 'csrf')?.value ?? '');
  const closed = await page.request.patch(`/api/work-folder-tasks/${task.id}`, {
    headers: { Origin: baseURL ?? '', 'X-CSRF-Token': csrfToken }, data: { status: 'done' },
  });
  expect(closed.status()).toBe(400);

  await page.goto('/app/tasks');
  const approval = page.locator('li', { hasText: subject });
  await expect(approval.getByRole('button', { name: 'Refuser' })).toBeVisible({ timeout: 30_000 });
  await page.screenshot({ path: 'test-results/agent-gestes/2-mes-taches.png', fullPage: true });
  await approval.getByRole('button', { name: 'Refuser' }).click();
  await expect(page.getByText('Dites pourquoi vous refusez : la personne qui reprend l’étape le lira.')).toBeVisible();
  await approval.getByRole('button', { name: 'Approuver' }).click();
  await expect(page.getByText('Approuvé.')).toBeVisible({ timeout: 30_000 });
  await expect(approval).toHaveCount(0);

  const answered = await (await page.request.get(`/api/work-folder-tasks/${task.id}`)).json();
  expect(answered.status).toBe('done');
  // Once only.
  const csrf = decodeURIComponent((await page.context().cookies()).find(c => c.name === 'csrf')?.value ?? '');
  const again = await page.request.post(`/api/work-folder-tasks/${task.id}/decide`, {
    headers: { Origin: baseURL ?? '', 'X-CSRF-Token': csrf }, data: { approve: false, reason: 'Trop tard' },
  });
  expect(again.status()).toBe(409);
  expect(errors).toEqual([]);
});

// Pilot « Nouveau prospect » (14/11): the trial CRM stands in for the agency's CRM, read like its tracking sheet.
test('The trial CRM page lists what the Agent wrote in it', async ({ page, baseURL }) => {
  const errors: string[] = [];
  page.on('pageerror', (error) => errors.push(error.message));
  await page.goto('/app/tasks');
  await api(page, baseURL, 'put', '/api/account', { language: 'fr-FR' });
  await page.goto('/app/crm-trial');
  await expect(page.getByRole('heading', { name: 'CRM d’essai' })).toBeVisible({ timeout: 30_000 });
  await expect(page.getByTestId('crm-trial')).toContainText(/Aucune société pour l’instant|Société/);
  await page.screenshot({ path: 'test-results/agent-gestes/3-crm-essai.png', fullPage: true });
  expect(errors).toEqual([]);
});

// 14/11: a folder opens a chat about itself, the folder already joined, for its Agents to work in it.
test('A folder opens a chat with itself joined', async ({ page, baseURL }) => {
  const errors: string[] = [];
  page.on('pageerror', (error) => errors.push(error.message));
  await page.goto('/app/tasks');
  await api(page, baseURL, 'put', '/api/account', { language: 'fr-FR' });
  const name = `Prospect chat ${Date.now()}`;
  const folder = await api(page, baseURL, 'post', '/api/work-folders', { name, type: 'client' });

  await page.goto(`/app/work-folders/${folder.id}`);
  await page.getByTestId('folder-chat-button').click();
  await page.waitForURL((url) => url.pathname === '/app/chat' && url.searchParams.get('work_folder_id') === folder.id);
  await expect(page.getByText(name).first()).toBeVisible({ timeout: 30_000 });
  await page.screenshot({ path: 'test-results/agent-gestes/4-discuter.png' });
  expect(errors).toEqual([]);
});

// 14/11: a task an Agent gave is answered from its card, with what the Agent reads when it resumes.
test('A task an Agent gave is done from its card with an answer for the Agent', async ({ page, baseURL }) => {
  const errors: string[] = [];
  page.on('pageerror', (error) => errors.push(error.message));
  await page.goto('/app/tasks');
  await api(page, baseURL, 'put', '/api/account', { language: 'fr-FR' });
  const me = await (await page.request.get('/api/account')).json();
  const stamp = Date.now();
  const client = await api(page, baseURL, 'post', '/api/work-folders', { name: `Prospect tâche ${stamp}`, type: 'client' });
  const project = await api(page, baseURL, 'post', '/api/work-folders', { name: `Nouveau prospect ${stamp}`, type: 'project', parent_id: client.id });
  const title = `Désigner le lead reco ${stamp}`;
  const task = await api(page, baseURL, 'post', `/api/work-folders/${project.id}/tasks`, {
    title, assignee_id: me.id, metadata: { agent_mission: `e2e-${stamp}`, process_name: 'Nouveau prospect' },
  });

  await page.goto('/app/tasks');
  // Ticked in the list, it opens rather than closing without a word for the Agent (14/11).
  await page.locator('li', { hasText: title }).getByRole('button', { name: 'Terminer' }).click({ timeout: 30_000 });
  const reply = page.getByTestId('task-pane-agent-reply');
  await expect(reply).toBeVisible({ timeout: 30_000 });
  expect((await (await page.request.get(`/api/work-folder-tasks/${task.id}`)).json()).status).not.toBe('done');
  await reply.getByLabel('Votre réponse à l’Agent').fill('Lead reco : Awa Diop.');
  await reply.getByRole('button', { name: 'Terminé, prévenir l’Agent' }).click();
  await expect(page.getByText('C’est fait. L’Agent lira votre réponse.')).toBeVisible({ timeout: 30_000 });

  const done = await (await page.request.get(`/api/work-folder-tasks/${task.id}`)).json();
  expect(done.status).toBe('done');
  expect(done.metadata.process_reason).toBe('Lead reco : Awa Diop.');
  expect(errors).toEqual([]);
});
