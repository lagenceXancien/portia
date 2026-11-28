// @vitest-environment jsdom
import path from 'node:path';
import { execFileSync } from 'node:child_process';
import { afterEach, beforeAll, describe, expect, it, vi } from 'vitest';

// The toasts are the only stand-in: the store, the Twig snippets and Alpine are the real ones.
const toasts = vi.hoisted(() => ({ show: vi.fn(), error: vi.fn(), success: vi.fn() }));
vi.mock('../../resources/assets/js/base/toast', () => ({ toast: toasts }));

import Alpine from 'alpinejs';
import { creationCompare, imagesOf, settingsOf } from '../../resources/assets/js/app/creation-compare.js';
import { initItemState } from '../../resources/assets/js/app/item-state.js';

/*
 * #451 Compare: two creations of the same type side by side. The feed's tiles carry a pick, a batch row a
 * « Compare » action, and the double view reads ← → Tab Escape. Rendered by Twig, mounted on the real store.
 */
const root = path.resolve(__dirname, '../..');

const render = () => String.raw`
require getcwd() . '/vendor/autoload.php';
$twig = new Twig\Environment(new Twig\Loader\FilesystemLoader(getcwd() . '/resources/views'), ['autoescape' => 'html']);
$twig->addFunction(new Twig\TwigFunction('__', fn($text) => $text));
$twig->addFunction(new Twig\TwigFunction('p__', fn($context, $text) => $text));
echo $twig->render('/snippets/creation-compare.twig', []);
echo '<!--row-->';
echo $twig->render('/snippets/creation-compare-row.twig', []);
echo '<!--pick-->';
echo $twig->render('/snippets/creation-compare-pick.twig', ['item' => 'item', 'ready' => "item.object === 'image' && item.output_file && $" . "itemState.success(item.state)"]);
`;

let bar;
let rowAction;
let pick;

const file = (id, hue) => ({
    id: `f-${id}`,
    url: `data:image/svg+xml,${encodeURIComponent(`<svg xmlns="http://www.w3.org/2000/svg" width="64" height="64"><rect width="64" height="64" fill="hsl(${hue},50%,50%)"/></svg>`)}`,
    width: 1024,
    height: 768,
});

const image = (id, extra = {}) => ({
    id,
    object: 'image',
    state: 3,
    model: `vendor/model-${id}`,
    params: { prompt: `prompt ${id}`, aspect_ratio: '4:3', quality: 'high', batch: extra.batch },
    output_file: file(id, id.charCodeAt(0) * 10),
    output_files: [],
    created_at: `2026-11-27T10:0${id.length}:00Z`,
    ...extra,
});

/** a, b, c, then d with four outputs, then e: the feed's order. */
function feedOf() {
    const d = image('d');
    d.output_files = [1, 2, 3, 4].map(n => file(`d${n}`, 40 * n));
    d.output_file = d.output_files[0];
    return [image('a'), image('b'), image('c'), d, image('e')];
}

beforeAll(() => {
    [bar, rowAction, pick] = execFileSync(process.env.PHP_BINARY || 'php', ['-r', render()], { cwd: root, encoding: 'utf8' }).split(/<!--row-->|<!--pick-->/);
    window.Alpine = Alpine;
    initItemState();
    creationCompare();
    Alpine.data('feed', () => ({
        creations: feedOf(),
        creationModelLabel: item => `Model ${item.id.toUpperCase()}`,
        // The feed's own arrows page through the creations; Compare must be first to read them.
        rows() { return [{ key: 'r1', items: this.creations.slice(0, 3) }, { key: 'r2', items: [this.creations[4]] }]; },
    }));
    Alpine.start();
});

const store = () => Alpine.store('creationCompare');

afterEach(async () => {
    store().close();
    store().clear();
    store().kinds = ['image'];
    document.body.innerHTML = '';
    await Alpine.nextTick();
    vi.clearAllMocks();
});

async function mount() {
    document.body.innerHTML = `<div id="feed" x-data="feed">${bar}
        <template x-for="row in rows()" :key="row.key"><article>
            <header>${rowAction}</header>
            <template x-for="item in row.items" :key="item.id"><div class="group" :data-id="item.id">${pick}</div></template>
        </article></template></div>`;
    await settle();
}

// A click lands one macrotask after what it was started from: the ticks alone left the dialog hidden.
const settle = async () => { for (let i = 0; i < 4; i++) await Alpine.nextTick(); await new Promise(resolve => setTimeout(resolve, 0)); };
const dialog = () => document.querySelector('[data-testid="creation-compare"]');
const shown = el => el && el.style.display !== 'none';
const pickOf = id => document.querySelector(`[data-id="${id}"] button[aria-label="Pick to compare"]`);
const sources = () => [...dialog().querySelectorAll('img')].map(img => img.getAttribute('src'));
const key = (name, init = {}) => {
    const event = new KeyboardEvent('keydown', { key: name, bubbles: true, cancelable: true, ...init });
    (document.activeElement || document.body).dispatchEvent(event);
    return event;
};

