// @vitest-environment jsdom
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { describe, expect, it, vi } from 'vitest';

// Issue #437, second line of defence: the bar's real Twig conditions are
// evaluated against the real studio after select(), every piece of the work
// in progress is kept, and the arrows stay off while typing in a real field.
vi.mock('alpinejs', () => ({ default: { data: vi.fn() } }));
vi.mock('../../resources/assets/js/app/api.js', () => ({
    default: { get: vi.fn(() => Promise.resolve({ json: () => Promise.resolve({}) })), post: vi.fn(), delete: vi.fn() },
}));
vi.mock('../../resources/assets/js/base/toast.js', () => ({
    toast: { show: vi.fn(), success: vi.fn(), error: vi.fn() },
}));
vi.mock('../../resources/assets/js/app/last-used.js', () => ({
    lastUsed: { getLastUsed: vi.fn(() => null), setLastUsed: vi.fn() },
}));

import Alpine from 'alpinejs';
import { videoView } from '../../resources/assets/js/app/video.js';
import { imagineView } from '../../resources/assets/js/app/imagine.js';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const read = relative => fs.readFileSync(path.join(root, relative), 'utf8');

/** The x-if of the <template> that wraps `marker`, as written in the Twig. */
function xIfAround(relative, marker) {
    const source = read(relative);
    const at = source.indexOf(marker);
    expect(at, `${marker} in ${relative}`).toBeGreaterThan(-1);
    const opens = [...source.slice(0, at).matchAll(/<template x-if="([^"]+)">/g)];
    expect(opens.length, `a <template x-if> before ${marker}`).toBeGreaterThan(0);

    return opens.at(-1)[1];
}

/** Evaluate an Alpine expression against the component, as x-if does. */
const evaluate = (expression, scope) => new Function('scope', `with (scope) { return (${expression}); }`)(scope);

const conditions = {
    bar: () => xIfAround('resources/views/snippets/media-composer.twig', '<form @submit.prevent'),
    promptEditor: () => xIfAround('resources/views/snippets/head/prompt-editor.twig', 'brainstorm-trigger.twig'),
    sourceBanner: () => xIfAround('resources/views/templates/app/video.twig', '<template x-if="sourceVideo">'),
};

function studio(register) {
    Alpine.data.mockClear();
    register();
    const [, factory] = Alpine.data.mock.calls.at(-1);
    const instance = factory(null, [], null);
    instance.adapter = { model: { key: 'm', name: 'm', granted: true, config: {} } };
    instance.$nextTick = callback => callback();
    instance.loadGenerationFeedback = vi.fn();
    instance.checkProgress = vi.fn();

    return instance;
}

const work = {
    video: s => {
        s.prompt = 'a lighthouse';
        s.negativePrompt = 'blur';
        s.frameItems = [{ source: 'library', resource: { id: 'img-1' } }];
        s.media = { reference_images: [{ id: 'ref-1' }] };
        s.sourceVideo = { id: 'src-video' };
        s.sourceAudio = { id: 'src-voice' };
        s.params = { duration: 8, resolution: '1080p' };
    },
    image: s => {
        s.prompt = 'a lighthouse';
        s.negativePrompt = 'blur';
        s.images = [{ id: 'img-1' }];
        s.media = { style: [{ id: 'ref-1' }] };
        s.sourceImage = { id: 'src-image' };
        s.params = { aspect_ratio: '1:1', num_images: 2 };
    },
};

const snapshot = s => JSON.stringify([
    s.prompt, s.negativePrompt, s.frameItems, s.images, s.media,
    s.sourceVideo, s.sourceAudio, s.sourceImage, s.params, s.adapter?.model?.key,
]);

describe.each([
    ['video', videoView],
    ['image', imagineView],
])('%s studio, a creation opened', (name, register) => {
    it('the real Twig conditions keep the prompt bar and the prompt editor', () => {
        const s = studio(register);
        s.select({ id: 'abc', state: 3 });

        expect(s.preview.id).toBe('abc');
        expect(evaluate(conditions.bar(), s)).toBeTruthy();
        expect(evaluate(conditions.promptEditor(), s)).toBeTruthy();
    });

    it('keeps every piece of the work in progress', () => {
        const s = studio(register);
        work[name](s);
        const before = snapshot(s);

        s.select({ id: 'abc', state: 3 });
        s.select({ id: 'def', state: 3 });

        expect(snapshot(s)).toBe(before);
    });

    it('leaves the arrows to a real field, textarea or contenteditable prompt', () => {
        const s = studio(register);
        s.stepCreation = vi.fn();
        const listener = event => s.stepCreationByKey(event);
        document.addEventListener('keydown', listener);
        document.body.innerHTML = `
            <input id="field">
            <textarea id="area"></textarea>
            <div role="menu"><button id="menuitem" role="menuitem">x</button></div>
            <div role="listbox"><span id="option" role="option">x</span></div>
            <div role="slider" id="slider" tabindex="0"></div>
            <div role="separator" id="separator" tabindex="0"></div>
            <div contenteditable="true" role="textbox"><p><span id="typed">a lighthouse</span></p></div>`;
        const press = target => target.dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowRight', bubbles: true, cancelable: true }));

        press(document.body);
        expect(s.stepCreation).not.toHaveBeenCalled(); // nothing open yet

        s.select({ id: 'abc', state: 3 });
        press(document.getElementById('field'));
        press(document.getElementById('area'));
        press(document.getElementById('typed'));
        for (const id of ['menuitem', 'option', 'slider', 'separator']) {
            press(document.getElementById(id));
        }
        expect(s.stepCreation).not.toHaveBeenCalled();

        press(document.body);
        expect(s.stepCreation).toHaveBeenCalledWith(1);

        document.removeEventListener('keydown', listener);
        document.body.innerHTML = '';
    });
});

describe('the video source banner', () => {
    it('shows a source video or voice while a creation is open', () => {
        const s = studio(videoView);
        s.select({ id: 'abc', state: 3 });

        expect(evaluate(conditions.sourceBanner(), s)).toBeFalsy();
        s.sourceAudio = { id: 'voice' };
        expect(evaluate(conditions.sourceBanner(), s)).toBeTruthy();
    });
});
