import { describe, expect, it, vi } from 'vitest';
import fs from 'node:fs';
import path from 'node:path';

vi.mock('alpinejs', () => ({ default: { data: vi.fn() } }));
vi.mock('../../resources/assets/js/app/api.js', () => ({
    default: { get: vi.fn(), post: vi.fn(), delete: vi.fn() },
}));
vi.mock('../../resources/assets/js/base/toast.js', () => ({
    toast: { show: vi.fn(), success: vi.fn(), error: vi.fn() },
}));

import { modelParamBindings } from '../../resources/assets/js/app/model-params.js';

const root = path.resolve(__dirname, '../..');
const read = relative => fs.readFileSync(path.join(root, relative), 'utf8');

function studio(slots) {
    const opened = [];
    const clicked = [];

    global.document = { querySelector: selector => ({ click: () => clicked.push(selector) }) };

    const panel = {
        ...modelParamBindings(),
        referenceSlots: () => slots,
        openReferenceLibrary: slot => opened.push(slot.key),
    };

    return { panel, opened, clicked };
}

const withLibrary = { key: 'frames', label: 'Images clés', nextTitle: 'Image de fin', supportsLibrary: true, canAdd: true, items: [] };
const withoutLibrary = { key: 'media:audio', label: 'Audio', supportsLibrary: false, canAdd: true, items: [] };

/**
 * Lot B — le clic pose la question.
 *
 * Cliquer sur une zone de référence ouvrait le disque dur d'autorité. Le choix
 * depuis la Bibliothèque existait, réduit à une pastille de vingt pixels sans
 * libellé : les testeurs téléchargeaient une image générée pour la réimporter
 * aussitôt.
 */
describe('adding a reference asks where it comes from', () => {
    it('offers the choice in the composer "+" menu, named after the frame it will fill', () => {
        const { panel } = studio([withLibrary]);
        global.window = { modal: { open: () => {}, close: () => {} } };

        panel.addReference();

        expect(panel.referenceMenuOpen).toBe(true);
        expect(panel.referenceActions().map(action => [action.source, action.label]))
            .toEqual([['file', 'Image de fin'], ['library', 'Image de fin']]);
    });

    it('opens the menu even when there is only one answer (#648: the menu also frames the creation)', () => {
        // V5's « + » opened the disk straight away for a zone with no library source.
        const { panel, clicked } = studio([withoutLibrary]);
        global.window = { modal: { open: () => {}, close: () => {} } };

        panel.addReference();

        expect(panel.referenceMenuOpen).toBe(true);
        expect(clicked).toEqual([]);
        // One row for the zone; no library for it, so the row goes to the device.
        expect(panel.plusAddActions().map(action => [action.key, action.label, action.supportsLibrary])).toEqual([['media:audio', 'Audio', false]]);
    });

    it('hands the chosen zone to the library picker', () => {
        const { panel, opened } = studio([withLibrary]);

        panel.runReferenceAction(panel.referenceActions().find(action => action.source === 'library'));

        expect(opened).toEqual(['frames']);
        expect(panel.referenceMenuOpen).toBe(false);
    });

    it('clicks the file field of that same zone for the computer', () => {
        const { panel, clicked } = studio([withLibrary]);

        panel.runReferenceAction(panel.referenceActions().find(action => action.source === 'file'));

        expect(clicked).toEqual(['[id="reference-input-frames"]']);
    });

    it('says so once every zone is full, through a row of the menu, not by opening the options itself (#648)', () => {
        const opened = [];
        const { panel } = studio([{ ...withLibrary, canAdd: false }]);
        global.window = { modal: { open: name => opened.push(name), close: () => {} } };

        panel.addReference();

        expect(panel.referenceMenuOpen).toBe(true);
        expect(opened).toEqual([]);
        expect(panel.plusHasZones()).toBe(true);
        expect(panel.plusAddActions()).toEqual([]);
        expect(panel.plusZonesFull()).toBe(true);
    });
});

describe('the composer carries the zones', () => {
    const template = read('resources/views/snippets/composer-attachments.twig');
    const plus = read('resources/views/snippets/studio-plus-menu.twig');

    it('keeps one file field per zone, which the « from the device » row opens; the « + » lives in its own menu (#648)', () => {
        expect(template).toContain(':id="`reference-input-${slot.key}`"');
        expect(template).not.toContain('addReference()');
        expect(plus).toContain('@click="addReference()"');
        expect(plus).toContain('x-for="action in plusAddActions()"');
    });

    it('mounts it in both studios that show references', () => {
        for (const studioName of ['imagine', 'video']) {
            expect(read(`resources/views/templates/app/${studioName}.twig`), studioName)
                .toContain('attachments: true');
        }
    });
});
