import { describe, expect, it, vi } from 'vitest';

// #255 : des références gardées dans une zone que le nouveau modèle n'a pas
// (alors qu'il en a d'autres) ne partent pas ; le panneau doit le dire.
vi.mock('alpinejs', () => ({ default: { data: vi.fn() } }));
vi.mock('../../resources/assets/js/app/api.js', () => ({
    default: { get: vi.fn(), post: vi.fn(), delete: vi.fn() },
}));
vi.mock('../../resources/assets/js/base/toast.js', () => ({
    toast: { show: vi.fn(), success: vi.fn(), error: vi.fn() },
}));
vi.mock('../../resources/assets/js/app/last-used.js', () => ({
    lastUsed: { getLastUsed: vi.fn(() => null), setLastUsed: vi.fn() },
}));

import Alpine from 'alpinejs';
import { imagineView } from '../../resources/assets/js/app/imagine.js';
import { videoView } from '../../resources/assets/js/app/video.js';
import { referenceMediaKind } from '../../resources/assets/js/app/model-params.js';

const adapter = (key, config) => ({ model: { key, name: key, granted: true, config } });
const file = (name, type) => new File(['x'], name, { type });

function mount(view, current, others = []) {
    Alpine.data.mockClear();
    view();

    const [, factory] = Alpine.data.mock.calls.at(-1);
    const studio = factory(null, [], null);
    studio.adapter = current;
    studio.adapters = [current, ...others];
    studio.$nextTick = callback => callback();

    return studio;
}

const frames = count => Array.from({ length: count }, (_, index) => ({
    source: 'file',
    file: file(`f${index}.png`, 'image/png'),
}));

describe('video: references kept in a zone the model lacks', () => {
    const seedance = adapter('video/seedance', { frames: { limit: 4 } });
    const edit = adapter('video/edit', {
        media_inputs: [{ key: 'video', mime: ['video/mp4'], limit: 1 }],
    });

    it('says the kept images will not be sent, and stops once the zone is back', () => {
        const studio = mount(videoView, seedance, [edit]);
        studio.frameItems = frames(4);

        expect(studio.referenceMissingZoneNotices()).toEqual([]);

        studio.adapter = edit;
        expect(studio.referencePlan().frames).toMatchObject({ present: false, sent: [] });
        expect(studio.referencePlan().frames.held).toHaveLength(4);
        expect(studio.referenceMissingZoneNotices()).toEqual(['4 images will not be sent with this model.']);

        studio.adapter = seedance;
        expect(studio.referenceMissingZoneNotices()).toEqual([]);
    });

    it('uses the singular for one, and names videos and sounds', () => {
        const framesOnly = adapter('video/frames', { frames: { limit: 2 } });
        const studio = mount(videoView, edit, [framesOnly]);
        studio.media = { video: [file('a.mp4', 'video/mp4')] };
        studio.adapter = framesOnly;

        expect(studio.referenceMissingZoneNotices()).toEqual(['1 video will not be sent with this model.']);

        studio.media = {
            video: [file('a.mp4', 'video/mp4'), file('b.mp4', 'video/mp4')],
            audio: [file('v.mp3', 'audio/mpeg'), file('w.mp3', 'audio/mpeg')],
        };
        expect(studio.referenceMissingZoneNotices()).toEqual([
            '2 videos will not be sent with this model.',
            '2 sounds will not be sent with this model.',
        ]);
    });

    it('leaves the other messages as they were', () => {
        const studio = mount(videoView, seedance, [edit]);
        studio.frameItems = frames(4);

        // Fewer references: the zone is there, its own notice speaks.
        studio.adapter = adapter('video/two', { frames: { limit: 2 } });
        expect(studio.referenceMissingZoneNotices()).toEqual([]);
        expect(studio.referenceZoneNotice(studio.referenceSlots()[0]))
            .toBe('This model accepts 2 references: only the first 2 will be sent.');

        // No zone at all: referenceNotice() speaks, not this one.
        studio.adapter = adapter('video/t2v', {});
        expect(studio.referenceMissingZoneNotices()).toEqual([]);
        expect(studio.referenceNotice()).toContain('uses no reference');
    });
});

describe('imagine: references kept in a zone the model lacks', () => {
    const three = adapter('image/three', { images: { limit: 3 } });
    const styleOnly = adapter('image/style', {
        media_inputs: [{ key: 'style', mime: ['image/png'], limit: 1 }],
    });

    it('counts files and library picks, not the source image', () => {
        const studio = mount(imagineView, three, [styleOnly]);
        studio.sourceImage = { id: 'src-1', title: 'Source', target: 'images' };
        studio.libraryReferences = { images: [{ id: 'lib-1', title: 'Lib' }] };
        studio.images = [file('a.png', 'image/png')];

        studio.adapter = styleOnly;
        expect(studio.referenceMissingZoneNotices()).toEqual(['2 images will not be sent with this model.']);

        studio.adapter = three;
        expect(studio.referenceMissingZoneNotices()).toEqual([]);
    });

    it('does not warn about a brushed mask', () => {
        const brush = adapter('image/brush', {
            images: { limit: 1 },
            media_inputs: [{ key: 'mask', mime: ['image/png'], role: 'mask' }],
        });
        const studio = mount(imagineView, styleOnly, [brush]);
        studio.media = { mask: [file('m.png', 'image/png')] };
        studio.adapter = brush;

        expect(studio.referenceMissingZoneNotices()).toEqual([]);
    });
});

describe('references with no file behind them', () => {
    it('counts a library frame (no file, no type) as an image', () => {
        const seedance = adapter('video/seedance', { frames: { limit: 4 } });
        const edit = adapter('video/edit', {
            media_inputs: [{ key: 'video', mime: ['video/mp4'], limit: 1 }],
        });
        const studio = mount(videoView, seedance, [edit]);
        studio.frameItems = [{ source: 'library', resource: { id: 'r1', title: 'Lib', output_file: { url: '/r1.png' } } }];

        studio.adapter = edit;
        expect(studio.referenceMissingZoneNotices()).toEqual(['1 image will not be sent with this model.']);
    });

    it('counts a library pick of a media zone as an image', () => {
        const studio = mount(imagineView, adapter('image/style', {
            images: { limit: 1 },
            media_inputs: [{ key: 'style', mime: ['image/png'], limit: 2 }],
        }));
        studio.libraryReferences = { 'media:style': [{ id: 'l1', title: 'L1' }, { id: 'l2', title: 'L2' }] };
        studio.adapter = adapter('image/plain', { images: { limit: 1 } });

        expect(studio.referenceMissingZoneNotices()).toEqual(['2 images will not be sent with this model.']);
    });

    it('reads the file type first, then the item, then the zone key', () => {
        const typed = (name, type) => ({ file: file(name, type) });

        expect(referenceMediaKind(typed('a.mp4', 'video/mp4'), 'media:reference')).toBe('video');
        expect(referenceMediaKind(typed('a.mkv', ''), 'media:video')).toBe('video');
        expect(referenceMediaKind(typed('a.bin', ''), 'media:voice')).toBe('sound');
        expect(referenceMediaKind(typed('a.bin', ''), 'media:other')).toBe('file');
        expect(referenceMediaKind({ source: 'library' }, 'frames')).toBe('image');
        expect(referenceMediaKind({ source: 'library-reference' }, 'media:other')).toBe('image');
        expect(referenceMediaKind({ source: 'library' }, 'media:other')).toBe('file');
    });
});
