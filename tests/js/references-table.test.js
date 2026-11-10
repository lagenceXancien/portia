import { afterAll, beforeAll, describe, expect, it } from 'vitest';
import { execFileSync, execSync, spawnSync } from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';

const root = path.resolve(__dirname, '../..');
const script = path.join(root, 'scripts/references-table.js');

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
                        frames: { limit: 2 },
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
                // No name: the row is named after its key.
                { key: 'a-none', type: 'image', config: {} },
                { key: 'a-keys', type: 'video', name: 'Keyframes', config: { frames: { limit: 3 } } },
                { key: 'a-solo', type: 'video', name: 'Solo', config: { frames: {} } },
                { key: 'a-mode', type: 'video', name: 'Mode', config: { frames: { limit: 2, mode: 'reference' } } },
                { key: 'a-endp', type: 'video', name: 'Endpoint', config: { frames: { limit: 4, endpoint_reference: 'x/ref' } } },
                { key: 'a-rmode', type: 'video', name: 'RefMode', config: { frames: { limit: 1, reference_mode: true } } },
            ],
        },
    ],
};

let dir;

function run(cwdRoot, ...args) {
    return execFileSync(process.execPath, [path.join(cwdRoot, 'scripts/references-table.js'), ...args], { encoding: 'utf8' });
}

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
    const json = () => JSON.parse(run(dir, '--json'));
    const byKey = () => Object.fromEntries(json().map(row => [row.key, row]));

    it('keeps image and video models only, sorted by type, service, key', () => {
        expect(json().map(row => row.key)).toEqual([
            'a-img', 'a-none', 'a-endp', 'a-keys', 'a-mode', 'a-rmode', 'a-solo', 'a-early', 'z-vid',
        ]);
    });

    it('classifies frames: a pair is start/end, more are keyframes, a reference flag wins', () => {
        const rows = byKey();
        const mode = key => rows[key].references.find(ref => ref.source === 'frames').mode;

        expect(mode('z-vid')).toBe('départ/fin');
        expect(mode('a-solo')).toBe('départ/fin');
        expect(mode('a-keys')).toBe('images clés');
        expect(mode('a-mode')).toBe('référence');
        expect(mode('a-endp')).toBe('référence');
        expect(mode('a-rmode')).toBe('référence');
        expect(rows['a-solo'].references[0].limit).toBeNull();
    });

    it('reads limits, kinds from mime, labels and required flag of each reference', () => {
        const rows = byKey();

        expect(rows['a-img'].references).toEqual([
            { source: 'images', label: 'Images', limit: 5, kinds: ['image'] },
        ]);
        expect(rows['z-vid'].family).toBe('Fam');
        expect(rows['z-vid'].service).toBe('zeta');
        expect(rows['z-vid'].references).toEqual([
            { source: 'frames', label: 'Frames', limit: 2, mode: 'départ/fin', kinds: [] },
            { source: 'media_inputs', key: 'ref_videos', label: 'Vidéos', limit: 3, kinds: ['image', 'video'], required: true },
            { source: 'media_inputs', key: 'ref_audio', label: 'ref_audio', limit: null, kinds: ['audio'], required: false },
        ]);
        expect(rows['a-none'].references).toEqual([]);
    });

    it('prints a Markdown row per model and the counts', () => {
        const lines = run(dir).trim().split(/\r?\n/);

        expect(lines[0]).toBe('| Modèle | Clé | Type | Service | Famille | Références acceptées |');
        expect(lines).toContain('| Image A | `a-img` | image | alpha |  | Images (5) |');
        expect(lines).toContain('| a-none | `a-none` | image | alpha |  | aucune |');
        expect(lines).toContain('| Keyframes | `a-keys` | vidéo | alpha |  | Frames (3), images clés |');
        expect(lines).toContain('| Pipe \\| Video | `z-vid` | vidéo | zeta | Fam | '
            + 'Frames (2), départ/fin ; Vidéos (3), image/vidéo, requis ; ref_audio, audio |');
        expect(lines).toContain('| Early | `a-early` | vidéo | zeta |  | Images (1) |');
        expect(lines.at(-1)).toBe('9 modèles image/vidéo, 1 sans aucune référence.');
    });
});

