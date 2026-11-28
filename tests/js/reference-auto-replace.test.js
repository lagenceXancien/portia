import { readFileSync } from 'node:fs';
import { afterEach, describe, expect, it, vi } from 'vitest';

// #447, owner's decision of 27/11: no « Replace » button, the replacement is automatic.
// A removal keeps the numbers of the others and the next file takes the freed one; a file
// dropped on a reference takes its place. The real mounted studios, the request that
// submit() hands to postBatch().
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
import { toast } from '../../resources/assets/js/base/toast.js';
import { imagineView } from '../../resources/assets/js/app/imagine.js';
import { videoView } from '../../resources/assets/js/app/video.js';

const registry = JSON.parse(readFileSync(new URL('../../config/registry/base.json', import.meta.url), 'utf8'));

function card(key) {
    let found = null;
    const walk = node => {
        if (found || !node || typeof node !== 'object') {
            return;
        }
        if (node.key === key && node.config) {
            found = node;
            return;
        }
        Object.values(node).forEach(walk);
    };
    walk(registry);

    return found;
}

function mount(view, config, key = 'test/model', workflow = view === videoView ? 'video.create' : 'all') {
    Alpine.data.mockClear();
    view();

    const [, factory] = Alpine.data.mock.calls.at(-1);
    const studio = factory(null, [], null);
    studio.workflow = workflow;
    studio.adapter = { model: { key, name: key, granted: true, config } };
    studio.adapters = [studio.adapter];
    studio.$nextTick = callback => callback?.();
    studio.postBatch = vi.fn(() => new Promise(() => {}));
    studio.rememberModel = vi.fn();

    return studio;
}

// Seedance 2.5, from the real registry: nine images, cited @Image1 to @Image9; videos @Video1...
const seedance = () => card('bytedance/seedance-2.5').config;

const png = name => new File(['x'], name, { type: 'image/png' });
const mp4 = name => new File(['x'], name, { type: 'video/mp4' });
const letters = count => 'abcdefghi'.slice(0, count).split('').map(letter => png(`${letter}.png`));
const dropOf = (...files) => ({ dataTransfer: { files } });

const frames = studio => studio.referenceSlots().find(slot => slot.key === 'frames');
const zoneNames = studio => frames(studio).items.map(item => item.name);
const zoneTags = studio => studio.referenceItems()
    .filter(entry => entry.slot.key === 'frames')
    .map(entry => studio.referenceItemLabel(entry));
const sentNames = (body, key = 'frames[]') => body.getAll(key).map(file => file.name);

async function sent(studio) {
    studio.isProcessing = false;
    await studio.submit();
    const [, body] = studio.postBatch.mock.calls.at(-1);

    return body;
}

afterEach(() => {
    vi.restoreAllMocks();
    toast.error.mockClear();
    toast.show.mockClear();
});

