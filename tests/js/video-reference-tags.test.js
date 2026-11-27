import { readFileSync } from 'node:fs';
import { describe, expect, it, vi } from 'vitest';

// #442 — une vidéo de référence se cite @video1, comme une image se cite @image1.
// Les cartes viennent du vrai registre : si la carte perd son reference_tag, le test casse.
vi.mock('alpinejs', () => ({ default: { data: vi.fn(), store: vi.fn(() => null) } }));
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

// A Library source video is set, the model is switched through the real path, and submit()
// runs with the request intercepted: returns what was sent and the labels shown.
function submitWithLibrarySource(key, workflow, names) {
    const studio = studioOn(key, workflow);
    studio.$nextTick = callback => callback?.();
    studio.sourceVideo = { id: 'library-video', url: 'https://cdn.test/library.mp4', title: 'Library clip', origin: 'library' };
    studio.selectModel(key, { keepWorkflow: true });
    studio.media = { reference_videos: names.map(name => new File(['x'], name, { type: 'video/mp4' })) };

    let sent = null;
    studio.postBatch = vi.fn((url, body) => {
        sent = { url, body };
        return new Promise(() => {});
    });

    const labels = studio.referenceItems().map(entry => `${studio.referenceItemLabel(entry)}=${entry.item.name}`);
    studio.submit(null);

    return { labels, sent };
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

        expect(studio.promptPlaceholder()).toBe('Use @image1, @video1 to refer to the added files');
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

// Audit #442 : ce que les cinq tests ci-dessus laissaient passer.
function studioWithCard(key, config, workflow = 'all') {
    const studio = studioOn('bytedance/seedance-2.5', workflow);
    studio.adapter = { model: { key, name: key, granted: true, config } };
    studio.adapters = [studio.adapter];

    return studio;
}

/** The thumbnail label of the options pane, evaluated as Alpine would on the real slots. */
function paneLabels(studio) {
    const template = readFileSync(
        new URL('../../resources/views/snippets/studio-options-fields.twig', import.meta.url),
        'utf8',
    );
    const match = template.match(/<template x-for="\(item, index\) in slot\.items"[\s\S]*?x-text="(item\.positionLabel[^"]*)"/);
    if (!match) {
        throw new Error('thumbnail label not found in studio-options-fields.twig');
    }
    const label = new Function('item', 'slot', 'index', `return (${match[1]});`);

    return studio.referenceSlots().flatMap(slot => slot.items.map((item, index) => label(item, slot, index)));
}

