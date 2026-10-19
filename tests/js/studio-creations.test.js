import { describe, expect, it, vi } from 'vitest';

vi.mock('../../resources/assets/js/app/api', () => ({ default: { get: vi.fn(() => new Promise(() => {})) } }));

const { toolTemplates } = await import('../../resources/assets/js/app/templates.js');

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
