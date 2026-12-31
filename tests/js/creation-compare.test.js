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
        creationsLoaded: true,
        creationModelLabel: item => `Model ${item.id.toUpperCase()}`,
        // The feed's own arrows page through the creations; Compare must be first to read them.
        rows() { return [{ key: 'r1', items: this.creations.filter(item => ['a', 'b', 'c'].includes(item.id)) }, { key: 'r2', items: this.creations.filter(item => item.id === 'e') }]; },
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
// x-show reveals on the next animation frame (Alpine's transition hook, jsdom runs as visible): wait for one.
const settle = async () => { for (let i = 0; i < 4; i++) await Alpine.nextTick(); await new Promise(resolve => requestAnimationFrame(() => setTimeout(resolve, 0))); };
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

        await vi.waitFor(() => expect(shown(dialog())).toBe(true));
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
        // Alpine draws a click's outcome a little after the ticks: wait for it rather than guess how long.
        await vi.waitFor(() => expect(shown(dialog())).toBe(true));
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

describe('what the feed no longer lists', () => {
    const feedData = () => Alpine.$data(document.getElementById('feed'));
    const barText = () => document.querySelector('#feed [role="status"]').textContent;

    it('forgets a creation deleted from its menu, so the bar and Compare follow', async () => {
        await mount();
        pickOf('a').click(); pickOf('b').click(); await settle();
        expect(barText()).toBe('2 creations picked to compare');

        // The feed's own handler filters `creations`; the event is what the picks listen to.
        window.dispatchEvent(new CustomEvent('library-item-deleted', { detail: { id: 'a' } }));
        feedData().creations = feedData().creations.filter(creation => creation.id !== 'a');
        await settle();

        expect(store().picks.map(pick => pick.id)).toEqual(['b']);
        expect(barText()).toBe('1 creation picked to compare');
        expect(store().compare(feedData().creations)).toBe(false);
        expect(shown(dialog())).toBe(false);
    });

    it('forgets the pick itself on the event, before the feed has changed', async () => {
        await mount();
        pickOf('a').click(); pickOf('b').click(); await settle();

        window.dispatchEvent(new CustomEvent('library-item-deleted', { detail: { id: 'b' } }));

        expect(store().picks.map(pick => pick.id)).toEqual(['a']);
    });

    it('forgets a pick that a new search, filter or type leaves out of the feed', async () => {
        await mount();
        pickOf('a').click(); pickOf('c').click(); await settle();
        expect(store().picks).toHaveLength(2);

        // resetCreations(): the feed empties, then lists what the new filter keeps.
        feedData().creationsLoaded = false;
        feedData().creations = [];
        await settle();
        expect(store().picks).toHaveLength(2);

        feedData().creations = feedOf().filter(creation => creation.id !== 'a');
        feedData().creationsLoaded = true;
        await settle();

        expect(store().picks.map(pick => pick.id)).toEqual(['c']);
        expect(barText()).toBe('1 creation picked to compare');
    });

    it('opens on what is still listed: a stale pick never becomes a broken picture', () => {
        const [a, b, c] = feedOf();
        store().toggle(a); store().toggle(b);

        expect(store().compare([b, c])).toBe(false);
        expect(store().open).toBe(false);
        expect(store().picks.map(pick => pick.id)).toEqual(['b']);
    });

    it('closes the view when the feed is torn down under it', async () => {
        const feed = feedOf();
        await mount();
        store().toggle(feed[0]); store().toggle(feed[1]);
        store().compare(feed);
        await settle();
        expect(store().open).toBe(true);

        document.getElementById('feed').remove();
        await settle();

        expect(store().open).toBe(false);
    });
});

describe('keyboard and screen readers', () => {
    it('keeps the pick in the tab order, shown on focus and wherever there is no hover', async () => {
        await mount();
        const button = pickOf('a');

        expect(button.tabIndex).toBe(0);
        expect(button.classList.contains('hidden')).toBe(false);
        for (const shownOn of ['group-hover:opacity-100', 'group-focus-within:opacity-100', 'focus-visible:opacity-100', '[@media(hover:none)]:opacity-100']) {
            expect(button.classList.contains(shownOn), shownOn).toBe(true);
        }
        button.focus();
        expect(document.activeElement).toBe(button);
    });

    it('prints the prompt under a picture without repeating it as the picture\'s name', async () => {
        const feed = feedOf();
        feed[1].params.prompt = '';
        feed[1].title = 'Titled';
        await mount();
        store().toggle(feed[0]); store().toggle(feed[1]);
        store().compare(feed);
        await settle();

        const alts = [...dialog().querySelectorAll('img')].map(img => img.getAttribute('alt'));
        expect(alts).toEqual(['', 'Titled']);
        expect(dialog().textContent).toContain('prompt a');
    });

    it('says which side is active when Tab changes it', async () => {
        const feed = feedOf();
        await mount();
        store().toggle(feed[0]); store().toggle(feed[1]);
        store().compare(feed);
        await settle();
        const live = dialog().querySelector('[data-testid="creation-compare-announcement"]');

        expect(live.getAttribute('aria-live')).toBe('polite');
        expect(live.textContent).toBe('');
        key('Tab'); await settle();
        expect(live.textContent).toBe('Active side: Right creation');
        key('Tab'); await settle();
        expect(live.textContent).toBe('Active side: Left creation');
    });
});

