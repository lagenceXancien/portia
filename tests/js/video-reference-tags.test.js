import { readFileSync } from 'node:fs';
import { describe, expect, it, vi } from 'vitest';

// #442 — une vidéo de référence se cite @video1, comme une image se cite @image1.
// Les cartes viennent du vrai registre : si la carte perd son reference_tag, le test casse.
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

    if (!found) {
        throw new Error(`card ${key} not found`);
    }

    return found;
}

function studioOn(key, workflow = 'all') {
    Alpine.data.mockClear();
    videoView();

    const [, factory] = Alpine.data.mock.calls.at(-1);
    const studio = factory(null, [], null);
    const model = card(key);
    studio.workflow = workflow;
    studio.adapter = { model: { key, name: key, granted: true, config: model.config } };
    studio.adapters = [studio.adapter];

    return studio;
}

function videoFile(name) {
    return { name, type: 'video/mp4', size: 10 };
}

function videoSlot(studio) {
    return studio.referenceSlots().find(slot => slot.inputKey === 'reference_videos');
}

describe('@video1 sur les vidéos de référence', () => {
    it('Seedance 2.5 reconnaît @video1 comme @image1', () => {
        const studio = studioOn('bytedance/seedance-2.5');
        const pattern = new RegExp(studio.tagPattern(), 'i');

        expect(studio.tagNames()).toEqual(['image', 'video']);
        expect(pattern.test('like in @video1')).toBe(true);
        expect(pattern.test('like in @image1')).toBe(true);
        expect(pattern.test('like in @audio1')).toBe(false);
    });

    it('Seedance 2.5 : les vignettes se lisent @Video1, @Video2', () => {
        const studio = studioOn('bytedance/seedance-2.5');
        studio.media = { reference_videos: [videoFile('a.mp4'), videoFile('b.mp4')] };

        expect(videoSlot(studio).referenceTag).toBe('Video');
        expect(studio.referenceItems().map(entry => studio.referenceItemLabel(entry)))
            .toEqual(['@Video1', '@Video2']);
    });

    it('Kling 4.0 dans Référence : même motif, même étiquette', () => {
        const studio = studioOn('kling/v4', 'video.reference');
        studio.media = { reference_videos: [videoFile('a.mp4'), videoFile('b.mp4')] };

        expect(studio.tagNames()).toContain('video');
        expect(new RegExp(studio.tagPattern(), 'i').test('@video2')).toBe(true);
        expect(studio.referenceItems().map(entry => studio.referenceItemLabel(entry)))
            .toEqual(['@Video1', '@Video2']);
    });

    it('le texte d’aide cite @video1 quand une zone vidéo porte une étiquette', () => {
        const studio = studioOn('bytedance/seedance-2.5');

        expect(studio.promptPlaceholder()).toBe('Use @image1 and @video1 to refer to the added files');
    });

    it('un modèle sans zone vidéo étiquetée ne change pas', () => {
        for (const key of ['minimax/h3', 'alibaba/wan-3.0']) {
            const studio = studioOn(key);

            expect(studio.mediaTagNames()).toEqual([]);
            expect(studio.tagNames()).not.toContain('video');
            expect(studio.tagPattern()).not.toMatch(/video/);
            expect(studio.promptPlaceholder()).not.toMatch(/@video1/);
        }
    });
});
