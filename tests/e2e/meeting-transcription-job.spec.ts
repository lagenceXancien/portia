import { expect, test, type APIRequestContext, type Browser } from '@playwright/test';

// Réunions en arrière-plan (04/12) : l'envoi répond tout de suite (202) et la
// page redemande le travail jusqu'à sa fin. Un faux audio suit tout le chemin
// sans rien coûter : il revient en erreur par la question, pas par l'envoi.
const email = process.env.AVATAWORK_E2E_EMAIL ?? '';
const password = process.env.AVATAWORK_E2E_PASSWORD ?? '';
const origin = process.env.AVATAWORK_E2E_BASE_URL ?? '';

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

test('A meeting is received at once and its outcome is asked for', async ({ browser, baseURL }) => {
  test.skip(!email || !password, 'The bench credentials were not generated.');

  const owner = await signIn(browser, baseURL, email);
  const sent = await owner.request.post('/api/ai/transcriptions', {
    headers: { Origin: origin, 'X-CSRF-Token': await csrf(owner.request) },
    multipart: { file: { name: 'meeting.mp3', mimeType: 'audio/mpeg', buffer: Buffer.from('not a recording') } },
  });
  expect(sent.status(), await sent.text()).toBe(202);
  const job = (await sent.json()).id as string;
  expect(job).toMatch(/^[0-9a-f-]{36}$/);

  // Another user cannot read it.
  const other = await signIn(browser, baseURL, `administrator-${email}`);
  expect((await other.request.get(`/api/ai/transcriptions/jobs/${job}`)).status()).toBe(404);
  await other.close();

  let answer = await owner.request.get(`/api/ai/transcriptions/jobs/${job}`);
  for (let attempt = 0; answer.status() === 202 && attempt < 30; attempt += 1) {
    await new Promise((resolve) => setTimeout(resolve, 1000));
    answer = await owner.request.get(`/api/ai/transcriptions/jobs/${job}`);
  }

  // The fake audio fails the way the upload used to: a 4xx with its message.
  expect([403, 422]).toContain(answer.status());
  expect(String((await answer.json()).message ?? '')).not.toBe('');
  await owner.close();
});

test('The Meetings page waits for the job and shows its outcome', async ({ browser, baseURL }, testInfo) => {
  test.skip(!email || !password, 'The bench credentials were not generated.');

  const owner = await signIn(browser, baseURL, email);
  const page = await owner.newPage();
  await page.goto('/app/transcriber');

  // As a user does: the import area opens the file picker.
  const picker = page.waitForEvent('filechooser');
  await page.getByRole('button', { name: /Drag and drop or import a file here/ }).click();
  await (await picker).setFiles({
    name: 'meeting.mp3',
    mimeType: 'audio/mpeg',
    buffer: Buffer.from('not a recording'),
  });
  // Chosen, the file shows as a waveform in place of the import area.
  await expect(page.getByRole('button', { name: /Drag and drop or import a file here/ })).toHaveCount(0);
  const form = page.locator('form:has(input[name="file"]):visible').first();

  const received = page.waitForResponse((response) =>
    response.url().endsWith('/api/ai/transcriptions') && response.request().method() === 'POST');
  const outcome = page.waitForResponse((response) =>
    response.url().includes('/api/ai/transcriptions/jobs/') && response.status() !== 202);
  await form.locator('button[type="submit"]').click();

  expect((await received).status()).toBe(202);
  const ended = await outcome;
  expect([403, 422]).toContain(ended.status());

  // The page says what went wrong, as it did when the upload waited.
  await expect(page.locator('toast-message')).toContainText(/\S/);
  await page.screenshot({ path: testInfo.outputPath('meeting-transcription-job.png') });
  await owner.close();
});