describe('what can be picked', () => {
    it('holds two at most: a third pick takes the place of the oldest', () => {
        const [a, b, c] = feedOf();

        store().toggle(a); store().toggle(b); store().toggle(c);

        expect(store().picks.map(pick => pick.id)).toEqual(['b', 'c']);
        expect([store().rank('a'), store().rank('b'), store().rank('c')]).toEqual([0, 1, 2]);

        store().toggle(b);
        expect(store().picks.map(pick => pick.id)).toEqual(['c']);
    });

    it('refuses a creation of another type than the pick, and what is not a picture', () => {
        store().kinds = ['image', 'video'];
        const [a] = feedOf();
        const clip = { id: 'v', object: 'video', state: 3, output_file: { id: 'fv', url: 'clip.mp4' } };

        store().toggle(a);
        store().toggle(clip);
        expect(store().picks.map(pick => pick.id)).toEqual(['a']);
        expect(toasts.error).toHaveBeenCalledWith('Pick two creations of the same type to compare them.');

        // Videos are not compared yet: the kinds the store knows decide.
        store().kinds = ['image'];
        store().clear();
        store().toggle(clip);
        store().toggle({ id: 'empty', object: 'image', output_file: null, output_files: [] });
        expect(store().picks).toEqual([]);
        expect(toasts.error).toHaveBeenCalledWith('Only images can be compared for now.');
    });

    it('reads every output of a multi-image creation, and the size of the picture as a setting', () => {
        const [, , , d] = feedOf();

        expect(imagesOf(d)).toHaveLength(4);
        expect(imagesOf({ output_file: file('x', 1), output_files: [] })).toHaveLength(1);
        expect(imagesOf({ output_file: null, output_files: [] })).toEqual([]);
        expect(settingsOf(d, d.output_file)).toEqual(['4:3', 'high', '1024 × 768']);
    });
});

