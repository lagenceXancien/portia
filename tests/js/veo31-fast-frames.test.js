import { describe, expect, it, vi } from 'vitest';
import fs from 'node:fs';
import path from 'node:path';

// Veo 3.1 Fast: fal.ai's endpoints take one image, or a start and an end frame.
// The Studio offered ten ("Images") and the server cut the surplus silently.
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
import { videoView } from '../../resources/assets/js/app/video.js';

const registry = JSON.parse(fs.readFileSync(
    path.resolve(__dirname, '../../config/registry/base.json'),
    'utf8',
));
const card = registry.directory
    .flatMap(service => service.models || [])
    .find(model => model.key === 'fal-ai/veo3.1/fast');

function studio() {
    Alpine.data.mockClear();
    videoView();
    const [, factory] = Alpine.data.mock.calls.at(-1);
    const component = factory(null, [], null);
    component.workflow = 'all';
    component.adapter = { model: { key: card.key, name: card.name, granted: true, config: card.config } };
    component.adapters = [component.adapter];

    return component;
}

const files = count => Array.from({ length: count }, (_, i) => ({ name: `f${i}.png`, type: 'image/png' }));

describe('Veo 3.1 Fast takes a start frame and an end frame', () => {
    it('announces two frames, named start and end', () => {
        const [slot] = studio().referenceSlots();

        expect(slot.limit).toBe(2);
        expect(slot.positions.map(p => p.short)).toEqual(['Départ', 'Fin']);
    });

    it('keeps the first two images of a pick of five, and names them', () => {
        const component = studio();

        component.addFrame({ target: { files: files(5), value: '' } });

        const [slot] = component.referenceSlots();
        expect(slot.items.map(item => item.name)).toEqual(['f0.png', 'f1.png']);
        expect(slot.items.map(item => item.positionLabel)).toEqual(['Départ', 'Fin']);
        expect(slot.canAdd).toBe(false);
    });
});
