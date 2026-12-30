import { expect, test, type Page } from '@playwright/test';

const api = async (page: Page, baseURL: string | undefined, method: 'post' | 'put' | 'patch', url: string, data: object) => {
  const csrf = decodeURIComponent((await page.context().cookies()).find(c => c.name === 'csrf')?.value ?? '');
  const response = await page.request[method](url, { headers: { Origin: baseURL ?? '', 'X-CSRF-Token': csrf }, data });
  expect(response.ok(), `${response.status()} ${await response.text()}`).toBe(true);
  return response.json();
};

const launcher = { type: 'launcher' };

// A project's workflows advance in the Chat (lot 11.4 of « Projets »): the latest run of the folder on screen opens in
// its conversation, where its card and « À vous » answer its steps; already there, the conversation is read again.
const openProcesses = async (page: Page) => {
  const folder = new URL(page.url()).pathname.match(/\/work-folders\/([0-9a-f-]{36})/)?.[1];
  if (folder) {
    const runs = (await (await page.request.get(`/api/work-folders/${folder}/processes`)).json()).runs || [];
    const run = runs.find((one: { conversation_id?: string }) => one.conversation_id);
    await page.goto(`/app/chat/${run.conversation_id}`);
  } else {
    await page.reload();
  }
  await page.getByTestId('workflow-card').first().waitFor({ timeout: 30000 });
};

// Docked above the composer, the card is one folded line (18/12): « Your turn » unfolds the waiting step's gestures.
const openYourTurn = async (page: Page) => {
  const run = page.getByTestId('workflow').first();
  await run.getByTestId('workflow-compact-toggle').and(page.locator('[aria-expanded="false"]')).click({ timeout: 30000 });
  await run.getByTestId('workflow-step-yours').first().waitFor();
};

// « My tasks » (UX PR 4, 09/12): a row opens its task in the pane on the right, where it is answered.
const openMine = async (page: Page, label: string, name: string) => {
  const row = page.getByTestId('my-tasks-row').filter({ hasText: label }).filter({ hasText: name });
  await row.getByText(label, { exact: true }).first().click({ timeout: 30000 });
  return { row, pane: page.getByTestId('task-pane') };
};

// Each step of a run, with what it is at, reads in the « Phases » pane its card's header opens (15/12); all unfolded.
const openPhases = async (page: Page) => {
  await page.getByTestId('workflow').first().getByTestId('workflow-progress-summary').click();
  const pane = page.getByTestId('work-process');
  await pane.getByTestId('work-process-phases').waitFor({ timeout: 30000 });
  for (const folded of await pane.locator('[data-testid="work-process-phase"] > button[aria-expanded="false"]').all()) {
    await folded.click();
  }
  return pane;
};

// A workflow launched on a folder, as the Chat launches it (the project page launches nothing since lot 11.4).
const launchWorkflow = async (page: Page, baseURL: string | undefined, folderId: string, name: string, answers: Record<string, string> = {}) => {
  const all = (await (await page.request.get('/api/processes')).json()).data;
  const process = all.find((one: { name: string }) => one.name === name);
  await api(page, baseURL, 'post', `/api/work-folders/${folderId}/processes`, { process_id: process.id, answers });
  await page.goto(`/app/work-folders/${folderId}`);
  await openProcesses(page);
};

// Trou n°13 : un processus dessiné, lancé sur un client, qui avance avec ses tâches et sa validation.
test('A process drawn by the owner runs on a client: a task, a refusal that loops back, an approval, the end', async ({ page, baseURL }) => {
  const errors: string[] = [];
  page.on('pageerror', (error) => errors.push(error.message));

  await page.goto('/app/work-folders');
  await api(page, baseURL, 'put', '/api/account', { language: 'fr-FR' });
  const stamp = Date.now();
  const name = `Nouveau prospect ${stamp}`;

  // A drawing that cannot run is refused, in French.
  const csrf = decodeURIComponent((await page.context().cookies()).find(c => c.name === 'csrf')?.value ?? '');
  const refused = await page.request.post('/api/processes', {
    headers: { Origin: baseURL ?? '', 'X-CSRF-Token': csrf },
    data: { name, nodes: [{ id: 'start', type: 'start' }], edges: [] },
  });
  expect(refused.status()).toBe(400);
  expect((await refused.json()).message).toBe('Un processus a besoin d’une fin.');

  await api(page, baseURL, 'post', '/api/processes', {
    name,
    description: 'Du premier contact au lancement',
    nodes: [
      { id: 'start', type: 'start', x: 0, y: 120 },
      { id: 'brief', type: 'task', label: 'Rédiger la proposition', config: { who: launcher, due_days: 3 }, x: 260, y: 120 },
      { id: 'check', type: 'approval', label: 'Valider la proposition', config: { who: launcher }, x: 560, y: 120 },
      { id: 'tell', type: 'notify', label: 'Prévenir l’équipe', config: { who: launcher, message: 'Projet lancé' }, x: 860, y: 40 },
      { id: 'end', type: 'end', x: 1160, y: 120 },
    ],
    edges: [
      { from: 'start', to: 'brief' },
      { from: 'brief', to: 'check' },
      { from: 'check', to: 'tell', port: 'yes' },
      { from: 'check', to: 'brief', port: 'no' },
      { from: 'tell', to: 'end' },
    ],
  });

  // Launched on a client: its tasks go in a project made for it.
  const client = await api(page, baseURL, 'post', '/api/work-folders', { name: `Prospect ${stamp}`, type: 'project' });
  await launchWorkflow(page, baseURL, client.id, name);
  const run = page.getByTestId('workflow').first();
  await expect(run.getByTestId('workflow-compact-toggle')).toContainText('Rédiger la proposition', { timeout: 30000 });
  await expect(run).toContainText('À vous, pour le');
  await page.screenshot({ path: 'test-results/processes/3-lance.png', fullPage: true });

  const runs = (await (await page.request.get(`/api/work-folders/${client.id}/processes`)).json()).runs;
  const taskId = runs[0].steps.brief.task_id;
  await api(page, baseURL, 'patch', `/api/work-folder-tasks/${taskId}`, { status: 'done' });

  // The approval: a refusal needs a reason and loops back to the task.
  await page.reload();
  await openProcesses(page);
  await openYourTurn(page);
  await expect(run.getByRole('button', { name: 'Refuser' })).toBeVisible({ timeout: 30000 });
  await page.screenshot({ path: 'test-results/processes/4-validation.png', fullPage: true });
  await run.getByPlaceholder('Raison (obligatoire pour refuser)').fill('Le budget manque');
  await run.getByRole('button', { name: 'Refuser' }).click();
  await expect(run.getByRole('button', { name: 'Refuser' })).toHaveCount(0, { timeout: 30000 });

  let state = (await (await page.request.get(`/api/work-folders/${client.id}/processes`)).json()).runs[0];
  expect(state.steps.brief).toMatchObject({ status: 'active', count: 2 });
  await api(page, baseURL, 'patch', `/api/work-folder-tasks/${state.steps.brief.task_id}`, { status: 'done' });

  // The approval answered from « My tasks » this time, as from the folder's tab (26/10).
  await page.goto('/app/tasks');
  const { row: approval, pane } = await openMine(page, 'Valider la proposition', name);
  await expect(pane.getByRole('button', { name: 'Refuser' })).toBeVisible({ timeout: 30000 });
  await page.screenshot({ path: 'test-results/processes/4b-mes-taches.png', fullPage: true });
  await pane.getByRole('button', { name: 'Refuser' }).click();
  await expect(page.getByText('Dites pourquoi vous refusez : la personne qui reprend l’étape le lira.')).toBeVisible();
  await pane.getByTestId('task-pane-approve').click();
  await expect(page.getByText('Autorisé.')).toBeVisible({ timeout: 30000 });
  await expect(approval).toHaveCount(0);

  await page.goto(`/app/work-folders/${client.id}`);
  await openProcesses(page);
  await expect(run.getByText('Terminé').first()).toBeVisible({ timeout: 30000 });
  await page.screenshot({ path: 'test-results/processes/5-termine.png', fullPage: true });

  state = (await (await page.request.get(`/api/work-folders/${client.id}/processes`)).json()).runs[0];
  expect(state.status).toBe('done');
  expect(state.history.map((entry: { node: string; port: string }) => `${entry.node}:${entry.port}`)).toEqual([
    'start:next', 'brief:next', 'check:no', 'brief:next', 'check:yes', 'tell:next', 'end:end',
  ]);
  expect(errors).toEqual([]);
});

// Trou n°13, lot 4 : « Nouveau processus » propose un dessin vide, le modèle prospect, ou l'IA.
test('The list of processes scrolls on its own, inside the window', async ({ page }) => {
  await page.setViewportSize({ width: 1280, height: 500 });
  await page.goto('/app/processes');
  const list = page.getByTestId('processes-list');
  await expect(list).toBeVisible({ timeout: 30000 });
  const box = await list.evaluate((element) => ({
    overflow: getComputedStyle(element).overflowY,
    bottom: element.getBoundingClientRect().bottom,
  }));
  expect(box.overflow).toBe('auto');
  expect(box.bottom).toBeLessThanOrEqual(500);
});

