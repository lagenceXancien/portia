// @vitest-environment jsdom
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import React, { act } from 'react';
import { createRoot } from 'react-dom/client';
import { ReactFlowProvider } from '@xyflow/react';
import Alpine from 'alpinejs';

/**
 * #718, point 3: in Visual Studio, a member who may read someone else's
 * creation downloads it through the route too. The canvas only knows the
 * author's resource, so a click asks the server for the creation as this
 * viewer sees it: the route comes back only where the server lets them read
 * it (`routable`), and the file then comes through it; otherwise it is the
 * stored file, as before. No name is suggested and nothing is written to the
 * canvas. The real panels are rendered with React; only the API is simulated.
 */
const fileId = (n) => `01a09792-751a-715f-8dfb-98862600000${n}`;
const route = (type, id, n) => `/api/library/${type}/${id}/files/${fileId(n)}/content`;
// The page asks once per creation: each test has creations of its own.
const uuid = (n) => `01a09792-751a-715f-8dfb-9886261000${String(n).padStart(2, '0')}`;

const imageFile = (n, routed, id) => ({
    id: fileId(n), object: 'image_file', url: `https://cdn.test/${n}.png`,
    ...(routed ? { download_name: `Mon-Espace_Affiche_2026-11-11_${n}.png`, download_url: route('images', id, n) } : {}),
});
const image = ({ id, owner = 'author', routed = false }) => {
    const files = [1, 2, 3].map((n) => imageFile(n, routed, id));

    return { object: 'image', id, title: 'Affiche', user: { id: owner }, output_file: files[0], output_files: files };
};
const video = ({ id, owner = 'author', routed = false }) => ({
    object: 'video', id, title: 'Chien', user: { id: owner },
    output_file: {
        id: fileId(9), object: 'file', url: 'https://cdn.test/chien.mp4',
        ...(routed ? { download_name: 'Mon-Espace_Chien_2026-11-11_2.mp4', download_url: route('videos', id, 9) } : {}),
    },
});

let api;
let studio;
let MediaPreviewModal;
let mediaDownloadClick;
let containers = [];
let followed = [];
let answers = {};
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

/**
 * A click as a person makes it; resolves once whatever it started is done.
 * Whether the page kept the link from being followed is read last, after the
 * page's own handlers; jsdom is then kept from navigating.
 */
async function click(link, init = {}) {
    const event = new MouseEvent('click', { bubbles: true, cancelable: true, button: 0, ...init });
    let defaultPrevented = null;
    const last = (seen) => {
        defaultPrevented = seen.defaultPrevented;
        seen.preventDefault();
    };
    document.addEventListener('click', last, { once: true });
    await act(async () => {
        link.dispatchEvent(event);
        for (let i = 0; i < 5; i++) {
            await new Promise((resolve) => setTimeout(resolve, 0));
        }
    });

    return { defaultPrevented };
}

/** What the page asked the library. */
const reads = () => api.get.mock.calls.filter(([path]) => String(path).startsWith('/library/')).map(([path]) => path);

const inspector = (output) => h(studio.InspectorResultPreview, {
    node: { id: 'n', data: { kind: output.object, title: 'Affiche', output } }, onPreview() {}, onSelectOutput() {},
});
const outputPreview = (resource) => h(
    studio.VisualStudioContext.Provider,
    { value: { openMediaPreview() {} } },
    h(studio.OutputPreview, { label: 'Vidéo', resource, type: 'video', onSave() {} }),
);
// A media node of the canvas, its result shown with its own buttons.
const mediaNode = (output) => h(
    ReactFlowProvider,
    null,
    h(studio.VisualStudioContext.Provider, { value: {} }, h(studio.MediaNode, {
        id: 'n', data: { kind: output.object, status: 'done', title: 'Chien', output },
    })),
);
const fullScreen = (resource, url) => h(MediaPreviewModal, {
    media: { label: 'Affiche', poster: '', resource, type: 'image', url }, onClose() {}, onCopy() {}, onSave() {},
});

beforeAll(async () => {
    globalThis.IS_REACT_ACT_ENVIRONMENT = true;
    vi.stubGlobal('localStorage', { getItem: () => null, setItem() {}, removeItem() {} });
    window.Alpine = Alpine;
    Alpine.store('user', { id: 'viewer' });

    api = (await import('../../resources/assets/js/app/api.js')).default;
    vi.spyOn(api, 'get').mockImplementation(async (path) => {
        const answer = answers[path];
        if (answer instanceof Error) {
            throw answer;
        }

        // The preview asks for its feedback: none.
        return { data: answer ?? { feedback: null } };
    });

    // The download the click hands to the browser, instead of navigating jsdom.
    vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(function () {
        followed.push({ href: this.getAttribute('href'), download: this.getAttribute('download'), attached: this.isConnected });
    });

    ({ mediaDownloadClick } = await import('../../resources/assets/js/app/media-download.js'));
    ({ default: MediaPreviewModal } = await import('../../resources/assets/js/app/visual-studio/media-preview.jsx'));
    studio = await import('../../resources/assets/js/app/visual-studio.jsx');
});

beforeEach(() => {
    followed = [];
    answers = {};
    api.get.mockClear();
});

afterEach(async () => {
    for (const { container, root } of containers) {
        await act(async () => root.unmount());
        container.remove();
    }
    containers = [];
});

