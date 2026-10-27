import {
  defineConfig,
  devices,
  type PlaywrightTestConfig,
} from '@playwright/test';

const releaseAuthenticated =
  process.env.AVATAWORK_E2E_RELEASE_AUTHENTICATED === '1';
const storageState = process.env.AVATAWORK_E2E_STORAGE_STATE
  ?? 'test-results/release-authenticated/storage-state.json';
const standardReporters = process.env.CI
  ? [[
    'line',
  ], [
    'junit',
    {
      outputFile: process.env.AVATAWORK_E2E_JUNIT_OUTPUT
        ?? 'test-results/playwright.xml',
    },
  ]]
  : [['list']];
const reporters = releaseAuthenticated
  ? [
    ...standardReporters,
    ['./scripts/no-skipped-playwright-reporter.mjs'],
  ]
  : standardReporters;

const projects: NonNullable<PlaywrightTestConfig['projects']> = [
  {
    name: 'public',
    testIgnore: [
      /release-public\.spec\.ts/,
      /release-authenticated\.setup\.ts/,
      /release-authenticated\.spec\.ts/,
      /missions-authenticated\.spec\.ts/,
      /routines-authenticated\.spec\.ts/,
      /workspace-positions\.spec\.ts/,
      /teams\.spec\.ts/,
      /task-assignee\.spec\.ts/,
      /alert-recipients\.spec\.ts/,
      /team-tracking\.spec\.ts/,
      /processes\.spec\.ts/,
      /watch-every-change\.spec\.ts/,
      /alert-positions\.spec\.ts/,
      /monthly-routines\.spec\.ts/,
      /routine-triggers\.spec\.ts/,
      /ax-brain-settings\.spec\.ts/,
      /ax-brain-tree\.spec\.ts/,
      /ax-brain-live-files\.spec\.ts/,
      /ax-brain-filing\.spec\.ts/,
      /editor-authenticated\.spec\.ts/,
      /agent-assistant-chat\.spec\.ts/,
      /mobile-authenticated\.spec\.ts/,
    ],
    use: { ...devices['Desktop Chrome'] },
  },
];

if (releaseAuthenticated) {
  projects.push(
    {
      name: 'release-public',
      testMatch: /release-public\.spec\.ts/,
      use: { ...devices['Desktop Chrome'] },
    },
    {
      name: 'release-authenticated-setup',
      testMatch: /release-authenticated\.setup\.ts/,
      use: { ...devices['Desktop Chrome'] },
    },
    {
      name: 'release-authenticated',
      // The screenshot pass only means something on a showcase bench, and a
      // skipped test fails the release reporter, so it joins only then.
      testMatch: process.env.AVATAWORK_E2E_SHOWCASE === '1'
        ? /(?:(?:release|missions|routines|editor)-authenticated|agent-assistant-chat|workspace-positions|teams|ax-brain-settings|ax-brain-tree|ax-brain-live-files|ax-brain-filing|task-assignee|alert-recipients|team-tracking|monthly-routines|routine-triggers|processes|watch-every-change|alert-positions|fusion-v5-screens|connectors-screens|v51-screens|studio-batch|share-members)\.spec\.ts/
        : /(?:(?:release|missions|routines|editor)-authenticated|agent-assistant-chat|workspace-positions|teams|ax-brain-settings|ax-brain-tree|ax-brain-live-files|ax-brain-filing|task-assignee|alert-recipients|team-tracking|monthly-routines|routine-triggers|processes|watch-every-change|alert-positions)\.spec\.ts/,
      dependencies: ['release-authenticated-setup'],
      use: {
        ...devices['Desktop Chrome'],
        storageState,
      },
    },
    {
      // Ce qu'un navigateur large ne montre pas : la barre latérale du suivi
      // disparaît sous `xl`, et une commande hors de l'écran ne se voit qu'ici.
      name: 'release-authenticated-mobile',
      testMatch: /mobile-authenticated\.spec\.ts/,
      dependencies: ['release-authenticated-setup'],
      use: {
        ...devices['Pixel 7'],
        storageState,
      },
    },
  );
}

export default defineConfig({
  testDir: './tests/e2e',
  outputDir: 'test-results/playwright',
  timeout: releaseAuthenticated ? 120_000 : 30_000,
  fullyParallel: false,
  forbidOnly: Boolean(process.env.CI),
  // The release suite shares one workspace holding a single credit, and its
  // tests are ordered to spend it exactly — that is how the refusals at the
  // cap are exercised. A retry spends the budget a second time and starves
  // whatever runs next, so this suite has to be deterministic or nothing.
  retries: releaseAuthenticated ? 0 : (process.env.CI ? 1 : 0),
  workers: releaseAuthenticated ? 1 : undefined,
  reporter: reporters,
  use: {
    baseURL: process.env.AVATAWORK_E2E_BASE_URL
      ?? 'http://avatawork.localhost',
    trace: 'retain-on-failure',
  },
  projects,
});