// 05/11, lot 2: a choice asks a person to pick one of named answers; the run follows that answer's arrow.
test('A choice is answered with one button per answer, and the process follows the answer picked', async ({ page, baseURL }) => {
  const errors: string[] = [];
  page.on('pageerror', (error) => errors.push(error.message));
  await page.goto('/app/work-folders');
  await api(page, baseURL, 'put', '/api/account', { language: 'fr-FR' });
  const name = `Choix de BU ${Date.now()}`;

  const process = await api(page, baseURL, 'post', '/api/processes', {
    name,
    nodes: [
      { id: 'start', type: 'start', x: 0, y: 0 },
      { id: 'bu', type: 'choice', label: 'Quelle BU ?', config: { who: launcher, options: ['Corporate', 'Pas de suite'] }, x: 300, y: 0 },
      { id: 'brief', type: 'task', label: 'Lire le brief', config: { who: launcher }, x: 600, y: 0 },
      { id: 'end', type: 'end', x: 600, y: 200 },
    ],
    edges: [
      { from: 'start', to: 'bu' },
      { from: 'bu', to: 'brief', port: 'option-0' },
      { from: 'bu', to: 'end', port: 'option-1' },
      { from: 'brief', to: 'end' },
    ],
  });

  // In « My tasks », the choice shows its answers as buttons.
  const client = await api(page, baseURL, 'post', '/api/work-folders', { name: `Client ${name}`, type: 'project' });
  const csrf = decodeURIComponent((await page.context().cookies()).find(c => c.name === 'csrf')?.value ?? '');
  const launched = await page.request.post(`/api/work-folders/${client.id}/processes`, {
    headers: { Origin: baseURL ?? '', 'X-CSRF-Token': csrf }, data: { process_id: process.id },
  });
  expect(launched.ok()).toBe(true);
  await page.goto('/app/tasks');
  const { pane: choicePane } = await openMine(page, 'Quelle BU ?', name);
  await expect(choicePane.getByRole('button', { name: 'Pas de suite' })).toBeVisible({ timeout: 30000 });
  await page.screenshot({ path: 'test-results/processes/11-choix-mes-taches.png', fullPage: true });

  // Answered from the folder's tab: « Pas de suite » goes straight to the end.
  await page.goto(`/app/work-folders/${client.id}`);
  await openProcesses(page);
  const run = page.getByTestId('workflow').first();
  await openYourTurn(page);
  await expect(run.getByRole('button', { name: 'Corporate' })).toBeVisible({ timeout: 30000 });
  await page.screenshot({ path: 'test-results/processes/12-choix-dossier.png', fullPage: true });
  await run.getByRole('button', { name: 'Pas de suite' }).click();
  await expect(run.getByText('Terminé').first()).toBeVisible({ timeout: 30000 });

  const state = (await (await page.request.get(`/api/work-folders/${client.id}/processes`)).json()).runs[0];
  expect(state.history.map((entry: { node: string; port: string }) => `${entry.node}:${entry.port}`)).toEqual([
    'start:next', 'bu:option-1', 'end:end',
  ]);
  expect(state.steps.brief).toBeUndefined();

  // Answered from « My tasks »: the step the answer opens shows there without reloading the page.
  const again = await page.request.post(`/api/work-folders/${client.id}/processes`, {
    headers: { Origin: baseURL ?? '', 'X-CSRF-Token': csrf }, data: { process_id: process.id },
  });
  expect(again.ok()).toBe(true);
  await page.goto('/app/tasks');
  const { pane: againPane } = await openMine(page, 'Quelle BU ?', name);
  await againPane.getByRole('button', { name: 'Corporate' }).click({ timeout: 30000 });
  await expect(page.getByTestId('my-tasks-row').filter({ hasText: 'Lire le brief' }).filter({ hasText: name })).toBeVisible({ timeout: 30000 });
  expect(errors).toEqual([]);
});

// 05/11, lot 2: « Designate » makes someone the role later blocks are given to.
test('A designation picks a person, and the blocks given to that role go to them', async ({ page, baseURL }) => {
  const errors: string[] = [];
  page.on('pageerror', (error) => errors.push(error.message));
  await page.goto('/app/work-folders');
  await api(page, baseURL, 'put', '/api/account', { language: 'fr-FR' });
  const name = `Reco désignée ${Date.now()}`;
  const process = await api(page, baseURL, 'post', '/api/processes', {
    name,
    nodes: [
      { id: 'start', type: 'start', x: 0, y: 0 },
      { id: 'pick', type: 'designate', label: 'Qui mène la reco ?', config: { who: launcher, among: [launcher], becomes: 'Responsable reco' }, x: 300, y: 0 },
      { id: 'write', type: 'task', label: 'Écrire la reco', config: { who: { type: 'role', id: 'Responsable reco' } }, x: 600, y: 0 },
      { id: 'end', type: 'end', x: 900, y: 0 },
    ],
    edges: [
      { from: 'start', to: 'pick' }, { from: 'pick', to: 'write' }, { from: 'write', to: 'end' },
    ],
  });

  // Launched: « My tasks » offers the people as buttons; the one picked gets the role's task.
  const client = await api(page, baseURL, 'post', '/api/work-folders', { name: `Client ${name}`, type: 'project' });
  const csrf = decodeURIComponent((await page.context().cookies()).find(c => c.name === 'csrf')?.value ?? '');
  const launched = await page.request.post(`/api/work-folders/${client.id}/processes`, {
    headers: { Origin: baseURL ?? '', 'X-CSRF-Token': csrf }, data: { process_id: process.id },
  });
  expect(launched.ok()).toBe(true);
  await page.goto('/app/tasks');
  const { pane: pick } = await openMine(page, 'Qui mène la reco ?', name);
  const me = (await (await page.request.get('/api/account')).json()).first_name;
  const person = pick.getByRole('button', { name: new RegExp(me) }).first();
  await expect(person).toBeVisible({ timeout: 30000 });
  await expect(pick.getByRole('button', { name: 'Terminer' })).toBeHidden();
  await page.screenshot({ path: 'test-results/processes/14-designer-mes-taches.png', fullPage: true });
  await person.click();
  await expect(page.getByTestId('my-tasks-row').filter({ hasText: 'Écrire la reco' }).filter({ hasText: name })).toBeVisible({ timeout: 30000 });

  const run = (await (await page.request.get(`/api/work-folders/${client.id}/processes`)).json()).runs[0];
  expect(run.steps.pick.status).toBe('done');
  expect(run.steps.write.assignee).toBe(run.launcher_id);
  expect(errors).toEqual([]);
});

test('An approval by everyone is set in the drawing and answered from « My tasks »', async ({ page, baseURL }) => {
  const errors: string[] = [];
  page.on('pageerror', (error) => errors.push(error.message));
  await page.goto('/app/work-folders');
  await api(page, baseURL, 'put', '/api/account', { language: 'fr-FR' });
  const name = `Visuels par tous ${Date.now()}`;
  const process = await api(page, baseURL, 'post', '/api/processes', {
    name,
    nodes: [
      { id: 'start', type: 'start', x: 0, y: 0 },
      { id: 'check', type: 'approval', label: 'Les visuels', config: { who: launcher, mode: 'all', others: [] }, x: 300, y: 0 },
      { id: 'end', type: 'end', x: 600, y: 0 },
    ],
    edges: [{ from: 'start', to: 'check' }, { from: 'check', to: 'end', port: 'yes' }],
  });

  const client = await api(page, baseURL, 'post', '/api/work-folders', { name: `Client ${name}`, type: 'project' });
  const csrf = decodeURIComponent((await page.context().cookies()).find(c => c.name === 'csrf')?.value ?? '');
  const launched = await page.request.post(`/api/work-folders/${client.id}/processes`, {
    headers: { Origin: baseURL ?? '', 'X-CSRF-Token': csrf }, data: { process_id: process.id },
  });
  expect(launched.ok()).toBe(true);
  await page.goto('/app/tasks');
  const { row: approval, pane } = await openMine(page, 'Les visuels', name);
  await pane.getByTestId('task-pane-approve').click({ timeout: 30000 });
  await expect(approval).toBeHidden();

  const run = (await (await page.request.get(`/api/work-folders/${client.id}/processes`)).json()).runs[0];
  expect(run.steps.check.port).toBe('yes');
  expect(run.steps.check.task_ids).toHaveLength(1);
  expect(run.status).toBe('done');
  expect(errors).toEqual([]);
});

