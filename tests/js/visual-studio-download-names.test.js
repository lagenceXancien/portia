// @vitest-environment jsdom
import { afterEach, beforeAll, describe, expect, it, vi } from 'vitest';
import React, { act } from 'react';
import { createRoot } from 'react-dom/client';
import Alpine from 'alpinejs';
import { readFileSync } from 'node:fs';
import path from 'node:path';

/**
 * #449, point 7: Visual Studio's download buttons name a creation the way
 * every other button does, through the route of its output file
 * (`download_url`, named by the server), and fall back to the stored file
 * where the route is missing or not the viewer's to use. The real panels are
 * rendered with React; only the API is simulated.
 *
 * They suggest no name of their own: the route names the file when it is
 * downloaded. A `download_name` the API sent (the author's, possibly naming a
 * work folder others cannot open, and stale after a rename) is neither shown
 * nor stored in the canvas.
 */
const IMAGE = '01a09792-751a-715f-8dfb-988626c004e7';
const VIDEO = '01a09792-751a-715f-8dfb-988626c00500';
const fileId = (n) => `01a09792-751a-715f-8dfb-98862600000${n}`;

const imageFile = (n, routed = true) => ({
    id: fileId(n), object: 'image_file', url: `https://cdn.test/${n}.png`, width: 1024, height: 768,
    ...(routed ? {
        download_name: `Mon-Espace_Affiche_2026-11-11_${n}.png`,
        download_url: `/api/library/images/${IMAGE}/files/${fileId(n)}/content`,
    } : {}),
});

const image = ({ owner = 'u', routed = true } = {}) => {
    const files = [1, 2, 3].map((n) => imageFile(n, routed));

    return { object: 'image', id: IMAGE, title: 'Affiche', user: { id: owner }, output_file: files[0], output_files: files };
};

const video = ({ owner = 'u', routed = true } = {}) => ({
    object: 'video', id: VIDEO, title: 'Chien sur la plage', user: { id: owner },
    output_file: {
        id: fileId(9), object: 'file', url: 'https://cdn.test/1d43335a.mp4',
        ...(routed ? {
            download_name: 'Mon-Espace_Chien-sur-la-plage_2026-11-11.mp4',
            download_url: `/api/library/videos/${VIDEO}/files/${fileId(9)}/content`,
        } : {}),
    },
});

let mediaDownloadOf;
let MediaPreviewModal;
let studio;
let containers = [];
const h = React.createElement;

async function draw(element) {
    const container = document.createElement('div');
    document.body.append(container);
    const root = createRoot(container);
    containers.push({ container, root });
    await act(async () => root.render(element));

    return container;
}

const downloadLink = (container) => [...container.querySelectorAll('a')].find((a) => a.querySelector('.ti-download'));

beforeAll(async () => {
    globalThis.IS_REACT_ACT_ENVIRONMENT = true;
    vi.stubGlobal('localStorage', { getItem: () => null, setItem() {}, removeItem() {} });
    window.Alpine = Alpine;
    Alpine.store('user', { id: 'u' });

    const api = (await import('../../resources/assets/js/app/api.js')).default;
    // The preview asks for its feedback: none.
    vi.spyOn(api, 'get').mockResolvedValue({ data: { feedback: null } });

    ({ mediaDownloadOf } = await import('../../resources/assets/js/app/media-download.js'));
    ({ default: MediaPreviewModal } = await import('../../resources/assets/js/app/visual-studio/media-preview.jsx'));
    studio = await import('../../resources/assets/js/app/visual-studio.jsx');
});

afterEach(async () => {
    for (const { container, root } of containers) {
        await act(async () => root.unmount());
        container.remove();
    }
    containers = [];
});

describe('the rule (mediaDownloadOf)', () => {
    it('takes the route of the file shown, for the viewer\'s own creation, and lets it name the file', () => {
        const item = image();

        expect(mediaDownloadOf(item, 'https://cdn.test/2.png')).toEqual({
            href: `/api/library/images/${IMAGE}/files/${fileId(2)}/content`,
            name: '',
        });
        expect(mediaDownloadOf(video(), 'https://cdn.test/1d43335a.mp4')).toEqual({
            href: `/api/library/videos/${VIDEO}/files/${fileId(9)}/content`,
            name: '',
        });
    });

    it('never repeats the name the API sent, which a rename makes stale', () => {
        const item = image();
        // Renamed since: the route now answers with the new title, the object
        // in memory still carries the old one.
        item.output_files[1].download_name = 'Mon-Espace_Ancien-titre_2026-11-11_2.png';

        expect(mediaDownloadOf(item, 'https://cdn.test/2.png').name).toBe('');
    });

    it('keeps the stored file for someone else\'s creation, a file without a route, or a URL of no creation', () => {
        expect(mediaDownloadOf(image({ owner: 'someone-else' }), 'https://cdn.test/2.png')).toEqual({ href: 'https://cdn.test/2.png', name: '' });
        expect(mediaDownloadOf(image({ routed: false }), 'https://cdn.test/2.png')).toEqual({ href: 'https://cdn.test/2.png', name: '' });
        expect(mediaDownloadOf(image(), 'https://elsewhere.test/reference.png')).toEqual({ href: 'https://elsewhere.test/reference.png', name: '' });
        expect(mediaDownloadOf(null, 'https://cdn.test/2.png')).toEqual({ href: 'https://cdn.test/2.png', name: '' });
        expect(mediaDownloadOf({ ...image(), user: null }, 'https://cdn.test/2.png')).toEqual({ href: 'https://cdn.test/2.png', name: '' });
        // Without a known viewer, nobody's creation is theirs.
        expect(mediaDownloadOf(image(), 'https://cdn.test/2.png', null)).toEqual({ href: 'https://cdn.test/2.png', name: '' });
    });
});

