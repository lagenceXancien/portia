import { afterEach, describe, expect, it, vi } from 'vitest';

// The notice module reads item states, whose file imports Alpine (needs a DOM).
vi.mock('alpinejs', () => ({ default: { reactive: value => value, magic: vi.fn() } }));
vi.mock('../../resources/assets/js/app/api', () => ({ default: { get: vi.fn(() => new Promise(() => {})) } }));
vi.mock('../../resources/assets/js/base/toast.js', () => ({ toast: { show: vi.fn(), error: vi.fn() } }));

const { toolTemplates } = await import('../../resources/assets/js/app/templates.js');
const studioBatch = (await import('../../resources/assets/js/app/studio-batch.js')).studioBatchBindings();

/** The mixin as a studio holds it, with the tool's own select() stubbed. */
function studio(activeTab) {
    return {
        ...toolTemplates,
        activeTab,
        creations: [{ id: 'old', object: 'image', state: 3 }],
        creationsKind: 'images',
        _itemType: 'images',
        paging: { creations: { cursor: null, more: true } },
        $itemState: { inFlight: state => state === 2 },
        select: vi.fn(),
    };
}

describe('the Créations tab', () => {
    it('keeps a generation sent from the feed in the feed, on top', () => {
        const s = studio('creations');

        s.showGenerated({ id: 'new', object: 'image', state: 2 });

        expect(s.select).not.toHaveBeenCalled();
        expect(s.creations.map(i => i.id)).toEqual(['new', 'old']);
        s.stopFollowingCreations();
    });

    it('opens it as version 5 does anywhere else', () => {
        const s = studio(null);
        const item = { id: 'new', object: 'image', state: 2 };

        s.showGenerated(item);

        expect(s.select).toHaveBeenCalledWith(item);
        expect(s.creations.map(i => i.id)).toEqual(['old']);
    });

    it('replaces a row in place and ignores another kind', () => {
        const s = studio('creations');

        s.upsertCreation({ id: 'old', object: 'image', state: 4 });
        s.upsertCreation({ id: 'clip', object: 'video', state: 3 });

        expect(s.creations).toEqual([{ id: 'old', object: 'image', state: 4 }]);
    });
});

describe('a model the studio does not know', () => {
    it('reads a name off its key', () => {
        const s = studio(null);
        s.findAdapter = () => null;

        expect(s.creationModelLabel({ model: 'fal-ai/ideogram/v4' })).toBe('Ideogram V4');
        expect(s.creationModelLabel({ model: 'nano-banana-pro' })).toBe('Nano Banana Pro');
    });
});

// 22/10: a batch of the studios (studio-batch.js) reads as one row, in launch order.
describe('a batch in the Créations tab', () => {
    it('puts the creations of one batch side by side, and leaves the others alone', () => {
        const s = studio('creations');
        s.creations = [
            { id: 'b2', created_at: '2026-10-22T10:00:02Z', params: { batch: 'x', aspect_ratio: '9:16' } },
            { id: 'b1', created_at: '2026-10-22T10:00:01Z', params: { batch: 'x', aspect_ratio: '1:1' } },
            { id: 'solo', created_at: '2026-10-22T09:00:00Z', params: { aspect_ratio: '1:1' } },
        ];

        const rows = s.creationRows();

        expect(rows.map(row => row.items.map(item => item.id))).toEqual([['b1', 'b2'], ['solo']]);
        expect(rows[0].head.id).toBe('b1');
        expect(rows[0].ratios).toBe('1:1, 9:16');
    });

    it('lays a batch of pictures in lines of four, each as wide as its format asks', () => {
        const s = studio('creations');
        const formats = ['1:1', '16:9', '1:1', '16:9', '1:1', '16:9'];
        s.creations = formats.map((ratio, i) => ({ id: `b${i}`, object: 'image', created_at: `2026-10-22T10:00:0${i}Z`, params: { batch: 'x', aspect_ratio: ratio } }));
        s.creations[0].output_file = { width: 1024, height: 1024 };

        const [row] = s.creationRows();

        expect(row.justify).toBe(true);
        expect(row.lines.map(line => line.items.length)).toEqual([4, 2]);
        expect(row.lines[0].spacer).toBe(0);
        expect(row.lines[1].spacer).toBeCloseTo(2 * (3 + 3 * 16 / 9) / 6);
        expect(s.creationRatio(s.creations[1])).toBeCloseTo(16 / 9);
    });

    it('opens the tab on the batch instead of the first result alone', () => {
        const s = studio(null);
        s.selectTab = vi.fn(tab => { s.activeTab = tab; });
        s.$store = { recents: { add: vi.fn() } };
        Object.assign(s, { showBatch: studioBatch.showBatch });

        s.showBatch([{ id: 'r1', object: 'image', state: 2 }, { id: 'r2', object: 'image', state: 2 }]);

        expect(s.select).not.toHaveBeenCalled();
        expect(s.selectTab).toHaveBeenCalledWith('creations');
        expect(s.creations.map(i => i.id)).toEqual(['r1', 'r2', 'old']);
        expect(s.$store.recents.add).toHaveBeenCalledTimes(2);
        s.stopFollowingCreations();
    });
});

