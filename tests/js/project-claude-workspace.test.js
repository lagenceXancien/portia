// @vitest-environment jsdom

import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { describe, expect, it, vi } from 'vitest';

vi.mock('../../resources/assets/js/app/api', () => ({ default: { get: vi.fn(), post: vi.fn(), patch: vi.fn(), delete: vi.fn() } }));
vi.mock('../../resources/assets/js/base/toast', () => ({ toast: { success: vi.fn(), error: vi.fn(), show: vi.fn() } }));
vi.mock('../../resources/assets/js/base/confirm', () => ({ confirmWindow: vi.fn() }));
vi.mock('../../resources/assets/js/base/translate', () => ({
  __: (text) => text,
  p__: (_ctx, text) => text,
}));

import { projectPage } from '../../resources/assets/js/app/project-page.js';

const readView = (rel) => readFileSync(resolve(process.cwd(), 'resources/views', rel), 'utf8');

describe('Claude-like Project / Folder workspace', () => {
  it('separates visual media thumbnails from compact horizontal document cards in projectPage', () => {
    const page = {
      ...projectPage(),
      folder: { id: 'f-1', type: 'project', name: 'Savonnerie Lagune', access: { capabilities: { edit: true } } },
      filedItems: [
        { id: 'doc-1', object: 'editor_document', title: 'Brief Savonnerie Lagune', updated_at: 300 },
        { id: 'img-1', object: 'image', title: 'Visuel flacon', output_file: { url: 'https://cdn.test/1.png' }, updated_at: 250 },
        { id: 'vid-1', object: 'video', title: 'Teaser 15s', output_file: { url: 'https://cdn.test/1.mp4' }, updated_at: 200 },
        { id: 'snd-1', object: 'speech', title: 'Voix off', updated_at: 150 },
        { id: 'conv-1', object: 'conversation', title: 'Lancement', message_count: 3, updated_at: 100 },
      ],
      visualStudioProjects: [],
      links: [],
    };

    expect(page.creationCount()).toBe(4);
    expect(page.visualCreationCards().map((c) => c.id)).toEqual(['img-1', 'vid-1']);
    expect(page.documentCreationCards().map((c) => c.id)).toEqual(['doc-1', 'snd-1']);
    expect(page.conversationCards().map((c) => c.id)).toEqual(['conv-1']);

    page.childCounts = { 'sub-1': 0, 'sub-2': 3 };
    expect(page.childMeta({ id: 'sub-1' })).toBe('No creation yet');
    expect(page.childMeta({ id: 'sub-2' })).toBe('3 creations');

    expect(page.cardDisplayTitle({ title: 'devis-savonnerie.md' })).toBe('devis-savonnerie');
    expect(page.cardTag({ title: 'devis-savonnerie.md', kind: 'text' })).toBe('MD');
    expect(page.cardDisplayTitle({ title: 'Brief Savonnerie' })).toBe('Brief Savonnerie');
    expect(page.cardTag({ title: 'Brief Savonnerie', kind: 'text' })).toBe('Text');
  });

  it('uses a 2-column Claude workspace with top-bar breadcrumb, always-on inline composer, compact doc cards and sticky context rail', () => {
    const folderTpl = readView('templates/app/work-folder.twig');
    const pathTpl = readView('snippets/head/work-folder-path.twig');
    const headerTpl = readView('snippets/project/header.twig');
    const tabsTpl = readView('snippets/project/tabs.twig');
    const allTpl = readView('snippets/project/all.twig');
    const railTpl = readView('snippets/project/context-rail.twig');

    // Top-bar breadcrumb + inline menu, 2-column workspace + sticky right rail.
    expect(folderTpl).toContain("before: '/snippets/head/work-folder-path.twig'");
    expect(folderTpl).toContain('menu_button: true');
    expect(folderTpl).toContain('snippets/project/context-rail.twig');
    expect(pathTpl).toContain('data-testid="project-head-path"');

    // Editorial serif H1 + calm underline tabs (no loud red tab-count pill).
    expect(headerTpl).toContain('heading-editorial');
    expect(headerTpl).toContain('snippets/project/active-work.twig');
    expect(tabsTpl).not.toContain('tab-count');

    // Always-on inline composer in all.twig (not gated inside empty.twig) + compact horizontal document cards.
    expect(allTpl).toContain('data-testid="project-composer"');
    expect(allTpl).toContain('chat_hide_folder_line: true');
    expect(allTpl).toContain('visualCreationCards()');
    expect(allTpl).toContain('documentCreationCards()');
    expect(allTpl).not.toContain('creation-cover.twig');

    // Sticky context rail covers Instructions, Context, Memory, Style, To do, and visibility footer.
    expect(railTpl).toContain('data-testid="project-context-rail"');
    expect(railTpl).toContain('data-testid="project-rail-instructions"');
    expect(railTpl).toContain('data-testid="project-rail-context"');
    expect(railTpl).toContain('data-testid="project-rail-memory"');
    expect(railTpl).toContain('data-testid="project-rail-style"');
    expect(railTpl).toContain('data-testid="project-rail-todo"');
    expect(railTpl).toContain('data-testid="project-rail-access"');

    // Composer popovers (+ menu, model, effort) adaptively flip downwards when near top of viewport.
    const composerTpl = readView('snippets/chat/composer.twig');
    expect(composerTpl).toContain('placeMenu(');
    expect(composerTpl).toContain("menuDown ? 'menu-bl' : 'menu-tl'");
    expect(composerTpl).toContain("menuDown ? '' : 'menu-tr'");
  });
});