describe('video: a removed reference keeps the numbers of the others', () => {
    it('removing the 3rd of 8 leaves the 7 others with their image and their number', () => {
        const studio = mount(videoView, seedance());
        studio.frameItems = letters(8).map(file => ({ source: 'file', file }));

        studio.removeReferenceItem(frames(studio), frames(studio).items[2]);

        expect(zoneNames(studio)).toEqual(['a.png', 'b.png', 'd.png', 'e.png', 'f.png', 'g.png', 'h.png']);
        expect(zoneTags(studio)).toEqual(['@Image1', '@Image2', '@Image4', '@Image5', '@Image6', '@Image7', '@Image8']);
    });

    it('the next file added takes the freed number, not the end', () => {
        const studio = mount(videoView, seedance());
        studio.frameItems = letters(8).map(file => ({ source: 'file', file }));
        studio.removeReferenceItem(frames(studio), frames(studio).items[2]);

        expect(frames(studio).nextTag).toBe('@Image3');

        studio.attachReferenceFiles(frames(studio), [png('new.png')]);

        expect(zoneNames(studio)).toEqual(['a.png', 'b.png', 'new.png', 'd.png', 'e.png', 'f.png', 'g.png', 'h.png']);
        expect(zoneTags(studio)).toEqual(['@Image1', '@Image2', '@Image3', '@Image4', '@Image5', '@Image6', '@Image7', '@Image8']);
        expect(frames(studio).nextTag).toBeNull();
    });

    it('with several holes the lowest number is taken first', () => {
        const studio = mount(videoView, seedance());
        studio.frameItems = letters(8).map(file => ({ source: 'file', file }));
        studio.removeReferenceItem(frames(studio), frames(studio).items[5]);
        studio.removeReferenceItem(frames(studio), frames(studio).items[2]);

        expect(zoneTags(studio)).toEqual(['@Image1', '@Image2', '@Image4', '@Image5', '@Image7', '@Image8']);

        studio.attachReferenceFiles(frames(studio), [png('x.png')]);
        expect(zoneNames(studio)).toEqual(['a.png', 'b.png', 'x.png', 'd.png', 'e.png', 'g.png', 'h.png']);

        studio.attachReferenceFiles(frames(studio), [png('y.png'), png('z.png')]);
        expect(zoneNames(studio)).toEqual(['a.png', 'b.png', 'x.png', 'd.png', 'e.png', 'y.png', 'g.png', 'h.png', 'z.png']);
        expect(zoneTags(studio)).toEqual(['@Image1', '@Image2', '@Image3', '@Image4', '@Image5', '@Image6', '@Image7', '@Image8', '@Image9']);
    });

    it('removing the last one leaves no hole: the next one lands at the end', () => {
        const studio = mount(videoView, seedance());
        studio.frameItems = letters(3).map(file => ({ source: 'file', file }));
        studio.removeReferenceItem(frames(studio), frames(studio).items[2]);

        expect(frames(studio).nextTag).toBeNull();
        expect(studio.openReferenceHoles()).toEqual([]);
    });

    it('a freed number is taken by a Library pick too, and the request says where it sits', async () => {
        const studio = mount(videoView, seedance());
        studio.frameItems = letters(4).map(file => ({ source: 'file', file }));
        studio.removeReferenceItem(frames(studio), frames(studio).items[1]);

        vi.stubGlobal('window', { modal: { close: vi.fn() } });
        studio.libraryPicker.kind = 'images';
        studio.libraryPicker.slotKey = 'frames';
        studio.libraryPicker.selected = [{ id: 'lib-1', title: 'Lib', output_file: { url: 'https://cdn.test/1.png' } }];
        studio.confirmReferenceLibrary();

        expect(zoneNames(studio)).toEqual(['a.png', 'Lib', 'c.png', 'd.png']);

        const body = await sent(studio);
        expect(body.getAll('frame_library_item_ids[]')).toEqual(['lib-1']);
        expect(body.getAll('frame_library_item_positions[]')).toEqual(['1']);
        expect(sentNames(body)).toEqual(['a.png', 'c.png', 'd.png']);
    });

    it('a media zone keeps its numbers too: @Video2 removed, the next video is @Video2', () => {
        const studio = mount(videoView, seedance());
        studio.media = { reference_videos: [mp4('v1.mp4'), mp4('v2.mp4'), mp4('v3.mp4')] };
        const zone = () => studio.referenceSlots().find(slot => slot.key === 'media:reference_videos');

        studio.removeReferenceItem(zone(), zone().items[1]);
        expect(zone().items.map(item => item.number)).toEqual([1, 3]);
        expect(zone().nextTag).toBe('@Video2');

        studio.attachReferenceFiles(zone(), [mp4('new.mp4')]);
        expect(studio.media.reference_videos.map(file => file.name)).toEqual(['v1.mp4', 'new.mp4', 'v3.mp4']);
        expect(zone().items.map(item => item.number)).toEqual([1, 2, 3]);
    });

    it('moving a picture leaves the free number where it was', () => {
        const studio = mount(videoView, seedance());
        studio.frameItems = letters(4).map(file => ({ source: 'file', file }));
        studio.removeReferenceItem(frames(studio), frames(studio).items[1]);

        studio.moveReferenceItem(frames(studio), frames(studio).items[2], -1);

        expect(zoneNames(studio)).toEqual(['a.png', 'd.png', 'c.png']);
        expect(frames(studio).items.map(item => item.number)).toEqual([1, 3, 4]);
    });

    it('a zone without tags keeps the old behaviour: the others close up', () => {
        const studio = mount(videoView, { frames: { limit: 2, mime: ['image/png'] } });
        studio.frameItems = letters(2).map(file => ({ source: 'file', file }));
        studio.removeReferenceItem(frames(studio), frames(studio).items[0]);

        expect(frames(studio).items.map(item => item.number)).toEqual([1]);
        expect(frames(studio).nextTag).toBeNull();
    });
});