// 27/10: ← → page through the creations while one is open.
describe('the arrows while a creation is open', () => {
    function opened(id) {
        const s = studio('creations');
        s.creations = [{ id: 'c1' }, { id: 'c2' }, { id: 'c3' }];
        s.creationsLoaded = true;
        s.preview = { id };
        s.form = false;
        s.openCreation = vi.fn(item => { s.preview = item; });
        return s;
    }

    it('→ goes to the older one, ← to the newer one', async () => {
        const s = opened('c2');

        await s.stepCreation(1);
        expect(s.preview.id).toBe('c3');

        await s.stepCreation(-1);
        await s.stepCreation(-1);
        expect(s.preview.id).toBe('c1');

        await s.stepCreation(-1);
        expect(s.preview.id).toBe('c1');
    });

    it('opens the creation large in the viewer, paging through the feed of its kind', () => {
        const s = opened('c2');
        s.creations = [
            { id: 'c1', object: 'image', output_file: { url: 'https://cdn.test/1.png' } },
            { id: 'c2', object: 'image', output_file: { url: 'https://cdn.test/2.png' }, params: { prompt: 'vase' } },
            { id: 'v1', object: 'video', output_file: { url: 'https://cdn.test/v.mp4' } },
        ];
        s.preview = s.creations[1];
        globalThis.window = { preview: { open: vi.fn() } };
        globalThis.document = { querySelectorAll: () => [] };

        s.viewCreation();

        const { items, index } = window.preview.open.mock.calls[0][0];
        expect(items.map(item => item.src)).toEqual(['https://cdn.test/1.png', 'https://cdn.test/2.png']);
        expect(index).toBe(1);
        expect(items[1]).toMatchObject({ title: 'vase', type: 'image' });
        delete globalThis.window;
        delete globalThis.document;
    });

    it('shows ‹ and › only where they lead somewhere', () => {
        const s = opened('c1');
        s.hasMore = () => false;

        expect(s.creationStepAvailable(-1)).toBe(false);
        expect(s.creationStepAvailable(1)).toBe(true);

        s.preview = { id: 'c3' };
        expect(s.creationStepAvailable(1)).toBe(false);
        s.hasMore = () => true;
        expect(s.creationStepAvailable(1)).toBe(true);

        s.creationsLoaded = false;
        expect(s.creationStepAvailable(-1)).toBe(true);
    });

    it('leaves the arrows alone while typing, in a modal, or with a modifier', () => {
        let modalOpen = false;
        globalThis.document = { querySelector: () => (modalOpen ? {} : null) };
        const s = opened('c2');
        s.stepCreation = vi.fn();
        const key = (target, extra = {}) => ({ key: 'ArrowRight', target, preventDefault: vi.fn(), ...extra });
        const field = { closest: () => ({}) };
        const page = { closest: () => null };

        s.stepCreationByKey(key(field));
        s.stepCreationByKey(key(page, { metaKey: true }));
        modalOpen = true;
        s.stepCreationByKey(key(page));
        modalOpen = false;
        expect(s.stepCreation).not.toHaveBeenCalled();

        s.stepCreationByKey(key(page));
        expect(s.stepCreation).toHaveBeenCalledWith(1);
        delete globalThis.document;
    });
});

