import fs from 'node:fs';
import path from 'node:path';
import { beforeEach, describe, expect, it } from 'vitest';
import { adapterLine, groupPickerAdapters, studioModelPickerBindings } from '../../resources/assets/js/app/model-picker.js';
import { activeModelConfig } from '../../resources/assets/js/app/model-workflows.js';

/*
 * C3 (02/11): the studios' picker groups the models by maker then line, the
 * newest first, the older versions folded away. These read the real
 * catalogue: a card that loses its family, its maker or its release month
 * moves, and they say so.
 */
const registry = JSON.parse(fs.readFileSync(path.resolve(__dirname, '../../config/registry/base.json'), 'utf8'));
const cards = type => registry.directory
    .flatMap(service => (service.models || []).filter(model => model.type === type))
    .map(model => ({ model: { ...model, granted: true } }));
const videos = cards('video');
const keys = list => list.map(adapter => adapter.model.key);

/** Every section open: what the user sees once they have opened them all. */
function allOpen(adapters) {
    const { groups } = groupPickerAdapters(adapters);

    return new Set(groups.flatMap(group => [group.key, ...group.lines.map(line => line.previousKey)]));
}

const byName = query => adapter => adapter.model.name.toLowerCase().includes(query);

describe('the line of a card', () => {
    it('is its family without the version', () => {
        const line = name => adapterLine({ model: { name: 'x', config: { product: { family: name } } } });

        expect(['Kling 4.0', 'Kling O3', 'Kling 2.6 Pro', 'FLUX.1 [pro]', 'FLUX 1.1 [pro]', 'Nano Banana 2', 'Hailuo H3'].map(line))
            .toEqual(['Kling', 'Kling', 'Kling', 'FLUX', 'FLUX', 'Nano Banana', 'Hailuo']);
        // Nothing to cut: the family is the line.
        expect(line('Background Remover')).toBe('Background Remover');
    });

    it('is read from the name when the card has no family', () => {
        expect(adapterLine({ model: { name: 'Kling 3.0 Turbo Pro', config: {} } })).toBe('Kling');
    });
});

describe('the studios\' picker on the real video catalogue', () => {
    let picker;
    let kuaishou;
    let kling;

    beforeEach(() => {
        picker = groupPickerAdapters(videos, { open: allOpen(videos) });
        kuaishou = picker.groups.find(group => group.label === 'Kuaishou');
        kling = kuaishou?.lines.find(line => line.label === 'Kling');
    });

    it('puts Kling 4.0 first under Kuaishou > Kling, its Edit beside it', () => {
        expect(kuaishou.lines[0].label).toBe('Kling');
        expect(keys(kling.current)).toEqual(['kling/v4', 'kling/v4/video-to-video/edit']);
    });

    it('folds every older Kling under the previous versions, the newest first', () => {
        expect(kling.previous).toHaveLength(23);
        expect(keys(kling.previous)).toContain('fal-ai/kling-video/v3/pro');
        expect(keys(kling.previous)).toContain('fal-ai/kling-video/v1.6/standard');

        const months = kling.previous.map(adapter => adapter.model.config?.product?.released || '');
        // Every Kling card has its month (C2): the newest folded one comes first, Kling 1.6 last.
        expect(months.every(Boolean)).toBe(true);
        expect(months).toEqual([...months].sort().reverse());
        expect(keys(kling.previous).slice(-2).sort()).toEqual(['fal-ai/kling-video/v1.6/pro', 'fal-ai/kling-video/v1.6/standard']);
    });

    it('keeps the folded versions out of the results while they are closed', () => {
        const folded = groupPickerAdapters(videos, { open: new Set([kuaishou.key]) });
        const line = folded.groups.find(group => group.key === kuaishou.key).lines.find(entry => entry.label === 'Kling');

        expect(line.previousOpen).toBe(false);
        expect(keys(folded.results)).toContain('kling/v4');
        expect(keys(folded.results)).not.toContain('fal-ai/kling-video/v3/pro');
    });

    it('lists the makers in alphabetical order, all closed until opened', () => {
        const closed = groupPickerAdapters(videos);
        const labels = closed.groups.map(group => group.label);

        expect(labels).toEqual(expect.arrayContaining(['Alibaba', 'ByteDance', 'Google', 'Kuaishou', 'xAI']));
        expect(labels).toEqual([...labels].sort((left, right) => left.localeCompare(right, 'fr')));
        expect(closed.groups.every(group => !group.open)).toBe(true);
        expect(closed.results).toEqual([]);
    });

    it('folds nothing in a line that has no date at all', () => {
        // Every real video card has its month now (C2): two undated families stand for a card added without one.
        // Zeta 2 leads by its name and states a higher version than Zeta 1, which a dated line would fold.
        const card = (key, name, family) => ({ model: { key, name, type: 'video', granted: true, config: { product: { brand: 'Acme', family } } } });
        const [line] = groupPickerAdapters([card('zeta-1', 'Zeta Classic', 'Zeta 1'), card('zeta-2', 'Zeta 2', 'Zeta 2')]).groups[0].lines;

        expect(line.previous).toEqual([]);
        expect(keys(line.current)).toEqual(['zeta-2', 'zeta-1']);
    });

    it('marks the sections that hold the selected model', () => {
        const selected = groupPickerAdapters(videos, { selectedKey: 'fal-ai/kling-video/v2.6/pro' });
        const group = selected.groups.find(entry => entry.selected);
        const line = group.lines.find(entry => entry.previousSelected);

        expect([group.label, line.label]).toEqual(['Kuaishou', 'Kling']);
        expect(selected.groups.filter(entry => entry.selected)).toHaveLength(1);
    });
});