describe('video: what the request carries while a number is free', () => {
    const twoOfEight = (prompt) => {
        const studio = mount(videoView, seedance());
        studio.frameItems = letters(8).map(file => ({ source: 'file', file }));
        studio.prompt = prompt;
        studio.removeReferenceItem(frames(studio), frames(studio).items[2]);

        return studio;
    };

    it('holds back a prompt that names the free number or one after it, and says which', async () => {
        for (const prompt of ['the dog from @image3', 'a cat @Image5 and a dog @image1', 'see #image8']) {
            const studio = twoOfEight(prompt);

            expect(studio.canSubmit()).toBe(false);
            expect(studio.submitBlockers()).toEqual(['Fill the empty @image3, or remove that number and the next ones from the prompt']);

            await studio.submit();
            expect(studio.postBatch).not.toHaveBeenCalled();
            expect(toast.error).toHaveBeenCalledWith('Fill the empty @image3, or remove that number and the next ones from the prompt');
        }
    });

    it('sends a prompt that names only the numbers before the hole, with the references closed up', async () => {
        const studio = twoOfEight('a cat @image1 meets @image2');

        expect(studio.canSubmit()).toBe(true);

        const body = await sent(studio);
        expect(sentNames(body)).toEqual(['a.png', 'b.png', 'd.png', 'e.png', 'f.png', 'g.png', 'h.png']);
        expect(body.get('prompt')).toBe('a cat @image1 meets @image2');
    });

    it('sends the new file in 3rd place once the free number is taken, with the prompt untouched', async () => {
        const studio = twoOfEight('the dog from @image3 next to @image8');
        studio.attachReferenceFiles(frames(studio), [png('new.png')]);

        const body = await sent(studio);

        expect(sentNames(body)).toEqual(['a.png', 'b.png', 'new.png', 'd.png', 'e.png', 'f.png', 'g.png', 'h.png']);
        expect(body.get('prompt')).toBe('the dog from @image3 next to @image8');
    });

    it('does not let the 9th through a limit of 8 when a number is free: it stays held', async () => {
        const studio = mount(videoView, { frames: { limit: 8, mime: ['image/png'], reference_tag: 'Image' } });
        studio.frameItems = letters(9).map(file => ({ source: 'file', file }));
        studio.removeReferenceItem(frames(studio), frames(studio).items[2]);

        expect(frames(studio).items.map(item => !!item.held)).toEqual([false, false, false, false, false, false, false, true]);
        expect(frames(studio).canAdd).toBe(true);
        expect(sentNames(await sent(studio))).toHaveLength(7);

        studio.attachReferenceFiles(frames(studio), [png('new.png')]);

        expect(frames(studio).canAdd).toBe(false);
        expect(sentNames(await sent(studio))).toEqual(['a.png', 'b.png', 'new.png', 'd.png', 'e.png', 'f.png', 'g.png', 'h.png']);
    });
});

