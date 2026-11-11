import { expect, test } from '@playwright/test';

/**
 * The studios' MCP endpoint, as an MCP client such as Claude Code reaches it: a personal API key in
 * `X-Api-Key`, no browser session. No creation is made here: the bench has no image provider.
 */
test.describe('studio mcp', () => {
    test.skip(process.env.AVATAWORK_E2E_SHOWCASE !== '1', 'showcase bench only');

    test('a key opens the endpoint, lists its tools and the models', async ({ page, playwright, baseURL }) => {
        await page.goto('/app', { waitUntil: 'domcontentloaded' });
        const csrf = decodeURIComponent((await page.context().cookies()).find(c => c.name === 'csrf')?.value ?? '');
        const created = await page.request.post('/api/account/rest-api-keys', { headers: { Origin: baseURL ?? '', 'X-CSRF-Token': csrf } });
        expect(created.status(), await created.text()).toBe(200);
        const key = (await created.json()).api_key as string;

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
            .toEqual(['list_models', 'create_image', 'create_video', 'get_creation']);

        const models = await rpc('tools/call', { name: 'list_models', arguments: { type: 'image' } });
        expect(models.isError, models.content[0].text).toBe(false);
        expect(JSON.parse(models.content[0].text).map((model: { model: string }) => model.model)).toContain('fal-ai/nano-banana-pro');

        // The studio's own refusal comes back as a tool error, not as a broken call.
        const missing = await rpc('tools/call', { name: 'get_creation', arguments: { id: '01a0d4e9-fa3b-7000-8000-000000000000' } });
        expect(missing.isError).toBe(true);
    });
});
