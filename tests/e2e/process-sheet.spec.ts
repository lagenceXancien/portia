import { execFileSync } from 'node:child_process';
import { mkdir } from 'node:fs/promises';
import path from 'node:path';

import { expect, test, type Browser, type Page } from '@playwright/test';

// The sheet of a process the chat wrote, read, tried then made (plan « 4 correctifs », 28/12). No model answers here:
// the sheet is handed to the pane as the chat's card does; all the rest is the real server, with its rights enforced.
const outputDir = path.join('test-results', 'process-sheet');
const email = process.env.AVATAWORK_E2E_EMAIL ?? '';
const password = process.env.AVATAWORK_E2E_PASSWORD ?? '';
const origin = process.env.AVATAWORK_E2E_BASE_URL ?? '';

const send = async (page: Page, method: 'post' | 'put' | 'patch', url: string, data: object) => {
  const csrf = decodeURIComponent((await page.context().cookies()).find((one) => one.name === 'csrf')?.value ?? '');
  return page.request[method](url, { headers: { Origin: origin, 'X-CSRF-Token': csrf }, data });
};
const post = (page: Page, url: string, data: object) => send(page, 'post', url, data);

/** A person of the bench's shared space (scripts/bootstrap-release-e2e.php), on a session of their own. */
const signIn = async (browser: Browser, baseURL: string | undefined, address: string) => {
  const context = await browser.newContext({ baseURL, storageState: { cookies: [], origins: [] }, viewport: { width: 1440, height: 900 } });
  const answer = await context.request.post('/api/auth/basic', { headers: { Origin: origin }, data: { email: address, password, locale: 'fr-FR' } });
  expect(answer.status(), await answer.text()).toBe(200);
  const page = await context.newPage();
  await page.goto('/app/chat');
  expect((await send(page, 'put', '/api/account', { language: 'fr-FR' })).ok()).toBe(true);
  return page;
};

const openSheet = async (page: Page, name: string, text: string, agents: object[] = []) => {
  await page.goto('/app/chat');
  const sheet = { name, text, description: '', starts: '', steps: [], new_agents: agents, savoir_faire: null, notes: [], process_id: null };
  await expect(async () => {
    await page.evaluate((one) => (window as never as { Alpine: { store: (key: string) => { show: (sheet: object) => void } } }).Alpine.store('processSheet').show(one), sheet);
    await expect(page.getByTestId('process-sheet-pane')).toBeVisible({ timeout: 2_000 });
  }).toPass({ timeout: 60_000 });
  return page.getByTestId('process-sheet-pane');
};

const processes = async (page: Page, name: string) => ((await (await page.request.get('/api/processes')).json()).data as { name: string }[]).filter((one) => one.name === name);

const flow = (name: string) => [
  `[Processus : ${name} ; au lancement, demander : Montant]`,
  '[Tâche #revoir : Préparer le dossier de {Montant} ; qui : @lanceur]',
  '[Validation : Le dossier est bon ; qui : @lanceur ; si oui → #classer ; si non → #revoir]',
  '[Tâche #classer : Classer le dossier ; qui : @lanceur]',
  '[Fin]',
].join('\n');