describe('where the focus goes back', () => {
    it('to the clicked element, even when the browser never focused it', async () => {
        const feed = feedOf();
        await mount();
        const origin = document.querySelector('#feed button');
        store().toggle(feed[0]); store().toggle(feed[1]);
        expect(document.activeElement).not.toBe(origin);

        store().compare(feed, origin);
        await settle();
        key('Escape'); await settle();

        expect(document.activeElement).toBe(origin);
    });

    it('to the picks bar when the opener was drawn again meanwhile', async () => {
        const feed = feedOf();
        await mount();
        const origin = document.createElement('button');
        document.querySelector('#feed article').append(origin);
        store().toggle(feed[0]); store().toggle(feed[1]);
        await settle();
        store().compare(feed, origin);
        await settle();

        origin.remove();
        key('Escape'); await settle();

        expect(document.activeElement.closest('[data-creation-compare-bar]')).not.toBeNull();
    });

    it('to the feed itself when there is no bar to go back to either', async () => {
        const feed = feedOf();
        await mount();
        const origin = document.createElement('button');
        document.querySelector('#feed article').append(origin);

        // Opened from a row: nothing is picked, the bar is hidden.
        store().compareRow(feed.slice(0, 2), origin);
        await settle();
        origin.remove();
        key('Escape'); await settle();

        expect(document.activeElement).toBe(document.getElementById('feed'));
        expect(document.activeElement.getAttribute('tabindex')).toBe('-1');
    });
});

