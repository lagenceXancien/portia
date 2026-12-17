import fs from 'node:fs';
import path from 'node:path';
import { execFileSync } from 'node:child_process';
import { afterEach, describe, expect, it, vi } from 'vitest';
import {
    collectAlpineUsage,
    componentNamesRequiredBeforeStart,
    createComponentLoader,
    selectAlpineIslandRoots,
} from '../../resources/assets/js/base/alpine-islands.js';

const root = process.cwd();

afterEach(() => {
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
});

describe('shell asset generation', () => {
    it('keeps every generated locale catalogue synchronized', () => {
        execFileSync('php', ['scripts/build-locales.php', '--check'], { cwd: root });

        const catalogs = fs.readdirSync(path.join(root, 'resources/assets/locales/generated'));
        expect(catalogs).toHaveLength(31);
        expect(catalogs).toContain('en-US.json');
        expect(catalogs).toContain('fr-FR.json');
    }, 15_000);

    it('draws icons with version 5\'s Tabler font, not generated masks', () => {
        // A mask paints the element's own background in the icon's shape, so
        // version 5's icon-on-a-coloured-circle markup rendered as a flat icon.
        const base = fs.readFileSync(path.join(root, 'resources/views/layouts/base.twig'), 'utf8');
        expect(base).toContain("'/resources/assets/css/icons.css'|asset");
        expect(base).not.toContain('icons.generated.css');

        // Portia 5.1: the font comes from the npm package, not a vendored copy.
        const icons = fs.readFileSync(path.join(root, 'resources/assets/css/icons.css'), 'utf8');
        expect(icons).toContain('@tabler/icons-webfont/dist/tabler-icons.min.css');
        expect(icons).toContain('/* @tabler-filled-glyphs */');

        const font = fs.readFileSync(path.join(root, 'node_modules/@tabler/icons-webfont/dist/tabler-icons.min.css'), 'utf8');
        expect(font).toContain('font-family:"tabler-icons"');
        for (const name of ['home', 'user-square-rounded', 'layout-sidebar']) {
            expect(font).toContain(`.ti-${name}:before`);
        }
    });

    it('sorts locale keys with a total order so catalogs never depend on file order', () => {
        // « Solide » et « solide » sont égales pour strnatcasecmp. Sans départage,
        // PHP 8 leur laissait leur ordre d'insertion, donc l'ordre d'énumération
        // des fichiers JS : les catalogues générés changeaient d'un checkout à
        // l'autre sous Linux et --check échouait par intermittence.
        const source = fs.readFileSync(path.join(root, 'scripts/build-locales.php'), 'utf8');

        expect(source).toContain('strnatcasecmp($a, $b) ?: strcmp($a, $b)');
        expect(source).not.toMatch(/\bksort\(\$keys/);
    });

    it('loads one hashed translation catalog for concurrent consumers', async () => {
        vi.stubGlobal('window', { locale: { code: 'en-US', messages: {} } });
        vi.stubGlobal('document', { documentElement: { lang: 'en-US' } });
        const fetchMock = vi.fn(async () => ({
            ok: true,
            json: async () => ({ Save: 'Save' }),
        }));
        vi.stubGlobal('fetch', fetchMock);

        const { loadLocaleCatalog } = await import('../../resources/assets/js/base/translate.js');
        const [first, second] = await Promise.all([
            loadLocaleCatalog('en-US'),
            loadLocaleCatalog('en-US'),
        ]);

        expect(fetchMock).toHaveBeenCalledTimes(1);
        expect(first).toEqual({ Save: 'Save' });
        expect(second).toEqual(first);
    }, 15_000);

    it('boots app and admin components through deferred Alpine islands', () => {
        for (const file of [
            'resources/assets/js/app/index.js',
            'resources/assets/js/admin/index.js',
        ]) {
            const source = fs.readFileSync(path.join(root, file), 'utf8');
            expect(source).toContain("root.setAttribute('x-ignore', '')");
            expect(source).toContain("root.dataset.alpineIsland = 'pending'");
            expect(source).toContain('Alpine.initTree(root)');
            expect(source).toContain('loadLocaleCatalog()');
            expect(source).toContain('componentNamesRequiredBeforeStart');
        }
    });

    it('keeps template components in their parent Alpine scope', async () => {
        const body = alpineElement('chat()');
        const island = alpineElement('editorView()', body);
        const nestedTemplateComponent = alpineElement('audience(conversation)');
        const content = queryRoot({ xdata: [nestedTemplateComponent] });
        const template = { content };
        const fakeDocument = queryRoot({ xdata: [body, island], templates: [template] });

        const usage = collectAlpineUsage(fakeDocument);

        expect(usage.roots.map(({ name }) => name)).toEqual(['chat', 'editorView']);
        expect([...usage.templateNames]).toEqual(['audience']);
        expect([...componentNamesRequiredBeforeStart(usage, body)]).toEqual(['audience', 'chat']);
        expect(selectAlpineIslandRoots(
            usage.roots,
            new Set(['editorView', 'audience']),
            body,
        )).toEqual([island]);
    });

    it('loads each Alpine component module only once', async () => {
        const loadChat = vi.fn(async () => {});
        const loadAudience = vi.fn(async () => {});
        const load = createComponentLoader([
            { names: ['chat'], load: loadChat },
            { names: ['audience'], load: loadAudience },
        ]);

        await load(new Set(['chat']));
        await load(new Set(['chat', 'audience']));

        expect(loadChat).toHaveBeenCalledTimes(1);
        expect(loadAudience).toHaveBeenCalledTimes(1);
    });

    it('keeps heavy component CSS out of the universal stylesheet', () => {
        const source = fs.readFileSync(path.join(root, 'resources/assets/css/index.css'), 'utf8');
        for (const name of ['editor.css', 'preview.css', 'dropzone.css', 'code.css']) {
            expect(source).not.toContain(name);
        }
        expect(source).not.toContain('icons.css');
    });

    it('hides the sidebar with the panel button, as in Claude', () => {
        const aside = fs.readFileSync(path.join(root, 'resources/views/sections/aside.twig'), 'utf8');
        const layout = fs.readFileSync(path.join(root, 'resources/views/layouts/main.twig'), 'utf8');

        // Le bouton panneau en tête du menu, et son double au même endroit
        // quand le menu est replié ; plus de poignée au bord (V5).
        expect(aside).toContain('snippets/panel-toggle.twig');
        expect(layout).toContain('lg:group-data-collapsed/html:block fixed top-1.5');
        expect(aside).not.toContain('absolute top-1/2 start-full');
    });
});

function alpineElement(expression, parentElement = null) {
    return {
        parentElement,
        getAttribute(name) {
            return name === 'x-data' ? expression : null;
        },
    };
}

function queryRoot({ xdata = [], templates = [] } = {}) {
    return {
        querySelectorAll(selector) {
            if (selector === '[x-data]') {
                return xdata;
            }
            if (selector === 'template') {
                return templates;
            }
            return [];
        },
    };
}
