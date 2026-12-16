import { mkdir } from 'node:fs/promises';
import path from 'node:path';

import { expect, test } from '@playwright/test';

/**
 * The studios' MCP endpoint and its guide (settings, API keys), learnt by doing: the key is made from
 * the guide, then an MCP client such as Claude Code reaches the endpoint with it (`X-Api-Key`, no browser
 * session) and each step ticks itself on the page. No creation is made here: the bench has no image
 * provider, so the last step stays open.
 */
const outputDir = path.join('test-results', 'studio-mcp');

test.describe('studio mcp', () => {
    test.skip(process.env.AVATAWORK_E2E_SHOWCASE !== '1', 'showcase bench only');

    test('the guide makes the key, and ticks each step the client really does', async ({ page, playwright, baseURL }) => {
        await mkdir(outputDir, { recursive: true });
        const errors: string[] = [];
        page.on('pageerror', error => errors.push(error.message));

        await page.goto('/app/settings/api-keys', { waitUntil: 'domcontentloaded' });
        const guide = page.locator('section', { hasText: 'Create from Claude' });
        await expect(guide.getByText('0 / 4')).toBeVisible({ timeout: 20_000 });
        await page.screenshot({ path: path.join(outputDir, '1-start.png'), fullPage: true });

        // The account's first key was never shown: the guide has a new one made, after the usual warning.
        await guide.getByRole('button', { name: 'Generate my key' }).click();
        await page.getByRole('button', { name: 'Generate new key' }).click();
        const shown = page.locator('modal-element[name="api-modal"] input');
        await expect(shown).toHaveValue(/^[0-9a-f]{64}$/);
        const key = await shown.inputValue();
        await page.getByRole('button', { name: 'I copied the key, close' }).click();

        // The command carries the key just made, and the address of this very site.
        await expect(guide.getByText('1 / 4')).toBeVisible();
        await expect(guide.getByText(`claude mcp add --transport http portia-studios ${baseURL}/api/mcp/studios --header "X-Api-Key: ${key}"`)).toBeVisible();
        await page.screenshot({ path: path.join(outputDir, '2-command.png'), fullPage: true });

        // Clients of their own, without the session's cookies (the runner would hand them over): only the key speaks.
        const blank = { baseURL, storageState: { cookies: [], origins: [] } };
        const anonymous = await playwright.request.newContext(blank);
        const client = await playwright.request.newContext({ ...blank, extraHTTPHeaders: { 'X-Api-Key': key } });
        const rpc = async (method: string, params: object = {}) => {
            const response = await client.post('/api/mcp/studios', { data: { jsonrpc: '2.0', id: 1, method, params } });
            expect(response.status(), await response.text()).toBe(200);
            return (await response.json()).result;
        };

        expect((await anonymous.post('/api/mcp/studios', { data: { jsonrpc: '2.0', id: 1, method: 'initialize' } })).status()).toBe(401);
        expect((await client.get('/api/mcp/studios')).status()).toBe(405);
        expect((await client.post('/api/mcp/studios', { data: { jsonrpc: '2.0', method: 'notifications/initialized' } })).status()).toBe(202);

        expect((await rpc('initialize')).serverInfo.name).toBe('Portia Studios');
        expect((await rpc('tools/list')).tools.map((tool: { name: string }) => tool.name))
            .toEqual(['list_models', 'create_image', 'create_video', 'list_creations', 'upload_file', 'find_data', 'read_data', 'get_creation']);
        await expect(guide.getByText('2 / 4')).toBeVisible({ timeout: 15_000 });
        await page.screenshot({ path: path.join(outputDir, '3-connected.png'), fullPage: true });

        const models = await rpc('tools/call', { name: 'list_models', arguments: { type: 'image' } });
        expect(models.isError, models.content[0].text).toBe(false);
        expect(JSON.parse(models.content[0].text).map((model: { model: string }) => model.model)).toContain('fal-ai/nano-banana-pro');
        await expect(guide.getByText('3 / 4')).toBeVisible({ timeout: 15_000 });
        await expect(guide.getByText('Waiting for your first creation…')).toBeVisible();
        await page.screenshot({ path: path.join(outputDir, '4-listed.png'), fullPage: true });

        // The studio's own refusal comes back as a tool error, not as a broken call.
        const missing = await rpc('tools/call', { name: 'get_creation', arguments: { id: '01a0d4e9-fa3b-7000-8000-000000000000' } });
        expect(missing.isError).toBe(true);

        // A local file reaches the library with the address upload_file gives: no key, no session, only that ticket.
        const upload = JSON.parse((await rpc('tools/call', { name: 'upload_file', arguments: {} })).content[0].text);
        const address = upload.command.match(/"(https?:\/\/[^"]+\/api\/mcp\/upload\/[^"]+)"/)?.[1] as string;
        expect(address, upload.command).toBeTruthy();
        const ticketPath = new URL(address).pathname;
        const file = {
            name: 'reference.png',
            mimeType: 'image/png',
            buffer: Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8DwHwAFBQIAX8jx0gAAAABJRU5ErkJggg==', 'base64'),
        };
        const uploaded = await anonymous.post(ticketPath, { multipart: { file } });
        expect(uploaded.status(), await uploaded.text()).toBe(201);
        const reference = await uploaded.json();
        expect(reference.type).toBe('image');
        expect((await anonymous.post(ticketPath.slice(0, -1) + (ticketPath.endsWith('a') ? 'b' : 'a'), { multipart: { file } })).status()).toBe(401);

        // Claude finds it again in the library, by its name.
        const library = await rpc('tools/call', { name: 'list_creations', arguments: { type: 'image', query: 'reference' } });
        expect(library.isError, library.content[0].text).toBe(false);
        expect(JSON.parse(library.content[0].text).map((item: { id: string }) => item.id)).toContain(reference.id);

        // The rest of Portia can be read, with the account's rights, and only read.
        const found = JSON.parse((await rpc('tools/call', { name: 'find_data', arguments: { query: 'work folders' } })).content[0].text);
        expect(found.map((entry: { path: string }) => entry.path)).toContain('/api/work-folders');
        const folders = await rpc('tools/call', { name: 'read_data', arguments: { path: '/api/work-folders', query: { limit: 5 } } });
        expect(folders.isError, folders.content[0].text).toBe(false);
        expect(JSON.parse(folders.content[0].text)).toBeTruthy();
        expect((await rpc('tools/call', { name: 'read_data', arguments: { path: '/admin/api/users' } })).isError).toBe(true);
        expect((await rpc('tools/call', { name: 'read_data', arguments: { path: '/api/nothing-here' } })).isError).toBe(true);

        // Back later, the key is masked: the steps done stay ticked, nothing asks to start again.
        await page.reload({ waitUntil: 'domcontentloaded' });
        await expect(guide.getByText('3 / 4')).toBeVisible({ timeout: 20_000 });
        expect(errors).toEqual([]);
    });
});
