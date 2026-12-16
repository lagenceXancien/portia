// @vitest-environment jsdom

import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';

vi.mock('../../resources/assets/css/preview.css', () => ({}));

const { PreviewController, PreviewElement } = await import('../../resources/assets/js/base/preview-element.js');

// #438, the real viewer: the real element, its cross, its backdrop and Escape, each leaving the
// video that played in it paused and the slot empty.
const paused = [];
let el;
let controller;

beforeAll(() => {
    HTMLMediaElement.prototype.pause = function pause() { paused.push(this); };
    HTMLMediaElement.prototype.play = () => Promise.resolve();
    customElements.define('preview-element', PreviewElement);
    el = document.createElement('preview-element');
    document.body.append(el);
    controller = new PreviewController(el);
});

beforeEach(async () => {
    paused.length = 0;
    controller.open({ items: [{ src: 'https://cdn.test/v.mp4', type: 'video', title: 'v' }], index: 0 });
    await vi.waitFor(() => expect(el.querySelector('.media video')).not.toBe(null));
    paused.length = 0;
});

const exits = {
    cross: () => el.querySelector('.close').click(),
    backdrop: () => el.querySelector('.backdrop').click(),
    Escape: () => document.body.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true })),
};

describe('the real viewer, closed', () => {
    for (const [how, exit] of Object.entries(exits)) {
        it(`by ${how} pauses the video it played and empties the slot`, () => {
            const video = el.querySelector('.media video');

            exit();

            expect(paused).toContain(video);
            expect(el.querySelector('.media video')).toBe(null);
            expect(el.classList.contains('open')).toBe(false);
            expect(controller.state).toBe(null);
        });
    }
});

// Whoever opens the viewer (previewReference, the generation params, a creation), the media
// playing in the page behind it is paused by the viewer itself; its own media is left alone.
describe('the real viewer, opened over a page that plays', () => {
    let pageVideo;
    let pageAudio;

    beforeEach(() => {
        controller.close();
        pageVideo = document.createElement('video');
        pageAudio = document.createElement('audio');
        document.body.append(pageVideo, pageAudio);
        paused.length = 0;
        window.preview = controller;
    });

    afterEach(() => {
        pageVideo.remove();
        pageAudio.remove();
        controller.close();
        delete window.preview;
    });

    it('pauses every page video and audio when opened through window.preview.open', () => {
        window.preview.open({ src: 'https://cdn.test/ref.mp4', type: 'video', title: 'ref' });

        expect(paused).toContain(pageVideo);
        expect(paused).toContain(pageAudio);
    });

    it('does not pause its own video, which is what the visitor came to play', () => {
        window.preview.open({ src: 'https://cdn.test/ref.mp4', type: 'video', title: 'ref' });

        const own = el.querySelector('.media video');
        expect(own).not.toBe(null);
        expect(paused).not.toContain(own);
    });

    it('opens on a page without media, and on an image, without error', () => {
        pageVideo.remove();
        pageAudio.remove();

        expect(() => window.preview.open({ src: 'https://cdn.test/i.png', type: 'image', title: 'i' })).not.toThrow();
        expect(el.classList.contains('open')).toBe(true);
    });

    it('leaves the page alone when the input is not renderable', () => {
        window.preview.open({ src: 'https://cdn.test/x', type: 'pdf', title: 'x' });

        expect(paused).toEqual([]);
    });
});