// 06/11, lot 2: « the first to come » starts its blocks at once; the first to end goes on, the others close.
test('The first to come goes on with the block that ends first and closes the other', async ({ page, baseURL }) => {
  const errors: string[] = [];
  page.on('pageerror', (error) => errors.push(error.message));
  await page.goto('/app/work-folders');
  await api(page, baseURL, 'put', '/api/account', { language: 'fr-FR' });
  const name = `Promesse ou relance ${Date.now()}`;
  const process = await api(page, baseURL, 'post', '/api/processes', {
    name,
    nodes: [
      { id: 'start', type: 'start', x: 0, y: 0 },
      { id: 'race', type: 'race', label: 'Promesse ou relance', x: 300, y: 0 },
      { id: 'signed', type: 'task', label: 'Recevoir la promesse signée', config: { who: launcher }, x: 600, y: 0 },
      { id: 'week', type: 'wait', label: 'Une semaine', config: { days: 7 }, x: 600, y: 150 },
      { id: 'end', type: 'end', x: 900, y: 0 },
    ],
    edges: [
      { from: 'start', to: 'race' }, { from: 'race', to: 'signed' }, { from: 'race', to: 'week' },
      { from: 'signed', to: 'end' }, { from: 'week', to: 'end' },
    ],
  });

  const client = await api(page, baseURL, 'post', '/api/work-folders', { name: `Client ${name}`, type: 'project' });
  await api(page, baseURL, 'post', `/api/work-folders/${client.id}/processes`, { process_id: process.id });
  const started = (await (await page.request.get(`/api/work-folders/${client.id}/processes`)).json()).runs[0];
  expect(started.steps.signed.status).toBe('active');
  expect(started.steps.week.status).toBe('active');

  // The signed promise comes first: the run goes on, the week no longer counts.
  await api(page, baseURL, 'patch', `/api/work-folder-tasks/${started.steps.signed.task_id}`, { status: 'done' });
  await page.goto(`/app/work-folders/${client.id}`);
  await openProcesses(page);
  const run = page.getByTestId('workflow').first();
  await expect(run.getByText('Terminé').first()).toBeVisible({ timeout: 30000 });
  await expect(await openPhases(page)).toContainText('Plus utile', { timeout: 30000 });
  await page.screenshot({ path: 'test-results/processes/17-premier-qui-arrive-dossier.png', fullPage: true });

  const state = (await (await page.request.get(`/api/work-folders/${client.id}/processes`)).json()).runs[0];
  expect(state.steps.week.status).toBe('skipped');
  expect(state.history.map((entry: { node: string; port: string }) => `${entry.node}:${entry.port}`)).toEqual([
    'start:next', 'race:next', 'signed:next', 'week:skipped', 'end:end',
  ]);
  expect(errors).toEqual([]);
});

// 07/11, lot 3: « at the same time » starts its blocks at once and goes on once they are all over.
test('At the same time starts its blocks together and goes on once they are all done', async ({ page, baseURL }) => {
  const errors: string[] = [];
  page.on('pageerror', (error) => errors.push(error.message));
  await page.goto('/app/work-folders');
  await api(page, baseURL, 'put', '/api/account', { language: 'fr-FR' });
  const name = `Production ${Date.now()}`;
  const process = await api(page, baseURL, 'post', '/api/processes', {
    name,
    nodes: [
      { id: 'start', type: 'start', x: 0, y: 0 },
      { id: 'both', type: 'together', label: 'Production', x: 300, y: 0 },
      { id: 'media', type: 'task', label: 'Préparer le plan média', config: { who: launcher }, x: 600, y: 0 },
      { id: 'visuals', type: 'task', label: 'Créer les visuels', config: { who: launcher }, x: 600, y: 150 },
      { id: 'end', type: 'end', x: 900, y: 0 },
    ],
    edges: [
      { from: 'start', to: 'both' }, { from: 'both', to: 'media', port: 'next' },
      { from: 'both', to: 'visuals', port: 'next' }, { from: 'both', to: 'end', port: 'after' },
    ],
  });

  const client = await api(page, baseURL, 'post', '/api/work-folders', { name: `Client ${name}`, type: 'project' });
  await api(page, baseURL, 'post', `/api/work-folders/${client.id}/processes`, { process_id: process.id });
  const started = (await (await page.request.get(`/api/work-folders/${client.id}/processes`)).json()).runs[0];
  expect(started.steps.media.status).toBe('active');
  expect(started.steps.visuals.status).toBe('active');

  // One block done: the run still waits for the other.
  await api(page, baseURL, 'patch', `/api/work-folder-tasks/${started.steps.media.task_id}`, { status: 'done' });
  await page.goto(`/app/work-folders/${client.id}`);
  await openProcesses(page);
  await expect(await openPhases(page)).toContainText('Attend que tout soit fini', { timeout: 30000 });
  await page.screenshot({ path: 'test-results/processes/20-en-meme-temps-dossier.png', fullPage: true });

  await api(page, baseURL, 'patch', `/api/work-folder-tasks/${started.steps.visuals.task_id}`, { status: 'done' });
  await page.reload();
  await openProcesses(page);
  await expect(page.getByTestId('workflow').first().getByText('Terminé').first()).toBeVisible({ timeout: 30000 });
  const state = (await (await page.request.get(`/api/work-folders/${client.id}/processes`)).json()).runs[0];
  expect(state.history.at(-2)).toMatchObject({ node: 'both', port: 'after' });
  expect(errors).toEqual([]);
});

// 06/11, lot 2: a reminder, someone told when late, and people forbidden, set in the panel and in the text.
test('A block forbidden to whoever launches is never given to them, and its reminder and lateness are set', async ({ page, baseURL }) => {
  const errors: string[] = [];
  page.on('pageerror', (error) => errors.push(error.message));
  await page.goto('/app/work-folders');
  await api(page, baseURL, 'put', '/api/account', { language: 'fr-FR' });
  const name = `Ouvrir le poste ${Date.now()}`;
  const process = await api(page, baseURL, 'post', '/api/processes', {
    name,
    nodes: [
      { id: 'start', type: 'start', x: 0, y: 0 },
      { id: 'open', type: 'approval', label: 'Ouvrir le poste', config: {
        who: launcher, due_days: 2, remind_days: 3, late_who: launcher, forbidden: [launcher],
      }, x: 300, y: 0 },
      { id: 'end', type: 'end', x: 600, y: 0 },
    ],
    edges: [{ from: 'start', to: 'open' }, { from: 'open', to: 'end', port: 'yes' }],
  });
  expect(process.nodes[1].config.forbidden).toEqual([{ type: 'launcher', id: null }]);

  // Only the launcher could take it, and the launcher is forbidden: the run stops and says why.
  const client = await api(page, baseURL, 'post', '/api/work-folders', { name: `Client ${name}`, type: 'project' });
  await api(page, baseURL, 'post', `/api/work-folders/${client.id}/processes`, { process_id: process.id });
  await page.goto(`/app/work-folders/${client.id}`);
  await openProcesses(page);
  await expect(await openPhases(page)).toContainText('Toutes les personnes qui pourraient prendre cette étape en sont exclues.', { timeout: 30000 });
  await page.screenshot({ path: 'test-results/processes/19-interdit-arrete.png', fullPage: true });
  expect(errors).toEqual([]);
});

// 07/11, lot 3: the form filled at launch; its answers name the blocks, and show on the run.
test('The form at launch is filled in the folder, and its answers fill the blocks', async ({ page, baseURL }) => {
  const errors: string[] = [];
  page.on('pageerror', (error) => errors.push(error.message));
  await page.goto('/app/work-folders');
  await api(page, baseURL, 'put', '/api/account', { language: 'fr-FR' });
  const name = `Prospect fiche ${Date.now()}`;
  const process = await api(page, baseURL, 'post', '/api/processes', {
    name,
    ask: [{ label: 'Nom du prospect', type: 'text' }, { label: 'Digital', type: 'yesno' }],
    nodes: [
      { id: 'start', type: 'start', x: 0, y: 0 },
      { id: 'call', type: 'task', label: 'Appeler {nom du prospect}', config: { who: launcher }, x: 300, y: 0 },
      { id: 'end', type: 'end', x: 600, y: 0 },
    ],
    edges: [{ from: 'start', to: 'call' }, { from: 'call', to: 'end' }],
  });

  // Launched with its answers (the Chat asks them); the task is named from the answer.
  const client = await api(page, baseURL, 'post', '/api/work-folders', { name: `Client ${name}`, type: 'project' });
  await launchWorkflow(page, baseURL, client.id, name, { 'Nom du prospect': 'Orange', Digital: 'yes' });
  const run = page.getByTestId('workflow').first();
  await expect(run).toContainText('Appeler Orange', { timeout: 30000 });
  const started = (await (await page.request.get(`/api/work-folders/${client.id}/processes`)).json()).runs[0];
  expect(started.process_id).toBe(process.id);
  expect(started.answers.map((answer: { value: string }) => answer.value)).toEqual(['Orange', 'yes']);
  const task = await (await page.request.get(`/api/work-folder-tasks/${started.steps.call.task_id}`)).json();
  expect(JSON.stringify(task)).toContain('Appeler Orange');
  await page.screenshot({ path: 'test-results/processes/27-fiche-lancee.png', fullPage: true });
  expect(errors).toEqual([]);
});