describe('a search in the picker', () => {
    it('opens only the groups that match, Kling 4.0 first', () => {
        const found = groupPickerAdapters(videos, { query: 'kling', matches: byName('kling') });

        expect(found.groups.map(group => group.label)).toEqual(['Kuaishou']);
        expect(found.groups[0].open).toBe(true);
        expect(found.groups[0].lines.every(line => line.previousOpen)).toBe(true);
        expect(found.results[0].model.key).toBe('kling/v4');
        // The 25 cards of the Kling line, then Kling Lip Sync in its own line.
        expect(found.groups[0].lines.map(line => line.label)).toEqual(['Kling', 'Lip Sync']);
        expect(found.results).toHaveLength(26);
    });

    it('leaves the previous versions where they are when only one of them matches', () => {
        const found = groupPickerAdapters(videos, { query: 'kling 2.6', matches: byName('kling 2.6') });
        const line = found.groups[0].lines[0];

        expect(line.current).toEqual([]);
        expect(keys(line.previous)).toEqual(['fal-ai/kling-video/v2.6/pro']);
        expect(keys(found.results)).toEqual(['fal-ai/kling-video/v2.6/pro']);
    });

    it('hides the pinned models, which sit in their groups anyway', () => {
        const pinned = videos.map(adapter => (adapter.model.key === 'kling/v4' ? { ...adapter, pinned: true } : adapter));

        expect(keys(groupPickerAdapters(pinned).pinned)).toEqual(['kling/v4']);
        expect(groupPickerAdapters(pinned, { query: 'kling', matches: byName('kling') }).pinned).toEqual([]);
    });
});

