// @vitest-environment jsdom
import { afterEach, beforeAll, describe, expect, it, vi } from 'vitest';

vi.mock('../../resources/assets/css/preview.css', () => ({}));
vi.mock('alpinejs', () => ({ default: { reactive: (value) => value, magic: vi.fn(), data: vi.fn(), store: () => {} } }));
vi.mock('../../resources/assets/js/app/api', () => ({ default: { get: vi.fn(() => new Promise(() => {})) } }));
vi.mock('../../resources/assets/js/app/api.js', () => ({ default: { get: vi.fn(() => new Promise(() => {})) } }));
vi.mock('../../resources/assets/js/base/toast.js', () => ({ toast: { show: vi.fn(), error: vi.fn(), success: vi.fn() } }));
vi.mock('../../resources/assets/js/base/toast', () => ({ toast: { show: vi.fn(), error: vi.fn(), success: vi.fn() } }));

const { PreviewController, PreviewElement } = await import('../../resources/assets/js/base/preview-element.js');
const { toolTemplates } = await import('../../resources/assets/js/app/templates.js');
const { filedCard, projectPage } = await import('../../resources/assets/js/app/project-page.js');

/**
 * #449: the full-screen viewer, opened on a creation, downloads it through the
 * route that names it on the server, even when the stored copy is on another
 * origin (a browser ignores a suggested name there). So does « Download » on a
 * project's selection. Without a route, both behave as before.
 */
const ROUTE = '/api/library/images/01a0/files/f2/content';

/** The links the page clicked, as the browser would have seen them. */
const clicked = [];
let el;
let controller;

beforeAll(() => {
    HTMLMediaElement.prototype.pause = () => {};
    HTMLMediaElement.prototype.play = () => Promise.resolve();
    HTMLAnchorElement.prototype.click = function click() {
        clicked.push({ href: this.getAttribute('href'), download: this.getAttribute('download') });
    };
    customElements.define('preview-element', PreviewElement);
    el = document.createElement('preview-element');
    document.body.append(el);
    controller = new PreviewController(el);
});

afterEach(() => {
    clicked.length = 0;
    controller.close();
});

describe('the viewer', () => {
    it('downloads a creation from another origin through its route, under its name', async () => {
        controller.open({
            items: [{ src: 'https://cdn.other/2.png', title: 'Affiche', type: 'image', downloadUrl: ROUTE, downloadName: 'Mon-Espace_Affiche_2026-11-11_2.png' }],
            index: 0,
        });

        await vi.waitFor(() => expect(el.querySelector('[data-action="download"]').hidden).toBe(false));
        el.querySelector('[data-action="download"]').click();

        expect(clicked).toEqual([{ href: ROUTE, download: 'Mon-Espace_Affiche_2026-11-11_2.png' }]);
    });

    it('keeps the stored file and the title without a route', async () => {
        controller.open({ items: [{ src: '/uploads/2.png', title: 'Affiche', type: 'image' }], index: 0 });

        await vi.waitFor(() => expect(el.querySelector('[data-action="download"]').hidden).toBe(false));
        el.querySelector('[data-action="download"]').click();

        expect(clicked).toEqual([{ href: '/uploads/2.png', download: 'Affiche' }]);
    });
});

describe('a Studio opening its creation in the viewer', () => {
    it('hands the viewer the route of the picture of the batch on screen', () => {
        const files = [1, 2, 3].map((n) => ({
            id: `f${n}`, url: `https://cdn.other/${n}.png`,
            download_url: `/api/library/images/01a0/files/f${n}/content`, download_name: `Mon-Espace_Affiche_2026-11-11_${n}.png`,
        }));
        const other = {
            id: 'v0', object: 'image', title: 'Autre',
            output_file: { url: 'https://cdn.other/o.png', download_url: '/api/library/images/v0/files/o/content', download_name: 'Mon-Espace_Autre_2026-11-10.png' },
        };
        // The feed holds the creation as listed (its first picture); the page shows the second.
        const listed = { id: '01a0', object: 'image', title: 'Affiche', output_file: files[0], output_files: files };
        const studio = { ...toolTemplates, creations: [other, listed], preview: { ...listed, output_file: files[1] } };
        window.preview = { open: vi.fn() };

        studio.viewCreation();

        const { items, index } = window.preview.open.mock.calls[0][0];
        // Every picture of a creation is a page of the viewer (#451): « Autre », then the three of the batch.
        expect(items).toHaveLength(4);
        expect(index).toBe(2);
        expect(items[index]).toMatchObject({ src: 'https://cdn.other/2.png', downloadUrl: files[1].download_url, downloadName: 'Mon-Espace_Affiche_2026-11-11_2.png' });
        expect(items.find((item) => item.title === 'Autre')).toMatchObject({ downloadUrl: other.output_file.download_url });
    });
});

describe('« Download » on a project selection', () => {
    it('fetches each creation through its route under its name, anything else as before', () => {
        const page = projectPage();
        const cards = [
            filedCard({ id: 'v1', object: 'video', title: 'Chien', output_file: { url: 'https://cdn.other/1d43.mp4', download_url: '/api/library/videos/v1/files/f/content', download_name: 'Mon-Espace_Chien_2026-11-11.mp4' } }),
            filedCard({ id: 's1', object: 'speech', title: 'Voix', output_file: { url: 'https://cdn.other/s.mp3' } }),
        ];
        page.selectedCards = () => cards;

        page.downloadSelected();

        expect(clicked).toEqual([
            { href: '/api/library/videos/v1/files/f/content', download: 'Mon-Espace_Chien_2026-11-11.mp4' },
            { href: 'https://cdn.other/s.mp3', download: 'Voix' },
        ]);
    });
});