// 07/11, lot 3: « If » decides alone from the form; only the way it chose runs.
test('If decides from the form at launch, and only its way runs', async ({ page, baseURL }) => {
  const errors: string[] = [];
  page.on('pageerror', (error) => errors.push(error.message));
  await page.goto('/app/work-folders');
  await api(page, baseURL, 'put', '/api/account', { language: 'fr-FR' });
  const name = `Prospect si ${Date.now()}`;
  const process = await api(page, baseURL, 'post', '/api/processes', {
    name,
    ask: [{ label: 'Digital', type: 'yesno' }, { label: 'Budget', type: 'text' }],
    nodes: [
      { id: 'start', type: 'start', x: 0, y: 0 },
      { id: 'si', type: 'if', config: { question: 'Digital', op: '=', value: 'oui' }, x: 0, y: 0 },
      { id: 'plan', type: 'task', label: 'Plan média digital', config: { who: launcher }, x: 0, y: 0 },
      { id: 'print', type: 'task', label: 'Plan média print', config: { who: launcher }, x: 0, y: 0 },
      { id: 'end', type: 'end', x: 0, y: 0 },
    ],
    edges: [
      { from: 'start', to: 'si' }, { from: 'si', to: 'plan', port: 'yes' }, { from: 'si', to: 'print', port: 'no' },
      { from: 'plan', to: 'end' }, { from: 'print', to: 'end' },
    ],
  });
  expect(process.nodes.find((node: { id: string }) => node.id === 'si').label).toBe('{Digital} = oui');

  // In the folder: « Oui » takes the digital way only.
  const client = await api(page, baseURL, 'post', '/api/work-folders', { name: `Client ${name}`, type: 'project' });
  await launchWorkflow(page, baseURL, client.id, name, { Digital: 'yes', Budget: '6 000 000' });
  await expect(page.getByTestId('workflow').first()).toContainText('Plan média digital', { timeout: 30000 });
  // The way not taken is folded under « steps outside this path ».
  const run = await openPhases(page);
  await expect(run.locator('li', { hasText: 'Digital = oui' })).toContainText('Oui', { timeout: 30000 });
  await run.getByTestId('work-process-offpath').getByRole('button').click();
  await expect(run.locator('li', { hasText: 'Plan média print' })).toBeVisible();
  await run.screenshot({ path: 'test-results/processes/29-si-lance.png' });
  const started = (await (await page.request.get(`/api/work-folders/${client.id}/processes`)).json()).runs[0];
  expect(started.steps.si.port).toBe('yes');
  expect(started.steps.print).toBeUndefined();
  expect(errors).toEqual([]);
});

// 07/11, lot 3: a phase groups blocks under a name, on the cards, in the text and in the folder.
test('A phase groups its blocks under its name', async ({ page, baseURL }) => {
  const errors: string[] = [];
  page.on('pageerror', (error) => errors.push(error.message));
  await page.goto('/app/work-folders');
  await api(page, baseURL, 'put', '/api/account', { language: 'fr-FR' });
  const name = `Prospect phase ${Date.now()}`;
  await api(page, baseURL, 'post', '/api/processes', {
    name,
    nodes: [
      { id: 'start', type: 'start', x: 0, y: 0 },
      { id: 'write', type: 'task', label: 'Écrire la reco', config: { who: launcher, phase: 'Recommandation' }, x: 0, y: 0 },
      { id: 'check', type: 'task', label: 'Relire la reco', config: { who: launcher, phase: 'Recommandation' }, x: 0, y: 0 },
      { id: 'end', type: 'end', x: 0, y: 0 },
    ],
    edges: [{ from: 'start', to: 'write' }, { from: 'write', to: 'check' }, { from: 'check', to: 'end' }],
  });

  const client = await api(page, baseURL, 'post', '/api/work-folders', { name: `Client ${name}`, type: 'project' });
  await launchWorkflow(page, baseURL, client.id, name);
  const run = page.getByTestId('workflow').first();
  await expect(run).toContainText('Écrire la reco', { timeout: 30000 });
  await run.screenshot({ path: 'test-results/processes/34-phase-dossier.png' });
  expect(errors).toEqual([]);
});

// 08/11, lot 3: « For each » repeats its blocks for each item of a list answered at launch.
test('For each repeats its blocks for each item of the list', async ({ page, baseURL }) => {
  const errors: string[] = [];
  page.on('pageerror', (error) => errors.push(error.message));
  await page.goto('/app/work-folders');
  await api(page, baseURL, 'put', '/api/account', { language: 'fr-FR' });
  const name = `Entretiens ${Date.now()}`;
  await api(page, baseURL, 'post', '/api/processes', {
    name,
    ask: [{ label: 'Candidats', type: 'text' }],
    nodes: [
      { id: 'start', type: 'start', x: 0, y: 0 },
      { id: 'each', type: 'each', config: { list: 'Candidats', mode: 'together' }, x: 0, y: 0 },
      { id: 'call', type: 'task', label: 'Appeler {candidats}', config: { who: launcher }, x: 0, y: 0 },
      { id: 'note', type: 'task', label: 'Noter {candidats}', config: { who: launcher }, x: 0, y: 0 },
      { id: 'end', type: 'end', x: 0, y: 0 },
    ],
    edges: [
      { from: 'start', to: 'each' }, { from: 'each', to: 'call', port: 'next' }, { from: 'call', to: 'note' },
      { from: 'each', to: 'end', port: 'after' },
    ],
  });

  const client = await api(page, baseURL, 'post', '/api/work-folders', { name: `Client ${name}`, type: 'project' });
  await launchWorkflow(page, baseURL, client.id, name, { Candidats: 'Awa, Kofi' });
  const run = await openPhases(page);
  await expect(run).toContainText('Appeler Awa', { timeout: 30000 });
  await expect(run).toContainText('Appeler Kofi');
  await expect(run).toContainText('Pour chaque : Awa, Kofi');
  await run.screenshot({ path: 'test-results/processes/36-pour-chaque-dossier.png' });
  expect(errors).toEqual([]);
});

// 08/11, lot 4: a meeting to hold and a document to bring, each a task the folder brings to an end.
test('Meeting and Document wait for the folder, a meeting held elsewhere is closed by hand', async ({ page, baseURL }) => {
  const errors: string[] = [];
  page.on('pageerror', (error) => errors.push(error.message));
  await page.goto('/app/work-folders');
  await api(page, baseURL, 'put', '/api/account', { language: 'fr-FR' });
  const name = `Brief ${Date.now()}`;
  const process = await api(page, baseURL, 'post', '/api/processes', {
    name,
    nodes: [
      { id: 'start', type: 'start', x: 0, y: 0 },
      { id: 'meet', type: 'meeting', label: 'Éclaircir le brief', config: { who: launcher, due_days: 3 }, x: 0, y: 0 },
      { id: 'doc', type: 'document', label: 'Le brief signé', config: { who: launcher }, x: 0, y: 0 },
      { id: 'end', type: 'end', x: 0, y: 0 },
    ],
    edges: [{ from: 'start', to: 'meet' }, { from: 'meet', to: 'doc' }, { from: 'doc', to: 'end' }],
  });

  const client = await api(page, baseURL, 'post', '/api/work-folders', { name: `Client ${name}`, type: 'project' });
  const run = await api(page, baseURL, 'post', `/api/work-folders/${client.id}/processes`, { process_id: process.id });
  await page.goto(`/app/work-folders/${client.id}`);
  await openProcesses(page);
  await expect(await openPhases(page)).toContainText('en attente de la transcription de la réunion', { timeout: 30000 });

  // Held outside Portia: its task closed by hand, the document is awaited next.
  await api(page, baseURL, 'patch', `/api/work-folder-tasks/${run.steps.meet.task_id}`, { status: 'done' });
  await page.reload();
  await openProcesses(page);
  await expect(await openPhases(page)).toContainText('en attente du document', { timeout: 30000 });
  await page.getByTestId('work-process').screenshot({ path: 'test-results/processes/41-reunion-document-dossier.png' });
  expect(errors).toEqual([]);
});

// 08/11, lot 4: the client answered by e-mail or on the phone; noted in the folder, the process goes on.
test('The client answer received outside Portia is noted in the folder', async ({ page, baseURL }) => {
  const errors: string[] = [];
  page.on('pageerror', (error) => errors.push(error.message));
  await page.goto('/app/work-folders');
  await api(page, baseURL, 'put', '/api/account', { language: 'fr-FR' });
  const name = `Offre ${Date.now()}`;
  const process = await api(page, baseURL, 'post', '/api/processes', {
    name,
    nodes: [
      { id: 'start', type: 'start', x: 0, y: 0 },
      { id: 'review', type: 'client', label: 'L’offre', x: 0, y: 0 },
      { id: 'redo', type: 'task', label: 'Revoir l’offre', config: { who: launcher }, x: 0, y: 0 },
      { id: 'end', type: 'end', x: 0, y: 0 },
    ],
    edges: [
      { from: 'start', to: 'review' }, { from: 'review', to: 'end', port: 'yes' },
      { from: 'review', to: 'redo', port: 'no' }, { from: 'redo', to: 'end' },
    ],
  });
  const client = await api(page, baseURL, 'post', '/api/work-folders', { name: `Client ${name}`, type: 'project' });
  await api(page, baseURL, 'post', `/api/work-folders/${client.id}/processes`, { process_id: process.id });

  await page.goto(`/app/work-folders/${client.id}`);
  await openProcesses(page);
  const run = page.getByTestId('workflow').first();
  await openYourTurn(page);
  await expect(run).toContainText('Réponse reçue ? Notez-la ici.', { timeout: 30000 });
  await run.getByPlaceholder('Note (facultatif)').fill('Trop cher, au téléphone');
  await run.screenshot({ path: 'test-results/processes/42-avis-hors-portia.png' });
  await run.getByRole('button', { name: 'Réponse : changements demandés' }).click();
  await expect(run).not.toContainText('Réponse reçue ? Notez-la ici.', { timeout: 30000 });
  const phases = await openPhases(page);
  await expect(phases).toContainText('Modifications demandées, notées par', { timeout: 30000 });
  await expect(phases).toContainText('« Trop cher, au téléphone »');
  await expect(phases).toContainText('Revoir l’offre');
  await phases.screenshot({ path: 'test-results/processes/43-avis-note.png' });
  expect(errors).toEqual([]);
});

