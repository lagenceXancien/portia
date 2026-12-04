import { expect, test, type Page } from '@playwright/test';

const api = async (page: Page, baseURL: string | undefined, method: 'post' | 'put' | 'patch', url: string, data: object) => {
  const csrf = decodeURIComponent((await page.context().cookies()).find(c => c.name === 'csrf')?.value ?? '');
  const response = await page.request[method](url, { headers: { Origin: baseURL ?? '', 'X-CSRF-Token': csrf }, data });
  expect(response.ok(), await response.text()).toBe(true);
  return response.json();
};

// Trou n°8 : une tâche a un responsable, qui voit le dossier ; « Mes tâches » réunit les siennes.
test('The owner gives a task to a member who sees the folder, then finds their own in My tasks', async ({ page, baseURL }) => {
  const errors: string[] = [];
  page.on('pageerror', (error) => errors.push(error.message));

  await page.goto('/app/work-folders');
  await api(page, baseURL, 'put', '/api/account', { language: 'fr-FR' });
  const stamp = Date.now();
  const client = await api(page, baseURL, 'post', '/api/work-folders', { name: `Client tâches ${stamp}`, type: 'project' });
  const project = await api(page, baseURL, 'post', '/api/work-folders', { name: `Refonte du site ${stamp}`, type: 'project', parent_id: client.id });

  // The member does not see the folder yet: they cannot be chosen.
  const access = await (await page.request.get(`/api/access/work_folder/${project.id}`)).json();
  const member = access.workspace_members.find((m: { name: string }) => m.name === 'member Validation');
  expect(member).toBeTruthy();
  let people = await (await page.request.get(`/api/work-folders/${project.id}/tasks/assignees`)).json();
  expect(people.data.map((p: { id: string }) => p.id)).not.toContain(member.id);

  await api(page, baseURL, 'put', `/api/access/work_folder/${project.id}/members/${member.id}`, { role: 'editor' });
  people = await (await page.request.get(`/api/work-folders/${project.id}/tasks/assignees`)).json();
  expect(people.data.map((p: { id: string }) => p.id)).toContain(member.id);

  // « À faire » (lot 3 of « Projets », 18/11): one line adds the task, its card on the right gives it to the member.
  await page.goto(`/app/work-folders/${project.id}?tab=todo`);
  const created = page.waitForResponse((r) => r.url().endsWith(`/api/work-folders/${project.id}/tasks`) && r.request().method() === 'POST');
  await page.getByTestId('project-task-add').fill('Maquette de la page d’accueil');
  await page.getByTestId('project-task-add').press('Enter');
  const task = await (await created).json();
  const row = page.getByTestId('project-task').filter({ hasText: 'Maquette de la page d’accueil' });
  await row.getByText('Maquette de la page d’accueil').click();
  const pane = page.getByTestId('task-pane');
  const field = pane.locator('div.relative', { hasText: 'Responsable' }).first();
  await field.getByRole('button').first().click();
  const given = page.waitForResponse((r) => r.url().endsWith(`/api/work-folder-tasks/${task.id}`) && r.request().method() === 'PATCH');
  await field.getByRole('menuitemcheckbox', { name: /member Validation/ }).click();
  expect((await (await given).json()).assignees.map((p: { id: string }) => p.id)).toContain(member.id);
  await page.screenshot({ path: 'test-results/task-assignee/1-tache-confiee.png' });
  await page.keyboard.press('Escape');
  await expect(row).toContainText('member Validation');

  // Given back to the owner, with a date: it shows in their « Mes tâches » page, folder named.
  const me = await (await page.request.get('/api/account')).json();
  const mine = await api(page, baseURL, 'patch', `/api/work-folder-tasks/${task.id}`, { assignee_id: me.id, due_at: '2026-12-01' });
  expect(mine.assignee.id).toBe(me.id);

  // Someone who cannot see the folder is refused.
  const csrf = decodeURIComponent((await page.context().cookies()).find(c => c.name === 'csrf')?.value ?? '');
  const refused = await page.request.patch(`/api/work-folder-tasks/${task.id}`, {
    headers: { Origin: baseURL ?? '', 'X-CSRF-Token': csrf },
    data: { assignee_id: '00000000-0000-4000-8000-000000000000' },
  });
  expect(refused.ok()).toBe(false);

  await page.goto('/app/tasks');
  await expect(page.getByRole('heading', { name: 'Mes tâches' })).toBeVisible();
  const line = page.locator('li', { hasText: 'Maquette de la page d’accueil' });
  await expect(line.getByText(`Refonte du site ${stamp}`).first()).toBeVisible();
  await page.screenshot({ path: 'test-results/task-assignee/3-page-mes-taches.png' });
  await page.setViewportSize({ width: 390, height: 844 });
  await page.screenshot({ path: 'test-results/task-assignee/4-telephone.png' });

  // Completed from the page, it leaves the list.
  await line.getByRole('button', { name: 'Terminer' }).click();
  await expect(line).toHaveCount(0);
  expect(errors).toEqual([]);
});
