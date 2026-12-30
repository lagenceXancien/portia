import { afterAll, beforeAll, describe, expect, it } from 'vitest';
import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';

const root = path.resolve(__dirname, '../..');
const script = path.join(root, 'scripts/references-table.js');
const header = '| Modèle | Clé | Type | Service | Famille | Références acceptées |';
const kindLabels = { image: 'image', video: 'vidéo', audio: 'audio' };

// The script reads <its dir>/../config/registry/base.json, so a copy of it
// next to a fixture registry runs the real code on data we control.
const fixture = {
    directory: [
        {
            key: 'zeta',
            models: [
                { key: 'z-text', type: 'llm', name: 'Text model', config: { images: { limit: 4 } } },
                // Its key sorts before every alpha key: only the service puts it after them.
                { key: 'a-early', type: 'video', name: 'Early', config: { images: { limit: 1 } } },
                {
                    key: 'z-vid',
                    type: 'video',
                    name: 'Pipe | Video',
                    config: {
                        product: { family: 'Fam' },
                        frames: { limit: 2, mime: ['image/png'] },
                        media_inputs: [
                            { key: 'ref_videos', label: 'Vidéos', limit: 3, mime: ['video/mp4', 'image/png'], required: true },
                            { key: 'ref_audio', mime: 'audio/mpeg' },
                        ],
                    },
                },
            ],
        },
        {
            key: 'alpha',
            models: [
                { key: 'a-img', type: 'image', name: 'Image A', config: { images: { limit: 5, mime: ['image/png'] } } },
                { key: 'a-none', type: 'image', name: 'Nothing', config: {} },
                { key: 'a-keys', type: 'video', name: 'Keyframes', config: { frames: { limit: 3, mime: 'image/jpeg' } } },
                { key: 'a-start', type: 'video', name: 'Start', config: { frames: { limit: 1, mime: ['image/png'] } } },
                { key: 'a-solo', type: 'video', name: 'Solo', config: { frames: {} } },
                { key: 'a-mode', type: 'video', name: 'Mode', config: { frames: { limit: 2, mode: 'reference' } } },
                { key: 'a-endp', type: 'video', name: 'Endpoint', config: { frames: { limit: 4, endpoint_reference: 'x/ref' } } },
                { key: 'a-rmode', type: 'video', name: 'RefMode', config: { frames: { limit: 1, reference_mode: true } } },
                { key: 'a-roles', type: 'video', name: 'Roles', config: { frames: { limit: 9, endpoint_reference: 'x/ref', roles: ['start', 'end', 'reference'] } } },
            ],
        },
    ],
};

function run(cwdRoot) {
    return execFileSync(process.execPath, [path.join(cwdRoot, 'scripts/references-table.js')], { encoding: 'utf8' });
}

// Splits a printed table row into its cells, keeping escaped pipes inside a cell.
function cells(line) {
    return line.slice(2, -2).split(/ (?<!\\)\| /).map(cell => cell.replace(/\\\|/g, '|'));
}