test('The Folder block makes the subfolders and puts the client in a team', async ({ page, baseURL }) => {
  const errors: string[] = [];
  page.on('pageerror', (error) => errors.push(error.message));
  await page.goto('/app/work-folders');
  await api(page, baseURL, 'put', '/api/account', { language: 'fr-FR' });
  const name = `Dossier ${Date.now()}`;
  const team = await api(page, baseURL, 'post', '/api/work-folders', { name: `Équipe ${name}`, type: 'team' });
  const process = await api(page, baseURL, 'post', '/api/processes', {
    name,
    nodes: [
      { id: 'start', type: 'start', x: 0, y: 0 },
      { id: 'prepare', type: 'folder', label: 'Préparer le dossier', config: { subfolders: ['Brief', 'Budget'], team: team.name }, x: 0, y: 0 },
      { id: 'end', type: 'end', x: 0, y: 0 },
    ],
    edges: [{ from: 'start', to: 'prepare' }, { from: 'prepare', to: 'end' }],
  });

  const client = await api(page, baseURL, 'post', '/api/work-folders', { name: `Client ${name}`, type: 'project' });
  await api(page, baseURL, 'post', `/api/work-folders/${client.id}/processes`, { process_id: process.id });
  await page.goto(`/app/work-folders/${client.id}`);
  await openProcesses(page);
  const run = await openPhases(page);
  await expect(run).toContainText('Sous-dossiers créés : Brief, Budget', { timeout: 30000 });
  await expect(run).toContainText(`Rangé dans Équipe ${name}`);
  await run.screenshot({ path: 'test-results/processes/46-bloc-dossier-fait.png' });
  const moved = await (await page.request.get(`/api/work-folders/${client.id}`)).json();
  expect(moved.parent?.id).toBe(team.id);
  expect(errors).toEqual([]);
});

test('An optional step is skipped and an on-demand one asked for in the folder; a milestone is ticked', async ({ page, baseURL }) => {
  const errors: string[] = [];
  page.on('pageerror', (error) => errors.push(error.message));
  await page.goto('/app/work-folders');
  await api(page, baseURL, 'put', '/api/account', { language: 'fr-FR' });
  const name = `Arrivée ${Date.now()}`;
  const process = await api(page, baseURL, 'post', '/api/processes', {
    name,
    nodes: [
      { id: 'start', type: 'start', x: 0, y: 0 },
      { id: 'laptop', type: 'task', label: 'Commander un ordinateur', config: { who: launcher, optional: true }, x: 0, y: 0 },
      { id: 'crm', type: 'task', label: 'Former au CRM', config: { who: launcher, on_demand: true }, x: 0, y: 0 },
      { id: 'mark', type: 'milestone', label: 'Accueil fini', x: 0, y: 0 },
      { id: 'end', type: 'end', x: 0, y: 0 },
    ],
    edges: [{ from: 'start', to: 'laptop' }, { from: 'laptop', to: 'crm' }, { from: 'crm', to: 'mark' }, { from: 'mark', to: 'end' }],
  });
  const client = await api(page, baseURL, 'post', '/api/work-folders', { name: `Client ${name}`, type: 'project' });
  await api(page, baseURL, 'post', `/api/work-folders/${client.id}/processes`, { process_id: process.id });
  await page.goto(`/app/work-folders/${client.id}`);
  await openProcesses(page);
  // Asked for from the « Phases » pane; the optional step under way is skipped from the card's « À vous ».
  const run = page.getByTestId('workflow').first();
  const phases = await openPhases(page);
  await expect(phases).toContainText('Facultative, non demandée', { timeout: 30000 });
  await phases.getByRole('button', { name: 'Demander cette étape' }).click();
  await expect(phases).toContainText('Demandée', { timeout: 30000 });
  await phases.screenshot({ path: 'test-results/processes/49-facultatif-dossier.png' });
  await openYourTurn(page);
  await run.getByRole('button', { name: 'Passer cette étape' }).first().click();
  await expect(phases).toContainText('Passée par', { timeout: 30000 });
  await expect(run.getByRole('button', { name: 'Passer cette étape' })).toHaveCount(0);
  await run.screenshot({ path: 'test-results/processes/50-facultatif-passee.png' });
  expect(errors).toEqual([]);
});

test('A step that opens when an event comes waits for it in the folder', async ({ page, baseURL }) => {
  const errors: string[] = [];
  page.on('pageerror', (error) => errors.push(error.message));
  await page.goto('/app/work-folders');
  await api(page, baseURL, 'put', '/api/account', { language: 'fr-FR' });
  const name = `Devis ${Date.now()}`;
  const process = await api(page, baseURL, 'post', '/api/processes', {
    name,
    nodes: [
      { id: 'start', type: 'start', x: 0, y: 0 },
      { id: 'prod', type: 'task', label: 'Lancer la production', config: { who: launcher, when: 'folder.document_added' }, x: 0, y: 0 },
      { id: 'end', type: 'end', x: 0, y: 0 },
    ],
    edges: [{ from: 'start', to: 'prod' }, { from: 'prod', to: 'end' }],
  });
  const client = await api(page, baseURL, 'post', '/api/work-folders', { name: `Client ${name}`, type: 'project' });
  await api(page, baseURL, 'post', `/api/work-folders/${client.id}/processes`, { process_id: process.id });
  await page.goto(`/app/work-folders/${client.id}`);
  await openProcesses(page);
  const run = page.getByTestId('workflow').first();
  await expect(run).toContainText('S’ouvre quand : un document ajouté au dossier', { timeout: 30000 });
  await run.screenshot({ path: 'test-results/processes/51-ouvre-quand.png' });
  expect(errors).toEqual([]);
});

test('A step is added to a running folder only, before a step not reached yet', async ({ page, baseURL }) => {
  const errors: string[] = [];
  page.on('pageerror', (error) => errors.push(error.message));
  await page.goto('/app/work-folders');
  await api(page, baseURL, 'put', '/api/account', { language: 'fr-FR' });
  const name = `Ajout ${Date.now()}`;
  const process = await api(page, baseURL, 'post', '/api/processes', {
    name,
    nodes: [
      { id: 'start', type: 'start', x: 0, y: 0 },
      { id: 'brief', type: 'task', label: 'Lire le brief', config: { who: launcher }, x: 0, y: 0 },
      { id: 'reco', type: 'task', label: 'Écrire la reco', config: { who: launcher }, x: 0, y: 0 },
      { id: 'end', type: 'end', x: 0, y: 0 },
    ],
    edges: [{ from: 'start', to: 'brief' }, { from: 'brief', to: 'reco' }, { from: 'reco', to: 'end' }],
  });
  const client = await api(page, baseURL, 'post', '/api/work-folders', { name: `Client ${name}`, type: 'project' });
  await api(page, baseURL, 'post', `/api/work-folders/${client.id}/processes`, { process_id: process.id });
  await page.goto(`/app/work-folders/${client.id}`);
  await openProcesses(page);
  const run = await openPhases(page);
  await expect(run).toContainText('Écrire la reco', { timeout: 30000 });
  await run.getByRole('button', { name: 'Ajouter une étape avant' }).first().click();
  await run.getByPlaceholder('Ce qu’il faut faire').fill('Appeler le client');
  // 09/11: the days field is named on screen.
  await run.getByLabel('Échéance').fill('3');
  await run.screenshot({ path: 'test-results/processes/52-ajout-etape.png' });
  await run.getByRole('button', { name: 'Ajouter', exact: true }).click();
  await expect(run).toContainText('Appeler le client', { timeout: 30000 });
  await expect(run).toContainText('Ajoutée à ce dossier par');
  await run.screenshot({ path: 'test-results/processes/53-ajout-etape-fait.png' });
  const model = await (await page.request.get('/api/processes')).json();
  expect(model.data.find((item: { id: string }) => item.id === process.id).nodes).toHaveLength(4);
  // 09/11: ticked in the project's « À faire », the step opens the added one, shown without reloading.
  await page.goto(`/app/work-folders/${client.id}?tab=todo`);
  const brief = page.getByTestId('project-task').filter({ hasText: 'Lire le brief' });
  await brief.getByRole('button', { name: 'Terminer' }).click();
  await expect(page.getByTestId('project-task').filter({ hasText: 'Appeler le client' })).toBeVisible({ timeout: 30000 });
  expect(errors).toEqual([]);
});

