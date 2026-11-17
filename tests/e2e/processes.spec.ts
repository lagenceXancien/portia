import { expect, test, type Page } from '@playwright/test';

const api = async (page: Page, baseURL: string | undefined, method: 'post' | 'put' | 'patch', url: string, data: object) => {
  const csrf = decodeURIComponent((await page.context().cookies()).find(c => c.name === 'csrf')?.value ?? '');
  const response = await page.request[method](url, { headers: { Origin: baseURL ?? '', 'X-CSRF-Token': csrf }, data });
  expect(response.ok(), `${response.status()} ${await response.text()}`).toBe(true);
  return response.json();
};

const launcher = { type: 'launcher' };

// Lot 3 (09/11): a folder's processes are under « Activité », first of its panels.
const openProcesses = async (page: Page) => {
  await page.getByRole('button', { name: 'Activité', exact: true }).click();
  await page.getByRole('button', { name: 'Processus', exact: true }).click();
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

  // The list, then the drawing.
  await page.goto('/app/processes');
  await expect(page.getByText(name)).toBeVisible({ timeout: 30000 });
  await page.screenshot({ path: 'test-results/processes/1-liste.png', fullPage: true });
  await page.getByText(name).click();
  await expect(page.locator('.react-flow__node-card', { hasText: 'Valider la proposition' })).toBeVisible({ timeout: 30000 });
  // A block goes in by a « + » (07/11): here, between the start and the first task.
  await page.getByRole('button', { name: 'Ajouter un bloc' }).first().click();
  await page.getByRole('menuitem', { name: 'Attendre' }).click();
  await expect(page.getByText('Attend le temps indiqué, ou un événement du dossier, puis continue.')).toBeVisible();
  // The new block waits a time by default; it may wait for an event of the folder instead (26/10).
  await page.getByRole('button', { name: 'Une durée' }).click();
  await page.getByRole('button', { name: 'Une tâche terminée' }).click();
  await expect(page.getByText('Jours', { exact: true })).toHaveCount(0);
  await page.screenshot({ path: 'test-results/processes/2-dessin.png' });

  // Launched on a client: its tasks go in a project made for it.
  const client = await api(page, baseURL, 'post', '/api/work-folders', { name: `Prospect ${stamp}`, type: 'client' });
  await page.goto(`/app/work-folders/${client.id}`);
  await openProcesses(page);
  // Other scenarios save processes at the same time: pick this one by its name.
  await page.locator('select[aria-label="Processus"]').evaluate((select: HTMLSelectElement, wanted) => {
    select.value = [...select.options].find((option) => option.text === wanted)?.value ?? '';
    select.dispatchEvent(new Event('change', { bubbles: true }));
  }, name);
  await page.getByRole('button', { name: 'Lancer', exact: true }).click();
  const run = page.locator('section', { hasText: 'Lancé le' }).first();
  await expect(run.getByText('Rédiger la proposition')).toBeVisible({ timeout: 30000 });
  await expect(run.getByText(/^Chez /)).toBeVisible();
  await page.screenshot({ path: 'test-results/processes/3-lance.png', fullPage: true });

  const runs = (await (await page.request.get(`/api/work-folders/${client.id}/processes`)).json()).runs;
  const taskId = runs[0].steps.brief.task_id;
  await api(page, baseURL, 'patch', `/api/work-folder-tasks/${taskId}`, { status: 'done' });

  // The approval: a refusal needs a reason and loops back to the task.
  await page.reload();
  await openProcesses(page);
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
  const approval = page.locator('li', { hasText: 'Valider la proposition' }).filter({ hasText: name });
  await expect(approval.getByRole('button', { name: 'Refuser' })).toBeVisible({ timeout: 30000 });
  await page.screenshot({ path: 'test-results/processes/4b-mes-taches.png', fullPage: true });
  await approval.getByRole('button', { name: 'Refuser' }).click();
  await expect(page.getByText('Dites pourquoi vous refusez : la personne qui reprend l’étape le lira.')).toBeVisible();
  await approval.getByRole('button', { name: 'Approuver' }).click();
  await expect(page.getByText('Approuvé.')).toBeVisible({ timeout: 30000 });
  await expect(approval).toHaveCount(0);

  await page.goto(`/app/work-folders/${client.id}`);
  await openProcesses(page);
  await expect(run.getByText('Terminé')).toBeVisible({ timeout: 30000 });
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

test('A new process can start from the lead-to-kick-off model, which asks for its Agent before it is saved', async ({ page, baseURL }) => {
  const errors: string[] = [];
  page.on('pageerror', (error) => errors.push(error.message));
  await page.goto('/app/work-folders');
  await api(page, baseURL, 'put', '/api/account', { language: 'fr-FR' });

  await page.goto('/app/processes');
  await page.getByRole('button', { name: 'Nouveau processus' }).click({ timeout: 30000 });
  await expect(page.getByText('Ou décrivez-le, et l’IA le dessine')).toBeVisible();
  await page.screenshot({ path: 'test-results/processes/6-trois-departs.png', fullPage: true });
  await page.getByRole('button', { name: /Nouveau prospect → lancement du projet/ }).click();

  for (const label of ['Qualifier le prospect', 'Préparer la note de découverte', 'Valider la proposition en interne', 'Réponse du client', 'Organiser la réunion de lancement']) {
    await expect(page.locator('.react-flow__node-card', { hasText: label })).toBeVisible({ timeout: 30000 });
  }
  await expect(page.getByPlaceholder('Nom du processus')).toHaveValue('Nouveau prospect → lancement du projet');
  await page.screenshot({ path: 'test-results/processes/7-modele-prospect.png' });

  // This bench has no Agent that may work alone: saving says which block needs one.
  // Lot 5 (09/11): the model is kept as a draft at once; publishing says which block needs an Agent.
  await expect(page.getByTestId('process-state')).toContainText('Brouillon enregistré, pas encore publié', { timeout: 30000 });
  await page.getByRole('button', { name: 'Publier' }).click();
  await expect(page.getByText('Choisissez l’Agent et sa consigne pour « Préparer la note de découverte ».')).toBeVisible({ timeout: 30000 });
  expect(errors).toEqual([]);
});

// Lot 5 of « Processus par consigne » (14/11): the whole workflow as one instruction, for one Agent.
test('A process is written as one instruction an Agent follows, and opens as start → Agent → end', async ({ page, baseURL }) => {
  const errors: string[] = [];
  page.on('pageerror', (error) => errors.push(error.message));
  await page.goto('/app/work-folders');
  await api(page, baseURL, 'put', '/api/account', { language: 'fr-FR' });
  // This bench has no Agent that may work alone: one is listed for the window.
  await page.route('**/api/missions/catalogue', (route) => route.fulfill({ json: { agents: [{ id: '01a1d99c-193a-73ec-97d1-5d71dd4b3174', name: 'Agent Prospects', automation: { enabled: true } }] } }));

  await page.goto('/app/processes');
  await page.getByRole('button', { name: 'Nouveau processus' }).click({ timeout: 30000 });
  await page.getByTestId('process-by-instruction').click();
  const form = page.getByTestId('process-instruction-form');
  await expect(form.getByLabel('Agent')).toHaveValue('01a1d99c-193a-73ec-97d1-5d71dd4b3174');
  await expect(form.getByRole('button', { name: 'Continuer' })).toBeDisabled();
  await form.getByLabel('Nom').fill('Nouveau prospect par consigne');
  await form.getByLabel('Consigne').fill('Pose l’étape Qualification ; demande au directeur de valider le budget et attends sa réponse ; si c’est validé, pose l’étape Proposition.');
  await page.screenshot({ path: 'test-results/processes/consigne-1-fenetre.png', fullPage: true });
  await form.getByRole('button', { name: 'Continuer' }).click();

  await expect(page.locator('.react-flow__node-card', { hasText: 'Suivre la consigne' })).toBeVisible({ timeout: 30000 });
  await expect(page.getByPlaceholder('Nom du processus')).toHaveValue('Nouveau prospect par consigne');
  await page.screenshot({ path: 'test-results/processes/consigne-2-dessin.png' });
  expect(errors).toEqual([]);
});

// 07/11: the drawing lays itself out from top to bottom; blocks go in by « + », a loop back is « Go to ».
test('An empty drawing is built with the « + »: a block on the line, a yes / no that goes back to it', async ({ page, baseURL }) => {
  const errors: string[] = [];
  page.on('pageerror', (error) => errors.push(error.message));
  await page.goto('/app/work-folders');
  await api(page, baseURL, 'put', '/api/account', { language: 'fr-FR' });

  await page.goto('/app/processes');
  await page.getByRole('button', { name: 'Nouveau processus' }).click({ timeout: 30000 });
  await page.getByRole('button', { name: /Dessin vide/ }).click();
  const name = `Dessin automatique ${Date.now()}`;
  await page.getByPlaceholder('Nom du processus').fill(name);

  // The « + » menu shows each block's name whole, and Échap closes it (07/11).
  await page.getByRole('button', { name: 'Ajouter un bloc' }).first().click();
  await expect(page.getByRole('menuitem', { name: 'Le premier qui arrive' })).toBeVisible();
  const cut = await page.locator('.process-canvas [role="menuitem"] span:last-child').evaluateAll((spans) => spans
    .filter((span) => span.offsetParent && span.scrollWidth > span.clientWidth + 1).map((span) => span.textContent));
  expect(cut).toEqual([]);
  await page.screenshot({ path: 'test-results/processes/23-menu-des-blocs.png' });
  await page.keyboard.press('Escape');
  await expect(page.getByRole('menuitem', { name: 'Le premier qui arrive' })).toBeHidden();

  // The « + » between the start and the end: a task, named in the panel.
  await page.getByRole('button', { name: 'Ajouter un bloc' }).first().click();
  await page.getByRole('menuitem', { name: 'Tâche' }).click();
  await page.locator('label', { hasText: /^Nom$/ }).locator('xpath=following-sibling::input').fill('Écrire la reco');
  await expect(page.locator('.react-flow__node-card', { hasText: 'Écrire la reco' })).toBeVisible();
  // A task may go to several people (07/11): « And » under « Who ».
  await expect(page.locator('label', { hasText: /^Et aussi$/ })).toBeVisible();
  await page.screenshot({ path: 'test-results/processes/24-tache-plusieurs.png' });

  // Under it, an approval: « Yes » goes on to the end, « No » is left open…
  await page.getByRole('button', { name: 'Ajouter un bloc' }).nth(1).click();
  await page.getByRole('menuitem', { name: 'Validation' }).click();
  await expect(page.locator('.react-flow__edge-text', { hasText: 'Oui' })).toBeVisible();
  await expect(page.locator('.react-flow__edge-text', { hasText: 'Non' })).toBeVisible();
  // … until it goes back to the task.
  await page.getByRole('button', { name: 'Ajouter un bloc' }).last().click();
  await page.getByRole('menuitem', { name: 'Aller à un bloc…' }).click();
  await page.getByRole('menuitem', { name: 'Écrire la reco' }).click();
  await expect(page.getByText('Aller à « Écrire la reco »')).toBeVisible();
  const cutJumps = await page.locator('.process-jump span.truncate').evaluateAll((spans) => spans
    .filter((span) => span.scrollWidth > span.clientWidth + 1).map((span) => span.textContent));
  expect(cutJumps).toEqual([]);
  await page.screenshot({ path: 'test-results/processes/21-dessin-automatique.png' });

  // A choice with no answers yet is « to set », hatched.
  await page.locator('.react-flow__controls-fitview').click();
  await page.getByRole('button', { name: 'Ajouter un bloc' }).first().click();
  await page.getByRole('menuitem', { name: 'Choix' }).click();
  await expect(page.locator('.process-card-todo')).toHaveCount(1);
  await expect(page.locator('.process-card-todo')).toContainText('À régler');
  await page.locator('.process-card-todo').getByRole('button', { name: 'Options' }).click();
  await page.getByRole('menuitem', { name: 'Supprimer' }).click();
  await expect(page.locator('.process-card-todo')).toHaveCount(0);

  // The head (07/11), on the start card: who launches, and the process that follows.
  await page.locator('.react-flow__node-card', { hasText: 'Lancé sur un dossier' }).click();
  await expect(page.getByText('Toute personne qui travaille sur le dossier peut le lancer.')).toBeVisible();
  const then = page.locator('select', { has: page.locator('option', { hasText: 'Rien : il s’arrête' }) });
  await expect(then).toHaveCount(1);
  const next = (await then.locator('option').count()) > 1 ? await then.locator('option').nth(1).getAttribute('value') : null;
  if (next) {
    await page.getByRole('button', { name: /Rien : il s.arrête à sa fin/ }).click();
    await page.locator('.select-enhanced-option:visible').nth(1).click();
    await expect(then).toHaveValue(next);
  }
  await page.screenshot({ path: 'test-results/processes/22-entete-processus.png' });

  await page.getByRole('button', { name: 'Publier' }).click();
  await expect(page.getByText('Le processus est publié.')).toBeVisible({ timeout: 30000 });
  const saved = (await (await page.request.get('/api/processes')).json()).data.find((process: { name: string }) => process.name === name);
  const arrows = saved.edges.map((edge: { from: string; to: string; port: string }) => {
    const label = (id: string) => saved.nodes.find((node: { id: string }) => node.id === id).type;
    return `${label(edge.from)}>${label(edge.to)}:${edge.port}`;
  });
  expect(arrows.sort()).toEqual(['approval>end:yes', 'approval>task:no', 'start>task:next', 'task>approval:next']);
  expect(saved.then).toBe(next || '');
  expect(errors).toEqual([]);
});

// 05/11, lot 1 : un processus écrit en balises est dessiné tel qu'écrit ; un bloc pas encore construit
// reste en rouge, s'enregistre, mais ne se lance pas.
test('A process written with tags is drawn as written, with what Portia understood, and a red block refuses the launch', async ({ page, baseURL }) => {
  const errors: string[] = [];
  page.on('pageerror', (error) => errors.push(error.message));
  await page.goto('/app/work-folders');
  await api(page, baseURL, 'put', '/api/account', { language: 'fr-FR' });
  const name = `Prospect balisé ${Date.now()}`;

  await page.goto('/app/processes');
  await page.getByRole('button', { name: 'Nouveau processus' }).click({ timeout: 30000 });
  const brief = page.locator('#process-brief');

  // Typing « [ » suggests the blocks; choosing one writes its tag.
  await brief.click();
  await brief.pressSequentially('[Vali');
  await expect(page.getByRole('option', { name: /Validation/ })).toBeVisible();
  await page.screenshot({ path: 'test-results/processes/8-suggestions.png', fullPage: true });
  await page.keyboard.press('Enter');
  await expect(brief).toHaveValue('[Validation : ');

  await brief.fill([
    `[Processus : ${name}]`,
    '[Tâche #dossier : Créer le dossier ; qui : @lanceur ; délai : 1 jour]',
    '[Désigner : Qui mène la reco ? ; qui : @lanceur ; parmi : @lanceur ; devient : @responsable reco]',
    '[Sous-processus : Brief éclairci]',
    '[Choix : Quelle BU ? ; si « Corporate » → #reco ; si « Pas de suite » → #stop]',
    '[Tâche #reco : Écrire la recommandation ; qui : @lanceur ; délai : 3 semaines ; avec : @lanceur]',
    '[Validation : Valider la reco ; qui : @lanceur ; si non → #reco]',
    '[Attendre : 2 jours]',
    '[Fin #stop]',
  ].join('\n'));
  await page.getByRole('button', { name: 'Dessiner' }).click();

  for (const label of ['Créer le dossier', 'Écrire la recommandation', 'Valider la reco', '2 jours']) {
    await expect(page.locator('.react-flow__node-card', { hasText: label })).toBeVisible({ timeout: 30000 });
  }
  // Lot 2: a choice and a designation are built; « Sous-processus » is not yet.
  await expect(page.locator('.react-flow__node-card', { hasText: 'Quelle BU ?' })).toContainText('Pas de suite');
  await expect(page.locator('.react-flow__node-card', { hasText: 'Quelle BU ?' })).not.toContainText('Pas encore construit');
  await expect(page.locator('.react-flow__node-card', { hasText: 'Qui mène la reco ?' })).toContainText('→ @responsable reco');
  await expect(page.locator('.react-flow__node-card', { hasText: 'Qui mène la reco ?' })).not.toContainText('Pas encore construit');
  await expect(page.locator('.react-flow__node-card', { hasText: 'Brief éclairci' })).toContainText('Pas encore construit');
  await expect(page.getByPlaceholder('Nom du processus')).toHaveValue(name);
  await expect(page.getByText('Ce que Portia a compris')).toBeVisible();
  await expect(page.getByText('8 blocs lus dans les balises, 0 dessinés par l’IA à partir des phrases.')).toBeVisible();
  await expect(page.locator('li', { hasText: 'Le bloc « Sous-processus » n’est pas encore construit.' })).toBeVisible();
  await expect(page.getByText('Le réglage « avec » de « Tâche » n’est pas encore construit : laissé de côté.')).toBeVisible();
  await page.screenshot({ path: 'test-results/processes/9-dessin-balises.png' });

  // Saved with its red block and its text.
  await page.getByRole('button', { name: 'Publier' }).click();
  await expect(page.getByText('Le processus est publié.')).toBeVisible({ timeout: 30000 });
  const saved = (await (await page.request.get('/api/processes')).json()).data.find((item: { name: string }) => item.name === name);
  expect(saved.source).toContain('[Choix : Quelle BU ?');
  expect(saved.edges.filter((edge: { label?: string }) => edge.label).map((edge: { label: string }) => edge.label).sort()).toEqual(['Corporate', 'Pas de suite']);

  // Not launched while a red block remains.
  const client = await api(page, baseURL, 'post', '/api/work-folders', { name: `Client ${name}`, type: 'client' });
  const csrf = decodeURIComponent((await page.context().cookies()).find(c => c.name === 'csrf')?.value ?? '');
  const launch = await page.request.post(`/api/work-folders/${client.id}/processes`, {
    headers: { Origin: baseURL ?? '', 'X-CSRF-Token': csrf }, data: { process_id: saved.id },
  });
  expect(launch.status()).toBe(400);
  expect((await launch.json()).message).toBe('Ce Processus contient encore des blocs pas encore construits, en rouge. Remplacez-les ou retirez-les avant de le lancer.');

  // Reopened after saving, « See as text » shows the text it was written with.
  await page.getByRole('button', { name: 'Texte', exact: true }).click();
  await expect(page.locator('textarea.font-mono')).toHaveValue(/\[Choix : Quelle BU \?/);
  expect(errors).toEqual([]);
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

  // The drawing: one exit per answer, each arrow named by its answer.
  await page.goto('/app/processes');
  await page.getByText(name).click({ timeout: 30000 });
  const node = page.locator('.react-flow__node-card', { hasText: 'Quelle BU ?' });
  await expect(node).toContainText('Corporate', { timeout: 30000 });
  await expect(page.locator('.react-flow__edge-text', { hasText: 'Corporate' })).toBeVisible();
  await expect(page.locator('.react-flow__edge-text', { hasText: 'Pas de suite' })).toBeVisible();
  await node.click();
  await expect(page.getByRole('button', { name: 'Ajouter une réponse' })).toBeVisible();
  await page.screenshot({ path: 'test-results/processes/10-choix-dessin.png' });

  // In « My tasks », the choice shows its answers as buttons.
  const client = await api(page, baseURL, 'post', '/api/work-folders', { name: `Client ${name}`, type: 'client' });
  const csrf = decodeURIComponent((await page.context().cookies()).find(c => c.name === 'csrf')?.value ?? '');
  const launched = await page.request.post(`/api/work-folders/${client.id}/processes`, {
    headers: { Origin: baseURL ?? '', 'X-CSRF-Token': csrf }, data: { process_id: process.id },
  });
  expect(launched.ok()).toBe(true);
  await page.goto('/app/tasks');
  const mine = page.locator('li', { hasText: 'Quelle BU ?' }).filter({ hasText: name });
  await expect(mine.getByRole('button', { name: 'Pas de suite' })).toBeVisible({ timeout: 30000 });
  await page.screenshot({ path: 'test-results/processes/11-choix-mes-taches.png', fullPage: true });

  // Answered from the folder's tab: « Pas de suite » goes straight to the end.
  await page.goto(`/app/work-folders/${client.id}`);
  await openProcesses(page);
  const run = page.locator('section', { hasText: 'Lancé le' }).first();
  await expect(run.getByRole('button', { name: 'Corporate' })).toBeVisible({ timeout: 30000 });
  await page.screenshot({ path: 'test-results/processes/12-choix-dossier.png', fullPage: true });
  await run.getByRole('button', { name: 'Pas de suite' }).click();
  await expect(run.getByText('Terminé')).toBeVisible({ timeout: 30000 });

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
  await page.locator('li', { hasText: 'Quelle BU ?' }).filter({ hasText: name })
    .getByRole('button', { name: 'Corporate' }).click({ timeout: 30000 });
  await expect(page.locator('li', { hasText: 'Lire le brief' }).filter({ hasText: name })).toBeVisible();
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

  // The drawing: the role under the designation, and « Who » of the task set to that role.
  await page.goto('/app/processes');
  await page.getByText(name).click({ timeout: 30000 });
  await expect(page.locator('.react-flow__node-card', { hasText: 'Qui mène la reco ?' })).toContainText('→ @Responsable reco', { timeout: 30000 });
  await expect(page.locator('.react-flow__node-card', { hasText: 'Écrire la reco' })).toContainText('@Responsable reco');
  await page.locator('.react-flow__node-card', { hasText: 'Qui mène la reco ?' }).click();
  await expect(page.getByRole('button', { name: 'Ajouter quelqu’un' }).first()).toBeVisible();
  await page.screenshot({ path: 'test-results/processes/13-designer-dessin.png' });

  // Launched: « My tasks » offers the people as buttons; the one picked gets the role's task.
  const client = await api(page, baseURL, 'post', '/api/work-folders', { name: `Client ${name}`, type: 'client' });
  const csrf = decodeURIComponent((await page.context().cookies()).find(c => c.name === 'csrf')?.value ?? '');
  const launched = await page.request.post(`/api/work-folders/${client.id}/processes`, {
    headers: { Origin: baseURL ?? '', 'X-CSRF-Token': csrf }, data: { process_id: process.id },
  });
  expect(launched.ok()).toBe(true);
  await page.goto('/app/tasks');
  const pick = page.locator('li', { hasText: 'Qui mène la reco ?' }).filter({ hasText: name });
  await expect(pick.getByRole('button').last()).toBeVisible({ timeout: 30000 });
  await expect(pick.getByRole('button', { name: 'Terminer' })).toBeHidden();
  await page.screenshot({ path: 'test-results/processes/14-designer-mes-taches.png', fullPage: true });
  await pick.getByRole('button').last().click();
  await expect(page.locator('li', { hasText: 'Écrire la reco' }).filter({ hasText: name })).toBeVisible();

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

  // The drawing says how they answer; the panel offers the others to add.
  await page.goto('/app/processes');
  await page.getByText(name).click({ timeout: 30000 });
  const block = page.locator('.react-flow__node-card', { hasText: 'Les visuels' });
  await expect(block).toContainText('Toutes les personnes', { timeout: 30000 });
  await block.click();
  await expect(page.getByRole('button', { name: 'Ajouter quelqu’un' }).first()).toBeVisible();
  await page.screenshot({ path: 'test-results/processes/15-validation-tous-dessin.png' });

  const client = await api(page, baseURL, 'post', '/api/work-folders', { name: `Client ${name}`, type: 'client' });
  const csrf = decodeURIComponent((await page.context().cookies()).find(c => c.name === 'csrf')?.value ?? '');
  const launched = await page.request.post(`/api/work-folders/${client.id}/processes`, {
    headers: { Origin: baseURL ?? '', 'X-CSRF-Token': csrf }, data: { process_id: process.id },
  });
  expect(launched.ok()).toBe(true);
  await page.goto('/app/tasks');
  const approval = page.locator('li', { hasText: 'Les visuels' }).filter({ hasText: name });
  await approval.getByRole('button', { name: 'Approuver' }).click({ timeout: 30000 });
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

  // The drawing, then the same written as tags: the block holds the two it waits for.
  await page.goto('/app/processes');
  await page.getByText(name).click({ timeout: 30000 });
  await expect(page.locator('.react-flow__node-card', { hasText: 'Promesse ou relance' })).toContainText('Le premier qui arrive', { timeout: 30000 });
  await page.screenshot({ path: 'test-results/processes/16-premier-qui-arrive-dessin.png' });
  await page.getByRole('button', { name: 'Texte', exact: true }).click();
  await expect(page.locator('textarea.font-mono')).toHaveValue(/\[Le premier qui arrive : Promesse ou relance\n {2}\[Tâche : Recevoir la promesse signée/);

  const client = await api(page, baseURL, 'post', '/api/work-folders', { name: `Client ${name}`, type: 'client' });
  await api(page, baseURL, 'post', `/api/work-folders/${client.id}/processes`, { process_id: process.id });
  const started = (await (await page.request.get(`/api/work-folders/${client.id}/processes`)).json()).runs[0];
  expect(started.steps.signed.status).toBe('active');
  expect(started.steps.week.status).toBe('active');

  // The signed promise comes first: the run goes on, the week no longer counts.
  await api(page, baseURL, 'patch', `/api/work-folder-tasks/${started.steps.signed.task_id}`, { status: 'done' });
  await page.goto(`/app/work-folders/${client.id}`);
  await openProcesses(page);
  const run = page.locator('section', { hasText: 'Lancé le' }).first();
  await expect(run.getByText('Terminé')).toBeVisible({ timeout: 30000 });
  await expect(run).toContainText('Plus utile');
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

  // The drawing, then the same written as tags: the block holds the two it starts.
  await page.goto('/app/processes');
  await page.getByText(name).click({ timeout: 30000 });
  await expect(page.locator('.react-flow__node-card', { hasText: 'Production' })).toContainText('En même temps', { timeout: 30000 });
  await page.screenshot({ path: 'test-results/processes/19-en-meme-temps-dessin.png' });
  // The same drawing in the dark theme (07/11): the colours are mixed from the theme's.
  await page.evaluate(() => { document.documentElement.dataset.mode = 'dark'; });
  await page.screenshot({ path: 'test-results/processes/19-en-meme-temps-sombre.png' });
  await page.evaluate(() => { delete document.documentElement.dataset.mode; });
  await page.getByRole('button', { name: 'Texte', exact: true }).click();
  await expect(page.locator('textarea.font-mono')).toHaveValue(/\[En même temps : attendre toutes ; Production\n {2}\[Tâche : Préparer le plan média/);

  const client = await api(page, baseURL, 'post', '/api/work-folders', { name: `Client ${name}`, type: 'client' });
  await api(page, baseURL, 'post', `/api/work-folders/${client.id}/processes`, { process_id: process.id });
  const started = (await (await page.request.get(`/api/work-folders/${client.id}/processes`)).json()).runs[0];
  expect(started.steps.media.status).toBe('active');
  expect(started.steps.visuals.status).toBe('active');

  // One block done: the run still waits for the other.
  await api(page, baseURL, 'patch', `/api/work-folder-tasks/${started.steps.media.task_id}`, { status: 'done' });
  await page.goto(`/app/work-folders/${client.id}`);
  await openProcesses(page);
  const run = page.locator('section', { hasText: 'Lancé le' }).first();
  await expect(run).toContainText('Attend la fin de tous ses blocs', { timeout: 30000 });
  await page.screenshot({ path: 'test-results/processes/20-en-meme-temps-dossier.png', fullPage: true });

  await api(page, baseURL, 'patch', `/api/work-folder-tasks/${started.steps.visuals.task_id}`, { status: 'done' });
  await page.reload();
  await openProcesses(page);
  await expect(page.locator('section', { hasText: 'Lancé le' }).first().getByText('Terminé')).toBeVisible({ timeout: 30000 });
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

  await page.goto('/app/processes');
  await page.getByText(name).click({ timeout: 30000 });
  await page.locator('.react-flow__node-card', { hasText: 'Ouvrir le poste' }).click({ timeout: 30000 });
  // Lot 5 (09/11): the settings seldom changed are folded, their value in sight.
  await expect(page.getByRole('button', { name: /^Jamais confié à/ })).toContainText('Le lanceur');
  await page.getByRole('button', { name: /^Si ça traîne/ }).click();
  await expect(page.getByText('Si retard, prévenir')).toBeVisible();
  await page.screenshot({ path: 'test-results/processes/18-relance-retard-interdit.png' });
  await page.getByRole('button', { name: 'Texte', exact: true }).click();
  await expect(page.locator('textarea.font-mono')).toHaveValue(/relance : tous les 3 jours ; si retard : → @lanceur ; interdit : @lanceur/);

  // Only the launcher could take it, and the launcher is forbidden: the run stops and says why.
  const client = await api(page, baseURL, 'post', '/api/work-folders', { name: `Client ${name}`, type: 'client' });
  await api(page, baseURL, 'post', `/api/work-folders/${client.id}/processes`, { process_id: process.id });
  await page.goto(`/app/work-folders/${client.id}`);
  await openProcesses(page);
  const run = page.locator('section', { hasText: 'Lancé le' }).first();
  await expect(run).toContainText('Toutes les personnes qui pourraient prendre cette étape en sont exclues.', { timeout: 30000 });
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

  // The start card says what it asks; written as tags, the head carries the form.
  await page.goto('/app/processes');
  await page.getByText(name).click({ timeout: 30000 });
  await expect(page.locator('.react-flow__node-card', { hasText: 'Départ' })).toContainText('Fiche : 2 questions', { timeout: 30000 });
  await page.locator('.react-flow__node-card', { hasText: 'Départ' }).click();
  await expect(page.locator('input[value="Nom du prospect"]')).toBeVisible();
  await page.screenshot({ path: 'test-results/processes/25-fiche-depart.png' });
  await page.getByRole('button', { name: 'Texte', exact: true }).click();
  // The settings of the process stay open beside the text: the text is the one in monospace.
  await expect(page.locator('textarea.font-mono')).toHaveValue(/au lancement, demander : Nom du prospect, Digital oui\/non\]/);

  // In the folder: the form, then the launch; the task is named from the answer.
  const client = await api(page, baseURL, 'post', '/api/work-folders', { name: `Client ${name}`, type: 'client' });
  await page.goto(`/app/work-folders/${client.id}`);
  await openProcesses(page);
  await page.locator('select[aria-label="Processus"]').evaluate((select: HTMLSelectElement, wanted) => {
    select.value = [...select.options].find((option) => option.text === wanted)?.value ?? '';
    select.dispatchEvent(new Event('change', { bubbles: true }));
  }, name);
  const launch = page.getByRole('button', { name: 'Lancer', exact: true });
  await expect(launch).toBeDisabled({ timeout: 30000 });
  await page.locator('label', { hasText: /^Nom du prospect$/ }).locator('xpath=following-sibling::input').fill('Orange');
  await page.getByRole('radio', { name: 'Oui', exact: true }).click();
  await page.screenshot({ path: 'test-results/processes/26-fiche-dossier.png' });
  await launch.click();
  const run = page.locator('section', { hasText: 'Lancé le' }).first();
  await expect(run).toContainText('Appeler Orange', { timeout: 30000 });
  await expect(run).toContainText('Digital :');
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

  // The card is named by its condition; its panel offers the questions of the form.
  await page.goto('/app/processes');
  await page.getByText(name).click({ timeout: 30000 });
  const card = page.locator('.react-flow__node-card', { hasText: '{Digital} = oui' });
  await expect(card).toContainText('Si', { timeout: 30000 });
  await card.click();
  await expect(page.locator('label', { hasText: /^Vérifie$/ })).toBeVisible();
  await page.screenshot({ path: 'test-results/processes/28-si-panneau.png' });
  await page.getByRole('button', { name: 'Texte', exact: true }).click();
  await expect(page.locator('textarea.font-mono')).toHaveValue(/\[Si : \{Digital\} = oui ; si oui → #\S+ ; si non → #\S+\]/);

  // In the folder: « Oui » takes the digital way only.
  const client = await api(page, baseURL, 'post', '/api/work-folders', { name: `Client ${name}`, type: 'client' });
  await page.goto(`/app/work-folders/${client.id}`);
  await openProcesses(page);
  await page.locator('select[aria-label="Processus"]').evaluate((select: HTMLSelectElement, wanted) => {
    select.value = [...select.options].find((option) => option.text === wanted)?.value ?? '';
    select.dispatchEvent(new Event('change', { bubbles: true }));
  }, name);
  await page.getByRole('radio', { name: 'Oui', exact: true }).click();
  await page.locator('label', { hasText: /^Budget$/ }).locator('xpath=following-sibling::input').fill('6 000 000');
  await page.getByRole('button', { name: 'Lancer', exact: true }).click();
  const run = page.locator('section', { hasText: 'Lancé le' }).first();
  await expect(run).toContainText('Plan média digital', { timeout: 30000 });
  await expect(run.locator('li', { hasText: '{Digital} = oui' })).toContainText('Oui');
  await expect(run.locator('li', { hasText: 'Plan média print' })).toContainText('Pas encore atteinte');
  await run.screenshot({ path: 'test-results/processes/29-si-lance.png' });
  const started = (await (await page.request.get(`/api/work-folders/${client.id}/processes`)).json()).runs[0];
  expect(started.steps.si.port).toBe('yes');
  expect(started.steps.print).toBeUndefined();
  expect(errors).toEqual([]);
});

// 07/11, lot 3: a process that starts alone says so on its start card, in its panel and in its text.
test('A process that starts alone shows what starts it', async ({ page, baseURL }) => {
  const errors: string[] = [];
  page.on('pageerror', (error) => errors.push(error.message));
  await page.goto('/app/work-folders');
  await api(page, baseURL, 'put', '/api/account', { language: 'fr-FR' });
  const name = `Prospect seul ${Date.now()}`;
  const process = await api(page, baseURL, 'post', '/api/processes', {
    name,
    starts: { event: 'folder.created', folder_type: 'client' },
    nodes: [
      { id: 'start', type: 'start', x: 0, y: 0 },
      { id: 'call', type: 'task', label: 'Appeler le prospect', config: { who: launcher }, x: 0, y: 0 },
      { id: 'end', type: 'end', x: 0, y: 0 },
    ],
    edges: [{ from: 'start', to: 'call' }, { from: 'call', to: 'end' }],
  });
  await page.goto('/app/processes');
  await page.getByText(name).click({ timeout: 30000 });
  const start = page.locator('.react-flow__node-card', { hasText: 'Départ' });
  await expect(start).toContainText('Quand un dossier client est créé', { timeout: 30000 });
  await start.click();
  await expect(page.getByRole('radiogroup', { name: 'Démarre' }).getByRole('radio', { name: 'Sur un événement' })).toHaveAttribute('aria-checked', 'true');
  await expect(page.getByText('Il démarre seul sur ce dossier')).toBeVisible();
  await page.screenshot({ path: 'test-results/processes/30-demarre-seul.png' });
  await page.getByRole('button', { name: 'Texte', exact: true }).click();
  await expect(page.locator('textarea.font-mono')).toHaveValue(/\[Processus : [^\]]*démarre : quand un dossier client est créé/);
  // It would start on every client the next scenarios create: removed.
  const csrf = decodeURIComponent((await page.context().cookies()).find(c => c.name === 'csrf')?.value ?? '');
  const removed = await page.request.delete(`/api/processes/${process.id}`, { headers: { Origin: baseURL ?? '', 'X-CSRF-Token': csrf } });
  expect(removed.ok()).toBe(true);
  expect(errors).toEqual([]);
});

// 07/11, lot 3: the folder stage, set at launch, shown under the folder's name.
test('The folder stage is set by the process and shown on the folder', async ({ page, baseURL }) => {
  const errors: string[] = [];
  page.on('pageerror', (error) => errors.push(error.message));
  await page.goto('/app/work-folders');
  await api(page, baseURL, 'put', '/api/account', { language: 'fr-FR' });
  const name = `Prospect étape ${Date.now()}`;
  await api(page, baseURL, 'post', '/api/processes', {
    name,
    stage: 'Nouveau prospect',
    nodes: [
      { id: 'start', type: 'start', x: 0, y: 0 },
      { id: 'reco', type: 'task', label: 'Écrire la recommandation', config: { who: launcher, stage: 'Recommandation' }, x: 0, y: 0 },
      { id: 'end', type: 'end', config: { stage: 'Devis' }, x: 0, y: 0 },
    ],
    edges: [{ from: 'start', to: 'reco' }, { from: 'reco', to: 'end' }],
  });

  // In the editor: the stage at launch on the start, the stage once done on the task, and in the text.
  await page.goto('/app/processes');
  await page.getByText(name).click({ timeout: 30000 });
  await page.locator('.react-flow__node-card', { hasText: 'Écrire la recommandation' }).click({ timeout: 30000 });
  await expect(page.getByRole('button', { name: /^Statut du dossier, une fois terminé/ })).toBeVisible();
  await page.screenshot({ path: 'test-results/processes/31-etape-bloc.png' });
  await page.getByRole('button', { name: 'Texte', exact: true }).click();
  const text = page.locator('textarea.font-mono');
  await expect(text).toHaveValue(/statut du dossier : Nouveau prospect/);
  await expect(text).toHaveValue(/Écrire la recommandation[^\]]*statut du dossier : Recommandation\]/);

  // Launched on a folder: its stage shows under its name.
  const client = await api(page, baseURL, 'post', '/api/work-folders', { name: `Client ${name}`, type: 'client' });
  await page.goto(`/app/work-folders/${client.id}`);
  await openProcesses(page);
  await page.locator('select[aria-label="Processus"]').evaluate((select: HTMLSelectElement, wanted) => {
    select.value = [...select.options].find((option) => option.text === wanted)?.value ?? '';
    select.dispatchEvent(new Event('change', { bubbles: true }));
  }, name);
  await page.getByRole('button', { name: 'Lancer', exact: true }).click();
  await expect(page.locator('section', { hasText: 'Lancé le' }).first()).toContainText('Écrire la recommandation', { timeout: 30000 });
  await page.reload();
  await expect(page.locator('.badge', { hasText: 'Nouveau prospect' })).toBeVisible({ timeout: 30000 });
  await page.screenshot({ path: 'test-results/processes/32-etape-dossier.png' });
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

  await page.goto('/app/processes');
  await page.getByText(name).click({ timeout: 30000 });
  const card = page.locator('.react-flow__node-card', { hasText: 'Écrire la reco' });
  await expect(card.locator('.process-phase')).toHaveText(/Recommandation/, { timeout: 30000 });
  await card.click();
  await expect(page.getByRole('button', { name: /^Phase/ })).toContainText('Recommandation');
  await page.screenshot({ path: 'test-results/processes/33-phase-dessin.png' });
  await page.getByRole('button', { name: 'Texte', exact: true }).click();
  await expect(page.locator('textarea.font-mono')).toHaveValue(/\[Phase : Recommandation\n {2}\[Tâche[^\n]*Écrire la reco[^\n]*\n {2}\[Tâche[^\n]*Relire la reco[^\n]*\n\]/);

  const client = await api(page, baseURL, 'post', '/api/work-folders', { name: `Client ${name}`, type: 'client' });
  await page.goto(`/app/work-folders/${client.id}`);
  await openProcesses(page);
  await page.locator('select[aria-label="Processus"]').evaluate((select: HTMLSelectElement, wanted) => {
    select.value = [...select.options].find((option) => option.text === wanted)?.value ?? '';
    select.dispatchEvent(new Event('change', { bubbles: true }));
  }, name);
  await page.getByRole('button', { name: 'Lancer', exact: true }).click();
  const run = page.locator('section', { hasText: 'Lancé le' }).first();
  await expect(run).toContainText('Écrire la reco', { timeout: 30000 });
  await expect(run.locator('li span.uppercase', { hasText: 'Recommandation' })).toHaveCount(1);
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

  await page.goto('/app/processes');
  await page.getByText(name).click({ timeout: 30000 });
  const card = page.getByTestId('rf__node-each');
  await expect(card).toContainText('Pour chaque', { timeout: 30000 });
  await card.click();
  await expect(page.locator('label', { hasText: /^Parcourt$/ })).toBeVisible();
  await page.screenshot({ path: 'test-results/processes/35-pour-chaque-dessin.png' });
  await page.getByRole('button', { name: 'Texte', exact: true }).click();
  await expect(page.locator('textarea.font-mono')).toHaveValue(/\[Pour chaque : \{Candidats\} ; en même temps\n {2}\[Tâche[^\n]*Appeler \{candidats\}[^\n]*\n {2}\[Tâche[^\n]*Noter \{candidats\}[^\n]*\n\]/);

  const client = await api(page, baseURL, 'post', '/api/work-folders', { name: `Client ${name}`, type: 'client' });
  await page.goto(`/app/work-folders/${client.id}`);
  await openProcesses(page);
  await page.locator('select[aria-label="Processus"]').evaluate((select: HTMLSelectElement, wanted) => {
    select.value = [...select.options].find((option) => option.text === wanted)?.value ?? '';
    select.dispatchEvent(new Event('change', { bubbles: true }));
  }, name);
  await page.locator('label', { hasText: /^Candidats$/ }).locator('xpath=following-sibling::input').fill('Awa, Kofi');
  await page.getByRole('button', { name: 'Lancer', exact: true }).click();
  const run = page.locator('section', { hasText: 'Lancé le' }).first();
  await expect(run).toContainText('Appeler Awa', { timeout: 30000 });
  await expect(run).toContainText('Appeler Kofi');
  await expect(run).toContainText('Pour chaque : Awa, Kofi');
  await expect(run.locator('li span.uppercase', { hasText: /^(Awa|Kofi)$/ })).toHaveCount(2);
  await run.screenshot({ path: 'test-results/processes/36-pour-chaque-dossier.png' });
  expect(errors).toEqual([]);
});

// 08/11, lot 4: the folders lined up by the stage their processes set.
test('The board by stage lines up the folders where their processes left them', async ({ page, baseURL }) => {
  const errors: string[] = [];
  page.on('pageerror', (error) => errors.push(error.message));
  await page.goto('/app/work-folders');
  await api(page, baseURL, 'put', '/api/account', { language: 'fr-FR' });
  const stamp = Date.now();
  const lead = `Nouveau prospect ${stamp}`;
  const quote = `Devis ${stamp}`;
  const process = await api(page, baseURL, 'post', '/api/processes', {
    name: `Prospect tableau ${stamp}`, stage: lead,
    nodes: [
      { id: 'start', type: 'start', x: 0, y: 0 },
      { id: 'qualify', type: 'task', label: 'Qualifier', config: { who: launcher }, x: 0, y: 0 },
      { id: 'end', type: 'end', config: { stage: quote }, x: 0, y: 0 },
    ],
    edges: [{ from: 'start', to: 'qualify' }, { from: 'qualify', to: 'end' }],
  });
  const first = await api(page, baseURL, 'post', '/api/work-folders', { name: `Orange ${stamp}`, type: 'client' });
  const second = await api(page, baseURL, 'post', '/api/work-folders', { name: `Wave ${stamp}`, type: 'client' });
  await api(page, baseURL, 'post', `/api/work-folders/${first.id}/processes`, { process_id: process.id });
  const run = await api(page, baseURL, 'post', `/api/work-folders/${second.id}/processes`, { process_id: process.id });
  await api(page, baseURL, 'patch', `/api/work-folder-tasks/${run.steps.qualify.task_id}`, { status: 'done' });

  await page.goto('/app/work-folders?layout=stages');
  const leads = page.locator(`section[aria-label="${lead}"]`);
  const quotes = page.locator(`section[aria-label="${quote}"]`);
  await expect(leads).toContainText(`Orange ${stamp}`, { timeout: 30000 });
  await expect(quotes).toContainText(`Wave ${stamp}`);
  await expect(leads).not.toContainText(`Wave ${stamp}`);
  // Lot 4 (09/11): the board is a layout of the V5 filter bar, « Colonnes » since 17/11.
  await expect(page.getByRole('button', { name: 'Colonnes' })).toHaveClass(/active/);
  await leads.scrollIntoViewIfNeeded();
  await page.screenshot({ path: 'test-results/processes/37-tableau-etapes.png' });

  // 08/11: moved by hand, from the arrows' menu, then by dragging; « No stage » holds the clients without one.
  const orange = leads.locator('.box', { hasText: `Orange ${stamp}` });
  await orange.getByRole('button', { name: 'Changer de statut' }).click();
  await page.screenshot({ path: 'test-results/processes/38-tableau-menu.png' });
  await page.locator('.menu[data-open]').getByRole('menuitemradio', { name: quote }).click();
  await expect(quotes).toContainText(`Orange ${stamp}`);
  await expect(quotes.locator('.box', { hasText: `Orange ${stamp}` })).toContainText('Ajouté à la main');
  // The pipeline (10/11): a client's card says where its process stands; the clients with no stage are
  // a narrow strip first, opened into a column on demand (17/11).
  await expect(leads.locator('.box', { hasText: `Orange ${stamp}` }).or(quotes.locator('.box', { hasText: `Orange ${stamp}` }))).toBeVisible();
  await quotes.locator('.box', { hasText: `Wave ${stamp}` }).getByRole('button', { name: 'Changer de statut' }).click();
  await page.locator('.menu[data-open]').getByRole('menuitem', { name: 'Retirer le statut' }).click();
  await expect(quotes).not.toContainText(`Wave ${stamp}`);
  await page.getByRole('button', { name: 'Sans statut', exact: true }).click();
  const none = page.locator('section[aria-label="Sans statut"]');
  await expect(none).toContainText(`Wave ${stamp}`);
  // A card dragged onto a column moves there too.
  await none.locator('.box', { hasText: `Wave ${stamp}` }).dragTo(leads);
  await expect(leads).toContainText(`Wave ${stamp}`);
  await leads.locator('.box', { hasText: `Wave ${stamp}` }).dragTo(none);
  await expect(none).toContainText(`Wave ${stamp}`);
  await page.screenshot({ path: 'test-results/processes/101-pipeline.png' });
  await page.reload();
  await page.getByRole('button', { name: 'Sans statut', exact: true }).click({ timeout: 30000 });
  await expect(page.locator(`section[aria-label="${quote}"]`)).toContainText(`Orange ${stamp}`, { timeout: 30000 });
  await expect(page.locator('section[aria-label="Sans statut"]')).toContainText(`Wave ${stamp}`);
  await page.screenshot({ path: 'test-results/processes/39-tableau-a-la-main.png' });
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

  await page.goto('/app/processes');
  await page.getByText(name).click({ timeout: 30000 });
  const card = page.getByTestId('rf__node-meet');
  await expect(card).toContainText('Réunion', { timeout: 30000 });
  await expect(page.getByTestId('rf__node-doc')).toContainText('Document');
  await card.click();
  await expect(page.getByText('Une personne tient une réunion.')).toBeVisible();
  await page.screenshot({ path: 'test-results/processes/40-reunion-document-dessin.png' });
  await page.getByRole('button', { name: 'Texte', exact: true }).click();
  await expect(page.locator('textarea.font-mono')).toHaveValue(/\[Réunion : Éclaircir le brief ; qui : @lanceur ; délai : 3 jours\]\n\[Document : Le brief signé ; qui : @lanceur\]/);

  const client = await api(page, baseURL, 'post', '/api/work-folders', { name: `Client ${name}`, type: 'client' });
  const run = await api(page, baseURL, 'post', `/api/work-folders/${client.id}/processes`, { process_id: process.id });
  await page.goto(`/app/work-folders/${client.id}`);
  await openProcesses(page);
  const shown = page.locator('section', { hasText: 'Lancé le' }).first();
  await expect(shown).toContainText('en attente de la transcription de la réunion', { timeout: 30000 });

  // Held outside Portia: its task closed by hand, the document is awaited next.
  await api(page, baseURL, 'patch', `/api/work-folder-tasks/${run.steps.meet.task_id}`, { status: 'done' });
  await page.reload();
  await openProcesses(page);
  await expect(page.locator('section', { hasText: 'Lancé le' }).first()).toContainText('en attente du document', { timeout: 30000 });
  await page.locator('section', { hasText: 'Lancé le' }).first().screenshot({ path: 'test-results/processes/41-reunion-document-dossier.png' });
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
  const client = await api(page, baseURL, 'post', '/api/work-folders', { name: `Client ${name}`, type: 'client' });
  await api(page, baseURL, 'post', `/api/work-folders/${client.id}/processes`, { process_id: process.id });

  await page.goto(`/app/work-folders/${client.id}`);
  await openProcesses(page);
  const run = page.locator('section', { hasText: 'Lancé le' }).first();
  await expect(run).toContainText('Le client a répondu en dehors de Portia ?', { timeout: 30000 });
  await run.getByPlaceholder('Ce que le client a dit (facultatif)').fill('Trop cher, au téléphone');
  await run.screenshot({ path: 'test-results/processes/42-avis-hors-portia.png' });
  await run.getByRole('button', { name: 'Modifications demandées' }).click();
  await expect(run).toContainText('Modifications demandées, notées par', { timeout: 30000 });
  await expect(run).toContainText('« Trop cher, au téléphone »');
  await expect(run).toContainText('Revoir l’offre');
  await expect(run).not.toContainText('Le client a répondu en dehors de Portia ?');
  await run.screenshot({ path: 'test-results/processes/43-avis-note.png' });
  expect(errors).toEqual([]);
});

test('The client answer awaited within a delay says the way on without it', async ({ page, baseURL }) => {
  const errors: string[] = [];
  page.on('pageerror', (error) => errors.push(error.message));
  await page.goto('/app/work-folders');
  await api(page, baseURL, 'put', '/api/account', { language: 'fr-FR' });
  const name = `Relance ${Date.now()}`;
  await api(page, baseURL, 'post', '/api/processes', {
    name,
    nodes: [
      { id: 'start', type: 'start', x: 0, y: 0 },
      { id: 'review', type: 'client', label: 'L’offre', config: { due_days: 5, silent: 'no' }, x: 0, y: 0 },
      { id: 'end', type: 'end', x: 0, y: 0 },
    ],
    edges: [{ from: 'start', to: 'review' }, { from: 'review', to: 'end', port: 'yes' }, { from: 'review', to: 'end', port: 'no' }],
  });

  await page.goto('/app/processes');
  await page.getByText(name).click({ timeout: 30000 });
  const card = page.getByTestId('rf__node-review');
  await expect(card).toContainText('5 jours', { timeout: 30000 });
  await card.click();
  const silent = page.locator('label', { hasText: 'Sans réponse à cette date' }).locator('..').locator('select');
  await expect(silent).toHaveValue('no');
  await silent.selectOption('yes');
  await page.screenshot({ path: 'test-results/processes/44-avis-sans-reponse.png' });
  await page.getByRole('button', { name: 'Texte', exact: true }).click();
  await expect(page.locator('textarea.font-mono')).toHaveValue(/\[Avis du client : L’offre ; délai : 5 jours ; si pas de réponse : approuvée/);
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

  await page.goto('/app/processes');
  await page.getByText(name, { exact: true }).click({ timeout: 30000 });
  const card = page.getByTestId('rf__node-prepare');
  await expect(card).toContainText('Brief, Budget', { timeout: 30000 });
  await card.click();
  await expect(page.locator('label', { hasText: 'Ranger dans l’équipe' }).locator('..').locator('select')).toHaveValue(team.name);
  await page.screenshot({ path: 'test-results/processes/45-bloc-dossier.png' });
  await page.getByRole('button', { name: 'Texte', exact: true }).click();
  await expect(page.locator('textarea.font-mono')).toHaveValue(/\[Dossier : Préparer le dossier ; sous-dossiers : Brief, Budget ; ranger dans : Équipe/);

  const client = await api(page, baseURL, 'post', '/api/work-folders', { name: `Client ${name}`, type: 'client' });
  await api(page, baseURL, 'post', `/api/work-folders/${client.id}/processes`, { process_id: process.id });
  await page.goto(`/app/work-folders/${client.id}`);
  await openProcesses(page);
  const run = page.locator('section', { hasText: 'Lancé le' }).first();
  await expect(run).toContainText('Sous-dossiers créés : Brief, Budget', { timeout: 30000 });
  await expect(run).toContainText(`Rangé dans Équipe ${name}`);
  await run.screenshot({ path: 'test-results/processes/46-bloc-dossier-fait.png' });
  const moved = await (await page.request.get(`/api/work-folders/${client.id}`)).json();
  expect(moved.parent?.id).toBe(team.id);
  expect(errors).toEqual([]);
});

test('The Client presentation block waits for a presentation sent, prepared from the folder', async ({ page, baseURL }) => {
  const errors: string[] = [];
  page.on('pageerror', (error) => errors.push(error.message));
  await page.goto('/app/work-folders');
  await api(page, baseURL, 'put', '/api/account', { language: 'fr-FR' });
  const name = `Présentation ${Date.now()}`;
  const process = await api(page, baseURL, 'post', '/api/processes', {
    name,
    nodes: [
      { id: 'start', type: 'start', x: 0, y: 0 },
      { id: 'show', type: 'present', label: 'Présenter l’offre', config: { who: launcher }, x: 0, y: 0 },
      { id: 'end', type: 'end', x: 0, y: 0 },
    ],
    edges: [{ from: 'start', to: 'show' }, { from: 'show', to: 'end' }],
  });
  const client = await api(page, baseURL, 'post', '/api/work-folders', { name: `Client ${name}`, type: 'client' });
  await api(page, baseURL, 'post', `/api/work-folders/${client.id}/processes`, { process_id: process.id });

  await page.goto(`/app/work-folders/${client.id}`);
  await openProcesses(page);
  const run = page.locator('section', { hasText: 'Lancé le' }).first();
  await expect(run).toContainText('en attente de l’envoi de la présentation', { timeout: 30000 });
  await run.screenshot({ path: 'test-results/processes/47-presentation-client.png' });
  await run.getByRole('button', { name: 'Préparer la présentation' }).click();
  await expect(page).toHaveURL(/\/app\/presentations\//, { timeout: 30000 });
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
  await page.goto('/app/processes');
  await page.getByText(name, { exact: true }).click({ timeout: 30000 });
  await expect(page.getByTestId('rf__node-laptop')).toContainText('facultative', { timeout: 30000 });
  await expect(page.getByTestId('rf__node-crm')).toContainText('à la demande');
  await expect(page.getByTestId('rf__node-mark')).toContainText('Jalon');
  await page.getByTestId('rf__node-laptop').click();
  await expect(page.getByLabel(/^Facultative/)).toBeChecked();
  await page.screenshot({ path: 'test-results/processes/48-facultatif-dessin.png' });

  const client = await api(page, baseURL, 'post', '/api/work-folders', { name: `Client ${name}`, type: 'client' });
  await api(page, baseURL, 'post', `/api/work-folders/${client.id}/processes`, { process_id: process.id });
  await page.goto(`/app/work-folders/${client.id}`);
  await openProcesses(page);
  const run = page.locator('section', { hasText: 'Lancé le' }).first();
  await expect(run).toContainText('À la demande : pas demandée', { timeout: 30000 });
  await run.getByRole('button', { name: 'Demander cette étape' }).click();
  await expect(run).toContainText('Demandée', { timeout: 30000 });
  await run.screenshot({ path: 'test-results/processes/49-facultatif-dossier.png' });
  await run.getByRole('button', { name: 'Passer cette étape' }).click();
  await expect(run).toContainText('Passée par', { timeout: 30000 });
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
  await page.goto('/app/processes');
  await page.getByText(name, { exact: true }).click({ timeout: 30000 });
  await expect(page.getByTestId('rf__node-prod')).toContainText('s’ouvre quand : un document ajouté au dossier', { timeout: 30000 });
  await page.getByRole('button', { name: 'Texte', exact: true }).click();
  await expect(page.locator('textarea.font-mono')).toHaveValue(/\[Tâche : Lancer la production ; qui : @lanceur ; quand : un document ajouté\]/);

  const client = await api(page, baseURL, 'post', '/api/work-folders', { name: `Client ${name}`, type: 'client' });
  await api(page, baseURL, 'post', `/api/work-folders/${client.id}/processes`, { process_id: process.id });
  await page.goto(`/app/work-folders/${client.id}`);
  await openProcesses(page);
  const run = page.locator('section', { hasText: 'Lancé le' }).first();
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
  const client = await api(page, baseURL, 'post', '/api/work-folders', { name: `Client ${name}`, type: 'client' });
  await api(page, baseURL, 'post', `/api/work-folders/${client.id}/processes`, { process_id: process.id });
  await page.goto(`/app/work-folders/${client.id}`);
  await openProcesses(page);
  const run = page.locator('section', { hasText: 'Lancé le' }).first();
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
  // 09/11: ticked in the folder's tasks, the step opens the added one, shown without reloading.
  // A client's projects are on its overview since 09/11.
  await page.getByRole('button', { name: 'Vue d’ensemble', exact: true }).click();
  await page.getByRole('link', { name, exact: true }).click();
  await page.getByRole('button', { name: /^Tâches/ }).click();
  const brief = page.locator('li', { hasText: 'Lire le brief' });
  await brief.getByRole('button', { name: 'Terminer' }).click();
  await expect(page.locator('li', { hasText: 'Appeler le client' })).toBeVisible({ timeout: 30000 });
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
  const client = await api(page, baseURL, 'post', '/api/work-folders', { name: `Client ${name}`, type: 'client' });
  await api(page, baseURL, 'post', `/api/work-folders/${client.id}/processes`, { process_id: process.id });

  // From « Mes tâches »: the card opens on the right, the list stays.
  await page.goto('/app/tasks');
  const card = page.getByTestId('task-pane');
  await page.locator('li', { hasText: 'Préparer le devis' }).filter({ hasText: name }).getByText('Préparer le devis').click();
  await expect(card.locator('#task-pane-title')).toHaveValue('Préparer le devis', { timeout: 30000 });
  await expect(card.getByTestId('task-pane-process')).toContainText(name);
  // Finishing pass (10/11): the card says where the task stands in its process.
  await expect(card.getByTestId('task-pane-process')).toContainText('Étape 1 sur 2');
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
  await card.getByRole('button', { name: 'Approuver' }).click();
  await expect(page.getByText('Approuvé.')).toBeVisible({ timeout: 30000 });
  await expect(card.getByTestId('task-pane-answer')).toHaveCount(0, { timeout: 30000 });
  await expect(approval).toHaveCount(0, { timeout: 30000 });

  // From a process step, in the folder's « Processes » tab.
  await page.goto(`/app/work-folders/${client.id}`);
  await openProcesses(page);
  await page.getByTestId('process-step-task').filter({ hasText: 'Préparer le devis' }).first().click();
  await expect(card.locator('#task-pane-title')).toHaveValue('Préparer le devis', { timeout: 30000 });

  // From the project's tasks: the card, and the folder still on screen.
  // A client's projects are on its overview since 09/11.
  await page.getByRole('button', { name: 'Vue d’ensemble', exact: true }).click();
  await page.getByRole('link', { name, exact: true }).click();
  await expect(page.getByRole('heading', { name, exact: true })).toBeVisible({ timeout: 30000 });
  const folderUrl = page.url();
  await page.getByRole('button', { name: /^Tâches/ }).click();
  await page.getByRole('button', { name: 'Terminées' }).click();
  await page.locator('li', { hasText: 'Valider le devis' }).getByText('Valider le devis').click();
  await expect(card.locator('#task-pane-title')).toHaveValue('Valider le devis', { timeout: 30000 });
  expect(page.url()).toBe(folderUrl);
  await page.screenshot({ path: 'test-results/processes/72-fiche-dossier.png' });

  // A property changed in the card is saved at once.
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
  const client = await api(page, baseURL, 'post', '/api/work-folders', { name: `Client ${name}`, type: 'client' });
  const run = (await api(page, baseURL, 'post', `/api/work-folders/${client.id}/processes`, { process_id: process.id })).run
    ?? (await (await page.request.get(`/api/work-folders/${client.id}/processes`)).json()).runs[0];
  const mine = async () => JSON.stringify((await (await page.request.get('/api/work-folder-tasks/mine')).json()).data ?? []);
  expect(await mine()).toContain(name);

  // Lot 3 (09/11): the folder opens on its overview, the run under way read at a glance.
  await page.goto(`/app/work-folders/${client.id}`);
  const strip = page.getByTestId('folder-overview-run');
  await expect(strip).toContainText(name, { timeout: 30000 });
  await expect(strip).toContainText('Étape 1 sur 1');
  await expect(strip).toContainText('Relire le brief');
  await page.screenshot({ path: 'test-results/processes/90-dossier-vue-ensemble.png', fullPage: true });

  await api(page, baseURL, 'post', `/api/processes/runs/${run.id}/cancel`, { node: '' });

  expect(await mine()).not.toContain(name);
  await page.goto(`/app/work-folders/${client.id}`);
  await expect(page.getByTestId('folder-overview-run')).toHaveCount(0, { timeout: 30000 });
  await openProcesses(page);
  await expect(page.getByText('Arrêtée avec le processus')).toBeVisible({ timeout: 30000 });
  // Something ran here: launching is a button now.
  await expect(page.getByRole('button', { name: 'Lancer un processus' })).toBeVisible();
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
  const client = await api(page, baseURL, 'post', '/api/work-folders', { name: `Client Moments ${stamp}`, type: 'client' });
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
  await page.getByRole('tab', { name: 'Faites' }).click();
  await expect(page.getByText(`Fait ${stamp}`)).toBeVisible({ timeout: 30000 });
  await page.getByRole('tab', { name: /J’attends les autres/ }).click();
  await expect(page.getByRole('tab', { name: /J’attends les autres/ })).toHaveAttribute('aria-selected', 'true');
  await page.screenshot({ path: 'test-results/processes/81-mes-taches-attente.png', fullPage: true });
  expect(errors).toEqual([]);
});

// Lot 4 de la refonte (09/11) : la liste des dossiers dit l'étape, le processus en cours, les tâches et qui y travaille.
test('The folder list shows each folder\'s stage, process, tasks and people, and filters by type', async ({ page, baseURL }) => {
  const errors: string[] = [];
  page.on('pageerror', (error) => errors.push(error.message));
  await page.goto('/app/work-folders');
  await api(page, baseURL, 'put', '/api/account', { language: 'fr-FR' });
  const stamp = Date.now();
  const name = `Colonnes ${stamp}`;
  const process = await api(page, baseURL, 'post', '/api/processes', {
    name,
    stage: `Prospect ${stamp}`,
    nodes: [
      { id: 'start', type: 'start', x: 0, y: 0 },
      { id: 'brief', type: 'task', label: 'Relire le brief', config: { who: launcher }, x: 0, y: 0 },
      { id: 'quote', type: 'task', label: 'Chiffrer', config: { who: launcher }, x: 0, y: 0 },
      { id: 'end', type: 'end', x: 0, y: 0 },
    ],
    edges: [{ from: 'start', to: 'brief' }, { from: 'brief', to: 'quote' }, { from: 'quote', to: 'end' }],
  });
  const client = await api(page, baseURL, 'post', '/api/work-folders', { name: `Client ${name}`, type: 'client' });
  await api(page, baseURL, 'post', `/api/work-folders/${client.id}/processes`, { process_id: process.id });
  const run = (await (await page.request.get(`/api/work-folders/${client.id}/processes`)).json()).runs[0];
  const me = await (await page.request.get('/api/account')).json();
  const late = new Date();
  late.setDate(late.getDate() - 3);
  await api(page, baseURL, 'post', `/api/work-folders/${run.task_folder_id}/tasks`, {
    title: 'Relancer le client', assignee_id: me.id,
    due_at: `${late.getFullYear()}-${String(late.getMonth() + 1).padStart(2, '0')}-${String(late.getDate()).padStart(2, '0')}`,
  });

  await page.goto('/app/work-folders');
  // The filter bar loads after the page: typed before, the search would be wiped.
  await expect(page.getByRole('button', { name: 'Liste', exact: true })).toHaveClass(/active/, { timeout: 30000 });
  await page.getByPlaceholder('Rechercher...').fill(name);
  const clientRow = page.locator('li', { has: page.getByText(`Client ${name}`, { exact: true }) });
  await expect(clientRow).toContainText(`Prospect ${stamp}`, { timeout: 30000 });
  await expect(clientRow).toContainText('0/2 · Relire le brief');
  // The process's task lives in its own project: the client's row counts it all the same.
  await expect(clientRow.getByText('1', { exact: true })).toBeVisible();
  const projectRow = page.locator('li', { has: page.getByText(name, { exact: true }) });
  await expect(projectRow).toContainText('1 en retard');
  await page.screenshot({ path: 'test-results/processes/95-liste-dossiers.png' });

  // Recette 09/11: the project the process works in shows it too, in its overview.
  const shown = (await (await page.request.get(`/api/work-folders/${run.task_folder_id}/processes`)).json()).runs;
  expect(shown.map((one: { id: string }) => one.id)).toContain(run.id);
  await page.goto(`/app/work-folders/${run.task_folder_id}`);
  await expect(page.getByTestId('folder-overview-run')).toContainText('Relire le brief', { timeout: 30000 });
  await page.goto('/app/work-folders');
  await expect(page.getByRole('button', { name: 'Liste', exact: true })).toHaveClass(/active/, { timeout: 30000 });
  await page.getByPlaceholder('Rechercher...').fill(name);

  // The type, from the filter bar: the client leaves the list.
  await page.getByRole('button', { name: /Type$/ }).click();
  await page.getByRole('button', { name: 'Projets', exact: true }).click();
  await expect(clientRow).toHaveCount(0, { timeout: 30000 });
  await expect(projectRow).toBeVisible();
  expect(errors).toEqual([]);
});

// Lot 5 de la refonte (09/11) : l'éditeur garde un brouillon tout seul ; les lancements suivent la version publiée.
test('The editor keeps a draft by itself, runs keep the published version until « Publish », and the « + » menu is sorted in families', async ({ page, baseURL }) => {
  const errors: string[] = [];
  page.on('pageerror', (error) => errors.push(error.message));
  await page.goto('/app/work-folders');
  await api(page, baseURL, 'put', '/api/account', { language: 'fr-FR' });
  const name = `Brouillon ${Date.now()}`;
  const process = await api(page, baseURL, 'post', '/api/processes', {
    name,
    nodes: [
      { id: 'start', type: 'start', x: 0, y: 0 },
      { id: 'call', type: 'task', label: 'Appeler le prospect', config: { who: launcher }, x: 0, y: 0 },
      { id: 'end', type: 'end', x: 0, y: 0 },
    ],
    edges: [{ from: 'start', to: 'call' }, { from: 'call', to: 'end' }],
  });
  const read = async () => (await (await page.request.get('/api/processes')).json()).data.find((one: { id: string }) => one.id === process.id);
  const kinds = (nodes: { type: string }[]) => nodes.map((node) => node.type).sort();

  await page.goto('/app/processes');
  await page.getByText(name, { exact: true }).click({ timeout: 30000 });
  await expect(page.getByTestId('process-state')).toContainText('Publié', { timeout: 30000 });
  await expect(page.getByRole('button', { name: 'Publier' })).toBeDisabled();

  // The « + » menu: the blocks in families, a line each, found by typing.
  await page.getByRole('button', { name: 'Ajouter un bloc' }).nth(1).click();
  const menu = page.locator('.process-canvas .menu[data-open]');
  await expect(menu.getByText('Des personnes font')).toBeVisible();
  await expect(menu.getByText('Quelqu’un décide')).toBeVisible();
  await expect(menu.getByText('Une personne fait quelque chose')).toBeVisible();
  await page.screenshot({ path: 'test-results/processes/96-menu-familles.png' });
  await menu.getByPlaceholder('Ajouter un bloc…').fill('tache');
  await expect(menu.getByRole('menuitem', { name: 'Tâche', exact: true })).toBeVisible();
  await expect(menu.getByText('Quelqu’un décide')).toBeHidden();
  await page.keyboard.press('Enter');
  await page.locator('#process-block-name').fill('Relancer le prospect');
  await expect(page.locator('.react-flow__node-card', { hasText: 'Relancer le prospect' })).toBeVisible();
  // The deadline in pills, the settings seldom changed folded with their value.
  await page.getByRole('radiogroup', { name: 'À rendre' }).getByRole('radio', { name: '2 jours' }).click();
  await expect(page.getByRole('button', { name: /^Si ça traîne/ })).toContainText('Rien');
  await page.screenshot({ path: 'test-results/processes/97-reglages-bloc.png' });

  // Kept as a draft by itself: the version published, the one runs use, has not changed.
  await expect(page.getByTestId('process-state')).toHaveText(/Brouillon enregistré/, { timeout: 30000 });
  let kept = await read();
  expect(kinds(kept.nodes)).toEqual(['end', 'start', 'task']);
  expect(kinds(kept.draft.nodes)).toEqual(['end', 'start', 'task', 'task']);

  // The process's own settings have their panel, out of the start.
  await page.getByRole('button', { name: 'Réglages du processus' }).click();
  const settings = page.getByTestId('process-settings');
  await expect(settings.getByRole('radio', { name: 'À la main' })).toHaveAttribute('aria-checked', 'true');
  await expect(settings.getByText('Toute personne qui travaille sur le dossier peut le lancer.')).toBeVisible();
  await page.screenshot({ path: 'test-results/processes/98-reglages-processus.png' });

  // « Publish »: the draft becomes the version runs use.
  await page.getByRole('button', { name: 'Publier' }).click();
  await expect(page.getByText('Le processus est publié.')).toBeVisible({ timeout: 30000 });
  await expect(page.getByTestId('process-state')).toContainText('Publié');
  kept = await read();
  expect(kinds(kept.nodes)).toEqual(['end', 'start', 'task', 'task']);
  expect(kept.nodes.find((node: { label: string }) => node.label === 'Relancer le prospect').config.due_days).toBe(2);
  expect(kept.draft).toBeUndefined();
  expect(errors).toEqual([]);
});

// Lot 6 de la refonte (09/11) : la liste dit comment chaque processus démarre, où il tourne, quand il a été lancé.
test('The list of processes says how each one starts, where it runs and when it was last launched, and creates in a window', async ({ page, baseURL }) => {
  const errors: string[] = [];
  page.on('pageerror', (error) => errors.push(error.message));
  await page.goto('/app/work-folders');
  await api(page, baseURL, 'put', '/api/account', { language: 'fr-FR' });
  const stamp = Date.now();
  const name = `Liste ${stamp}`;
  // It starts alone only in a folder no other scenario makes.
  const process = await api(page, baseURL, 'post', '/api/processes', {
    name,
    starts: { event: 'folder.created', folder_type: 'client', in: `Nulle part ${stamp}` },
    nodes: [
      { id: 'start', type: 'start', x: 0, y: 0 },
      { id: 'call', type: 'task', label: 'Appeler le prospect', config: { who: launcher, phase: 'Avant-vente' }, x: 0, y: 0 },
      { id: 'end', type: 'end', x: 0, y: 0 },
    ],
    edges: [{ from: 'start', to: 'call' }, { from: 'call', to: 'end' }],
  });
  const client = await api(page, baseURL, 'post', '/api/work-folders', { name: `Client ${name}`, type: 'client' });
  await api(page, baseURL, 'post', `/api/work-folders/${client.id}/processes`, { process_id: process.id });

  await page.goto('/app/processes');
  await page.getByPlaceholder('Rechercher…').fill(name, { timeout: 30000 });
  const row = page.getByTestId('process-row').filter({ hasText: name });
  await expect(row).toHaveCount(1);
  await expect(row).toContainText('1 bloc · 1 phase');
  await expect(row).toContainText('Client créé');
  await expect(row.getByTitle('Quand un dossier client est créé dans Nulle part')).toBeVisible();
  await expect(row).toContainText('1 dossier');
  await expect(row).toContainText('Aujourd\'hui');
  await page.getByRole('tab', { name: 'En cours' }).click();
  await expect(row).toBeVisible();
  await page.getByRole('tab', { name: 'Démarrent seuls' }).click();
  await expect(row).toBeVisible();
  await page.getByPlaceholder('Rechercher…').fill('');
  await page.screenshot({ path: 'test-results/processes/99-liste-processus.png' });

  // A new process: an empty drawing, the model or a description, in a V5 window that Échap closes.
  await page.getByRole('button', { name: 'Nouveau processus' }).click();
  const window = page.getByRole('dialog', { name: 'Nouveau processus' });
  await expect(window).toBeVisible();
  await expect(window.getByRole('button', { name: /Dessin vide/ })).toBeVisible();
  await page.screenshot({ path: 'test-results/processes/100-nouveau-processus.png' });
  await page.keyboard.press('Escape');
  await expect(window).toBeHidden();

  // Its settings say where it runs.
  await row.click();
  await page.getByRole('button', { name: 'Réglages du processus' }).click();
  await expect(page.getByTestId('process-settings')).toContainText('1 dossier');

  // Finishing pass (10/11): removing asks in a V5 window, not in the browser's own box.
  await page.getByRole('button', { name: 'Retour' }).click();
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
  const client = await api(page, baseURL, 'post', '/api/work-folders', { name: `Corbeille ${stamp}`, type: 'client' });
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

test('Portia proposes from the folders a process ran on', async ({ page, baseURL }) => {
  const errors: string[] = [];
  page.on('pageerror', (error) => errors.push(error.message));
  await page.goto('/app/work-folders');
  await api(page, baseURL, 'put', '/api/account', { language: 'fr-FR' });
  const name = `Propose ${Date.now()}`;
  const process = await api(page, baseURL, 'post', '/api/processes', {
    name,
    nodes: [
      { id: 'start', type: 'start', x: 0, y: 0 },
      { id: 'laptop', type: 'task', label: 'Commander un ordinateur', config: { who: launcher, optional: true }, x: 0, y: 0 },
      { id: 'end', type: 'end', x: 0, y: 0 },
    ],
    edges: [{ from: 'start', to: 'laptop' }, { from: 'laptop', to: 'end' }],
  });
  for (const index of [1, 2]) {
    const client = await api(page, baseURL, 'post', '/api/work-folders', { name: `Client ${name} ${index}`, type: 'client' });
    const run = await api(page, baseURL, 'post', `/api/work-folders/${client.id}/processes`, { process_id: process.id });
    await api(page, baseURL, 'post', `/api/processes/runs/${run.id}/skip`, { node: 'laptop' });
  }
  await page.goto('/app/processes');
  await page.getByText(name, { exact: true }).click({ timeout: 30000 });
  await page.getByRole('button', { name: 'Ce que Portia propose' }).click();
  await expect(page.getByTestId('process-suggestions')).toContainText('« Commander un ordinateur » a été passée dans 2 dossiers sur 2', { timeout: 30000 });
  await page.screenshot({ path: 'test-results/processes/54-portia-propose.png' });
  expect(errors).toEqual([]);
});

test('For each goes on once enough items are over, as drawn and written', async ({ page, baseURL }) => {
  const errors: string[] = [];
  page.on('pageerror', (error) => errors.push(error.message));
  await page.goto('/app/work-folders');
  await api(page, baseURL, 'put', '/api/account', { language: 'fr-FR' });
  const name = `Assez ${Date.now()}`;
  await api(page, baseURL, 'post', '/api/processes', {
    name,
    ask: [{ label: 'Candidats', type: 'text' }],
    nodes: [
      { id: 'start', type: 'start', x: 0, y: 0 },
      { id: 'each', type: 'each', config: { list: 'Candidats', mode: 'together', enough: 2 }, x: 0, y: 0 },
      { id: 'call', type: 'task', label: 'Voir {candidats}', config: { who: launcher }, x: 0, y: 0 },
      { id: 'end', type: 'end', x: 0, y: 0 },
    ],
    edges: [{ from: 'start', to: 'each' }, { from: 'each', to: 'call', port: 'next' }, { from: 'each', to: 'end', port: 'after' }],
  });
  await page.goto('/app/processes');
  await page.getByText(name, { exact: true }).click({ timeout: 30000 });
  await expect(page.getByTestId('rf__node-each')).toContainText('dès que 2 sont finis', { timeout: 30000 });
  await page.getByTestId('rf__node-each').click();
  await expect(page.getByText('Les éléments encore ouverts sont alors fermés.')).toBeVisible();
  await page.screenshot({ path: 'test-results/processes/55-pour-chaque-assez.png' });
  await page.getByRole('button', { name: 'Texte', exact: true }).click();
  await expect(page.locator('textarea.font-mono')).toHaveValue(/\[Pour chaque : \{Candidats\} ; en même temps ; dès que 2 sont finis\n/);
  expect(errors).toEqual([]);
});

test('A process that starts alone may start only in one folder', async ({ page, baseURL }) => {
  const errors: string[] = [];
  page.on('pageerror', (error) => errors.push(error.message));
  await page.goto('/app/work-folders');
  await api(page, baseURL, 'put', '/api/account', { language: 'fr-FR' });
  const name = `Fiche ${Date.now()}`;
  await api(page, baseURL, 'post', '/api/processes', {
    name,
    starts: { event: 'folder.document_added', in: 'RH / Fiches de poste' },
    nodes: [
      { id: 'start', type: 'start', x: 0, y: 0 },
      { id: 'read', type: 'task', label: 'Relire la fiche', config: { who: launcher }, x: 0, y: 0 },
      { id: 'end', type: 'end', x: 0, y: 0 },
    ],
    edges: [{ from: 'start', to: 'read' }, { from: 'read', to: 'end' }],
  });
  await page.goto('/app/processes');
  await page.getByText(name, { exact: true }).click({ timeout: 30000 });
  await expect(page.getByTestId('rf__node-start')).toContainText('Quand un document est ajouté au dossier dans RH / Fiches de poste', { timeout: 30000 });
  await page.getByTestId('rf__node-start').click();
  await expect(page.getByPlaceholder('ex. RH / Fiches de poste (vide : partout)')).toHaveValue('RH / Fiches de poste');
  await page.screenshot({ path: 'test-results/processes/56-demarre-dans.png' });
  await page.getByRole('button', { name: 'Texte', exact: true }).click();
  await expect(page.locator('textarea.font-mono')).toHaveValue(/démarre : quand un document est ajouté au dossier dans RH \/ Fiches de poste/);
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
  await page.goto('/app/processes');
  await page.getByText(name, { exact: true }).click({ timeout: 30000 });
  await expect(page.getByTestId('rf__node-ask')).toContainText('Demander', { timeout: 30000 });
  await page.getByRole('button', { name: 'Texte', exact: true }).click();
  await expect(page.locator('textarea.font-mono')).toHaveValue(/\[Demander : Le budget ; qui : @lanceur ; questions : Budget\]/);

  const client = await api(page, baseURL, 'post', '/api/work-folders', { name: `Client ${name}`, type: 'client' });
  await api(page, baseURL, 'post', `/api/work-folders/${client.id}/processes`, { process_id: process.id });
  await page.goto(`/app/work-folders/${client.id}`);
  await openProcesses(page);
  const run = page.locator('section', { hasText: 'Lancé le' }).first();
  await expect(run).toContainText('en attente des réponses', { timeout: 30000 });
  await run.locator('label', { hasText: /^Budget$/ }).locator('xpath=following-sibling::input').fill('20 000 €');
  await run.screenshot({ path: 'test-results/processes/57-demander.png' });
  await run.getByRole('button', { name: 'Envoyer les réponses' }).click();
  await expect(run).toContainText('Répondu par', { timeout: 30000 });
  await expect(run).toContainText('Écrire l’offre à 20 000 €');
  await run.screenshot({ path: 'test-results/processes/58-demander-repondu.png' });
  expect(errors).toEqual([]);
});

test('A whole phase has a deadline, set on one of its blocks and written on the phase', async ({ page, baseURL }) => {
  const errors: string[] = [];
  page.on('pageerror', (error) => errors.push(error.message));
  await page.goto('/app/work-folders');
  await api(page, baseURL, 'put', '/api/account', { language: 'fr-FR' });
  const name = `Phase délai ${Date.now()}`;
  await api(page, baseURL, 'post', '/api/processes', {
    name,
    nodes: [
      { id: 'start', type: 'start', x: 0, y: 0 },
      { id: 'write', type: 'task', label: 'Écrire la reco', config: { who: launcher, phase: 'Recommandation' }, x: 0, y: 0 },
      { id: 'end', type: 'end', x: 0, y: 0 },
    ],
    edges: [{ from: 'start', to: 'write' }, { from: 'write', to: 'end' }],
    phases: [{ name: 'Recommandation', due_days: 10, late_who: launcher }],
  });
  await page.goto('/app/processes');
  await page.getByText(name, { exact: true }).click({ timeout: 30000 });
  await page.getByTestId('rf__node-write').click({ timeout: 30000 });
  // Lot 5 (09/11): in the folded « Phase », the deadline in pills (10 days: typed) and who is told.
  await page.getByRole('button', { name: /^Phase/ }).click();
  await expect(page.getByRole('radiogroup', { name: 'Délai de toute la phase' }).getByRole('radio', { name: 'Autre' })).toHaveAttribute('aria-checked', 'true');
  await expect(page.getByRole('spinbutton', { name: 'Délai de toute la phase' })).toHaveValue('10');
  await expect(page.getByRole('radiogroup', { name: 'Si la phase est en retard, prévenir' }).getByRole('radio', { name: 'Quelqu’un' })).toHaveAttribute('aria-checked', 'true');
  await page.screenshot({ path: 'test-results/processes/59-phase-delai.png' });
  await page.getByRole('button', { name: 'Texte', exact: true }).click();
  await expect(page.locator('textarea.font-mono')).toHaveValue(/\[Phase : Recommandation ; délai : 10 jours ; si retard : → @lanceur\n/);
  expect(errors).toEqual([]);
});

test('A phase folds into one card on the drawing and opens again on a click', async ({ page, baseURL }) => {
  const errors: string[] = [];
  page.on('pageerror', (error) => errors.push(error.message));
  await page.goto('/app/work-folders');
  await api(page, baseURL, 'put', '/api/account', { language: 'fr-FR' });
  const name = `Replier ${Date.now()}`;
  await api(page, baseURL, 'post', '/api/processes', {
    name,
    nodes: [
      { id: 'start', type: 'start', x: 0, y: 0 },
      { id: 'brief', type: 'task', label: 'Lire le brief', config: { who: launcher, phase: 'Brief' }, x: 0, y: 0 },
      { id: 'call', type: 'task', label: 'Appeler le client', config: { who: launcher, phase: 'Brief' }, x: 0, y: 0 },
      { id: 'reco', type: 'task', label: 'Écrire la reco', config: { who: launcher }, x: 0, y: 0 },
      { id: 'end', type: 'end', x: 0, y: 0 },
    ],
    edges: [{ from: 'start', to: 'brief' }, { from: 'brief', to: 'call' }, { from: 'call', to: 'reco' }, { from: 'reco', to: 'end' }],
  });
  await page.goto('/app/processes');
  await page.getByText(name, { exact: true }).click({ timeout: 30000 });
  await page.getByTestId('process-folds').getByRole('button', { name: 'Replier « Brief »' }).click({ timeout: 30000 });
  const folded = page.getByTestId('rf__node-fold:brief');
  await expect(folded).toContainText('2 blocs repliés');
  await expect(page.getByTestId('rf__node-brief')).toHaveCount(0);
  await page.screenshot({ path: 'test-results/processes/60-phase-repliee.png' });
  await folded.click();
  await expect(page.getByTestId('rf__node-brief')).toBeVisible();
  expect(errors).toEqual([]);
});

test('A process starts on a date, once or every month, on the folder written', async ({ page, baseURL }) => {
  const errors: string[] = [];
  page.on('pageerror', (error) => errors.push(error.message));
  await page.goto('/app/work-folders');
  await api(page, baseURL, 'put', '/api/account', { language: 'fr-FR' });
  const name = `Paie ${Date.now()}`;
  await api(page, baseURL, 'post', '/api/processes', {
    name,
    starts: { event: 'schedule', at: '2026-12-01', every: 'month', on: 'RH / Paie' },
    nodes: [
      { id: 'start', type: 'start', x: 0, y: 0 },
      { id: 'pay', type: 'task', label: 'Préparer la paie', config: { who: launcher }, x: 0, y: 0 },
      { id: 'end', type: 'end', x: 0, y: 0 },
    ],
    edges: [{ from: 'start', to: 'pay' }, { from: 'pay', to: 'end' }],
  });
  await page.goto('/app/processes');
  await page.getByText(name, { exact: true }).click({ timeout: 30000 });
  await expect(page.getByTestId('rf__node-start')).toContainText('Chaque mois à partir du 01/12/2026, sur RH / Paie', { timeout: 30000 });
  await page.getByTestId('rf__node-start').click();
  await expect(page.getByPlaceholder('ex. RH / Paie')).toHaveValue('RH / Paie');
  // The app's calendar (09/11): it shows the date, and a day picked is kept.
  const date = page.locator('x-datepicker input[type="text"]');
  await expect(date).toHaveValue(/2026/);
  await date.click();
  await page.locator('.menu[data-open="true"]').getByText('15', { exact: true }).click();
  await page.screenshot({ path: 'test-results/processes/61-date-fixe.png' });
  await page.getByRole('button', { name: 'Texte', exact: true }).click();
  await expect(page.locator('textarea.font-mono')).toHaveValue(/démarre : chaque mois à partir du 15\/12\/2026, sur RH \/ Paie/);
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
  await page.goto('/app/processes');
  await page.getByText(name, { exact: true }).click({ timeout: 30000 });
  await expect(page.getByTestId('rf__node-brief')).toContainText('depuis un modèle', { timeout: 30000 });
  await page.getByTestId('rf__node-brief').click();
  await expect(page.locator('label', { hasText: 'Créé depuis le modèle' }).locator('..').locator('select')).toHaveValue('brief');
  await page.screenshot({ path: 'test-results/processes/62-document-modele.png' });

  const client = await api(page, baseURL, 'post', '/api/work-folders', { name: `Client ${name}`, type: 'client' });
  await api(page, baseURL, 'post', `/api/work-folders/${client.id}/processes`, { process_id: process.id });
  await page.goto(`/app/work-folders/${client.id}`);
  await openProcesses(page);
  const run = page.locator('section', { hasText: 'Lancé le' }).first();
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
  await page.goto('/app/processes');
  await page.getByText(name, { exact: true }).click({ timeout: 30000 });
  await expect(page.getByTestId('rf__node-kick')).toContainText('dans 2 jours à 16 h', { timeout: 30000 });
  await page.getByRole('button', { name: 'Texte', exact: true }).click();
  await expect(page.locator('textarea.font-mono')).toHaveValue(/\[Réunion : Lancement ; qui : @lanceur ; quand : dans 2 jours à 16 h\]/);

  const client = await api(page, baseURL, 'post', '/api/work-folders', { name: `Client ${name}`, type: 'client' });
  await api(page, baseURL, 'post', `/api/work-folders/${client.id}/processes`, { process_id: process.id });
  await page.goto(`/app/work-folders/${client.id}`);
  await openProcesses(page);
  const run = page.locator('section', { hasText: 'Lancé le' }).first();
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
  const client = await api(page, baseURL, 'post', '/api/work-folders', { name: `Fenêtres ${Date.now()}`, type: 'client' });
  const project = await api(page, baseURL, 'post', '/api/work-folders', { name: 'Projet fenêtres', type: 'project', parent_id: client.id });
  await page.goto(`/app/work-folders/${project.id}`);
  await expect(page.getByRole('heading', { name: 'Projet fenêtres' })).toBeVisible({ timeout: 30000 });

  const show = async (name: string) => {
    await page.evaluate((wanted) => {
      document.querySelectorAll('modal-element').forEach((modal) => modal.classList.toggle('open', modal.getAttribute('name') === wanted));
    }, name);
    await page.waitForTimeout(300);
    await page.screenshot({ path: `test-results/modals/${name}.png` });
  };
  for (const name of ['work-folder-profile', 'work-folder-move', 'work-folder-item', 'work-folder-web-import', 'work-folder-link', 'work-folder-trash-modal', 'new-workspace', 'shortcuts', 'usage-credits']) {
    await show(name);
  }

  // The note's window is taller than the screen: « Enregistrer » is in sight without scrolling.
  await show('work-folder-person');
  const save = page.locator('modal-element[name="work-folder-person"]').getByRole('button', { name: 'Enregistrer' });
  await expect(save).toBeInViewport({ ratio: 1 });
  // Its two actions sit on the right, the main one last.
  const cancel = page.locator('modal-element[name="work-folder-person"]').getByRole('button', { name: 'Annuler' });
  expect((await cancel.boundingBox())!.x).toBeLessThan((await save.boundingBox())!.x);
  expect((await save.boundingBox())!.width).toBeLessThan(260);

  // The same card in the dark, then as a sheet on a phone: the actions stack, the main one on top.
  await page.evaluate(() => { document.documentElement.dataset.mode = 'dark'; });
  await page.screenshot({ path: 'test-results/modals/dark-work-folder-person.png' });
  await show('work-folder-trash-modal');
  await page.screenshot({ path: 'test-results/modals/dark-work-folder-trash-modal.png' });
  await page.evaluate(() => { document.documentElement.dataset.mode = 'light'; });
  await page.setViewportSize({ width: 390, height: 760 });
  await show('work-folder-person');
  await page.screenshot({ path: 'test-results/modals/phone-work-folder-person.png' });
  await expect(save).toBeInViewport({ ratio: 1 });
  expect((await save.boundingBox())!.y).toBeLessThan((await cancel.boundingBox())!.y);
  expect(errors).toEqual([]);
});