describe('@video1 : les cas limites', () => {
    it('Kling 4.0 dans Créer ne propose ni zone ni étiquette vidéo', () => {
        // The zone is video.reference only (« Tous » shows every zone, as before #442).
        const studio = studioOn('kling/v4', 'video.create');

        expect(videoSlot(studio)).toBeUndefined();
        expect(studio.mediaTagNames()).toEqual([]);
        expect(studio.tagNames()).not.toContain('video');
        expect(studio.promptPlaceholder()).toBe('Use @image1 or @element1 to reference the added images');
    });

    it('les modèles à images étiquetées sans zone vidéo gardent leur texte d’aide', () => {
        const expected = {
            'bytedance/seedance-2.0/text-to-video': 'Use @image1 to reference the added images',
            'fal-ai/kling-video/o3/pro': 'Use @image1 or @element1 to reference the added images',
            'fal-ai/kling-video/v3/pro': 'Use @element1 to reference the added images',
        };

        for (const [key, placeholder] of Object.entries(expected)) {
            const studio = studioOn(key);

            expect(studio.tagNames(), key).not.toContain('video');
            expect(studio.promptPlaceholder(), key).toBe(placeholder);
        }
    });

    it('Seedance 2.5 : les images restent @Image, les vidéos @Video, chacune comptée à part', () => {
        const studio = studioOn('bytedance/seedance-2.5');
        studio.frameItems = [
            { source: 'file', file: { name: 'a.png', type: 'image/png', size: 10 } },
            { source: 'file', file: { name: 'b.png', type: 'image/png', size: 10 } },
        ];
        studio.media = { reference_videos: [videoFile('a.mp4'), videoFile('b.mp4')] };

        expect(studio.referenceItems().map(entry => studio.referenceItemLabel(entry)))
            .toEqual(['@Image1', '@Image2', '@Video1', '@Video2']);
    });

    it('le panneau d’options lit les mêmes étiquettes que la pile du composeur', () => {
        const studio = studioOn('bytedance/seedance-2.5');
        studio.frameItems = [{ source: 'file', file: { name: 'a.png', type: 'image/png', size: 10 } }];
        studio.media = { reference_videos: [videoFile('a.mp4'), videoFile('b.mp4')] };

        expect(paneLabels(studio)).toEqual(['@Image1', '@Video1', '@Video2']);
        expect(paneLabels(studio))
            .toEqual(studio.referenceItems().map(entry => studio.referenceItemLabel(entry)));
    });

    it('même règle que le serveur : hors de la famille image_urls, @video1 n’est pas une étiquette', () => {
        // normalizeReferenceTags() ne réécrit @video1 qu'en image_urls / Image / elements_also.
        const base = card('bytedance/seedance-2.5').config;
        const studio = studioWithCard('test/elements-with-videos', {
            ...base,
            frames: { ...base.frames, reference_mode: 'elements', reference_tag: 'Element' },
        });

        expect(studio.tagNames()).toEqual(['element', 'image']);
    });

    it('une vidéo de la Bibliothèque reste en mémoire, non envoyée, dans l’onglet « Tous »', () => {
        // Hors d'un outil qui prend des vidéos de référence, la source ne part pas : les numéros
        // suivent l'envoi. Ici on ne regarde que ce qui part, via le vrai submit().
        const { labels, sent } = submitWithLibrarySource('bytedance/seedance-2.5', 'all', ['a.mp4', 'b.mp4']);

        expect(sent.body.has('source_video_id')).toBe(false);
        expect(sent.body.getAll('media_reference_videos[]').map(file => file.name)).toEqual(['a.mp4', 'b.mp4']);
        expect(labels).toEqual(['@Video1=a.mp4', '@Video2=b.mp4']);
    });

    it('une vidéo de la Bibliothèque devient la première vidéo de référence : les numéros suivent l’envoi (#440)', () => {
        // Le serveur met la source en tête de video_urls : elle est @Video1, les fichiers la suivent.
        for (const key of ['bytedance/seedance-2.5', 'kling/v4']) {
            const { labels, sent } = submitWithLibrarySource(key, 'video.reference', ['a.mp4', 'b.mp4']);

            expect(sent.body.get('source_video_id'), key).toBe('library-video');
            expect(sent.body.get('source_video_target'), key).toBe('media:reference_videos');
            expect(sent.body.getAll('media_reference_videos[]').map(file => file.name), key).toEqual(['a.mp4', 'b.mp4']);
            expect(labels, key).toEqual(['@Video1=Library clip', '@Video2=a.mp4', '@Video3=b.mp4']);
        }
    });

    it('submit() envoie les vidéos dans l’ordre des vignettes, et l’invite telle que tapée', () => {
        const studio = studioOn('bytedance/seedance-2.5');
        studio.$nextTick = callback => callback?.();
        studio.prompt = 'The pose of @video2, the pace of @video1';
        const first = new File(['1'], 'first.mp4', { type: 'video/mp4' });
        const second = new File(['2'], 'second.mp4', { type: 'video/mp4' });
        studio.media = { reference_videos: [first, second] };
        let sent = null;
        studio.postBatch = vi.fn((url, body) => {
            sent = { url, body };
            return new Promise(() => {});
        });

        const labels = studio.referenceItems().map(entry => `${studio.referenceItemLabel(entry)}=${entry.item.name}`);
        studio.submit(null);

        expect(sent.url).toBe('/ai/videos');
        expect(sent.body.get('model')).toBe('bytedance/seedance-2.5');
        expect(sent.body.get('prompt')).toContain('The pose of @video2, the pace of @video1');
        expect(sent.body.getAll('media_reference_videos[]').map(file => file.name)).toEqual(['first.mp4', 'second.mp4']);
        expect(labels).toEqual(['@Video1=first.mp4', '@Video2=second.mp4']);
    });
});