// Lot 1 de la refonte (09/11) : une tâche s'ouvre dans la même fiche à droite, depuis Mes tâches,
// la liste d'un dossier ou une étape de processus ; la liste reste à l'écran.
test('A task opens in the card on the right, from My tasks, a folder and a process step', async ({ page, baseURL }) => {
  const errors: string[] = [];
  page.on('pageerror', (error) => errors.push(error.message));
  await page.goto('/app/work-folders');
  await api(page, baseURL, 'put', '/api/account', { language: 'fr-FR' });
  const name = `Fiche ${Date.now()}`;
  const process = await api(page, baseURL, 'post', '/api/processes', {
    name,
    nodes: [
      { id: 'start', type: 'start', x: 0, y: 0 },
      { id: 'quote', type: 'task', label: 'Préparer le devis', config: { who: launcher }, x: 0, y: 0 },
      { id: 'check', type: 'approval', label: 'Valider le devis', config: { who: launcher }, x: 0, y: 0 },
      { id: 'end', type: 'end', x: 0, y: 0 },
    ],
    edges: [{ from: 'start', to: 'quote' }, { from: 'quote', to: 'check' }, { from: 'check', to: 'end', port: 'yes' }, { from: 'check', to: 'quote', port: 'no' }],
  });
  const client = await api(page, baseURL, 'post', '/api/work-folders', { name: `Client ${name}`, type: 'project' });
  await api(page, baseURL, 'post', `/api/work-folders/${client.id}/processes`, { process_id: process.id });

  // From « Mes tâches »: the card opens on the right, the list stays.
  await page.goto('/app/tasks');
  const card = page.getByTestId('task-pane');
  await page.locator('li', { hasText: 'Préparer le devis' }).filter({ hasText: name }).getByText('Préparer le devis').click();
  await expect(card.locator('#task-pane-title')).toHaveValue('Préparer le devis', { timeout: 30000 });
  await expect(card.getByTestId('task-pane-process')).toContainText(name);
  // Finishing pass (10/11): the card says where the task stands in its process.
  await expect(card.getByTestId('task-pane-process')).toContainText('Étape 1');
  await expect(page).toHaveURL(/\/app\/tasks$/);
  await page.screenshot({ path: 'test-results/processes/70-fiche-mes-taches.png' });

  // Ticked in the card: the process opens the approval, which the list shows at once.
  await card.getByRole('button', { name: 'Terminer' }).click();
  const approval = page.locator('li', { hasText: 'Valider le devis' }).filter({ hasText: name });
  await expect(approval).toBeVisible({ timeout: 30000 });

  // The approval answered in the card.
  await approval.getByText('Valider le devis').click();
  await expect(card.locator('#task-pane-title')).toHaveValue('Valider le devis', { timeout: 30000 });
  await expect(card.getByTestId('task-pane-answer')).toBeVisible();
  await page.screenshot({ path: 'test-results/processes/71-fiche-decision.png' });
  await card.getByRole('button', { name: 'Autoriser' }).click();
  await expect(page.getByText('Autorisé.')).toBeVisible({ timeout: 30000 });
  await expect(card.getByTestId('task-pane-answer')).toHaveCount(0, { timeout: 30000 });
  await expect(approval).toHaveCount(0, { timeout: 30000 });


  // From the project's « À faire »: the card, and the project still on screen.
  await page.goto(`/app/work-folders/${client.id}?tab=todo`);
  await expect(page.getByTestId('project-todo')).toBeVisible({ timeout: 30000 });
  const folderUrl = page.url();
  await page.getByRole('button', { name: /Faites ·/ }).click();
  await page.getByTestId('project-task').filter({ hasText: 'Valider le devis' }).getByText('Valider le devis').click();
  await expect(card.locator('#task-pane-title')).toHaveValue('Valider le devis', { timeout: 30000 });
  expect(page.url()).toBe(folderUrl);
  await page.screenshot({ path: 'test-results/processes/72-fiche-dossier.png' });

  // A property changed in the card is saved at once; an approval keeps its fields under « More details ».
  await card.getByTestId('task-pane-more-details').click();
  await card.locator('#task-pane-description').fill('Envoyé au client le 9 novembre.');
  await card.locator('#task-pane-title').click();
  const run = (await (await page.request.get(`/api/work-folders/${client.id}/processes`)).json()).runs[0];
  await expect.poll(async () => {
    const tasks = (await (await page.request.get(`/api/work-folders/${run.task_folder_id}/tasks?limit=50`)).json()).data ?? [];
    return tasks.find((task: { title: string }) => task.title === 'Valider le devis')?.description;
  }, { timeout: 15000 }).toBe('Envoyé au client le 9 novembre.');
  expect(errors).toEqual([]);
});

// 09/11 : un processus arrêté à la main ferme les tâches de ses étapes en cours.
test('A process stopped by hand closes the tasks of its steps under way', async ({ page, baseURL }) => {
  await page.goto('/app/work-folders');
  await api(page, baseURL, 'put', '/api/account', { language: 'fr-FR' });
  const name = `Arrêt ${Date.now()}`;
  const process = await api(page, baseURL, 'post', '/api/processes', {
    name,
    nodes: [
      { id: 'start', type: 'start', x: 0, y: 0 },
      { id: 'brief', type: 'task', label: 'Relire le brief', config: { who: launcher }, x: 0, y: 0 },
      { id: 'end', type: 'end', x: 0, y: 0 },
    ],
    edges: [{ from: 'start', to: 'brief' }, { from: 'brief', to: 'end' }],
  });
  const client = await api(page, baseURL, 'post', '/api/work-folders', { name: `Client ${name}`, type: 'project' });
  const run = (await api(page, baseURL, 'post', `/api/work-folders/${client.id}/processes`, { process_id: process.id })).run
    ?? (await (await page.request.get(`/api/work-folders/${client.id}/processes`)).json()).runs[0];
  const mine = async () => JSON.stringify((await (await page.request.get('/api/work-folder-tasks/mine')).json()).data ?? []);
  expect(await mine()).toContain(name);

  // « Projets », lot 3: « À faire » reads the run under way at a glance.
  await page.goto(`/app/work-folders/${client.id}?tab=todo`);
  const strip = page.getByTestId('folder-overview-run');
  await expect(strip).toContainText(name, { timeout: 30000 });
  await expect(strip).toContainText('Relire le brief');
  await expect(strip).toContainText('0/1');
  await page.screenshot({ path: 'test-results/processes/90-projet-a-faire.png', fullPage: true });

  await api(page, baseURL, 'post', `/api/processes/runs/${run.id}/cancel`, { node: '' });

  expect(await mine()).not.toContain(name);
  await page.goto(`/app/work-folders/${client.id}?tab=todo`);
  await expect(page.getByTestId('project-todo')).toBeVisible({ timeout: 30000 });
  await expect(page.getByTestId('folder-overview-run')).toHaveCount(0);
  await openProcesses(page);
  await expect(await openPhases(page)).toContainText('Arrêtée avec le processus', { timeout: 30000 });
  await page.screenshot({ path: 'test-results/processes/91-dossier-activite.png', fullPage: true });
});

// Lot 2 de la refonte (09/11) : Mes tâches par moment, la recherche, l'ajout rapide dans « Personnel », les faites.
test('My tasks reads by moment, searches, adds to the personal folder and lists what is done', async ({ page, baseURL }) => {
  const errors: string[] = [];
  page.on('pageerror', (error) => errors.push(error.message));
  await page.goto('/app/work-folders');
  await api(page, baseURL, 'put', '/api/account', { language: 'fr-FR' });
  const stamp = Date.now();
  const day = (offset: number) => { const date = new Date(); date.setDate(date.getDate() + offset); return `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')}`; };
  const client = await api(page, baseURL, 'post', '/api/work-folders', { name: `Client Moments ${stamp}`, type: 'project' });
  const project = await api(page, baseURL, 'post', '/api/work-folders', { name: `Projet ${stamp}`, type: 'project', parent_id: client.id });
  const me = await (await page.request.get('/api/account')).json();
  const add = (title: string, extra: object) => api(page, baseURL, 'post', `/api/work-folders/${project.id}/tasks`, { title, assignee_id: me.id, ...extra });
  await add(`Retard ${stamp}`, { due_at: day(-3) });
  await add(`Jour ${stamp}`, { due_at: day(0) });
  await add(`Loin ${stamp}`, { due_at: day(30) });
  await add(`Fait ${stamp}`, { status: 'done' });

  await page.goto('/app/tasks');
  const group = (key: string) => page.locator(`section[data-group="${key}"]`);
  await expect(group('late').getByText(`Retard ${stamp}`)).toBeVisible({ timeout: 30000 });
  await expect(group('today').getByText(`Jour ${stamp}`)).toBeVisible();
  await expect(group('later').getByText(`Loin ${stamp}`)).toBeVisible();
  await expect(group('late').locator('li', { hasText: `Retard ${stamp}` })).toContainText(`Client Moments ${stamp} › Projet ${stamp}`);
  await page.screenshot({ path: 'test-results/processes/80-mes-taches-moments.png', fullPage: true });

  // The search keeps what it names.
  await page.getByPlaceholder('Rechercher...').fill(`Jour ${stamp}`);
  await expect(page.getByText(`Retard ${stamp}`)).toHaveCount(0);
  await expect(page.getByText(`Jour ${stamp}`)).toBeVisible();
  await page.getByPlaceholder('Rechercher...').fill('');

  // Added for today, in the person's own folder.
  await group('today').getByRole('button', { name: 'Ajouter pour aujourd’hui' }).click();
  await page.locator('#my-tasks-add-today').fill(`Rapide ${stamp}`);
  await page.locator('#my-tasks-add-today').press('Enter');
  const quick = group('today').locator('li', { hasText: `Rapide ${stamp}` });
  await expect(quick).toBeVisible({ timeout: 30000 });
  await expect(quick).toContainText('Personnel');

  // Done: the latest first.
  await page.getByRole('tab', { name: 'Terminées' }).click();
  await expect(page.getByText(`Fait ${stamp}`)).toBeVisible({ timeout: 30000 });
  await page.getByRole('tab', { name: /J’attends les autres/ }).click();
  await expect(page.getByRole('tab', { name: /J’attends les autres/ })).toHaveAttribute('aria-selected', 'true');
  await page.screenshot({ path: 'test-results/processes/81-mes-taches-attente.png', fullPage: true });
  expect(errors).toEqual([]);
});

