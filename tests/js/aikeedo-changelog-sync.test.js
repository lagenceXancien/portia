import { readFile } from 'node:fs/promises';
import path from 'node:path';

import { beforeAll, describe, expect, it } from 'vitest';

const repositoryRoot = path.resolve(import.meta.dirname, '../..');

describe('Aikeedo changelog parity', () => {
    let registry;
    let chatTemplate;
	let sessionLimitTemplate;

    beforeAll(async () => {
        [registry, chatTemplate, sessionLimitTemplate] = await Promise.all([
            readFile(path.join(repositoryRoot, 'config/registry/base.json'), 'utf8').then(JSON.parse),
            readFile(path.join(repositoryRoot, 'resources/views/templates/app/chat.twig'), 'utf8'),
			readFile(path.join(repositoryRoot, 'resources/views/snippets/chat/session-limit-banner.twig'), 'utf8'),
        ]);
    });

    it('exposes the unified Seedream 5.0 Lite image model', () => {
        const falai = registry.directory.find(service => service.key === 'falai');
        const matches = falai.models.filter(model => model.key === 'fal-ai/bytedance/seedream/v5/lite');

        expect(matches).toHaveLength(1);
        expect(matches[0]).toMatchObject({
            name: 'Seedream 5.0 Lite',
            attributes: { turbo: true },
            config: {
                endpoint: '/fal-ai/bytedance/seedream/v5/lite/text-to-image',
                images: {
                    endpoint: '/fal-ai/bytedance/seedream/v5/lite/edit',
                    limit: 10,
                },
            },
        });
    });

    it('does not advertise the removed Grok Imagine Image Pro model', () => {
        const xai = registry.directory.find(service => service.key === 'xai');

        expect(xai.models.some(model => model.key === 'grok-imagine-image-pro')).toBe(false);
        expect(xai.models.some(model => model.key === 'grok-imagine-image')).toBe(true);
    });

    it('renders the session limit and reset notice above the chat composer', () => {
        expect(chatTemplate).toContain('{% include "snippets/chat/session-limit-banner.twig" %}');
        expect(sessionLimitTemplate).toContain("option.billing.usage_mode|default('unpaced') == 'session'");
        expect(sessionLimitTemplate).toContain('data-testid="chat-session-limit-banner"');
        expect(sessionLimitTemplate).toContain('$store.workspace.usage_session.used_percent >= 100');
        expect(sessionLimitTemplate).toContain('$store.workspace.usage_session.resets_at');
        expect(sessionLimitTemplate).toContain("modal.open('usage-credits')");
    });
});
