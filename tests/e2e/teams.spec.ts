import { expect, test, type Page } from '@playwright/test';

const setLanguage = async (page: Page, baseURL: string | undefined, language: string) => {
  const csrf = decodeURIComponent((await page.context().cookies()).find(c => c.name === 'csrf')?.value ?? '');
  const response = await page.request.put('/api/account', {
    headers: { Origin: baseURL ?? '', 'X-CSRF-Token': csrf },
    data: { language },
  });
  expect(response.ok()).toBe(true);
};

// Trou n°7, on « Projets » (lot 4, 18/11): a team and its projects; a team is seen by its members only.
test('The owner creates a team, files a project in it and moves another one there', async ({ page, baseURL }) => {
  const errors: string[] = [];
  page.on('pageerror', (error) => errors.push(error.message));
  await page.goto('/app/work-folders');
  await setLanguage(page, baseURL, 'fr-FR');
  const stamp = Date.now();
  const teamName = `Équipe Nord ${stamp}`;
  // A first project, so the page shows its list and not the welcome of an empty workspace (run alone).
  const csrfStart = decodeURIComponent((await page.context().cookies()).find(c => c.name === 'csrf')?.value ?? '');
  expect((await page.request.post('/api/work-folders', {
    headers: { Origin: baseURL ?? '', 'X-CSRF-Token': csrfStart },
    data: { name: `Départ ${stamp}`, type: 'project' },
  })).ok()).toBe(true);
  await page.reload();

  // « Nouvelle équipe »: a name; its people are managed right after.
  await page.getByRole('button', { name: 'Nouvelle équipe' }).first().click();
  const teamForm = page.getByTestId('new-team-modal');
  await teamForm.locator('#new-team-name').fill(teamName);
  const madeTeam = page.waitForResponse((r) => r.url().endsWith('/api/work-folders') && r.request().method() === 'POST');
  await teamForm.getByTestId('new-team-create').click();
  const team = await (await madeTeam).json();
  expect(team.type).toBe('team');
  await expect(page.getByTestId('manage-team-modal')).toBeVisible();
  await page.screenshot({ path: 'test-results/teams/1-equipe-creee.png' });
  await page.keyboard.press('Escape');

  // A project made straight into the team, from « Nouveau projet » → « Pour ».
  const create = async (name: string, forTeam: boolean) => {
    await page.goto('/app/work-folders');
    await page.getByRole('button', { name: 'Nouveau projet' }).first().click();
    const form = page.getByTestId('new-project-modal');
    await form.locator('#new-project-name').fill(name);
    if (forTeam) {
      await form.getByRole('radio', { name: teamName }).click();
      await expect(form.getByText(`Vu et modifié par tous les membres de « ${teamName} ».`)).toBeVisible();
    }
    // No AI on the bench: the project is made without its preparation.
    const prepare = form.getByTestId('new-project-prepare').locator('input');
    if (await prepare.count() && await prepare.isChecked()) {
      await form.getByTestId('new-project-prepare').click();
    }
    await form.getByTestId('new-project-create').click();
    await page.waitForURL(/\/app\/work-folders\/[0-9a-f-]{36}/);
    const id = page.url().match(/[0-9a-f-]{36}/)![0];
    return (await page.request.get(`/api/work-folders/${id}`)).json();
  };
  const acme = await create(`Acme ${stamp}`, true);
  expect(acme.parent?.id).toBe(team.id);

  // An existing project moved into the team, from its card's menu.
  const beta = await create(`Beta ${stamp}`, false);
  expect(beta.parent?.id ?? null).toBeNull();
  await page.goto('/app/work-folders');
  const card = page.locator('li', { has: page.locator(`a[href$="/app/work-folders/${beta.id}"]`) }).first();
  await card.hover();
  await card.getByRole('button', { name: 'Actions du projet' }).click();
  await card.getByRole('button', { name: 'Déplacer…' }).click();
  const destination = page.locator('#work-folder-move-destination');
  // A project goes to Moi or a team, never into another project.
  await expect(destination).toBeEnabled({ timeout: 30_000 });
  await expect(destination.locator('option', { hasText: teamName })).toHaveCount(1);
  await expect(destination.locator('option', { hasText: `Acme ${stamp}` })).toHaveCount(0);
  await destination.selectOption({ label: teamName }, { force: true });
  const moved = page.waitForResponse((r) => r.url().endsWith(`/api/access/work_folder/${beta.id}/move`));
  await page.getByRole('button', { name: 'Déplacer', exact: true }).click();
  expect((await moved).ok()).toBe(true);
  expect((await (await page.request.get(`/api/work-folders/${beta.id}`)).json()).parent?.id).toBe(team.id);

  // The team's tab shows its two projects (a tab per team since 09/12; one « Équipes » tab past four teams).
  await page.goto('/app/work-folders');
  const tabs = page.getByTestId('projects-tabs');
  const direct = tabs.getByRole('tab', { name: teamName });
  // The team tabs come once the teams are read.
  await expect(direct.or(tabs.getByTestId('projects-tab-teams'))).toBeVisible({ timeout: 30_000 });
  if (await direct.count()) {
    await direct.click();
  } else {
    await tabs.getByTestId('projects-tab-teams').click();
    await page.getByRole('button', { name: teamName }).click();
  }
  await expect(page.getByTestId('team-section')).toBeVisible();
  const list = page.getByRole('list', { name: 'Projets' });
  await expect(list.getByText(`Acme ${stamp}`).first()).toBeVisible();
  await expect(list.getByText(`Beta ${stamp}`).first()).toBeVisible();
  await page.screenshot({ path: 'test-results/teams/2-section-equipe.png' });

  // A team stays at the top: the server refuses one inside a project.
  const csrf = decodeURIComponent((await page.context().cookies()).find(c => c.name === 'csrf')?.value ?? '');
  const refused = await page.request.post('/api/work-folders', {
    headers: { Origin: baseURL ?? '', 'X-CSRF-Token': csrf },
    data: { name: 'Nested team', type: 'team', parent_id: acme.id },
  });
  expect(refused.ok()).toBe(false);
  expect(errors).toEqual([]);
});