// Rows of the printed table keyed by model key, each with its references cell split per zone.
function table(output) {
    const lines = output.trim().split(/\r?\n/);
    const rows = {};

    for (const line of lines.slice(2)) {
        if (!line.startsWith('| ')) break;
        const [name, key, type, service, family, references] = cells(line);
        rows[key.replace(/`/g, '')] = {
            name, type, service, family,
            zones: references === 'aucune' ? [] : references.split(' ; '),
        };
    }

    return { lines, rows };
}

let dir;

beforeAll(() => {
    dir = fs.mkdtempSync(path.join(os.tmpdir(), 'refs-table-'));
    fs.mkdirSync(path.join(dir, 'scripts'));
    fs.mkdirSync(path.join(dir, 'config/registry'), { recursive: true });
    fs.copyFileSync(script, path.join(dir, 'scripts/references-table.js'));
    fs.writeFileSync(path.join(dir, 'config/registry/base.json'), JSON.stringify(fixture));
});

afterAll(() => {
    if (dir) fs.rmSync(dir, { recursive: true, force: true });
});

describe('scripts/references-table.js on a fixture registry', () => {
    it('keeps image and video models only, sorted by type, service, key', () => {
        const { lines } = table(run(dir));

        expect(lines[0]).toBe(header);
        expect(Object.keys(table(run(dir)).rows)).toEqual([
            'a-img', 'a-none', 'a-endp', 'a-keys', 'a-mode', 'a-rmode', 'a-roles', 'a-solo', 'a-start', 'a-early', 'z-vid',
        ]);
    });

    it('classifies frames: one is a start, a pair is start/end, more are keyframes, a reference flag wins', () => {
        const { rows } = table(run(dir));

        expect(rows['a-start'].zones).toEqual(['Frames (1), départ, image']);
        expect(rows['a-solo'].zones).toEqual(['Frames, départ']);
        expect(rows['z-vid'].zones[0]).toBe('Frames (2), départ/fin, image');
        expect(rows['a-keys'].zones).toEqual(['Frames (3), images clés, image']);
        expect(rows['a-mode'].zones).toEqual(['Frames (2), référence']);
        expect(rows['a-endp'].zones).toEqual(['Frames (4), référence']);
        expect(rows['a-rmode'].zones).toEqual(['Frames (1), référence']);
        // The roles a card lets the user give (#443) are printed with its frames; none, nothing.
        expect(rows['a-roles'].zones).toEqual(['Frames (9), référence, rôles départ/fin/référence']);
    });

    it('prints a Markdown row per model with limits, types, labels and the required flag, then the counts', () => {
        const { lines } = table(run(dir));

        expect(lines).toContain('| Image A | `a-img` | image | alpha |  | Images (5), image |');
        expect(lines).toContain('| Nothing | `a-none` | image | alpha |  | aucune |');
        expect(lines).toContain('| Pipe \\| Video | `z-vid` | vidéo | zeta | Fam | '
            + 'Frames (2), départ/fin, image ; Vidéos (3), image/vidéo, requis ; ref_audio, audio |');
        expect(lines).toContain('| Early | `a-early` | vidéo | zeta |  | Images (1) |');
        expect(lines.at(-1)).toBe('11 modèles image/vidéo, 1 sans aucune référence.');
    });
});

describe('scripts/references-table.js on the real registry', () => {
    const registry = JSON.parse(fs.readFileSync(path.join(root, 'config/registry/base.json'), 'utf8'));
    const models = registry.directory
        .flatMap(service => service.models || [])
        .filter(model => model.type === 'image' || model.type === 'video');
    const zonesOf = model => {
        const config = model.config || {};
        return [
            ...(config.images ? [['images', config.images]] : []),
            ...(config.frames ? [['frames', config.frames]] : []),
            ...(config.media_inputs || []).map(input => [`media_inputs.${input.key}`, input]),
        ];
    };
    let rows;
    let lines;

    beforeAll(() => {
        ({ rows, lines } = table(run(root)));
    });

    it('lists every image and video model with every declared reference', () => {
        expect(Object.keys(rows)).toHaveLength(models.length);
        for (const model of models) {
            expect(rows[model.key]?.zones.length, model.key).toBe(zonesOf(model).length);
        }
        expect(lines.at(-1)).toMatch(new RegExp(`^${models.length} modèles image/vidéo, \\d+ sans aucune référence\\.$`));
    });

    it('prints each limit as a positive whole number', () => {
        const offenders = Object.entries(rows).flatMap(([key, row]) => row.zones
            .filter(zone => /\(/.test(zone) && !/\((?:[1-9]\d*)\)/.test(zone))
            .map(zone => `${key}: ${zone}`));

        expect(offenders).toEqual([]);
    });

    it('prints for every zone the known types of its mime: image, video or audio', () => {
        const offenders = [];

        for (const model of models) {
            zonesOf(model).forEach(([name, form], index) => {
                const mimes = form.mime === undefined ? [] : [].concat(form.mime);
                const expected = Object.keys(kindLabels)
                    .filter(kind => mimes.some(mime => String(mime).split('/')[0] === kind))
                    .map(kind => kindLabels[kind])
                    .join('/');
                const printed = rows[model.key].zones[index].split(', ')
                    .find(part => part.split('/').every(kind => Object.values(kindLabels).includes(kind)));
                if (!expected || printed !== expected) {
                    offenders.push(`${model.key} ${name}: ${JSON.stringify(mimes)} printed as ${JSON.stringify(printed)}`);
                }
            });
        }

        expect(offenders).toEqual([]);
    });
});