describe('the result tab of the inspector', () => {
    const node = (output, kind = 'image') => ({ id: 'n', data: { kind, title: 'Affiche', output } });

    it('downloads the picture of the batch on screen through its route', async () => {
        const output = image();
        output.output_file = output.output_files[1];
        const container = await draw(h(studio.InspectorResultPreview, { node: node(output), onPreview() {}, onSelectOutput() {} }));

        expect(downloadLink(container).getAttribute('href')).toBe(output.output_files[1].download_url);
        expect(downloadLink(container).getAttribute('download')).toBe('');
    });

    it('keeps the stored file of a creation that is not the viewer\'s', async () => {
        const container = await draw(h(studio.InspectorResultPreview, { node: node(video({ owner: 'someone-else' }), 'video'), onPreview() {}, onSelectOutput() {} }));

        expect(downloadLink(container).getAttribute('href')).toBe('https://cdn.test/1d43335a.mp4');
        expect(downloadLink(container).getAttribute('download')).toBe('');
    });
});

describe('the output node\'s previews', () => {
    const preview = (resource, type) => h(
        studio.VisualStudioContext.Provider,
        { value: { openMediaPreview() {} } },
        h(studio.OutputPreview, { label: 'Vidéo', resource, type, onSave() {} }),
    );

    it('downloads a video through its route', async () => {
        const container = await draw(preview(video(), 'video'));

        expect(downloadLink(container).getAttribute('href')).toBe(`/api/library/videos/${VIDEO}/files/${fileId(9)}/content`);
        expect(downloadLink(container).getAttribute('download')).toBe('');
    });

    it('keeps the stored file without a route', async () => {
        const container = await draw(preview(video({ routed: false }), 'video'));

        expect(downloadLink(container).getAttribute('href')).toBe('https://cdn.test/1d43335a.mp4');
        expect(downloadLink(container).getAttribute('download')).toBe('');
    });
});

describe('the full-screen preview', () => {
    const media = (resource, url, type = 'image') => ({ label: 'Affiche', poster: '', resource, type, url });

    it('downloads the media shown through its route', async () => {
        const item = image();
        const container = await draw(h(MediaPreviewModal, { media: media(item, 'https://cdn.test/3.png'), onClose() {}, onCopy() {}, onSave() {} }));

        expect(downloadLink(container).getAttribute('href')).toBe(item.output_files[2].download_url);
        expect(downloadLink(container).getAttribute('download')).toBe('');
    });

    it('keeps the URL of a reference image, which belongs to no creation', async () => {
        const container = await draw(h(MediaPreviewModal, { media: media(null, 'https://elsewhere.test/reference.png'), onClose() {}, onCopy() {}, onSave() {} }));

        expect(downloadLink(container).getAttribute('href')).toBe('https://elsewhere.test/reference.png');
        expect(downloadLink(container).getAttribute('download')).toBe('');
    });
});

/** A function of visual-studio.jsx, as written (helpers/canva-callback.js, which jsdom cannot load). */
function canvasFunction(name, dependencies = {}) {
    const source = readFileSync(path.join(process.cwd(), 'resources/assets/js/app/visual-studio.jsx'), 'utf8').replace(/\r\n/g, '\n');
    const start = source.indexOf(`function ${name}(`);
    const end = source.indexOf('\n}', start);
    if (start < 0 || end < 0) throw new Error(`Fonction absente : ${name}`);

    return new Function(...Object.keys(dependencies), `return (${source.slice(start, end + 2)});`)(...Object.values(dependencies));
}

describe('a canvas saved and opened again', () => {
    const sanitizeMediaFile = canvasFunction('sanitizeMediaFile');
    const store = canvasFunction('sanitizeMediaResourceForStorage', {
        sanitizeMediaFile,
        sanitizeResourceParams: () => ({}),
        sanitizeResourceMeta: () => ({}),
    });

    it('keeps the route and whose creation it is', () => {
        const stored = JSON.parse(JSON.stringify(store(image())));

        expect(stored.user).toEqual({ id: 'u' });
        expect(stored.output_files[1]).toMatchObject({
            download_url: `/api/library/images/${IMAGE}/files/${fileId(2)}/content`,
        });
        expect(mediaDownloadOf(stored, 'https://cdn.test/2.png').href).toBe(`/api/library/images/${IMAGE}/files/${fileId(2)}/content`);
        expect(mediaDownloadOf(stored, 'https://cdn.test/2.png', 'another-member').href).toBe('https://cdn.test/2.png');
    });

    it('does not keep the name the API sent: it can name the author\'s work folder and goes stale', () => {
        const item = image();
        item.output_file = { ...item.output_file, download_name: 'Dossier-client-secret_Affiche_2026-11-11_1.png' };
        const encoded = JSON.stringify(store(item));

        expect(encoded).not.toContain('download_name');
        expect(encoded).not.toContain('Dossier-client-secret');
        expect(encoded).not.toContain('Mon-Espace_Affiche');
    });

    it('keeps only the author\'s id, not the rest of their profile', () => {
        const item = image();
        item.user = { id: 'u', name: 'Mia Member', email: 'mia@example.test', avatar: 'https://cdn.test/a.png', role: 'admin' };

        expect(JSON.parse(JSON.stringify(store(item))).user).toEqual({ id: 'u' });
    });

    it('stores nothing more for a file without a route', () => {
        const stored = store(image({ routed: false }));

        expect(stored.output_file).not.toHaveProperty('download_url');
        expect(stored.output_file).not.toHaveProperty('download_name');
    });
});
