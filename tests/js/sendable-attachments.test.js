import { describe, expect, it, vi } from 'vitest';

// The studios reach Alpine, the api client and the toast element on import.
vi.mock('alpinejs', () => ({ default: { data: vi.fn(), store: vi.fn(() => undefined) } }));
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
import { sendableAttachments } from '../../resources/assets/js/app/model-params.js';
import { videoView } from '../../resources/assets/js/app/video.js';

// Recette 02/11 : changer de modèle garde les références ; seules celles que
// le modèle prend partent avec la requête.
describe('what leaves with the request, per references zone', () => {
    it('sends the first ones a smaller limit takes and holds the rest', () => {
        const plan = sendableAttachments({ images: ['a', 'b', 'c'] }, { images: 2 });

        expect(plan.images.sent).toEqual(['a', 'b']);
        expect(plan.images.held).toEqual(['c']);
        expect(plan.images.limit).toBe(2);
    });

    it('holds everything in a zone that takes none', () => {
        const plan = sendableAttachments({ images: ['a', 'b'] }, { images: 0 });

        expect(plan.images.sent).toEqual([]);
        expect(plan.images.held).toEqual(['a', 'b']);
    });

    it('keeps a zone the model lacks, sends nothing from it', () => {
        const plan = sendableAttachments(
            { images: ['a'], 'media:style': ['s'] },
            { images: 4 },
        );

        expect(plan.images.sent).toEqual(['a']);
        expect(plan['media:style']).toEqual({ present: false, limit: 0, sent: [], held: ['s'] });
    });

    it('gives a kept zone back once a model has it again', () => {
        const zones = { 'media:style': ['s'] };

        expect(sendableAttachments(zones, {})['media:style'].sent).toEqual([]);
        expect(sendableAttachments(zones, { 'media:style': 1 })['media:style'].sent).toEqual(['s']);
    });

    it('counts library picks and the source image against the limit, in order', () => {
        const source = { key: 'images:source', source: 'library' };
        const picked = { key: 'images:library:1:0', source: 'library-reference', id: '1' };
        const file = { key: 'images:file:0:a.png', source: 'file' };

        const plan = sendableAttachments({ images: [source, picked, file] }, { images: 2 });

        expect(plan.images.sent).toEqual([source, picked]);
        expect(plan.images.held).toEqual([file]);
    });

    it('sends nothing from a zone whose limit is negative or not a number', () => {
        // slice(0, -1) would send all but the last one.
        const negative = sendableAttachments({ images: ['a', 'b', 'c'] }, { images: -1 });
        const garbled = sendableAttachments({ images: ['a', 'b'] }, { images: 'many' });

        expect(negative.images).toEqual({ present: true, limit: 0, sent: [], held: ['a', 'b', 'c'] });
        expect(garbled.images).toEqual({ present: true, limit: 0, sent: [], held: ['a', 'b'] });
    });
});

function adapter(key, config) {
    return { model: { key, name: key, granted: true, config } };
}

function videoStudio(current) {
    Alpine.data.mockClear();
    videoView();

    const [, factory] = Alpine.data.mock.calls.at(-1);
    const studio = factory(null, [], null);
    studio.workflow = 'all';
    studio.adapter = current;
    studio.adapters = [current];
    studio.$nextTick = callback => callback();

    return studio;
}

const frame = name => ({ source: 'file', file: new File(['x'], name, { type: 'image/png' }) });

describe('a video model switch keeps the frames', () => {
    it('greys the frames past the new limit and says so', () => {
        const studio = videoStudio(adapter('video/three', { frames: { limit: 3 } }));
        studio.frameItems = [frame('a.png'), frame('b.png'), frame('c.png')];

        studio.adapter = adapter('video/one', { frames: { limit: 1 } });
        const [slot] = studio.referenceSlots();

        expect(slot.items.map(item => !!item.held)).toEqual([false, true, true]);
        expect(slot.heldCount).toBe(2);
        expect(studio.referenceZoneNotice(slot)).toBe('This model accepts 1 reference: only the first will be sent.');
        expect(studio.frameItems).toHaveLength(3);
    });

    it('holds them all on a model with no frame zone, and gives them back', () => {
        const studio = videoStudio(adapter('video/two', { frames: { limit: 2 } }));
        studio.frameItems = [frame('a.png')];

        studio.adapter = adapter('video/t2v', {});
        expect(studio.referenceSlots()).toEqual([]);
        expect(studio.referenceNotice()).toContain('uses no reference');
        expect(studio.referencePlan().frames.sent).toEqual([]);

        studio.adapter = adapter('video/two', { frames: { limit: 2 } });
        expect(studio.referencePlan().frames.sent).toHaveLength(1);
        expect(studio.referenceNotice()).toBe('');
    });

    it('does not count frames kept for another model as given to this one', () => {
        const studio = videoStudio(adapter('video/two', { frames: { limit: 2 } }));
        studio.frameItems = [frame('a.png'), frame('b.png')];
        expect(studio.inputCount()).toBe(2);
        expect(studio.hasAnyReferenceInput()).toBe(true);

        // A sound zone takes no image: they are kept (an image zone would be given them, #440).
        studio.adapter = adapter('video/media-only', { media_inputs: [{ key: 'reference', mime: ['audio/mpeg'] }] });
        expect(studio.inputCount()).toBe(0);
        expect(studio.hasAnyReferenceInput()).toBe(false);

        studio.adapter = adapter('video/one', { frames: { limit: 1 } });
        expect(studio.inputCount()).toBe(1);
    });

    it('keeps the source video through a switch, sent only where it fits', () => {
        const edit = adapter('video/edit', { media_inputs: [{ key: 'video', mime: ['video/mp4'] }] });
        const studio = videoStudio(edit);
        studio.workflow = 'video.edit';
        studio.sourceVideo = { id: 'v-1', title: 'Clip' };

        studio.adapters = [edit, adapter('video/t2v', {})];
        studio.selectModel('video/t2v', { keepWorkflow: true });

        expect(studio.sourceVideo).toEqual({ id: 'v-1', title: 'Clip' });
        expect(studio.sourceVideoInUse()).toBe(false);

        studio.selectModel('video/edit', { keepWorkflow: true });
        expect(studio.sourceVideoInUse()).toBe(true);
    });
});
