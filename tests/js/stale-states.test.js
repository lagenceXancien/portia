import { describe, expect, it } from 'vitest';
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';

const read = (path) => readFileSync(resolve(__dirname, '../../resources', path), 'utf8');

// 20/12: the sidebar and the Work pane kept an old state until the page was reloaded.
describe('counts and lists follow what just changed', () => {
    it('an Agent whose state changes tells the page', () => {
        expect(read('assets/js/app/agent-thread.js')).toContain("new CustomEvent('task-changed', { detail: { mission: id } })");
    });

    it('the Work pane reloads on that signal, once it has loaded', () => {
        expect(read('views/snippets/chat/side-panel.twig')).toContain('@task-changed.window="loaded && load()"');
    });

    it('a project deleted or restored refreshes the recent projects and the count', () => {
        const list = read('assets/js/app/projects-list.js');
        expect(list).toContain("['work-folders-changed', 'task-changed']");
        expect(list.match(/foldersChanged\(\)/g).length).toBe(3);
        expect(read('assets/js/app/palette.js')).toContain("window.addEventListener('work-folders-changed', () => this.load())");
    });
});
