import { expect, it, vi } from 'vitest';

const { stores, open } = vi.hoisted(() => ({ stores: {}, open: vi.fn() }));
vi.mock('alpinejs', () => ({ default: { store: (name, value) => { stores[name] = value; }, data: vi.fn() } }));
vi.mock('../../resources/assets/js/base/translate.js', () => ({ __: text => text }));
vi.mock('../../resources/assets/js/base/toast.js', () => ({ toast: { error: vi.fn(), success: vi.fn() } }));
vi.mock('../../resources/assets/js/base/sidebar.js', () => ({ default: { hasPane: () => true, open } }));
vi.mock('../../resources/assets/js/app/markdown.js', () => ({ markdownToHtml: text => text }));

import { canvasView } from '../../resources/assets/js/app/canvas.js';

it('previews an Agent image in the chat right panel without creating a document', () => {
    vi.stubGlobal('document', { documentElement: { dataset: {} } });
    canvasView();
    const canvas = stores.canvas;
    canvas.openMedia({ kind: 'image', name: 'plan.png', url: 'https://cdn.example.test/plan.png' });
    expect(canvas.artifact).toMatchObject({ title: 'plan.png', format: 'image', media: { kind: 'image', url: 'https://cdn.example.test/plan.png' } });
    expect(canvas.artifact.id).toBeUndefined();
    expect(open).toHaveBeenCalledWith('canvas');
    vi.unstubAllGlobals();
});

it('shows the light copy of a rendered film, and downloads the original', () => {
    vi.stubGlobal('document', { documentElement: { dataset: {} } });
    canvasView();
    const canvas = stores.canvas;
    const film = { kind: 'video', name: 'film.mp4', url: 'https://cdn.example.test/film.mp4', previewUrl: 'https://cdn.example.test/film-light.mp4' };
    canvas.openMedia(film);
    expect(canvas.artifact.media).toMatchObject({ url: film.previewUrl, download: film.url });
    canvas.openMedia({ ...film, downloadUrl: '/api/library/videos/v/files/f/content' });
    expect(canvas.artifact.media).toMatchObject({ url: film.previewUrl, download: '/api/library/videos/v/files/f/content' });
    vi.unstubAllGlobals();
});

it('opens an Agent report / Library document directly inside the right Canvas Artifact pane', async () => {
    vi.stubGlobal('document', { documentElement: { dataset: {} } });
    const get = vi.fn().mockResolvedValue({
        data: {
            id: '01a27927-493d-70e1-b7bc-db569183e6bb',
            title: 'Lecteur de brief',
            content: '## 1. Résumé\nBrief Maison Solène analysé.',
        },
    });
    vi.stubGlobal('api', { get });
    open.mockClear();

    canvasView();
    const canvas = stores.canvas;
    const ok = await canvas.openDocument('01a27927-493d-70e1-b7bc-db569183e6bb', 'Lecteur de brief');

    expect(ok).toBe(true);
    expect(get).toHaveBeenCalledWith('/library/documents/01a27927-493d-70e1-b7bc-db569183e6bb', {}, { errorHandler: false });
    expect(canvas.artifact).toMatchObject({
        id: 'doc:01a27927-493d-70e1-b7bc-db569183e6bb',
        documentId: '01a27927-493d-70e1-b7bc-db569183e6bb',
        editorUrl: '/app/editor/01a27927-493d-70e1-b7bc-db569183e6bb',
        title: 'Lecteur de brief',
        format: 'markdown',
        content: '## 1. Résumé\nBrief Maison Solène analysé.',
        readonly_document: true,
    });
    expect(open).toHaveBeenCalledWith('canvas');
    vi.unstubAllGlobals();
});