// #451: ← → go picture by picture, then on to the next creation.
describe('the arrows through a creation with several pictures', () => {
    const file = (id) => ({ id, url: `https://cdn.test/${id}.png` });
    const image = (id, ...ids) => ({
        id,
        object: 'image',
        title: id,
        output_file: file(ids[0] ?? `${id}-1`),
        output_files: ids.map(file),
    });

    function feed(openId) {
        const s = studio('creations');
        s.creations = [
            image('a', 'a1', 'a2', 'a3'),
            image('b', 'b1'),
            image('c', 'c1', 'c2'),
        ];
        s.creationsLoaded = true;
        s.hasMore = () => false;
        s.preview = s.creations.find(c => c.id === openId);
        s.openCreation = vi.fn(item => { s.preview = item; });
        return s;
    }

    const shown = s => s.preview.output_file.id;

    it('→ walks the pictures, then the next creation, and stops at the end of the feed', async () => {
        const s = feed('a');
        const seen = [shown(s)];

        for (let i = 0; i < 6; i++) {
            await s.stepCreation(1);
            seen.push(shown(s));
        }

        expect(seen).toEqual(['a1', 'a2', 'a3', 'b1', 'c1', 'c2', 'c2']);
    });

    it('← walks back through them, entering a creation on its last picture', async () => {
        const s = feed('c');
        const seen = [shown(s)];

        for (let i = 0; i < 7; i++) {
            await s.stepCreation(-1);
            seen.push(shown(s));
        }

        expect(seen).toEqual(['c1', 'b1', 'a3', 'a2', 'a1', 'a1', 'a1', 'a1']);
        expect(s.preview.id).toBe('a');
    });

    it('keeps the picture chosen by a thumbnail as the starting point', async () => {
        const s = feed('a');
        s.preview = { ...s.preview, output_file: file('a2') };

        await s.stepCreation(-1);
        expect(shown(s)).toBe('a1');
        await s.stepCreation(1);
        await s.stepCreation(1);
        expect(shown(s)).toBe('a3');
    });

    it('lights ‹ › while pictures remain, even at the end of the feed', () => {
        const s = feed('c');

        expect(s.creationStepAvailable(1)).toBe(true);
        s.preview = { ...s.preview, output_file: file('c2') };
        expect(s.creationStepAvailable(1)).toBe(false);
        expect(s.creationStepAvailable(-1)).toBe(true);

        const first = feed('a');
        expect(first.creationStepAvailable(-1)).toBe(false);
        first.preview = { ...first.preview, output_file: file('a2') };
        expect(first.creationStepAvailable(-1)).toBe(true);
    });

    it('does not step inside a video, which has one file', async () => {
        const s = feed('a');
        s.creations.push({ id: 'v', object: 'video', output_file: file('v1'), output_files: [file('v1'), file('v2')] });
        s.preview = s.creations[3];

        await s.stepCreation(1);

        expect(s.preview.id).toBe('v');
        expect(shown(s)).toBe('v1');
    });

    it('opens every picture in the viewer, on the shown one', () => {
        const s = feed('c');
        s.creations.push({ id: 'v', object: 'video', output_file: file('v1') });
        s.preview = { ...s.creations[2], output_file: file('c2') };
        globalThis.window = { preview: { open: vi.fn() } };
        globalThis.document = { querySelectorAll: () => [] };

        s.viewCreation();

        const { items, index } = window.preview.open.mock.calls[0][0];
        expect(items.map(item => item.src.split('/').pop())).toEqual(['a1.png', 'a2.png', 'a3.png', 'b1.png', 'c1.png', 'c2.png']);
        expect(items[1].title).toBe('a');
        expect(index).toBe(5);
        delete globalThis.window;
        delete globalThis.document;
    });

    it('keeps the key guards: typing and the viewer keep their arrows', async () => {
        globalThis.document = { querySelector: () => null };
        const s = feed('a');
        const key = target => ({ key: 'ArrowRight', target, preventDefault: vi.fn() });

        s.stepCreationByKey(key({ closest: () => ({}) }));
        expect(shown(s)).toBe('a1');

        s.stepCreationByKey(key({ closest: () => null }));
        expect(shown(s)).toBe('a2');
        delete globalThis.document;
    });

    it('lights ‹ › towards the neighbouring creation from the last or first picture', () => {
        const s = feed('a');
        s.preview = { ...s.preview, output_file: file('a3') };
        expect(s.creationStepAvailable(1)).toBe(true);

        const last = feed('c');
        expect(last.creationStepAvailable(-1)).toBe(true);
    });

    it('changes only the shown picture: the open creation keeps the rest, the feed its rows', async () => {
        const s = feed('a');
        s.preview = { ...s.preview, params: { prompt: 'vase' }, state: 3 };

        await s.stepCreation(1);

        expect(s.preview).toMatchObject({ id: 'a', title: 'a', params: { prompt: 'vase' }, state: 3 });
        expect(s.preview.output_files.map(f => f.id)).toEqual(['a1', 'a2', 'a3']);
        expect(s.creations.map(c => c.output_file.id)).toEqual(['a1', 'b1', 'c1']);
    });

    it('sends the open creation as it is shown to the viewer, not its older row in the feed', () => {
        const s = feed('b');
        s.preview = { ...s.preview, output_file: file('b2'), output_files: [file('b1'), file('b2'), file('b3')] };
        globalThis.window = { preview: { open: vi.fn() } };
        globalThis.document = { querySelectorAll: () => [] };

        s.viewCreation();

        const { items, index } = window.preview.open.mock.calls[0][0];
        expect(items.map(item => item.src.split('/').pop())).toEqual(['a1.png', 'a2.png', 'a3.png', 'b1.png', 'b2.png', 'b3.png', 'c1.png', 'c2.png']);
        expect(index).toBe(4);
        delete globalThis.window;
        delete globalThis.document;
    });

    it('keeps one page per video in the viewer', () => {
        const s = feed('a');
        const video = (id) => ({ id, object: 'video', output_file: { id, url: `https://cdn.test/${id}.mp4` }, output_files: [] });
        s.creations.push(video('v1'), video('v2'));
        s.preview = s.creations[4];
        globalThis.window = { preview: { open: vi.fn() } };
        globalThis.document = { querySelectorAll: () => [] };

        s.viewCreation();

        const { items, index } = window.preview.open.mock.calls[0][0];
        expect(items.map(item => item.src)).toEqual(['https://cdn.test/v1.mp4', 'https://cdn.test/v2.mp4']);
        expect(items.every(item => item.type === 'video')).toBe(true);
        expect(index).toBe(1);
        delete globalThis.window;
        delete globalThis.document;
    });
});