describe('what the first tests leave open (audit)', () => {
    async function openOn(first, second, feed) {
        await mount();
        store().toggle(first); store().toggle(second);
        store().compare(feed);
        await settle();
    }
    const sides = () => [...dialog().querySelectorAll('section[role="group"]')];

    it('does not open on a single pick', async () => {
        const feed = feedOf();
        await mount();
        store().toggle(feed[0]);

        expect(store().compare(feed)).toBe(false);
        await settle();
        expect(store().open).toBe(false);
        expect(shown(dialog())).toBe(false);
    });

    it('empties the picks from the bar', async () => {
        await mount();
        pickOf('a').click(); pickOf('b').click(); await settle();

        document.querySelector('#feed button[aria-label="Clear the comparison"]').click(); await settle();

        expect(store().picks).toEqual([]);
        expect(pickOf('a').getAttribute('aria-pressed')).toBe('false');
    });

    it('opens the bar on the feed it is given', async () => {
        await mount();
        pickOf('a').click(); pickOf('c').click(); await settle();
        [...document.querySelectorAll('#feed > div button')].find(button => button.textContent.trim() === 'Compare').click();
        await settle();

        // The run is the feed's pictures, not the two picks alone.
        expect(store().list).toHaveLength(8);
    });

    it('forgets a pick that left the feed rather than adding it at the end of the run', async () => {
        const feed = feedOf();
        const gone = image('z');
        await mount();
        store().toggle(feed[0]); store().toggle(gone);

        expect(store().compare(feed)).toBe(false);
        await settle();

        expect(store().picks.map(pick => pick.id)).toEqual(['a']);
        expect(store().list).toEqual([]);
        expect(shown(dialog())).toBe(false);
    });

    it('starts on the picture the feed shows now, not the one the pick held', async () => {
        const feed = feedOf();
        const d = feed[3];
        const picked = { ...d };
        d.output_file = d.output_files[2];
        await openOn(feed[0], picked, feed);

        expect(sources()[1]).toBe(d.output_files[2].url);
    });

    it('steps back with Previous', async () => {
        const feed = feedOf();
        await openOn(feed[0], feed[1], feed);
        const [previous, next] = [...dialog().querySelectorAll('button')].filter(button => ['Previous', 'Next'].includes(button.textContent.trim()));

        next.click(); await settle();
        previous.click(); await settle();

        expect(sources()).toEqual([feed[0].output_file.url, feed[1].output_file.url]);
    });

    it('makes a side active on click, and outlines the active side', async () => {
        const feed = feedOf();
        await openOn(feed[0], feed[1], feed);

        sides()[1].click(); await settle();

        expect(sides().map(side => side.getAttribute('aria-current'))).toEqual([null, 'true']);
        expect(sides()[1].classList.contains('border-content')).toBe(true);
        expect(sides()[0].classList.contains('border-line-dimmed')).toBe(true);
    });

    it('leaves a key with a modifier to the page', async () => {
        const feed = feedOf();
        await openOn(feed[0], feed[1], feed);

        const event = key('ArrowRight', { ctrlKey: true }); await settle();

        expect(event.defaultPrevented).toBe(false);
        expect(sources()).toEqual([feed[0].output_file.url, feed[1].output_file.url]);
    });

    it('lets the feed read the arrows again once closed', async () => {
        const feed = feedOf();
        await openOn(feed[0], feed[1], feed);
        key('Escape'); await settle();

        const reached = vi.fn();
        window.addEventListener('keydown', reached);
        key('ArrowRight');
        window.removeEventListener('keydown', reached);

        expect(reached).toHaveBeenCalledTimes(1);
    });

    it('reads a number setting once', () => {
        expect(settingsOf({ params: { resolution: 1080, size: '1024x1024', image_size: '1024x1024' } }, null)).toEqual(['1080', '1024x1024']);
    });

    it('gives both pictures the same fixed height, not a cap', async () => {
        const feed = feedOf();
        await openOn(feed[0], feed[1], feed);

        for (const img of dialog().querySelectorAll('img')) {
            expect([...img.classList]).toEqual(expect.arrayContaining(['h-[30dvh]', 'sm:h-[60dvh]', 'object-contain']));
        }
    });

    it('numbers the picks on their tiles and shows the pick on every tile once one is picked', async () => {
        await mount();
        pickOf('c').click(); pickOf('a').click(); await settle();

        expect(pickOf('c').textContent.trim()).toBe('1');
        expect(pickOf('a').textContent.trim()).toBe('2');
        expect(pickOf('b').classList.contains('!opacity-100')).toBe(true);
    });

    it('keeps the pick click from reaching its tile', async () => {
        await mount();
        const tile = vi.fn();
        document.querySelector('[data-id="a"]').addEventListener('click', tile);

        pickOf('a').click(); await settle();

        expect(tile).not.toHaveBeenCalled();
    });

    it('teleports the one double view to the body', async () => {
        await mount();
        expect(document.querySelectorAll('[data-testid="creation-compare"]')).toHaveLength(1);
        expect(dialog().parentElement).toBe(document.body);
    });

    it('steps through creations of the type of the picks only', async () => {
        const feed = feedOf();
        feed.splice(1, 0, { id: 'v', object: 'video', state: 3, params: {}, output_file: { id: 'fv', url: 'clip.mp4' }, output_files: [] });
        await openOn(feed[0], feed[2], feed);

        expect(store().list.map(entry => entry.item.object)).not.toContain('video');
    });

    it('writes under each side its own settings', async () => {
        const feed = feedOf();
        const wide = { ...feed[1], params: { ...feed[1].params, aspect_ratio: '16:9', quality: 'low' }, output_file: { ...feed[1].output_file, width: 1920, height: 1080 } };
        await openOn(feed[0], wide, feed.map(item => item.id === wide.id ? wide : item));

        expect(sides()[1].textContent).toContain('16:9');
        expect(sides()[1].textContent).toContain('1920 × 1080');
        expect(sides()[1].textContent).not.toContain('4:3');
    });

    it('finds the shown picture by its address when the files carry no id', async () => {
        const feed = feedOf();
        const d = feed[3];
        d.output_files = d.output_files.map(({ id, ...rest }) => rest);
        d.output_file = { ...d.output_files[2] };
        await openOn(feed[0], d, feed);

        expect(sources()[1]).toBe(d.output_files[2].url);
    });

    it('says its refusals in the page language', () => {
        window.locale = { messages: { 'Only images can be compared for now.': 'Seules les images, pour l’instant.' } };
        try {
            store().toggle({ id: 'empty', object: 'image', output_file: null, output_files: [] });
            expect(toasts.error).toHaveBeenCalledWith('Seules les images, pour l’instant.');
        } finally {
            delete window.locale;
        }
    });
});