describe('video: a file dropped on a reference replaces it in place', () => {
    it('drop on the 3rd of 8: same number, nothing else moves, the old preview is freed', async () => {
        const revoke = vi.spyOn(URL, 'revokeObjectURL');
        const studio = mount(videoView, seedance());
        studio.prompt = 'the dog from @image3';
        studio.frameItems = letters(8).map(file => ({ source: 'file', file }));
        const oldUrl = studio.referenceItemUrl(frames(studio).items[2]);
        const keyBefore = frames(studio).items[2].key;

        studio.dropOnReferenceItem(dropOf(png('new.png')), frames(studio), frames(studio).items[2]);

        expect(zoneNames(studio)).toEqual(['a.png', 'b.png', 'new.png', 'd.png', 'e.png', 'f.png', 'g.png', 'h.png']);
        expect(zoneTags(studio)[2]).toBe('@Image3');
        expect(revoke).toHaveBeenCalledTimes(1);
        expect(revoke).toHaveBeenCalledWith(oldUrl);
        expect(frames(studio).items[2].key).not.toBe(keyBefore);

        const body = await sent(studio);
        expect(sentNames(body)).toEqual(['a.png', 'b.png', 'new.png', 'd.png', 'e.png', 'f.png', 'g.png', 'h.png']);
        expect(body.get('prompt')).toBe('the dog from @image3');
    });

    it('redraws the thumbnail when the new file has the same name', () => {
        const studio = mount(videoView, seedance());
        studio.frameItems = letters(3).map(file => ({ source: 'file', file }));
        const before = frames(studio).items[1];

        studio.dropOnReferenceItem(dropOf(png('b.png')), frames(studio), before);

        const after = frames(studio).items[1];
        expect(after.name).toBe('b.png');
        expect(after.key).not.toBe(before.key);
        expect(studio.referenceItemUrl(after)).not.toBe(studio.referenceItemUrl(before));
    });

    it('works with a full zone: nothing is added, one is swapped', async () => {
        const studio = mount(videoView, seedance());
        studio.frameItems = letters(9).map(file => ({ source: 'file', file }));
        expect(frames(studio).canAdd).toBe(false);

        studio.dropOnReferenceItem(dropOf(png('new.png')), frames(studio), frames(studio).items[2]);

        expect(zoneNames(studio)).toHaveLength(9);
        expect(zoneNames(studio)[2]).toBe('new.png');
        expect(frames(studio).canAdd).toBe(false);
        expect(sentNames(await sent(studio))).toEqual(['a.png', 'b.png', 'new.png', 'd.png', 'e.png', 'f.png', 'g.png', 'h.png', 'i.png']);
    });

    it('works on a « Not sent » reference: it stays held, what is sent does not change', async () => {
        const studio = mount(videoView, { frames: { limit: 3, mime: ['image/png'], reference_tag: 'Image' } });
        studio.frameItems = letters(5).map(file => ({ source: 'file', file }));
        const held = frames(studio).items[4];
        expect(held.held).toBe(true);

        studio.dropOnReferenceItem(dropOf(png('new.png')), frames(studio), held);

        expect(zoneNames(studio)).toEqual(['a.png', 'b.png', 'c.png', 'd.png', 'new.png']);
        expect(frames(studio).items[4].held).toBe(true);
        expect(sentNames(await sent(studio))).toEqual(['a.png', 'b.png', 'c.png']);
    });

    it('keeps a number that is free where it is when a neighbour is replaced', () => {
        const studio = mount(videoView, seedance());
        studio.frameItems = letters(5).map(file => ({ source: 'file', file }));
        studio.removeReferenceItem(frames(studio), frames(studio).items[1]);

        studio.dropOnReferenceItem(dropOf(png('new.png')), frames(studio), frames(studio).items[1]);

        expect(zoneNames(studio)).toEqual(['a.png', 'new.png', 'd.png', 'e.png']);
        expect(zoneTags(studio)).toEqual(['@Image1', '@Image3', '@Image4', '@Image5']);
    });

    it('replaces a Library frame by a file, in the same place, and a file by a Library frame', async () => {
        const studio = mount(videoView, seedance());
        studio.frameItems = [
            { source: 'file', file: png('a.png') },
            { source: 'library', resource: { id: 'lib-1', title: 'Lib', output_file: { url: 'https://cdn.test/1.png' } } },
            { source: 'file', file: png('c.png') },
        ];

        studio.dropOnReferenceItem(dropOf(png('new.png')), frames(studio), frames(studio).items[1]);
        let body = await sent(studio);
        expect(sentNames(body)).toEqual(['a.png', 'new.png', 'c.png']);
        expect(body.getAll('frame_library_item_ids[]')).toEqual([]);

        const resource = { id: 'lib-2', title: 'Two', output_file: { url: 'https://cdn.test/2.png' } };
        studio.replaceReferenceItem(frames(studio), frames(studio).items[0], { source: 'library', resource });
        body = await sent(studio);
        expect(body.getAll('frame_library_item_ids[]')).toEqual(['lib-2']);
        expect(body.getAll('frame_library_item_positions[]')).toEqual(['0']);
        expect(sentNames(body)).toEqual(['new.png', 'c.png']);
    });

    it('replaces a file of a media zone in place', () => {
        const studio = mount(videoView, seedance());
        studio.media = { reference_videos: [mp4('v1.mp4'), mp4('v2.mp4'), mp4('v3.mp4')] };
        const zone = () => studio.referenceSlots().find(slot => slot.key === 'media:reference_videos');

        studio.dropOnReferenceItem(dropOf(mp4('new.mp4')), zone(), zone().items[1]);

        expect(studio.media.reference_videos.map(file => file.name)).toEqual(['v1.mp4', 'new.mp4', 'v3.mp4']);
    });

    it('refuses a file the zone does not take, and changes nothing', () => {
        const studio = mount(videoView, seedance());
        studio.frameItems = letters(3).map(file => ({ source: 'file', file }));

        studio.dropOnReferenceItem(dropOf(mp4('clip.mp4')), frames(studio), frames(studio).items[1]);

        expect(zoneNames(studio)).toEqual(['a.png', 'b.png', 'c.png']);
        expect(toast.show).toHaveBeenCalled();
    });
});

