import { readFile } from 'node:fs/promises';
import path from 'node:path';

import { beforeAll, describe, expect, it } from 'vitest';

const repositoryRoot = path.resolve(import.meta.dirname, '../..');

describe('editor chat parity with the main chat', () => {
    let chatTemplate;
    let editorTemplate;
    let editorComposer;
    let chatScript;

    beforeAll(async () => {
        [chatTemplate, editorTemplate, editorComposer, chatScript] = await Promise.all([
            readFile(path.join(repositoryRoot, 'resources/views/templates/app/chat.twig'), 'utf8'),
            readFile(path.join(repositoryRoot, 'resources/views/templates/app/editor.twig'), 'utf8'),
            readFile(path.join(repositoryRoot, 'resources/views/snippets/chat/editor-composer.twig'), 'utf8'),
            readFile(path.join(repositoryRoot, 'resources/assets/js/app/chat.js'), 'utf8'),
        ]);
    });

    it('uses the same reasoning control and translated effort labels', () => {
        const sharedControl = '{% include "snippets/chat/reasoning-control.twig" %}';

        expect(chatTemplate).toContain(sharedControl);
        expect(editorComposer).toContain(sharedControl);
        expect(editorTemplate).toContain("'none': __('Désactivé')");
        expect(editorTemplate).toContain("'max': __('Max')");
    });

    it('keeps the shared composer enhancements in the embedded editor', () => {
        expect(editorComposer).toContain('{% include "snippets/chat/scroll-to-bottom.twig" %}');
        expect(editorComposer).toContain('{% include "snippets/chat/session-limit-banner.twig" %}');
        expect(editorComposer).toContain('{% include "snippets/chat/attachment-stack.twig"');
        expect(editorComposer).toContain('{% include "snippets/chat/unavailable-model.twig" %}');
        expect(editorComposer).toContain('data-testid="editor-chat-composer-glow"');
        expect(editorComposer).toContain('has-[textarea:focus]:shadow-lg');
        expect(editorComposer).toContain(':accept="adapter.file_accept"');
        expect(editorComposer).toContain('addFiles($refs.file.files).finally(');
        expect(editorComposer).toContain('adapter.model.config?.premium');
    });

    it('binds scroll state to the embedded message pane instead of the page shell', () => {
        expect(editorTemplate).toContain('x-ref="messages"');
        expect(chatScript).toContain("this.contentElement = this.$refs.messages || document.getElementById('content');");
    });
});