describe('the page player while leaving it', () => {
    afterEach(() => vi.unstubAllGlobals());

    /** A studio whose result column holds one playing player. */
    function playing(activeTab = null) {
        const player = { pause: vi.fn() };
        const s = studio(activeTab);
        vi.stubGlobal('document', { querySelectorAll: selector => (selector === '[data-creation-player]' ? [player] : []) });
        s.loadTab = vi.fn();
        return { s, player };
    }

    it('pauses before "Open full screen" opens the viewer', () => {
        const { s, player } = playing();
        s.preview = { id: 'v1', object: 'video', output_file: { url: 'https://cdn.test/v.mp4' } };
        s.creations = [s.preview];
        globalThis.window = { preview: { open: vi.fn(() => expect(player.pause).toHaveBeenCalled()) } };

        s.viewCreation();

        expect(player.pause).toHaveBeenCalledTimes(1);
        expect(window.preview.open).toHaveBeenCalled();
        delete globalThis.window;
    });

    it('pauses when a tab opens over the result', () => {
        const { s, player } = playing();

        s.selectTab('community');

        expect(player.pause).toHaveBeenCalledTimes(1);
        expect(s.activeTab).toBe('community');
    });

    it('pauses on a tab already loaded, coming back to it', () => {
        const { s, player } = playing();
        s.creationsLoaded = true;

        s.selectTab('creations');

        expect(s.loadTab).not.toHaveBeenCalled();
        expect(player.pause).toHaveBeenCalledTimes(1);
    });

    it('does not restart the player when the tab closes', () => {
        const { s, player } = playing();
        player.play = vi.fn();

        s.selectTab('community');
        s.selectTab('community');
        s.closeTab();

        expect(s.activeTab).toBe(null);
        expect(player.play).not.toHaveBeenCalled();
    });
});