// 30/12 : un processus programmé dit son heure de départ, et on la change sur sa fiche.
test('The hour of a process on a date is read and changed on its page', async ({ page, baseURL }) => {
  await page.goto('/app/work-folders');
  await api(page, baseURL, 'put', '/api/account', { language: 'fr-FR' });
  const name = `Paie ${Date.now()}`;
  await api(page, baseURL, 'post', '/api/processes', {
    name,
    starts: { event: 'schedule', at: '2099-12-01', every: 'month', on: name },
    nodes: [
      { id: 'start', type: 'start', x: 0, y: 0 },
      { id: 'pay', type: 'task', label: 'Préparer la paie', config: { who: launcher }, x: 0, y: 0 },
      { id: 'end', type: 'end', x: 0, y: 0 },
    ],
    edges: [{ from: 'start', to: 'pay' }, { from: 'pay', to: 'end' }],
  });

  await page.goto('/app/processes');
  await page.getByPlaceholder('Rechercher…').fill(name, { timeout: 30000 });
  await page.getByTestId('process-row').filter({ hasText: name }).click();
  const sheet = page.getByTestId('process-window');
  await expect(sheet).toContainText(`Chaque mois à partir du 01/12/2099 à 08:00, sur ${name}`);
  await sheet.getByLabel('Heure de départ').fill('14:30', { timeout: 15000 });
  await sheet.getByTestId('process-start-time').getByRole('button', { name: 'Enregistrer' }).click();
  await expect(sheet).toContainText('01/12/2099 à 14:30');
  await page.screenshot({ path: 'test-results/processes/107-heure-de-depart.png' });
  await page.setViewportSize({ width: 390, height: 844 });
  await page.screenshot({ path: 'test-results/processes/108-heure-de-depart-telephone.png' });
});

// Lot 6 de la refonte (09/11) : la liste dit comment chaque processus démarre, où il tourne, quand il a été lancé.
test('The list of processes says how each one starts, where it runs and when it was last launched', async ({ page, baseURL }) => {
  const errors: string[] = [];
  page.on('pageerror', (error) => errors.push(error.message));
  await page.goto('/app/work-folders');
  await api(page, baseURL, 'put', '/api/account', { language: 'fr-FR' });
  const stamp = Date.now();
  const name = `Liste ${stamp}`;
  // It starts alone only in a folder no other scenario makes.
  const process = await api(page, baseURL, 'post', '/api/processes', {
    name,
    starts: { event: 'folder.created', folder_type: 'top', in: `Nulle part ${stamp}` },
    nodes: [
      { id: 'start', type: 'start', x: 0, y: 0 },
      { id: 'call', type: 'task', label: 'Appeler le prospect', config: { who: launcher, phase: 'Avant-vente' }, x: 0, y: 0 },
      { id: 'end', type: 'end', x: 0, y: 0 },
    ],
    edges: [{ from: 'start', to: 'call' }, { from: 'call', to: 'end' }],
  });
  const client = await api(page, baseURL, 'post', '/api/work-folders', { name: `Client ${name}`, type: 'project' });
  await api(page, baseURL, 'post', `/api/work-folders/${client.id}/processes`, { process_id: process.id });

  await page.goto('/app/processes');
  await page.getByPlaceholder('Rechercher…').fill(name, { timeout: 30000 });
  const row = page.getByTestId('process-row').filter({ hasText: name });
  await expect(row).toHaveCount(1);
  await expect(row).toContainText('Projet créé');
  await expect(row.getByTitle('Quand un projet est créé dans Nulle part')).toBeVisible();
  await expect(row).toContainText('1 dossier');
  await expect(row).toContainText('Aujourd\'hui');
  await page.getByRole('tab', { name: 'En cours' }).click();
  await expect(row).toBeVisible();
  await page.getByRole('tab', { name: 'Démarrent seuls' }).click();
  await expect(row).toBeVisible();
  await page.getByPlaceholder('Rechercher…').fill('');
  await page.screenshot({ path: 'test-results/processes/99-liste-processus.png' });

  // Finishing pass (10/11): removing asks in a V5 window, not in the browser's own box.
  const line = page.getByTestId('process-row').filter({ hasText: name });
  await line.getByRole('button', { name: 'Options' }).click({ timeout: 30000 });
  await line.getByRole('menuitem', { name: 'Supprimer' }).click();
  const ask = page.getByRole('alertdialog');
  await expect(ask).toContainText('Supprimer le processus');
  await page.screenshot({ path: 'test-results/processes/102-supprimer-processus.png' });
  await ask.getByRole('button', { name: 'Annuler' }).click();
  await expect(line).toBeVisible();
  await line.getByRole('button', { name: 'Options' }).click();
  await line.getByRole('menuitem', { name: 'Supprimer' }).click();
  await page.getByRole('alertdialog').getByRole('button', { name: 'Supprimer' }).click();
  await expect(line).toHaveCount(0);
  expect(errors).toEqual([]);
});

// Yves, 10/11: a client sent to the trash takes its projects with it, and brings them back once restored.
test('A client in the trash takes its projects with it, and brings back only those', async ({ page, baseURL }) => {
  const errors: string[] = [];
  page.on('pageerror', (error) => errors.push(error.message));
  await page.goto('/app/work-folders');
  await api(page, baseURL, 'put', '/api/account', { language: 'fr-FR' });
  const stamp = Date.now();
  const client = await api(page, baseURL, 'post', '/api/work-folders', { name: `Corbeille ${stamp}`, type: 'project' });
  const kept = await api(page, baseURL, 'post', '/api/work-folders', { name: `Projet suivi ${stamp}`, type: 'project', parent_id: client.id });
  const before = await api(page, baseURL, 'post', '/api/work-folders', { name: `Projet déjà jeté ${stamp}`, type: 'project', parent_id: client.id });
  const csrf = decodeURIComponent((await page.context().cookies()).find(c => c.name === 'csrf')?.value ?? '');
  const headers = { Origin: baseURL ?? '', 'X-CSRF-Token': csrf };
  const names = async () => ((await (await page.request.get(`/api/work-folders?view=all&query=${stamp}&limit=50`)).json()).data || [])
    .map((folder: { name: string }) => folder.name).sort();

  expect((await page.request.delete(`/api/work-folders/${before.id}`, { headers })).ok()).toBe(true);
  // The trash tells its batches apart by the second: the two are a second apart, as two gestures are.
  await page.waitForTimeout(1100);
  expect((await page.request.delete(`/api/work-folders/${client.id}`, { headers })).ok()).toBe(true);
  expect(await names()).toEqual([]);

  // Restored: the client and the project that left with it; the one thrown away before stays in the trash.
  expect((await page.request.post(`/api/access/work_folder/${client.id}/restore`, { headers })).ok()).toBe(true);
  expect(await names()).toEqual([`Corbeille ${stamp}`, `Projet suivi ${stamp}`]);
  expect(kept.id).toBeTruthy();
  expect(errors).toEqual([]);
});

test('An Ask step is answered in the folder and its answers go on', async ({ page, baseURL }) => {
  const errors: string[] = [];
  page.on('pageerror', (error) => errors.push(error.message));
  await page.goto('/app/work-folders');
  await api(page, baseURL, 'put', '/api/account', { language: 'fr-FR' });
  const name = `Demander ${Date.now()}`;
  const process = await api(page, baseURL, 'post', '/api/processes', {
    name,
    nodes: [
      { id: 'start', type: 'start', x: 0, y: 0 },
      { id: 'ask', type: 'ask', label: 'Le budget', config: { who: launcher, questions: [{ label: 'Budget', type: 'text' }] }, x: 0, y: 0 },
      { id: 'write', type: 'task', label: 'Écrire l’offre à {budget}', config: { who: launcher }, x: 0, y: 0 },
      { id: 'end', type: 'end', x: 0, y: 0 },
    ],
    edges: [{ from: 'start', to: 'ask' }, { from: 'ask', to: 'write' }, { from: 'write', to: 'end' }],
  });
  const client = await api(page, baseURL, 'post', '/api/work-folders', { name: `Client ${name}`, type: 'project' });
  await api(page, baseURL, 'post', `/api/work-folders/${client.id}/processes`, { process_id: process.id });
  await page.goto(`/app/work-folders/${client.id}`);
  await openProcesses(page);
  const run = page.getByTestId('workflow').first();
  await expect(await openPhases(page)).toContainText('en attente des réponses', { timeout: 30000 });
  // A form to fill waits folded over the answer: the person opens it.
  await run.getByTestId('workflow-compact-toggle').click();
  await run.locator('label', { hasText: /^Budget$/ }).locator('xpath=following-sibling::input').fill('20 000 €');
  await run.screenshot({ path: 'test-results/processes/57-demander.png' });
  await run.getByRole('button', { name: 'Envoyer les réponses' }).click();
  const phases = page.getByTestId('work-process');
  await expect(phases).toContainText('Répondu par', { timeout: 30000 });
  await expect(phases).toContainText('Écrire l’offre à 20 000 €');
  await run.screenshot({ path: 'test-results/processes/58-demander-repondu.png' });
  expect(errors).toEqual([]);
});