describe('imagine: a file dropped on a reference replaces it', () => {
    const config = { images: { limit: 3, mime: ['image/png'] }, media_inputs: [{ key: 'style', mime: ['image/png'], limit: 1 }] };
    const zone = (studio, key = 'images') => studio.referenceSlots().find(slot => slot.key === key);
    const imageNames = studio => zone(studio).items.map(item => item.name);

    it('file for file: same place, nothing else moves, the old preview is freed, the request has it', async () => {
        const revoke = vi.spyOn(URL, 'revokeObjectURL');
        const studio = mount(imagineView, config);
        studio.images = letters(3);
        const oldUrl = studio.referenceItemUrl(zone(studio).items[1]);

        studio.dropOnReferenceItem(dropOf(png('new.png')), zone(studio), zone(studio).items[1]);

        expect(imageNames(studio)).toEqual(['a.png', 'new.png', 'c.png']);
        expect(revoke).toHaveBeenCalledWith(oldUrl);

        studio.isProcessing = false;
        const body = await sent(studio);
        expect(sentNames(body, 'images[]')).toEqual(['a.png', 'new.png', 'c.png']);
    });

    it('works with a full zone and on a held reference', () => {
        const studio = mount(imagineView, { images: { limit: 2, mime: ['image/png'] } });
        studio.images = letters(3);
        expect(zone(studio).canAdd).toBe(false);
        expect(zone(studio).items[2].held).toBe(true);

        studio.dropOnReferenceItem(dropOf(png('new.png')), zone(studio), zone(studio).items[2]);
        studio.dropOnReferenceItem(dropOf(png('top.png')), zone(studio), zone(studio).items[0]);

        expect(imageNames(studio)).toEqual(['top.png', 'b.png', 'new.png']);
        expect(zone(studio).items.map(item => !!item.held)).toEqual([false, false, true]);
    });

    it('a Library image gives way to a file, and a file to a Library image, without changing the count', async () => {
        const studio = mount(imagineView, config);
        studio.libraryReferences = { images: [{ id: 'lib-1', title: 'One' }] };
        studio.images = [png('a.png'), png('b.png')];

        studio.dropOnReferenceItem(dropOf(png('new.png')), zone(studio), zone(studio).items[0]);
        expect(studio.libraryReferences.images).toBeUndefined();
        expect(studio.images.map(file => file.name)).toEqual(['a.png', 'b.png', 'new.png']);

        const revoke = vi.spyOn(URL, 'revokeObjectURL');
        studio.referenceItemUrl(zone(studio).items[0]);
        studio.replaceReferenceItem(zone(studio), zone(studio).items[0], { id: 'lib-2', title: 'Two', output_file: { id: 'f2', url: 'https://cdn.test/2.png' } });

        expect(revoke).toHaveBeenCalledTimes(1);
        expect(zone(studio).items.map(item => item.name)).toEqual(['Two', 'b.png', 'new.png']);

        const body = await sent(studio);
        expect(body.getAll('source_image_ids[]')).toEqual(['lib-2']);
        expect(sentNames(body, 'images[]')).toEqual(['b.png', 'new.png']);
    });

    it('replaces a Library image by another one in place, and a media file in place', () => {
        const studio = mount(imagineView, config);
        studio.libraryReferences = { images: [{ id: 'lib-1', title: 'One' }, { id: 'lib-2', title: 'Two' }] };
        studio.media = { style: [png('s.png')] };

        studio.replaceReferenceItem(zone(studio), zone(studio).items[0], { id: 'lib-3', title: 'Three' });
        expect(studio.libraryReferences.images.map(reference => reference.id)).toEqual(['lib-3', 'lib-2']);

        studio.dropOnReferenceItem(dropOf(png('t.png')), zone(studio, 'media:style'), zone(studio, 'media:style').items[0]);
        expect(studio.media.style.map(file => file.name)).toEqual(['t.png']);
    });

    it('does not replace the image an edit works on, nor take an image the zone already holds', () => {
        const studio = mount(imagineView, config);
        studio.sourceImage = { id: 'src-1', title: 'Source', url: 'https://cdn.test/s.png', target: 'images' };
        studio.libraryReferences = { images: [{ id: 'lib-1', title: 'One' }] };

        expect(studio.replaceReferenceItem(zone(studio), zone(studio).items[0], png('x.png'))).toBe(false);
        expect(studio.replaceReferenceItem(zone(studio), zone(studio).items[1], { id: 'lib-1', title: 'One' })).toBe(false);
        expect(studio.sourceImage.id).toBe('src-1');
    });

    it('redraws the thumbnail when the new file has the same name', () => {
        const studio = mount(imagineView, config);
        studio.images = letters(2);
        const before = zone(studio).items[0];

        studio.dropOnReferenceItem(dropOf(png('a.png')), zone(studio), before);

        expect(zone(studio).items[0].key).not.toBe(before.key);
    });
});
