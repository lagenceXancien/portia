import { readFile } from 'node:fs/promises';
import path from 'node:path';

import { beforeAll, describe, expect, it } from 'vitest';

const repositoryRoot = path.resolve(import.meta.dirname, '../..');

describe('chat reasoning budget slider layout', () => {
    let chatTemplate;
	let reasoningTemplate;
    let inputStyles;
    let menuStyles;

    beforeAll(async () => {
        [chatTemplate, reasoningTemplate, inputStyles, menuStyles] = await Promise.all([
            readFile(path.join(repositoryRoot, 'resources/views/templates/app/chat.twig'), 'utf8'),
			readFile(path.join(repositoryRoot, 'resources/views/snippets/chat/reasoning-control.twig'), 'utf8'),
            readFile(path.join(repositoryRoot, 'resources/assets/css/input.css'), 'utf8'),
            readFile(path.join(repositoryRoot, 'resources/assets/css/menu.css'), 'utf8'),
        ]);
    });

    it('opens the reasoning menu toward the left edge of its trigger', () => {
        expect(chatTemplate).toContain('{% include "snippets/chat/reasoning-control.twig" %}');
        expect(reasoningTemplate).toContain('reasoning-effort-menu menu menu-tr');
        expect(reasoningTemplate).not.toContain('reasoning-effort-menu menu menu-tl');
        expect(menuStyles).toContain('inset-inline-end: 0');
        expect(menuStyles).toContain('calc(100dvw - 2rem)');
        expect(menuStyles).not.toContain('inset-inline-end: -3rem');
    });

    it('lets the native range own pointer drags from the active thumb', () => {
        expect(inputStyles).toMatch(/\.reasoning-effort-stop\.is-active\s*{\s*pointer-events: none;/);
        expect(inputStyles).toMatch(/\.reasoning-effort-input[\s\S]*cursor: ew-resize;/);
        expect(inputStyles).toMatch(/\.reasoning-effort-input[\s\S]*touch-action: none;/);
        expect(reasoningTemplate).toContain('data-testid="chat-reasoning-range"');
        expect(reasoningTemplate).toContain('@input="setReasoningEffortIndex($event.target.value)"');
    });
});