test.describe.serial('the sheet of a process', () => {
  test.skip(!email || !password, 'The bench credentials were not generated.');
  const errors: string[] = [];
  let owner: Page;
  let member: Page;
  let memberId = '';
  const allow = async (users: string[]) => {
    const access = await (await owner.request.get('/api/missions/agent-access')).json();
    const agents = { ...(access.agents || {}), '~processes': { all: false, users, positions: [], teams: [] } };
    const saved = await post(owner, '/api/missions/agent-access', { positions: access.positions || [], members: access.members || {}, agents });
    expect(saved.ok(), await saved.text()).toBe(true);
  };

  test.beforeAll(async ({ browser, baseURL }) => {
    test.setTimeout(180_000);
    await mkdir(outputDir, { recursive: true });
    owner = await signIn(browser, baseURL, `maker-${email}`);
    member = await signIn(browser, baseURL, `colleague-${email}`);
    for (const page of [owner, member]) page.on('pageerror', (error) => errors.push(error.message));
    const people = (await (await owner.request.get('/api/missions/agent-access')).json()).member_list as { id: string; email: string }[];
    memberId = people.find((one) => one.email === `colleague-${email}`)?.id ?? '';
    expect(memberId).not.toBe('');
  });

  test('Sheet: tried before it is made, then made once', async () => {
    test.setTimeout(180_000);
    const name = `Contrôle ${Date.now()}`;
    let pane = await openSheet(owner, name, flow(name));
    await pane.getByTestId('process-simulate').click({ timeout: 30_000 });
    await expect(pane.getByTestId('process-simulation-state')).toHaveText('Va jusqu’au bout', { timeout: 30_000 });
    await expect(pane.getByText('Préparer le dossier de Exemple de « Montant »')).toBeVisible();
    await expect(pane.getByTestId('process-simulation').getByText('Fin', { exact: true })).toBeVisible();
    await expect(pane.getByText('Tous les chemins de ce processus ont été essayés.')).toBeVisible();
    await pane.getByTestId('process-simulation').scrollIntoViewIfNeeded();
    await owner.screenshot({ path: path.join(outputDir, '01-simulation.png') });

    // A refusal goes back to the first step, and comes again with an approval.
    await pane.getByRole('tab', { name: 'Refus' }).click();
    await expect(pane.getByText('passage 2').first()).toBeVisible();
    await owner.screenshot({ path: path.join(outputDir, '02-refus.png') });

    // The person's own data: the old result says so until it is played again.
    await pane.getByText('Changer les données d’exemple').click();
    await pane.getByLabel('Montant').fill('1 200 €');
    await pane.getByLabel('Montant').press('Tab');
    await expect(pane.getByTestId('process-simulation-old')).toBeVisible();
    await pane.getByTestId('process-simulate').click();
    await expect(pane.getByText('Préparer le dossier de 1 200 €').first()).toBeVisible({ timeout: 30_000 });
    await expect(pane.getByTestId('process-simulation-old')).toBeHidden();

    // One step ends otherwise.
    await pane.getByRole('tab', { name: 'Tout va bien' }).click();
    await pane.getByTestId('process-simulation-end').first().selectOption('no');
    await expect(pane.getByRole('tab', { name: 'Vos choix' })).toHaveAttribute('aria-selected', 'true', { timeout: 30_000 });
    expect(await processes(owner, name)).toHaveLength(0);

    // Opened on a phone: everything holds in the width.
    await owner.setViewportSize({ width: 390, height: 844 });
    pane = await openSheet(owner, name, flow(name));
    await pane.getByTestId('process-simulate').click({ timeout: 30_000 });
    await expect(pane.getByTestId('process-simulation-state')).toBeVisible({ timeout: 30_000 });
    await pane.getByTestId('process-simulation-state').scrollIntoViewIfNeeded();
    await owner.screenshot({ path: path.join(outputDir, '03-simulation-phone.png') });
    const box = (await pane.boundingBox())!;
    expect(box.x).toBeGreaterThanOrEqual(0);
    expect(box.x + box.width).toBeLessThanOrEqual(391);
    expect(await pane.evaluate((one) => one.scrollWidth <= one.clientWidth + 1)).toBe(true);
    await owner.setViewportSize({ width: 1440, height: 900 });

    // Made, once, even after a reload.
    await pane.getByTestId('process-sheet-make').click();
    await expect(pane.getByText('Le processus est créé et publié.')).toBeVisible({ timeout: 30_000 });
    pane = await openSheet(owner, name, flow(name));
    await expect(pane.getByText('Le processus est créé et publié.')).toBeVisible({ timeout: 30_000 });
    expect(await processes(owner, name)).toHaveLength(1);
    expect(errors).toEqual([]);
  });

  test('Sheet: a member allowed makes it, and no longer once the right is withdrawn', async () => {
    test.setTimeout(180_000);
    const name = `Suivi ${Date.now()}`;
    const sheet = { text: flow(name) };
    await allow([]);
    for (const url of ['/api/missions/process-sheet', '/api/missions/process-sheet/check', '/api/processes/dry-run-preview']) {
      expect((await post(member, url, { sheet })).status(), url).toBe(403);
    }

    await allow([memberId]);
    const pane = await openSheet(member, name, flow(name));
    await pane.getByTestId('process-simulate').click({ timeout: 30_000 });
    await expect(pane.getByTestId('process-simulation-state')).toHaveText('Va jusqu’au bout', { timeout: 30_000 });
    await pane.getByTestId('process-sheet-make').click();
    await expect(pane.getByText('Le processus est créé et publié.')).toBeVisible({ timeout: 30_000 });
    expect(await processes(owner, name)).toHaveLength(1);

    // Open on the screen when the right goes: the server refuses, and says it.
    const other = `Suite ${Date.now()}`;
    const again = await openSheet(member, other, flow(other));
    await expect(again.getByTestId('process-sheet-make')).toBeEnabled({ timeout: 30_000 });
    await allow([]);
    await again.getByTestId('process-sheet-make').click();
    await expect(again.getByText('Vous ne pouvez pas créer de processus dans cet espace.')).toBeVisible({ timeout: 30_000 });
    await member.screenshot({ path: path.join(outputDir, '04-droit-retire.png') });
    expect(await processes(owner, other)).toHaveLength(0);
    expect(errors).toEqual([]);
  });

  test('Sheet: a new Agent is made with it by the owner alone', async () => {
    test.setTimeout(180_000);
    const name = `Relecture ${Date.now()}`;
    const agent = `Relecteur ${Date.now()}`;
    const text = [`[Processus : ${name}]`, `[Agent : Relire la pièce ; agent : ${agent} ; consigne : « Relis la pièce. »]`, '[Fin]'].join('\n');
    const agents = [{ name: agent, role: 'Relecture', instructions: '1. Relis la pièce.' }];

    await allow([memberId]);
    let pane = await openSheet(member, name, text, agents);
    await expect(pane.getByTestId('process-sheet-problems')).toBeVisible({ timeout: 30_000 });
    await expect(pane.getByTestId('process-sheet-new-agent')).toHaveCount(0);
    await expect(pane.getByTestId('process-sheet-make')).toBeDisabled();
    await member.screenshot({ path: path.join(outputDir, '07-agent-membre.png') });
    await allow([]);

    pane = await openSheet(owner, name, text, agents);
    await expect(pane.getByText('Aucune application : il travaille seulement dans Portia.')).toBeVisible({ timeout: 30_000 });
    await expect(pane.getByTestId('process-sheet-problems')).toHaveCount(0);
    await owner.screenshot({ path: path.join(outputDir, '08-agent-proprietaire.png') });
    await pane.getByTestId('process-simulate').click();
    await expect(pane.getByTestId('process-simulation-state')).toHaveText('Va jusqu’au bout', { timeout: 30_000 });
    await pane.getByTestId('process-sheet-make').click();
    await expect(pane.getByText('Le processus est créé et publié.')).toBeVisible({ timeout: 30_000 });
    const mine = JSON.stringify(await (await owner.request.get('/api/missions/owned-agents')).json());
    expect(mine.split(`"name":"${agent}"`).length - 1).toBe(1);
    expect(errors).toEqual([]);
  });

  // No application answers here: the stop is written as the engine writes it, the rest is the real server.
  test('Sheet: a process stopped for a value goes back to its step, then takes the value written', async () => {
    test.setTimeout(180_000);
    const name = `Reprise ${Date.now()}`;
    const who = { type: 'launcher' };
    const drawn = await (await post(owner, '/api/processes', {
      name,
      nodes: [
        { id: 'start', type: 'start', x: 0, y: 0 },
        { id: 'read', type: 'task', label: 'Lire la pièce', config: { who }, x: 0, y: 0 },
        { id: 'write', type: 'task', label: 'Préparer un brouillon', config: { who }, x: 0, y: 0 },
        { id: 'end', type: 'end', x: 0, y: 0 },
      ],
      edges: [{ from: 'start', to: 'read' }, { from: 'read', to: 'write' }, { from: 'write', to: 'end' }],
    })).json();
    const folder = await (await post(owner, '/api/work-folders', { name: `Client ${name}`, type: 'project' })).json();
    expect((await post(owner, `/api/work-folders/${folder.id}/processes`, { process_id: drawn.id })).ok()).toBe(true);
    const run = async () => (await (await owner.request.get(`/api/work-folders/${folder.id}/processes`)).json()).runs[0];
    const doRead = async () => {
      const task = (await run()).steps.read.task_id;
      expect((await send(owner, 'patch', `/api/work-folder-tasks/${task}`, { status: 'done' })).ok()).toBe(true);
      await expect.poll(async () => (await run()).steps.write?.status, { timeout: 30_000 }).toBe('active');
    };
    const stopped = async () => {
      const why = 'Le champ « Référence » est vide : l’étape « Lire la pièce » ne l’a pas donné.';
      const stop = { kind: 'missing', name: 'Référence', from: 'read', step: 'Lire la pièce', redo: ['Lire la pièce'] };
      const steps = [['stop', [(await run()).id, 'write', { reason: 'action_missing', reason_detail: why, stop }]]];
      execFileSync(process.env.PHP_BINARY || 'php', ['-d', 'variables_order=EGPCS', 'scripts/qa-agent-conversation.php'],
        { input: JSON.stringify(steps), encoding: 'utf8' });
      await owner.goto(`/app/chat/${(await run()).conversation_id}`);
      const card = owner.getByTestId('workflow').first();
      await card.getByTestId('workflow-compact-toggle').and(owner.locator('[aria-expanded="false"]')).click({ timeout: 30_000 });
      await expect(card.getByTestId('process-step-blocked')).toContainText(why, { timeout: 30_000 });
      await expect(card.getByText(why).filter({ visible: true })).toHaveCount(1);
      return card;
    };

    await doRead();
    let card = await stopped();
    await owner.screenshot({ path: path.join(outputDir, '09-etape-arretee.png') });
    await card.getByTestId('process-step-resume-from').click();
    await expect(card.getByText('Seront refaites : Lire la pièce.')).toBeVisible();
    await card.getByTestId('process-step-resume-confirm').click();
    await expect.poll(async () => (await run()).steps.read.status, { timeout: 30_000 }).toBe('active');

    await doRead();
    card = await stopped();
    await card.getByTestId('process-step-give').getByRole('textbox').fill('FAC-42');
    await owner.screenshot({ path: path.join(outputDir, '10-valeur-donnee.png') });
    await card.getByTestId('process-step-give').getByRole('button').click();
    await expect.poll(async () => (await run()).steps.write.status, { timeout: 30_000 }).toBe('active');
    expect(JSON.stringify((await run()).answers)).toContain('FAC-42');
    expect(errors).toEqual([]);
  });

  test('Sheet: an application not connected is told, and what stops the trial with it', async () => {
    test.setTimeout(180_000);
    const name = `Courriel ${Date.now()}`;
    const pane = await openSheet(owner, name, [
      `[Processus : ${name}]`,
      '[Action #ecrire : Préparer le courriel ; outil : outlook / OUTLOOK_CREATE_DRAFT ; avec : subject = « Bonjour »]',
      '[Fin]',
    ].join('\n'));
    await expect(pane.getByTestId('process-sheet-action-state')).toContainText('À connecter', { timeout: 30_000 });
    await expect(pane.getByTestId('process-sheet-connect')).toBeVisible();
    await owner.screenshot({ path: path.join(outputDir, '05-a-connecter.png') });
    await pane.getByTestId('process-simulate').click();
    await expect(pane.getByTestId('process-simulation-state')).toHaveText('S’arrête', { timeout: 30_000 });
    await expect(pane.getByText('Connectez d’abord « outlook »').first()).toBeVisible();
    await expect(pane.getByTestId('process-simulation-end')).toHaveCount(0);
    await owner.screenshot({ path: path.join(outputDir, '06-simulation-arret.png') });
    expect(errors).toEqual([]);
  });
});
