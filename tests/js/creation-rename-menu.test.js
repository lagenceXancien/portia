// @vitest-environment jsdom
import { afterEach, beforeAll, describe, expect, it, vi } from 'vitest';
import { execFileSync } from 'node:child_process';
import Alpine from 'alpinejs';

/**
 * #449, point 6: « Rename » in the ⋮ menu of a Créations tile, the head bar's
 * save in a modal. The real creation-menu.twig, rendered by PHP, is mounted in
 * the real itemHead scope the feed gives it, inside a studio holding the open
 * item; only the API is simulated.
 */
const render = String.raw`
require getcwd() . '/vendor/autoload.php';
$twig = new Twig\Environment(new Twig\Loader\FilesystemLoader(getcwd() . '/resources/views'), ['autoescape' => 'html']);
$twig->addFunction(new Twig\TwigFunction('__', fn($text) => $text));
$twig->addFunction(new Twig\TwigFunction('p__', fn($context, $text) => $text));
$twig->addGlobal('option', ['features' => ['video' => ['is_enabled' => true]]]);
echo json_encode([
    'creationMenu' => $twig->render('snippets/creation-menu.twig', []),
    'libraryMenu' => $twig->render('snippets/library/media-menu.twig', []),
]);
`;

const IMAGE = '01a09792-751a-715f-8dfb-988626c004e7';
const fileId = (n) => `01a09792-751a-715f-8dfb-98862600000${n}`;

const file = (n, title = 'Affiche') => ({
    id: fileId(n), object: 'image_file', url: `https://cdn.test/${n}.png`, extension: 'png',
    download_name: `Mon-Espace_${title}_2026-11-11_${n}.png`,
    download_url: `/api/library/images/${IMAGE}/files/${fileId(n)}/content`,
});

const image = (edit = true) => {
    const files = [1, 2, 3].map((n) => file(n));

    return {
        id: IMAGE, object: 'image', title: 'Affiche', state: 3, user: { id: 'u' },
        access: { capabilities: { read: true, download: true, use: true, edit, share: true, trash: true } },
        params: { prompt: 'Une affiche' }, output_file: files[0], output_files: files, meta: {},
    };
};

/** What the server answers: the item under its new title, every file renamed. */
const renamed = (title) => {
    const slug = title.replace(/ /g, '-');
    const files = [1, 2, 3].map((n) => file(n, slug));

    return { ...image(), title, download_name: files[0].download_name, output_file: files[0], output_files: files };
};

let html;
let api;
let roots = [];

const tick = async () => {
    for (let i = 0; i < 5; i++) {
        await new Promise((resolve) => setTimeout(resolve, 0));
    }
};

/** The feed's itemHead scope, inside a studio whose open item is `preview`. */
async function mount(preview = null) {
    const root = document.createElement('div');
    window.__studio = {
        _itemType: 'images', preview, closeTab() {}, attachHandoffImage() {},
        // The Studio's favourite star (#451, creation-favorites.js) is in the same menu.
        canFavorite() { return false; }, toggleFavorite() {},
    };
    root.setAttribute('x-data', 'window.__studio');
    root.innerHTML = `<div x-data="itemHead(null, { select: false, delete_modal: 'creation-delete-modal', api_type: 'images', item_url: 'app/imagine' })">${html.creationMenu}</div>`;
    document.body.append(root);
    roots.push(root);
    Alpine.initTree(root);
    await tick();

    return root;
}

const feed = (root) => Alpine.$data(root.querySelector('[x-data^="itemHead"]'));
const renameButton = (root) => [...root.querySelectorAll('button')].find((b) => b.querySelector('.ti-pencil'));
const downloadLink = (root) => [...root.querySelectorAll('a')].find((a) => a.querySelector('.ti-download'));
const titleInput = (root) => root.querySelector('#creation-rename-title');
const form = (root) => root.querySelector('modal-element[name="creation-rename-modal"] form');

async function openMenu(root, item) {
    feed(root).menu = item;
    await tick();
}

async function type(root, value) {
    const input = titleInput(root);
    input.value = value;
    input.dispatchEvent(new Event('input'));
    await tick();
}

beforeAll(async () => {
    vi.stubGlobal('localStorage', { getItem: () => null, setItem() {}, removeItem() {} });
    html = JSON.parse(execFileSync('php', ['-r', render], { encoding: 'utf8' }));

    api = (await import('../../resources/assets/js/app/api.js')).default;
    const { initMediaDownload } = await import('../../resources/assets/js/app/media-download.js');
    const { initItemState } = await import('../../resources/assets/js/app/item-state.js');
    const { itemHeadView } = await import('../../resources/assets/js/app/item-head.js');
    window.libraryMediaActions = (await import('../../resources/assets/js/app/library-media-actions.js')).libraryMediaActions;

    window.Alpine = Alpine;
    initMediaDownload();
    initItemState();
    itemHeadView();
    Alpine.directive('tooltip', () => {});
    Alpine.start();
});

afterEach(() => {
    roots.forEach((root) => root.remove());
    roots = [];
    vi.restoreAllMocks();
    delete window.modal;
});

