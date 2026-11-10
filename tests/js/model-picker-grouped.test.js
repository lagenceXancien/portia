import fs from 'node:fs';
import path from 'node:path';
import { beforeEach, describe, expect, it } from 'vitest';
import { adapterLine, groupPickerAdapters, studioModelPickerBindings } from '../../resources/assets/js/app/model-picker.js';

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
        // Kling 3.0 4K has no month of its own: it is dated by its family, February 2026.
        expect(keys(kling.previous).indexOf('fal-ai/kling-video/v3/4k')).toBeLessThan(keys(kling.previous).indexOf('fal-ai/kling-video/o1/image-to-video'));
        const dated = months.filter(Boolean);
        expect(dated).toEqual([...dated].sort().reverse());
        // The two Turbo cards have neither a month nor a family: they close the list.
        expect(keys(kling.previous).slice(-2).sort()).toEqual(['fal-ai/kling-video/v3/turbo/pro', 'fal-ai/kling-video/v3/turbo/standard']);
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
        const grok = picker.groups.find(group => group.label === 'xAI').lines.find(line => line.label === 'Grok Video');

        expect(grok.previous).toEqual([]);
        expect(grok.current.length).toBeGreaterThan(1);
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