test('A Document block made from an Editor model opens it from the folder', async ({ page, baseURL }) => {
  const errors: string[] = [];
  page.on('pageerror', (error) => errors.push(error.message));
  await page.goto('/app/work-folders');
  await api(page, baseURL, 'put', '/api/account', { language: 'fr-FR' });
  const name = `Modèle ${Date.now()}`;
  const process = await api(page, baseURL, 'post', '/api/processes', {
    name,
    nodes: [
      { id: 'start', type: 'start', x: 0, y: 0 },
      { id: 'brief', type: 'document', label: 'Le brief', config: { who: launcher, template: 'brief' }, x: 0, y: 0 },
      { id: 'end', type: 'end', x: 0, y: 0 },
    ],
    edges: [{ from: 'start', to: 'brief' }, { from: 'brief', to: 'end' }],
  });
  const client = await api(page, baseURL, 'post', '/api/work-folders', { name: `Client ${name}`, type: 'project' });
  await api(page, baseURL, 'post', `/api/work-folders/${client.id}/processes`, { process_id: process.id });
  await page.goto(`/app/work-folders/${client.id}`);
  await openProcesses(page);
  const run = page.getByTestId('workflow').first();
  await openYourTurn(page);
  const open = run.getByRole('link', { name: 'Ouvrir le document' });
  await expect(open).toBeVisible({ timeout: 30000 });
  await run.screenshot({ path: 'test-results/processes/63-document-modele-dossier.png' });
  await open.click();
  await expect(page).toHaveURL(/\/app\/editor\//, { timeout: 30000 });
  expect(errors).toEqual([]);
});

test('A meeting is planned a few days after its block starts, written and shown in the folder', async ({ page, baseURL }) => {
  const errors: string[] = [];
  page.on('pageerror', (error) => errors.push(error.message));
  await page.goto('/app/work-folders');
  await api(page, baseURL, 'put', '/api/account', { language: 'fr-FR' });
  const name = `Réunion prévue ${Date.now()}`;
  const process = await api(page, baseURL, 'post', '/api/processes', {
    name,
    nodes: [
      { id: 'start', type: 'start', x: 0, y: 0 },
      { id: 'kick', type: 'meeting', label: 'Lancement', config: { who: launcher, meet: { days: 2, hour: 16 } }, x: 0, y: 0 },
      { id: 'end', type: 'end', x: 0, y: 0 },
    ],
    edges: [{ from: 'start', to: 'kick' }, { from: 'kick', to: 'end' }],
  });
  const client = await api(page, baseURL, 'post', '/api/work-folders', { name: `Client ${name}`, type: 'project' });
  await api(page, baseURL, 'post', `/api/work-folders/${client.id}/processes`, { process_id: process.id });
  await page.goto(`/app/work-folders/${client.id}`);
  await openProcesses(page);
  const run = await openPhases(page);
  await expect(run).toContainText('réunion prévue', { timeout: 30000 });
  await run.screenshot({ path: 'test-results/processes/64-reunion-prevue.png' });
  expect(errors).toEqual([]);
});

// 10/11: one look for every window. A long one keeps its actions in reach, at the bottom of the card.
test('The windows share one look, and a long one keeps its actions in sight', async ({ page, baseURL }) => {
  const errors: string[] = [];
  page.on('pageerror', (error) => errors.push(error.message));
  await page.setViewportSize({ width: 1280, height: 620 });
  await page.goto('/app/work-folders');
  await api(page, baseURL, 'put', '/api/account', { language: 'fr-FR' });
  const client = await api(page, baseURL, 'post', '/api/work-folders', { name: `Fenêtres ${Date.now()}`, type: 'project' });
  const project = await api(page, baseURL, 'post', '/api/work-folders', { name: 'Projet fenêtres', type: 'project', parent_id: client.id });
  await page.goto(`/app/work-folders/${project.id}`);
  // A project inside a client opens in the client's page, named in its « Location » (Option 1, 09/12).
  await expect(page.getByRole('navigation', { name: 'Emplacement' })).toContainText('Projet fenêtres', { timeout: 30000 });

  const show = async (name: string) => {
    await page.evaluate((wanted) => {
      document.querySelectorAll('modal-element').forEach((modal) => modal.classList.toggle('open', modal.getAttribute('name') === wanted));
    }, name);
    await page.waitForTimeout(300);
    await page.screenshot({ path: `test-results/modals/${name}.png` });
  };
  for (const name of ['work-folder-profile', 'work-folder-move', 'work-folder-web-import', 'work-folder-link', 'work-folder-trash-modal', 'new-workspace', 'shortcuts', 'usage-credits']) {
    await show(name);
  }

  // The note's window is taller than the screen: « Enregistrer » is in sight without scrolling.
  await show('work-folder-item');
  const save = page.locator('modal-element[name="work-folder-item"]').getByRole('button', { name: 'Enregistrer' });
  await expect(save).toBeInViewport({ ratio: 1 });
  // Its two actions sit on the right, the main one last.
  const cancel = page.locator('modal-element[name="work-folder-item"]').getByRole('button', { name: 'Annuler' });
  expect((await cancel.boundingBox())!.x).toBeLessThan((await save.boundingBox())!.x);
  expect((await save.boundingBox())!.width).toBeLessThan(260);

  // The same card in the dark, then as a sheet on a phone: the actions stack, the main one on top.
  await page.evaluate(() => { document.documentElement.dataset.mode = 'dark'; });
  await page.screenshot({ path: 'test-results/modals/dark-work-folder-item.png' });
  await show('work-folder-trash-modal');
  await page.screenshot({ path: 'test-results/modals/dark-work-folder-trash-modal.png' });
  await page.evaluate(() => { document.documentElement.dataset.mode = 'light'; });
  await page.setViewportSize({ width: 390, height: 760 });
  await show('work-folder-item');
  await page.screenshot({ path: 'test-results/modals/phone-work-folder-item.png' });
  await expect(save).toBeInViewport({ ratio: 1 });
  expect((await save.boundingBox())!.y).toBeLessThan((await cancel.boundingBox())!.y);
  expect(errors).toEqual([]);
});

// Essai 17/12: a long form stays folded over the answer; work handed out may leave what follows start at once; a
// presentation is never dated by default.
test('A form to fill waits folded, and what follows tasks handed out may start without them', async ({ page, baseURL }) => {
  await page.goto('/app/work-folders');
  await api(page, baseURL, 'put', '/api/account', { language: 'fr-FR' });
  const name = `Sans attendre ${Date.now()}`;
  await api(page, baseURL, 'post', '/api/processes', {
    name,
    nodes: [
      { id: 'start', type: 'start', x: 0, y: 0 },
      { id: 'ask', type: 'ask', label: 'Compléter le besoin', config: { who: launcher, questions: [{ label: 'Budget', type: 'text' }] }, x: 200, y: 0 },
      { id: 'split', type: 'share', label: 'Répartir les livrables', config: { who: launcher }, x: 400, y: 0 },
      { id: 'show', type: 'present', label: 'Présenter au client', config: { who: launcher }, x: 600, y: 0 },
      { id: 'end', type: 'end', x: 800, y: 0 },
    ],
    edges: [{ from: 'start', to: 'ask' }, { from: 'ask', to: 'split' }, { from: 'split', to: 'show' }, { from: 'show', to: 'end' }],
  });
  const client = await api(page, baseURL, 'post', '/api/work-folders', { name: `Client ${name}`, type: 'project' });
  await launchWorkflow(page, baseURL, client.id, name);
  const run = page.getByTestId('workflow').first();

  const toggle = run.getByTestId('workflow-compact-toggle');
  await expect(toggle).toContainText('Compléter le besoin', { timeout: 30000 });
  await expect(run.getByTestId('workflow-step-yours')).toHaveCount(0);
  await page.screenshot({ path: 'test-results/processes/40-formulaire-replie.png' });
  await toggle.click();
  await run.getByTestId('workflow-step-yours').locator('input').first().fill('5 M FCFA');
  await run.getByTestId('workflow-step-yours').getByRole('button', { name: 'Envoyer les réponses' }).click();

  await expect(toggle).toContainText('Répartir les livrables', { timeout: 30000 });
  await toggle.click();
  const step = run.getByTestId('workflow-step-yours');
  await step.locator('input[type="text"], input:not([type])').first().fill('Bannières web');
  await step.locator('select').first().selectOption({ index: 1 });
  await step.getByText('Attendre que toutes ces tâches').click();
  await page.screenshot({ path: 'test-results/processes/41-repartir-sans-attendre.png' });
  await step.getByRole('button', { name: 'Confier ces tâches' }).click();

  await expect(toggle).toContainText('Présenter au client', { timeout: 30000 });
  await openYourTurn(page);
  const present = run.getByRole('button', { name: 'Présentée en réunion' });
  await expect(present).toBeVisible({ timeout: 30000 });
  await expect(present).toBeDisabled();
  await expect(run).toContainText('Bannières web');
  await page.screenshot({ path: 'test-results/processes/42-suite-en-parallele.png' });
});