describe('« Rename » in the ⋮ menu of a creation tile', () => {
    it('is offered for a creation its viewer may edit, and not otherwise', async () => {
        const root = await mount();

        await openMenu(root, image(true));
        expect(renameButton(root)?.textContent.trim()).toBe('Rename');

        await openMenu(root, image(false));
        expect(renameButton(root)).toBeUndefined();
    });

    it('saves the new title through the library update and the next download is named after it', async () => {
        window.modal = { open: vi.fn(), close: vi.fn() };
        const item = image();
        // The same creation open in the studio, the third picture of the batch on screen.
        const open = image();
        open.output_file = open.output_files[2];
        const recent = { id: IMAGE, title: 'Affiche' };
        Alpine.store('recents', { find: (id) => (id === IMAGE ? recent : null), remove() {} });
        const post = vi.spyOn(api, 'post').mockResolvedValue({ json: async () => renamed('Chat au soleil') });
        const root = await mount(open);

        await openMenu(root, item);
        renameButton(root).click();
        await tick();

        expect(window.modal.open).toHaveBeenCalledWith('creation-rename-modal');
        expect(feed(root).menu).toBeNull();
        expect(titleInput(root).value).toBe('Affiche');

        await type(root, '  Chat au soleil  ');
        form(root).dispatchEvent(new Event('submit', { cancelable: true }));
        await tick();

        expect(post).toHaveBeenCalledWith(`/library/${IMAGE}`, { title: 'Chat au soleil' });
        expect(window.modal.close).toHaveBeenCalled();
        expect(titleInput(root)).toBeNull();

        // Everywhere the title shows: the tile, the Recents row, the open item.
        expect(item.title).toBe('Chat au soleil');
        expect(recent.title).toBe('Chat au soleil');
        expect(open.title).toBe('Chat au soleil');
        // The open item keeps the picture on screen, under its new name.
        expect(open.output_file).toBe(open.output_files[2]);
        expect(open.output_file.download_name).toBe('Mon-Espace_Chat-au-soleil_2026-11-11_3.png');

        await openMenu(root, item);
        expect(downloadLink(root).getAttribute('href')).toBe(item.output_file.download_url);
        expect(downloadLink(root).getAttribute('download')).toBe('Mon-Espace_Chat-au-soleil_2026-11-11_1.png');
    });

    it('sends nothing for a blank title', async () => {
        window.modal = { open: vi.fn(), close: vi.fn() };
        const post = vi.spyOn(api, 'post');
        const root = await mount();

        await openMenu(root, image());
        renameButton(root).click();
        await tick();
        await type(root, '   ');

        expect(form(root).querySelector('button[type="submit"]').disabled).toBe(true);
        form(root).dispatchEvent(new Event('submit', { cancelable: true }));
        await tick();
        expect(post).not.toHaveBeenCalled();
    });

    it('keeps the modal and the typed title when the save fails', async () => {
        window.modal = { open: vi.fn(), close: vi.fn() };
        const item = image();
        vi.spyOn(api, 'post').mockRejectedValue(new Error('403'));
        const root = await mount();

        await openMenu(root, item);
        renameButton(root).click();
        await tick();
        await type(root, 'Chat au soleil');
        form(root).dispatchEvent(new Event('submit', { cancelable: true }));
        await tick();

        expect(window.modal.close).not.toHaveBeenCalled();
        expect(titleInput(root).value).toBe('Chat au soleil');
        expect(item.title).toBe('Affiche');
        expect(item.output_file.download_name).toBe('Mon-Espace_Affiche_2026-11-11_1.png');
    });

    it('closes without a request when the title is unchanged', async () => {
        window.modal = { open: vi.fn(), close: vi.fn() };
        const post = vi.spyOn(api, 'post');
        const root = await mount();

        await openMenu(root, image());
        renameButton(root).click();
        await tick();
        form(root).dispatchEvent(new Event('submit', { cancelable: true }));
        await tick();

        expect(post).not.toHaveBeenCalled();
        expect(window.modal.close).toHaveBeenCalled();
    });
});

/** The other two renames save the same way and refresh the download names too. */
describe('the renames that already existed', () => {
    it('the head bar\'s title: the open item\'s download is named after the new title', async () => {
        vi.spyOn(api, 'post').mockResolvedValue({ json: async () => renamed('Chat au soleil') });
        const item = image();
        item.output_file = item.output_files[1];
        const root = document.createElement('div');
        window.__head = item;
        root.setAttribute('x-data', "itemHead(window.__head, { api_type: 'images', item_url: 'app/imagine' })");
        document.body.append(root);
        roots.push(root);
        Alpine.initTree(root);
        await tick();
        const head = Alpine.$data(root);

        head.startRename(item);
        head.renameValue = 'Chat au soleil';
        await head.commitRename(item);

        expect(item.title).toBe('Chat au soleil');
        expect(item.output_file).toBe(item.output_files[1]);
        expect(item.output_file.download_name).toBe('Mon-Espace_Chat-au-soleil_2026-11-11_2.png');
    });

    it('the Library\'s « Rename »: each image of the batch is downloaded under the new title', async () => {
        window.modal = { open: vi.fn(), close: vi.fn() };
        vi.spyOn(api, 'post').mockResolvedValue({ json: async () => renamed('Chat au soleil') });
        const menu = image();
        const root = document.createElement('div');
        window.__library = {
            ...window.libraryMediaActions('/library/images'),
            resources: [menu], menu, menuX: 0, menuY: 0, menuEnd: false,
        };
        root.setAttribute('x-data', 'window.__library');
        root.innerHTML = html.libraryMenu;
        document.body.append(root);
        roots.push(root);
        Alpine.store('recents', { find() { return null; }, remove() {} });
        Alpine.initTree(root);
        await tick();
        const library = Alpine.$data(root);

        library.startMediaRename(menu);
        library.renameValue = 'Chat au soleil';
        await library.saveMediaRename();
        library.menu = menu;
        await tick();
        root.querySelector('details').open = true;

        expect([...root.querySelectorAll('details a')].map((a) => a.getAttribute('download'))).toEqual([
            'Mon-Espace_Chat-au-soleil_2026-11-11_1.png',
            'Mon-Espace_Chat-au-soleil_2026-11-11_2.png',
            'Mon-Espace_Chat-au-soleil_2026-11-11_3.png',
        ]);
    });
});
