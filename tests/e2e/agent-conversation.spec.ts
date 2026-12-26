import { execFileSync } from 'node:child_process';
import { expect, test, type Page } from '@playwright/test';

// December 2026: one talks with an Agent as with a person. No model answers here: this scenario plays the Agent
// (scripts/qa-agent-conversation.php), so what is checked is what the person sees and what the Agent is told.
const email = `conversation-${process.env.AVATAWORK_E2E_EMAIL ?? ''}`;
const password = process.env.AVATAWORK_E2E_PASSWORD ?? '';
const origin = process.env.AVATAWORK_E2E_BASE_URL ?? '';

type Told = { sessions: number; status: string; heard: string[]; results: string[] };

/** What the Agent does, then two rounds of the engine loop. Gives back what the Agent was told so far. */
const play = (...steps: [string, ...unknown[]][]): Told => {
  const output = execFileSync(process.env.PHP_BINARY || 'php', [
    '-d', 'variables_order=EGPCS', 'scripts/qa-agent-conversation.php',
  ], { input: JSON.stringify([...steps, ['work', 2]].map(([step, ...rest]) => [step, rest])), encoding: 'utf8' });

  return JSON.parse(output.trim().split('\n').at(-1) ?? '');
};

const sees = (page: Page, text: string | RegExp) => expect(page.getByText(text).filter({ visible: true }).first())
  .toBeVisible({ timeout: 30_000 });

/** The engine goes round until the Agent has been told this; the page then says it is at it. */
const hears = async (page: Page, words: string) => {
  await expect.poll(() => play().heard.at(-1) ?? '', { timeout: 60_000 }).toContain(words);
  await sees(page, /Portia (réfléchit|travaille)/);
};

/** Written in the composer, and gone from it once the server holds it. */
const say = async (page: Page, text: string) => {
  const composer = page.getByTestId('chat-compose-input');
  await composer.click();
  await page.keyboard.type(text);
  await expect(composer).toHaveJSProperty('value', text);
  await page.getByTestId('chat-compose-submit').click();
  await expect(composer).toHaveJSProperty('value', '', { timeout: 30_000 });
  await sees(page, text);
};

test('One talks with an Agent: answers in words, goes on, pauses, corrects', async ({ browser, baseURL }) => {
  test.skip(!process.env.AVATAWORK_E2E_EMAIL || !password, 'The bench credentials were not generated.');
  test.setTimeout(300_000);
  play(['open', email, 'Portia']);

  // A blank context: the project's stored session would otherwise make the login a cookie request.
  const context = await browser.newContext({ baseURL, storageState: { cookies: [], origins: [] } });
  const signedIn = await context.request.post('/api/auth/basic', {
    headers: { Origin: origin }, data: { email, password, locale: 'fr-FR' },
  });
  expect(signedIn.status()).toBe(200);
  const page = await context.newPage();
  const errors: string[] = [];
  page.on('pageerror', (error) => errors.push(error.message));
  // One PHP server answers here, one request at a time: a live stream would hold it. The page asks again by itself.
  await page.route('**/api/missions/*/events*', (route) => route.abort());

  await page.goto('/app/chat');
  await expect(async () => {
    await page.getByTestId('chat-plus').click();
    await expect(page.getByTestId('chat-agent-toggle')).toBeVisible({ timeout: 3_000 });
  }).toPass({ timeout: 60_000 });
  await page.getByTestId('chat-agent-toggle').click();
  await page.getByTestId('chat-agent-menu').getByText('Portia', { exact: true }).first().click();

  // Its question is answered by writing.
  await say(page, 'Prépare le devis pour Marc.');
  await hears(page, 'Prépare le devis pour Marc.');
  play(['call', [['ask_user', { question: 'Quelle remise faut-il appliquer ?', options: ['Aucune', '5 %'] }]]]);
  await sees(page, 'Quelle remise faut-il appliquer ?');
  await say(page, 'Aucune, et pour jeudi.');
  expect(play().results.at(-1)).toContain('Aucune, et pour jeudi.');
  play(['reply', 'Le devis est prêt, sans remise.']);
  await sees(page, 'Le devis est prêt, sans remise.');

  // Once it has finished, what is written goes on with the same Agent, which has forgotten nothing.
  await say(page, 'Mets plutôt vendredi.');
  await hears(page, 'Mets plutôt vendredi.');
  let told = play();
  expect([told.sessions, told.heard.length]).toEqual([1, 2]);

  // Paused, it goes on with what it is told next.
  await page.getByTestId('chat-pause').click();
  await expect(async () => {
    play();
    await expect(page.getByText('En pause.').filter({ visible: true }).first()).toBeVisible({ timeout: 4_000 });
  }).toPass({ timeout: 40_000 });
  await say(page, 'Ajoute aussi la livraison.');
  told = play();
  expect([told.sessions, told.status]).toEqual([1, 'running']);
  expect(told.heard.at(-1)).toContain('Ajoute aussi la livraison.');

  // An action it asks for is corrected in words: it is not done, and the Agent knows why.
  play(['call', [['write_with_approval_in_portia', {
    what: 'Créer le projet « Ventes 2025 »', method: 'POST', path: '/api/work-folders', body: { title: 'Ventes 2025' },
  }]]]);
  await expect(page.getByTestId('agent-approval-card').filter({ visible: true }).first()).toBeVisible({ timeout: 30_000 });
  await say(page, 'Appelle-le « Ventes de novembre ».');
  told = play();
  expect(told.results.at(-1)).toContain('Cette action n’a pas été faite.');
  expect(told.results.at(-1)).toContain('Appelle-le « Ventes de novembre ».');
  play(['reply', 'C’est noté pour le nom.']);
  await sees(page, 'C’est noté pour le nom.');
  await page.screenshot({ path: 'test-results/agent-conversation.png', fullPage: true });

  // Opened again, the thread reads in the order it was said.
  await page.reload();
  await sees(page, 'C’est noté pour le nom.');
  // The page never leaves a « ? » alone on its line: its space there is a non-breaking one.
  const thread = (await page.locator('.message').allInnerTexts()).join('\n').replaceAll('\u00a0', ' ');
  const places = [
    'Prépare le devis pour Marc.', 'Quelle remise faut-il appliquer ?', 'Aucune, et pour jeudi.',
    'Le devis est prêt, sans remise.', 'Mets plutôt vendredi.', 'Ajoute aussi la livraison.',
    'Appelle-le « Ventes de novembre ».', 'C’est noté pour le nom.',
  ].map((words) => thread.indexOf(words));
  expect(places).not.toContain(-1);
  expect(places).toEqual([...places].sort((one, other) => one - other));

  // The Chat only says that it hands over: nothing starts before a click, and the Agent receives the request itself.
  const request = 'Say: Je confie ce travail à Portia, il commence tout de suite.';
  await page.goto('/app/chat');
  await say(page, request);
  await sees(page, 'Rien n’est encore lancé');
  await page.getByTestId('chat-follow-up-item').filter({ hasText: 'Oui, confiez-le à Portia' }).first().click();
  await hears(page, `</contexte>\n\n${request}`);
  play(['reply', 'Je m’en occupe.']);
  await sees(page, 'Je m’en occupe.');
  expect(errors).toEqual([]);
  await context.close();
});
