'use strict';

const { spawnSync } = require('node:child_process');

if (!process.env.AVATAWORK_E2E_JWT) {
    console.error('AVATAWORK_E2E_JWT is required for authenticated Chat/Assistants E2E tests.');
    process.exit(1);
}

const executable = process.execPath;
const playwrightCli = require.resolve('@playwright/test/cli');
const result = spawnSync(
    executable,
    [playwrightCli, 'test', 'tests/e2e/chat-assistant.spec.ts'],
    {
        stdio: 'inherit',
        env: {
            ...process.env,
            AVATAWORK_E2E_REQUIRE_AUTH: '1',
        },
    }
);

if (result.error) {
    console.error(result.error.message);
}

process.exit(result.status ?? 1);