describe('scripts/references-table.js on the real registry', () => {
    const registry = JSON.parse(fs.readFileSync(path.join(root, 'config/registry/base.json'), 'utf8'));
    const models = registry.directory
        .flatMap(service => service.models || [])
        .filter(model => model.type === 'image' || model.type === 'video');

    it('lists every image and video model with every declared reference', () => {
        const rows = JSON.parse(run(root, '--json'));

        expect(rows).toHaveLength(models.length);
        const declared = models.reduce((sum, model) => {
            const config = model.config || {};
            return sum + (config.images ? 1 : 0) + (config.frames ? 1 : 0) + (config.media_inputs || []).length;
        }, 0);
        expect(rows.reduce((sum, row) => sum + row.references.length, 0)).toBe(declared);
        for (const row of rows) {
            for (const reference of row.references) {
                if (reference.source === 'media_inputs') expect(reference.kinds.length).toBeGreaterThan(0);
            }
        }
    });

    // Moved from registry-references.test.js: the same data rules, read
    // through what the script prints rather than through a copy of its logic.
    it('prints each limit as a positive whole number or null', () => {
        const offenders = JSON.parse(run(root, '--json')).flatMap(row => row.references
            .filter(ref => ref.limit !== null && !(Number.isInteger(ref.limit) && ref.limit > 0))
            .map(ref => `${row.key} ${ref.source}: ${JSON.stringify(ref.limit)}`));

        expect(offenders).toEqual([]);
    });

    it('prints a kind for every declared mime, all of them image, video or audio', () => {
        const rows = Object.fromEntries(JSON.parse(run(root, '--json')).map(row => [row.key, row]));
        const offenders = [];

        for (const model of models) {
            const config = model.config || {};
            const forms = [
                ...(config.images ? [['images', config.images]] : []),
                ...(config.frames ? [['frames', config.frames]] : []),
                ...(config.media_inputs || []).map(input => [`media_inputs.${input.key}`, input]),
            ];
            forms.forEach(([name, form], index) => {
                if (form.mime === undefined) return;
                const mimes = Array.isArray(form.mime) ? form.mime : [form.mime];
                const expected = [...new Set(mimes.map(mime => String(mime).split('/')[0]))].sort();
                const printed = [...rows[model.key].references[index].kinds].sort();
                if (JSON.stringify(printed) !== JSON.stringify(expected)) {
                    offenders.push(`${model.key} ${name}: ${JSON.stringify(mimes)} printed as ${JSON.stringify(printed)}`);
                }
            });
        }

        expect(offenders).toEqual([]);
    });

    it('ends the Markdown with the model count', () => {
        const lines = run(root).trim().split(/\r?\n/);

        expect(lines.at(-1)).toMatch(new RegExp(`^${models.length} modèles image/vidéo, \\d+ sans aucune référence\\.$`));
    });
});

describe('scripts/references-table.js on an unreadable registry', () => {
    it('exits 1 and names the file when base.json is not valid JSON', () => {
        const broken = fs.mkdtempSync(path.join(os.tmpdir(), 'refs-table-broken-'));
        try {
            fs.mkdirSync(path.join(broken, 'scripts'));
            fs.mkdirSync(path.join(broken, 'config/registry'), { recursive: true });
            fs.copyFileSync(script, path.join(broken, 'scripts/references-table.js'));
            fs.writeFileSync(path.join(broken, 'config/registry/base.json'), '{ "directory": [');

            const result = spawnSync(process.execPath, [path.join(broken, 'scripts/references-table.js')], { encoding: 'utf8' });

            expect(result.status).toBe(1);
            expect(result.stdout).toBe('');
            expect(result.stderr).toMatch(/^config\/registry\/base\.json is not valid JSON: /);
        } finally {
            fs.rmSync(broken, { recursive: true, force: true });
        }
    });
});

describe('npm run qa:references', () => {
    it('runs the script and prints the table of the real registry', () => {
        const pkg = JSON.parse(fs.readFileSync(path.join(root, 'package.json'), 'utf8'));
        expect(pkg.scripts['qa:references']).toBe('node scripts/references-table.js');

        const output = execSync('npm run --silent qa:references', { cwd: root, encoding: 'utf8' });

        expect(output).toBe(run(root));
        expect(output.split(/\r?\n/)[0]).toBe('| Modèle | Clé | Type | Service | Famille | Références acceptées |');
    }, 60000);
});
