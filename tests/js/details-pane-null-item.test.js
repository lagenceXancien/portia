// @vitest-environment jsdom
import { afterAll, afterEach, beforeAll, describe, expect, it, vi } from 'vitest';
import { execFileSync } from 'node:child_process';
import Alpine from 'alpinejs';

/**
 * The Details pane must close cleanly when the open generation goes away.
 *
 * A Studio clears its open item on Send (`submit()` sets `preview = null`) and
 * after a delete (`remove()`). The pane's bindings live under
 * `<template x-if="item">`, so that x-if has to tear them down before any of
 * them reads the null item. It used not to: the audience chip nested inside
 * the pane is a second `x-model`/`x-modelable` component, and its start-up
 * read and deferred write were recorded on the pane's x-if, which then sat
 * behind its own children. Clearing the item ran every binding on null first
 * (about twenty "Cannot read properties of null" errors), then the x-if.
 *
 * The markup is the real details.twig rendered as Imagine renders it.
 */
const render = String.raw`
require getcwd() . '/vendor/autoload.php';
$twig = new Twig\Environment(new Twig\Loader\FilesystemLoader(getcwd() . '/resources/views'), ['autoescape' => 'html']);
$twig->addFunction(new Twig\TwigFunction('__', fn($text) => $text));
$twig->addFunction(new Twig\TwigFunction('p__', fn($context, $text) => $text));
$twig->addGlobal('option', ['billing' => ['usage_mode' => 'unpaced']]);
echo $twig->render('snippets/details.twig', ['ref' => 'preview', 'insights' => '/snippets/details/imagine.twig']);
`;

const item = (overrides = {}) => ({
    id: '01a09792-751a-715f-8dfb-988626c004e7',
    object: 'image',
    title: 'A lighthouse at dusk',
    cost: 12.5,
    model: 'gpt-image-2',
    created_at: '2026-11-02T10:00:00Z',
    updated_at: '2026-11-02T10:01:00Z',
    access: { scope: 'PRIVATE' },
    output_file: { url: '/uploads/a.png', width: 1024, height: 768, size: 204800 },
    params: { prompt: 'A lighthouse at dusk', quality: 'high' },
    input_files: [{ url: '/uploads/ref.png', meta: { name: 'ref.png' } }],
    ...overrides,
});

const ticks = async () => {
    for (let i = 0; i < 5; i++) {
        await new Promise((resolve) => setTimeout(resolve, 0));
    }
};

let pane;
const errors = [];
const realSetTimeout = globalThis.setTimeout;

beforeAll(async () => {
    // The panel controller item-head.js imports reads the stored pane on load.
    vi.stubGlobal('localStorage', { getItem: () => null, setItem() {}, removeItem() {} });
    const { itemHeadView } = await import('../../resources/assets/js/app/item-head.js');
    const { audienceView } = await import('../../resources/assets/js/app/audience.js');
    const { initInsights } = await import('../../resources/assets/js/app/insights.js');
    // The pane's Download quick action reads `$mediaDownload`, which the app registers.
    const { initMediaDownload } = await import('../../resources/assets/js/app/media-download.js');

    pane = execFileSync('php', ['-r', render], { encoding: 'utf8' });

    // Alpine reports an expression error with console.warn, then rethrows it
    // from a timer; both are collected so neither escapes the test.
    vi.spyOn(console, 'warn').mockImplementation((message, ...rest) => {
        errors.push([String(message), ...rest.map(String)].join(' '));
    });
    globalThis.setTimeout = (callback, ...rest) => realSetTimeout(() => {
        try {
            typeof callback === 'function' && callback();
        } catch (error) {
            errors.push(`uncaught: ${error.message}`);
        }
    }, ...rest);
    window.addEventListener('error', (event) => errors.push(`window: ${event.message}`));

    window.Alpine = Alpine;
    itemHeadView();
    audienceView();
    initInsights();
    initMediaDownload();
    Alpine.data('studio', (preview) => ({
        preview,
        findAdapter: () => ({ model: { name: 'GPT Image 2' } }),
    }));
    Alpine.start();
});

afterEach(async () => {
    document.body.innerHTML = '';
    await ticks();
    errors.length = 0;
});

afterAll(() => {
    globalThis.setTimeout = realSetTimeout;
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
});

/** Mounts the pane under a Studio-like scope and returns that scope. */
async function mount(preview = null) {
    document.body.innerHTML = `<div id="studio" x-data='studio(${JSON.stringify(preview)})'>${pane}</div>`;
    // Started by hand as well as by Alpine's observer (it skips a started
    // tree), so a scenario does not depend on the one before it.
    Alpine.initTree(document.getElementById('studio'));
    await ticks();

    return Alpine.$data(document.getElementById('studio'));
}

const details = () => document.querySelector('[data-pane="details"]');

async function expectClosed() {
    expect(errors).toEqual([]);
    expect(details().textContent).toContain('Nothing is open yet.');
    expect(details().querySelector('h3')).toBeNull();

    // An error thrown inside Alpine's mutateDom leaves its mutation observer
    // off for the rest of the page: markup added later would never start.
    const later = document.createElement('span');
    later.setAttribute('x-data', '{ said: "still alive" }');
    later.setAttribute('x-text', 'said');
    document.body.append(later);
    await ticks();
    expect(later.textContent).toBe('still alive');
}

describe('the Details pane when the open item is cleared', () => {
    // A control: the pane only went wrong once the item had opened
    // client-side, which is what a Studio does after a first Send. Kept first
    // because a failing scenario can leave Alpine's scheduler broken for the
    // ones after it.
    it('closes without an error on a page that started with the item open', async () => {
        const studio = await mount(item());
        expect(details().querySelector('h3').textContent).toContain('A lighthouse at dusk');

        studio.preview = null;
        await ticks();

        await expectClosed();
    });

    it('closes without an error after an item opened client-side', async () => {
        const studio = await mount();
        studio.preview = item();
        await ticks();
        expect(details().querySelector('h3').textContent).toContain('A lighthouse at dusk');
        // The audience chip is still there, bound to the open item.
        expect(details().querySelector('[x-data^="audience("] button').textContent).toContain('Only me');
        expect(errors).toEqual([]);

        studio.preview = null;
        await ticks();

        await expectClosed();
    });

    it('closes without an error after the open item was replaced by its update', async () => {
        const studio = await mount();
        studio.preview = item();
        await ticks();
        studio.preview = item({ title: 'A lighthouse at night', access: { scope: 'WORKSPACE' } });
        await ticks();
        expect(details().querySelector('h3').textContent).toContain('A lighthouse at night');
        // The chip under its own x-if still follows the open item.
        expect(details().querySelector('[x-data^="audience("] button').textContent).toContain('Workspace');

        studio.preview = null;
        await ticks();

        await expectClosed();
    });

    it('opens again after being cleared', async () => {
        const studio = await mount();
        studio.preview = item();
        await ticks();
        studio.preview = null;
        await ticks();
        studio.preview = item({ title: 'Second' });
        await ticks();
        expect(details().querySelector('h3').textContent).toContain('Second');
        studio.preview = null;
        await ticks();

        await expectClosed();
    });
});