describe('the rows of the picker', () => {
    const host = adapters => ({
        ...studioModelPickerBindings(),
        query: '',
        adapter: null,
        workflowAdapters: () => adapters,
        search: (query, adapter) => adapter.model.name.toLowerCase().includes(query),
        adapterDisplayName: adapter => adapter.model.name,
    });
    const card = key => videos.find(adapter => adapter.model.key === key);

    it('say how many references a model takes, and of which kind', () => {
        const picker = host(videos);
        const references = { model: { key: 'refs', name: 'Refs', config: { images: { limit: 4, mime: ['image/png'] }, media_inputs: [{ key: 'clip', mime: ['video/mp4'] }] } } };

        expect(picker.adapterRowChips(references)).toEqual([
            { key: 'refs', label: 'Refs 5' },
            { key: 'kinds', label: 'Image · Video' },
        ]);
        expect(picker.adapterRowChips({ model: { key: 'none', name: 'None', config: {} } })).toEqual([{ key: 'refs', label: 'No refs' }]);
    });

    it('count the references the studio\'s own form offers for that model', () => {
        const picker = { ...host(videos), activeModelConfig: () => ({ frames: { limit: 2 } }) };

        expect(picker.adapterRowChips(card('kling/v4'))[0].label).toBe('Refs 2');
    });

    it('count the most references one generation takes, a shared field once', () => {
        const images = cards('image');
        const refs = (list, key, workflow, kind) => {
            const picker = { ...host(list), activeModelConfig: adapter => activeModelConfig(adapter, workflow, kind) };

            return picker.adapterRowChips(list.find(adapter => adapter.model.key === key))[0].label;
        };

        // Kling 4.0's frames and reference images both fill `image_urls`, of 10.
        expect(refs(videos, 'kling/v4', 'video.create', 'video')).toBe('Refs 10');
        expect(refs(videos, 'kling/v4', 'video.reference', 'video')).toBe('Refs 15');
        // Kling 3.0 4K: a start, an end and two elements (#290).
        expect(refs(videos, 'fal-ai/kling-video/v3/4k', 'video.create', 'video')).toBe('Refs 4');
        expect(refs(images, 'fal-ai/flux-pro/v1.1', 'image.create', 'image')).toBe('Refs 1');
        expect(refs(images, 'fal-ai/flux/dev', 'image.create', 'image')).toBe('No refs');
        // Under « All », only the zones one tool sends together add up: Kling O1's
        // frames (Create) and references (Reference) never leave at once.
        expect(refs(videos, 'fal-ai/kling-video/o1/image-to-video', 'all', 'video')).toBe('Refs 7');
        // GPT Image 2 edits with its 10 images and the mask, which Create leaves out.
        expect(refs(images, 'openai/gpt-image-2', 'all', 'image')).toBe('Refs 11');
        expect(refs(images, 'openai/gpt-image-2', 'image.create', 'image')).toBe('Refs 10');
    });

    it('show the version unless the name already says it', () => {
        const picker = host(videos);

        expect(picker.adapterVersion(card('fal-ai/kling-video/v2.5-turbo/pro'))).toBe('2.5 Turbo Pro');
        expect(picker.adapterVersion(card('kling/v4'))).toBe('');
    });

    it('find a maker by its name, which the studio\'s own search does not read', () => {
        const picker = host(videos);
        const found = picker.groupedWorkflowAdapters('kuaishou');

        expect(found.groups.map(group => group.label)).toEqual(['Kuaishou']);
    });
});

/*
 * What the tests above left open. Each one fails on its own when the
 * behaviour it names is taken out of model-picker.js.
 */