describe('@video1 : texte d’aide et numérotation (retours de revue)', () => {
    it('le texte d’aide cite les étiquettes réellement actives, sans @element1 inventé', () => {
        // Seedance 2.5: image + video. Kling 4.0 (Reference): image + element + video.
        expect(studioOn('bytedance/seedance-2.5').promptPlaceholder())
            .toBe('Use @image1, @video1 to refer to the added files');
        expect(studioOn('kling/v4', 'video.reference').promptPlaceholder())
            .toBe('Use @image1, @element1, @video1 to refer to the added files');
    });

    it('une carte hors famille image_urls ne cite pas @video1 dans l’aide ni sur la vignette', () => {
        const base = card('bytedance/seedance-2.5').config;
        const studio = studioWithCard('test/elements-with-videos', {
            ...base,
            frames: { ...base.frames, reference_mode: 'elements', reference_tag: 'Element' },
        });

        expect(studio.promptPlaceholder()).toBe('Use @element1 to reference the added images');
        expect(videoSlot(studio).referenceTag).toBeNull();
    });

    it('invariant : une vidéo source hors parcours « Modifier » n’est pas envoyée, les numéros suivent les fichiers envoyés', () => {
        // The server puts a source video first in video_urls, so a sent source would shift every
        // @Video number. Whether the Studio drops it or keeps it, it must not be sent here, and
        // each label must name the file at that position in the request.
        const { labels, sent } = submitWithLibrarySource('bytedance/seedance-2.5', 'all', ['a.mp4', 'b.mp4']);
        const files = sent.body.getAll('media_reference_videos[]').map(file => file.name);

        expect(sent.body.has('source_video_id')).toBe(false);
        expect(files).toEqual(['a.mp4', 'b.mp4']);
        expect(labels).toEqual(files.map((name, index) => `@Video${index + 1}=${name}`));
    });
});

// Second audit #442: every real card meets at least two of the three conditions of
// normalizeReferenceTags(), so dropping one went unseen. One synthetic card per condition.
describe('@video1 : chacune des trois conditions du serveur suffit seule', () => {
    const cases = {
        'reference_mode image_urls seul': { reference_mode: 'image_urls', reference_tag: 'Element', elements_also: false },
        'reference_tag Image seul': { reference_mode: undefined, reference_tag: 'Image', elements_also: false },
        'elements_also seul': { reference_mode: 'elements', reference_tag: 'Element', elements_also: true },
    };

    for (const [label, frames] of Object.entries(cases)) {
        it(label, () => {
            const base = card('bytedance/seedance-2.5').config;
            const studio = studioWithCard(`test/${label}`, { ...base, frames: { ...base.frames, ...frames } });
            studio.media = { reference_videos: [videoFile('a.mp4')] };

            expect(studio.tagNames(), label).toContain('image');
            expect(studio.tagNames(), label).toContain('video');
            expect(new RegExp(studio.tagPattern(), 'i').test('@video1'), label).toBe(true);
            expect(videoSlot(studio).referenceTag, label).toBe('Video');
            expect(studio.promptPlaceholder(), label).toMatch(/@video1/);
        });
    }
});

describe('@video1 : une étiquette partagée par deux zones', () => {
    it('ne compte qu’une fois le nom de l’étiquette', () => {
        const base = card('bytedance/seedance-2.5').config;
        const second = { ...base.media_inputs[0], key: 'more_videos', field: 'more_video_urls' };
        const studio = studioWithCard('test/two-video-zones', { ...base, media_inputs: [...base.media_inputs, second] });

        expect(studio.activeMediaInputs().filter(input => input.reference_tag === 'Video')).toHaveLength(2);
        expect(studio.mediaTagNames()).toEqual(['video']);
        expect(studio.tagNames()).toEqual(['image', 'video']);
    });
});