describe('the picks on the feed', () => {
    it('ticks two tiles, shows the bar, and opens the double view on them', async () => {
        await mount();
        expect(shown(document.querySelector('#feed > div'))).toBe(false);
        expect(shown(dialog())).toBe(false);

        pickOf('a').click(); await settle();
        const compare = [...document.querySelectorAll('#feed button')].find(button => button.textContent.trim() === 'Compare' && button.closest('#feed > div'));
        expect(shown(document.querySelector('#feed > div'))).toBe(true);
        expect(document.querySelector('#feed [role="status"]').textContent).toBe('1 creation picked to compare');
        expect(compare.disabled).toBe(true);
        expect(pickOf('a').getAttribute('aria-pressed')).toBe('true');
        expect(pickOf('a').getAttribute('aria-label')).toBe('Pick to compare');

        pickOf('c').click(); await settle();
        expect(document.querySelector('#feed [role="status"]').textContent).toBe('2 creations picked to compare');
        expect(compare.disabled).toBe(false);

        compare.click(); await settle();

        expect(shown(dialog())).toBe(true);
        expect(dialog().getAttribute('role')).toBe('dialog');
        expect(dialog().getAttribute('aria-modal')).toBe('true');
        expect(sources()).toEqual([feedOf()[0].output_file.url, feedOf()[2].output_file.url]);
        const sides = [...dialog().querySelectorAll('section[role="group"]')];
        expect(sides.map(side => side.getAttribute('aria-label'))).toEqual(['Left creation', 'Right creation']);
        // The model and the main settings under each side.
        expect(sides[0].textContent).toContain('Model A');
        expect(sides[1].textContent).toContain('Model C');
        expect(sides[0].textContent).toContain('4:3');
        expect(sides[0].textContent).toContain('high');
        expect(sides[0].textContent).toContain('1024 × 768');
        expect(sides[0].textContent).toContain('prompt a');
        // Same height: both pictures share one fixed height.
        const [left, right] = [...dialog().querySelectorAll('img')];
        expect(left.className).toBe(right.className);
        expect(left.className).toMatch(/h-\[/);
    });

    it('moves both sides with the arrows, through the images of a creation and on to the next', async () => {
        const feed = feedOf();
        const [a, b, c, d, e] = feed;
        const d1 = d.output_files;
        await mount();
        store().toggle(a); store().toggle(c);
        store().compare(feed);
        await settle();
        expect(sources()).toEqual([a.output_file.url, c.output_file.url]);

        // → : b and d's first picture, then d's second and e's picture would be beyond: d holds four.
        const seen = [];
        const arrow = name => { const event = key(name); seen.push(event.defaultPrevented); return event; };

        arrow('ArrowRight'); await settle();
        expect(sources()).toEqual([b.output_file.url, d1[0].url]);

        arrow('ArrowRight'); await settle();
        expect(sources()).toEqual([c.output_file.url, d1[1].url]);

        arrow('ArrowRight'); await settle();
        expect(sources()).toEqual([d1[0].url, d1[2].url]);

        arrow('ArrowRight'); await settle();
        expect(sources()).toEqual([d1[1].url, d1[3].url]);

        arrow('ArrowRight'); await settle();
        expect(sources()).toEqual([d1[2].url, e.output_file.url]);

        // The right side is at the end of the feed: both stay, rather than part.
        arrow('ArrowRight'); await settle();
        expect(sources()).toEqual([d1[2].url, e.output_file.url]);

        arrow('ArrowLeft'); await settle();
        expect(sources()).toEqual([d1[1].url, d1[3].url]);
        expect(seen.every(Boolean)).toBe(true);
        expect(dialog().textContent).toContain('5 of 8');
    });

    it('starts each side on the picture its creation shows', async () => {
        const feed = feedOf();
        const d = feed[3];
        d.output_file = d.output_files[2];
        await mount();

        store().toggle(feed[0]); store().toggle(d);
        store().compare(feed);
        await settle();

        expect(sources()[1]).toBe(d.output_files[2].url);
    });

    it('keeps the feed from reading the arrows it uses', async () => {
        const feed = feedOf();
        await mount();
        const reached = vi.fn();
        window.addEventListener('keydown', reached);
        store().toggle(feed[0]); store().toggle(feed[1]);
        store().compare(feed);
        await settle();

        key('ArrowRight'); key('Tab'); key('Escape');
        window.removeEventListener('keydown', reached);

        expect(reached).not.toHaveBeenCalled();
    });

    it('lets Tab change the active side, and nothing else move', async () => {
        const feed = feedOf();
        await mount();
        store().toggle(feed[0]); store().toggle(feed[1]);
        store().compare(feed);
        await settle();
        const sides = () => [...dialog().querySelectorAll('section[role="group"]')].map(side => side.getAttribute('aria-current'));

        expect(sides()).toEqual(['true', null]);
        expect(document.activeElement).toBe(dialog());

        expect(key('Tab').defaultPrevented).toBe(true); await settle();
        expect(sides()).toEqual([null, 'true']);
        expect(document.activeElement).toBe(dialog());

        key('Tab', { shiftKey: true }); await settle();
        expect(sides()).toEqual(['true', null]);
    });

    it('closes on Escape and hands the focus back to where it was', async () => {
        const feed = feedOf();
        await mount();
        store().toggle(feed[0]); store().toggle(feed[1]);
        const opener = pickOf('b');
        opener.focus();

        store().compare(feed);
        await settle();
        expect(document.activeElement).toBe(dialog());

        const event = key('Escape'); await settle();

        expect(event.defaultPrevented).toBe(true);
        expect(shown(dialog())).toBe(false);
        expect(store().open).toBe(false);
        expect(document.activeElement).toBe(opener);
        // Closed, the keys are the page's again.
        expect(key('ArrowRight').defaultPrevented).toBe(false);
    });

    it('disables the buttons at either end of the run, and steps by click', async () => {
        const feed = feedOf();
        await mount();
        store().toggle(feed[0]); store().toggle(feed[1]);
        store().compare(feed);
        await settle();
        const [previous, next] = [...dialog().querySelectorAll('button')].filter(button => ['Previous', 'Next'].includes(button.textContent.trim()));

        expect(previous.disabled).toBe(true);
        expect(next.disabled).toBe(false);

        next.click(); await settle();
        expect(sources()).toEqual([feed[1].output_file.url, feed[2].output_file.url]);
        expect(previous.disabled).toBe(false);
    });
});

describe('a batch row', () => {
    it('offers Compare on a row with two takes and not on one with a single take', async () => {
        await mount();
        const actions = [...document.querySelectorAll('article')].map(article => !![...article.querySelectorAll('header button')].find(button => button.textContent.trim() === 'Compare'));

        expect(actions).toEqual([true, false]);
    });

    it('opens its first two takes and steps through its takes', async () => {
        await mount();
        [...document.querySelectorAll('article header button')].find(button => button.textContent.trim() === 'Compare').click();
        await settle();
        const [a, b, c] = feedOf();

        expect(shown(dialog())).toBe(true);
        expect(sources()).toEqual([a.output_file.url, b.output_file.url]);

        key('ArrowRight'); await settle();
        expect(sources()).toEqual([b.output_file.url, c.output_file.url]);

        // The row ends with its last take: the arrows stop there.
        key('ArrowRight'); await settle();
        expect(sources()).toEqual([b.output_file.url, c.output_file.url]);
    });

    it('needs two takes that are done', () => {
        const [a, b] = feedOf();

        expect(store().rowReady([a, b])).toBe(true);
        expect(store().rowReady([a, { ...b, output_file: null, output_files: [] }])).toBe(false);
        expect(store().rowReady([a, { ...b, object: 'video' }])).toBe(false);
        expect(store().compareRow([a])).toBe(false);
    });
});