describe('the picker, on the rules the first tests did not pin down', () => {
    const images = cards('image');
    const lineOf = (groups, brand, label) => groups.find(group => group.label === brand).lines.find(line => line.label === label);
    const retire = (list, retired) => list.map(adapter => (retired.includes(adapter.model.key)
        ? { model: { ...adapter.model, attributes: { ...adapter.model.attributes, deprecated: true } } }
        : adapter));

    it('keeps an undated newer version among the current ones, rather than folding it under an older one', () => {
        // Every real card has its month now (C2): Xeno 3.0 stands for a new version added before its month is known.
        const card = (key, family, released) => ({ model: { key, name: family, type: 'video', granted: true, config: { product: { brand: 'Acme', family, ...(released ? { released } : {}) } } } });
        const { groups } = groupPickerAdapters([card('xeno-2.1', 'Xeno 2.1', '2025-02'), card('xeno-3.0', 'Xeno 3.0', null), card('xeno-2.2', 'Xeno 2.2', '2025-07')]);
        const xeno = lineOf(groups, 'Acme', 'Xeno');

        // It follows the dated cards, but it is no previous version of Xeno 2.2.
        expect(keys(xeno.current)).toEqual(['xeno-2.2', 'xeno-3.0']);
        expect(keys(xeno.previous)).toEqual(['xeno-2.1']);
    });

    it('sorts the lines of a maker by their newest month, not by name', () => {
        const { groups } = groupPickerAdapters(images);

        // Kling Image (2026-02) is newer than the Kling line, whose only image is Kling O1 Image (2025-12).
        expect(groups.find(group => group.label === 'Kuaishou').lines.map(line => line.label)).toEqual(['Kling Image', 'Kling']);
    });

    it('dates a card without a month by the newest month of its family', () => {
        const card = (key, name, released) => ({ model: { key, name, granted: true, config: { product: { family: 'Xeno 2', ...(released ? { released } : {}) } } } });
        const list = [card('a', 'Xeno 2 A', '2025-01'), card('b', 'Xeno 2 B', '2025-06'), card('z', 'Xeno 2 Z', null)];

        // Z has no month: it is as new as B, the family's newest, so it comes before A.
        expect(keys(groupPickerAdapters(list).groups[0].lines[0].current)).toEqual(['b', 'z', 'a']);
    });

    it('moves a retired current version to the end of the previous ones', () => {
        const { groups } = groupPickerAdapters(retire(videos, ['kling/v4/video-to-video/edit']));
        const kling = lineOf(groups, 'Kuaishou', 'Kling');

        expect(keys(kling.current)).toEqual(['kling/v4']);
        expect(keys(kling.previous).at(-1)).toBe('kling/v4/video-to-video/edit');
    });

    it('makes the newest version still offered the current one when the newest is retired', () => {
        const { groups } = groupPickerAdapters(retire(videos, ['kling/v4', 'kling/v4/video-to-video/edit']));
        const kling = lineOf(groups, 'Kuaishou', 'Kling');

        expect(keys(kling.current)).not.toContain('kling/v4');
        expect(kling.current.length).toBeGreaterThan(0);
        expect(kling.current.every(adapter => !adapter.model.attributes?.deprecated)).toBe(true);
        expect(keys(kling.previous).slice(-2).sort()).toEqual(['kling/v4', 'kling/v4/video-to-video/edit']);
    });

    it('counts the cards of a maker, not its lines', () => {
        const kuaishou = groupPickerAdapters(videos).groups.find(group => group.label === 'Kuaishou');

        expect(kuaishou.count).toBe(26);
    });

    it('never pins a model outside the plan', () => {
        const pinned = videos.map(adapter => (['kling/v4', 'fal-ai/kling-video/v3/pro'].includes(adapter.model.key)
            ? { pinned: true, model: { ...adapter.model, granted: adapter.model.key === 'kling/v4' } }
            : adapter));

        expect(keys(groupPickerAdapters(pinned).pinned)).toEqual(['kling/v4']);
    });

    it('finds what the studio\'s own search finds, such as a word of the description', () => {
        const picker = {
            ...studioModelPickerBindings(),
            query: '',
            adapter: null,
            workflowAdapters: () => videos,
            search: (query, adapter) => adapter.model.key === 'kling/v4' && query === 'thirty seconds',
            adapterDisplayName: adapter => adapter.model.name,
        };

        expect(keys(picker.groupedWorkflowAdapters('thirty seconds').results)).toEqual(['kling/v4']);
    });

    it('takes images in a zone that names no file type', () => {
        const picker = { ...studioModelPickerBindings(), activeModelConfig: () => ({ frames: { limit: 2 } }) };

        expect(picker.adapterRowChips(videos[0])).toEqual([
            { key: 'refs', label: 'Refs 2' },
            { key: 'kinds', label: 'Image' },
        ]);
    });
});
