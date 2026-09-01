import { readFile } from 'node:fs/promises';
import path from 'node:path';

import { beforeAll, describe, expect, it } from 'vitest';

const repositoryRoot = path.resolve(import.meta.dirname, '../..');

describe('document editor history controls', () => {
    let editorTemplate;
    let editorScript;

    beforeAll(async () => {
        [editorTemplate, editorScript] = await Promise.all([
            readFile(path.join(repositoryRoot, 'resources/views/templates/app/editor.twig'), 'utf8'),
            readFile(path.join(repositoryRoot, 'resources/assets/js/app/editor.js'), 'utf8'),
        ]);
    });

    it('renders undo and redo controls for desktop and mobile layouts', () => {
        expect(editorTemplate.match(/class="avata-editor-history-actions(?: md:hidden)?"/g)).toHaveLength(2);
        expect(editorTemplate.match(/@click="undo\(\)" :disabled="!canUndo"/g)).toHaveLength(2);
        expect(editorTemplate.match(/@click="redo\(\)" :disabled="!canRedo"/g)).toHaveLength(2);
        expect(editorTemplate).toContain('ti-arrow-back-up');
        expect(editorTemplate).toContain('ti-arrow-forward-up');
    });

    it('routes toolbar actions through the same history step used by keyboard shortcuts', () => {
        expect(editorScript).toContain("undo() {\n            return this.stepEditorHistory('undo');");
        expect(editorScript).toContain("redo() {\n            return this.stepEditorHistory('redo');");
        expect(editorScript).toContain("this.stepEditorHistory(direction);");
    });
});