describe('someone else\'s creation the viewer may read', () => {
    it('comes through the route the server gives this viewer, without a name', async () => {
        // The canvas holds the author's resource, without the route; the server
        // answers with this viewer's own reading, which carries it.
        const id = uuid(1);
        answers[`/library/${id}`] = video({ id, routed: true });
        const container = await draw(outputPreview(video({ id })));
        const link = downloadLink(container);

        expect(link.getAttribute('href')).toBe('https://cdn.test/chien.mp4');
        const event = await click(link);

        expect(event.defaultPrevented).toBe(true);
        expect(reads()).toEqual([`/library/${id}`]);
        expect(followed).toEqual([{ href: route('videos', id, 9), download: '', attached: true }]);
        // The canvas is unchanged: nothing was stored, no link left behind.
        expect(link.getAttribute('href')).toBe('https://cdn.test/chien.mp4');
        expect(document.body.querySelectorAll('a[href^="/api/library"]')).toHaveLength(0);
    });

    it('takes the picture of the batch on screen, in the inspector and the full-screen preview', async () => {
        const id = uuid(2);
        answers[`/library/${id}`] = image({ id, routed: true });
        const output = image({ id });
        output.output_file = output.output_files[1];
        await click(downloadLink(await draw(inspector(output))));
        await click(downloadLink(await draw(fullScreen(image({ id }), 'https://cdn.test/3.png'))));

        expect(followed.map((link) => link.href)).toEqual([route('images', id, 2), route('images', id, 3)]);
        // Asked once for the creation, whichever panel asks.
        expect(reads()).toEqual([`/library/${id}`]);
    });

    it('comes through the route from the media node on the canvas too', async () => {
        const id = uuid(11);
        answers[`/library/${id}`] = video({ id, routed: true });
        const link = downloadLink(await draw(mediaNode(video({ id }))));

        expect(link.getAttribute('href')).toBe('https://cdn.test/chien.mp4');
        const event = await click(link);

        expect(event.defaultPrevented).toBe(true);
        expect(reads()).toEqual([`/library/${id}`]);
        expect(followed).toEqual([{ href: route('videos', id, 9), download: '', attached: true }]);
    });

    it('finds the file shown by its id when its stored address has changed since', async () => {
        const id = uuid(3);
        const fresh = video({ id, routed: true });
        fresh.output_file.url = 'https://cdn.test/chien.mp4?signed=new';
        answers[`/library/${id}`] = fresh;
        await click(downloadLink(await draw(outputPreview(video({ id })))));

        expect(followed.map((link) => link.href)).toEqual([route('videos', id, 9)]);
    });
});

describe('what keeps the stored file, as before', () => {
    it('a creation the server gives this viewer no route for', async () => {
        // A private creation shown in a shared canvas: the server answers without the route.
        const id = uuid(4);
        answers[`/library/${id}`] = image({ id, routed: false });
        const event = await click(downloadLink(await draw(inspector(image({ id })))));

        expect(event.defaultPrevented).toBe(true);
        expect(followed).toEqual([{ href: 'https://cdn.test/1.png', download: '', attached: true }]);
    });

    it('a creation the server no longer answers for, asked again at the next click', async () => {
        const id = uuid(5);
        answers[`/library/${id}`] = new Error('404');
        const container = await draw(outputPreview(video({ id })));
        await click(downloadLink(container));
        expect(followed.map((link) => link.href)).toEqual(['https://cdn.test/chien.mp4']);

        answers[`/library/${id}`] = video({ id, routed: true });
        await click(downloadLink(container));
        expect(followed.map((link) => link.href)).toEqual(['https://cdn.test/chien.mp4', route('videos', id, 9)]);
        expect(reads()).toEqual([`/library/${id}`, `/library/${id}`]);
    });

    it('an answer about another creation', async () => {
        const id = uuid(6);
        answers[`/library/${id}`] = video({ id: uuid(60), routed: true });
        await click(downloadLink(await draw(outputPreview(video({ id })))));

        expect(followed.map((link) => link.href)).toEqual(['https://cdn.test/chien.mp4']);
    });
});

describe('what asks nothing', () => {
    it('the viewer\'s own creation with its route', async () => {
        const id = uuid(7);
        const link = downloadLink(await draw(outputPreview(video({ id, owner: 'viewer', routed: true }))));
        const event = await click(link);

        expect(link.getAttribute('href')).toBe(route('videos', id, 9));
        expect(event.defaultPrevented).toBe(false);
        expect(reads()).toEqual([]);
        expect(followed).toEqual([]);
    });

    it('a reference image, which belongs to no creation', async () => {
        const event = await click(downloadLink(await draw(fullScreen(null, 'https://elsewhere.test/reference.png'))));

        expect(event.defaultPrevented).toBe(false);
        expect(reads()).toEqual([]);
        expect(mediaDownloadClick(image({ id: uuid(8) }), 'https://elsewhere.test/reference.png')).toBeUndefined();
    });

    it('a click for a new tab or a window, left to the browser', async () => {
        const id = uuid(9);
        answers[`/library/${id}`] = video({ id, routed: true });
        const container = await draw(outputPreview(video({ id })));

        for (const modifier of ['ctrlKey', 'metaKey', 'shiftKey', 'altKey']) {
            expect((await click(downloadLink(container), { [modifier]: true })).defaultPrevented).toBe(false);
        }
        expect((await click(downloadLink(container), { button: 1 })).defaultPrevented).toBe(false);
        expect(reads()).toEqual([]);
        expect(followed).toEqual([]);
    });
});

describe('a canvas saved before the route', () => {
    it('asks for the viewer\'s own creation too, and takes the route it is given', async () => {
        const id = uuid(10);
        answers[`/library/${id}`] = image({ id, owner: 'viewer', routed: true });
        const stored = studio.sanitizeMediaResourceForStorage(image({ id, owner: 'viewer' }));
        await click(downloadLink(await draw(inspector(stored))));

        expect(followed.map((link) => link.href)).toEqual([route('images', id, 1)]);
        // What the canvas stores is still free of any name.
        expect(JSON.stringify(stored)).not.toContain('download_name');
    });
});
