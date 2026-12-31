// @vitest-environment jsdom
import { afterEach, beforeAll, describe, expect, it, vi } from 'vitest';
import { execFileSync } from 'node:child_process';
import Alpine from 'alpinejs';
import { normalizeMessageGroups } from '../../resources/assets/js/app/agent-message.js';

/**
 * #449: every download button of an image or a video points at the library
 * route that names the file on the server (`download_url`, same origin, sent
 * back with Content-Disposition), whichever button it is. A file without that
 * route (an older item, an external file) keeps its stored URL and the name the
 * button gave it before.
 *
 * The markup is the real Twig of each button, rendered by PHP and mounted with
 * Alpine and the real `$mediaDownload` magic.
 */
const render = String.raw`
require getcwd() . '/vendor/autoload.php';
$twig = new Twig\Environment(new Twig\Loader\FilesystemLoader(getcwd() . '/resources/views'), ['autoescape' => 'html']);
$twig->addFunction(new Twig\TwigFunction('__', fn($text) => $text));
$twig->addFunction(new Twig\TwigFunction('p__', fn($context, $text) => $text));
$twig->addGlobal('option', ['billing' => ['usage_mode' => 'unpaced'], 'features' => ['video' => ['is_enabled' => true]]]);
echo json_encode([
    'imagineHead' => $twig->render('snippets/head/imagine.twig', []),
    'videoHead' => $twig->render('snippets/head/video.twig', []),
    'creationMenu' => $twig->render('snippets/creation-menu.twig', []),
    'details' => $twig->render('snippets/details.twig', ['ref' => 'preview', 'insights' => '/snippets/details/imagine.twig']),
    'libraryMenu' => $twig->render('snippets/library/media-menu.twig', []),
    'chatCard' => $twig->render('snippets/cards/media.twig', []),
    'chatMessage' => $twig->render('snippets/cards/message.twig', ['ref' => 'message']),
]);
`;

const IMAGE = '01a09792-751a-715f-8dfb-988626c004e7';
const VIDEO = '01a09792-751a-715f-8dfb-988626c00500';

const imageFile = (n, routed = true) => ({
    id: `01a09792-751a-715f-8dfb-98862600000${n}`,
    object: 'image_file',
    url: `https://cdn.test/${n}.png`,
    extension: 'png',
    width: 1024,
    height: 768,
    ...(routed ? {
        download_name: `Mon-Espace_Affiche_2026-11-11_${n}.png`,
        download_url: `/api/library/images/${IMAGE}/files/01a09792-751a-715f-8dfb-98862600000${n}/content`,
    } : {}),
});

const image = (routed = true) => {
    const files = [1, 2, 3].map((n) => imageFile(n, routed));

    return {
        id: IMAGE, object: 'image', title: 'Affiche', state: 3, user: { id: 'u' },
        access: { scope: 'PRIVATE', capabilities: { read: true, download: true, use: true, edit: true, share: true, trash: true } },
        params: { prompt: 'Une affiche' }, cost: 1, model: 'm',
        created_at: '2026-11-11T08:00:00Z', updated_at: '2026-11-11T08:00:00Z',
        output_file: files[0], output_files: files, input_files: [], meta: {},
    };
};

const video = (routed = true) => ({
    id: VIDEO, object: 'video', title: 'Chien sur la plage', state: 3, user: { id: 'u' },
    access: { scope: 'PRIVATE', capabilities: { read: true, download: true, use: true, edit: true, share: true, trash: true } },
    params: { prompt: 'Un chien' }, cost: 1, model: 'm',
    created_at: '2026-11-11T08:00:00Z', updated_at: '2026-11-11T08:00:00Z',
    output_file: {
        id: '01a09792-751a-715f-8dfb-988626000099', object: 'file', url: 'https://cdn.test/1d43335a.mp4', extension: 'mp4',
        ...(routed ? {
            download_name: 'Mon-Espace_Chien-sur-la-plage_2026-11-11.mp4',
            download_url: `/api/library/videos/${VIDEO}/files/01a09792-751a-715f-8dfb-988626000099/content`,
        } : {}),
    },
    input_files: [], meta: {},
});

let html;
let roots = [];

const tick = async () => {
    for (let i = 0; i < 5; i++) {
        await new Promise((resolve) => setTimeout(resolve, 0));
    }
};

/** Mounts one rendered snippet inside a component holding `scope`. */
async function mount(markup, scope, wrap = (inner) => inner) {
    const root = document.createElement('div');
    window.__scope = scope;
    root.setAttribute('x-data', 'window.__scope');
    root.innerHTML = wrap(markup);
    document.body.append(root);
    roots.push(root);
    Alpine.initTree(root);
    await tick();

    return root;
}

/** The download link: the anchor holding the download icon. */
const links = (root) => [...root.querySelectorAll('a')].filter((a) => a.querySelector('.ti-download, .ti-photo'));

const menuScope = (extra = {}) => ({
    closeMenu() {}, canFavorite() { return false; }, menuStyle() { return ''; }, copyImgToClipboard() {}, fileIntoSharePoint() {},
    montageFrom() {}, isMenuOpen() { return false; }, itemUrl(item) { return `app/x/${item.id}`; },
    pendingDelete: null, deleteItem() {}, _itemType: 'images',
    // The tile menu's « Rename » (creation-rename-menu.test.js).
    canRename() { return true; }, startMenuRename() {}, renameTarget: null, renameValue: '', isRenamingItem: false,
    ...extra,
});

beforeAll(async () => {
    vi.stubGlobal('localStorage', { getItem: () => null, setItem() {}, removeItem() {} });
    vi.spyOn(console, 'warn').mockImplementation(() => {});
    html = JSON.parse(execFileSync('php', ['-r', render], { encoding: 'utf8' }));

    const { initMediaDownload } = await import('../../resources/assets/js/app/media-download.js');
    const { initItemState } = await import('../../resources/assets/js/app/item-state.js');
    const { mediaCardView } = await import('../../resources/assets/js/app/media-card.js');
    const { libraryMediaActions } = await import('../../resources/assets/js/app/library-media-actions.js');
    const { itemHeadView } = await import('../../resources/assets/js/app/item-head.js');
    const { audienceView } = await import('../../resources/assets/js/app/audience.js');
    const { initInsights } = await import('../../resources/assets/js/app/insights.js');
    window.libraryMediaActions = libraryMediaActions;

    window.Alpine = Alpine;
    initMediaDownload();
    initItemState();
    mediaCardView();
    itemHeadView();
    audienceView();
    initInsights();
    Alpine.directive('tooltip', () => {});
    Alpine.start();
});

afterEach(() => {
    roots.forEach((root) => root.remove());
    roots = [];
});

describe('the head bar of the Image Studio', () => {
    it('downloads the image on screen through its route, under the server name', async () => {
        const item = image();
        // The third picture of the batch is the one shown.
        item.output_file = item.output_files[2];
        const root = await mount(html.imagineHead, menuScope({ item }), (inner) => `<ul>${inner}</ul>`);

        const [link] = links(root);
        expect(link.getAttribute('href')).toBe(item.output_files[2].download_url);
        expect(link.getAttribute('download')).toBe('Mon-Espace_Affiche_2026-11-11_3.png');
    });

    it('keeps the stored file and the title for an image without a route', async () => {
        const item = image(false);
        const root = await mount(html.imagineHead, menuScope({ item }), (inner) => `<ul>${inner}</ul>`);

        const [link] = links(root);
        expect(link.getAttribute('href')).toBe('https://cdn.test/1.png');
        expect(link.getAttribute('download')).toBe('Affiche.png');
    });
});

describe('the head bar of the Video Studio', () => {
    it('downloads the video through its route instead of « video.mp4 »', async () => {
        const item = video();
        const root = await mount(html.videoHead, menuScope({ item }), (inner) => `<ul>${inner}</ul>`);

        const [link] = links(root);
        expect(link.getAttribute('href')).toBe(`/api/library/videos/${VIDEO}/files/01a09792-751a-715f-8dfb-988626000099/content`);
        expect(link.getAttribute('download')).toBe('Mon-Espace_Chien-sur-la-plage_2026-11-11.mp4');
    });

    it('falls back to the stored file for a video without a route', async () => {
        const root = await mount(html.videoHead, menuScope({ item: video(false) }), (inner) => `<ul>${inner}</ul>`);

        const [link] = links(root);
        expect(link.getAttribute('href')).toBe('https://cdn.test/1d43335a.mp4');
        expect(link.getAttribute('download')).toBe('video.mp4');
    });
});

describe('the ⋮ menu of a creation tile', () => {
    it.each([['image', image], ['video', video]])('downloads a %s through its route', async (kind, make) => {
        const menu = make();
        const root = await mount(html.creationMenu, menuScope({ menu, _itemType: `${kind}s` }));

        const [link] = links(root);
        expect(link.getAttribute('href')).toBe(menu.output_file.download_url);
        expect(link.getAttribute('download')).toBe(menu.output_file.download_name);
    });

    it('keeps the stored file without a route', async () => {
        const root = await mount(html.creationMenu, menuScope({ menu: image(false) }));

        const [link] = links(root);
        expect(link.getAttribute('href')).toBe('https://cdn.test/1.png');
        expect(link.getAttribute('download')).toBe('Affiche.png');
    });
});

describe('the quick actions of the Details pane', () => {
    const scope = (item) => ({ preview: item, pendingDelete: null, findAdapter: () => null, montageFrom() {} });

    it.each([['image', image], ['video', video]])('downloads a %s through its route', async (kind, make) => {
        const item = make();
        const root = await mount(html.details, scope(item));

        const link = [...root.querySelectorAll('a')].find((a) => a.querySelector('.ti-download'));
        expect(link.getAttribute('href')).toBe(item.output_file.download_url);
        expect(link.getAttribute('download')).toBe(item.output_file.download_name);
    });

    it('keeps the stored file without a route', async () => {
        const item = video(false);
        const root = await mount(html.details, scope(item));

        const link = [...root.querySelectorAll('a')].find((a) => a.querySelector('.ti-download'));
        expect(link.getAttribute('href')).toBe('https://cdn.test/1d43335a.mp4');
        expect(link.getAttribute('download')).toBe('');
    });
});

describe('the Library menu', () => {
    const scope = (menu, type) => ({
        ...window.libraryMediaActions(`/library/${type}`),
        resources: [menu], menu, menuX: 0, menuY: 0, menuEnd: false,
        $store: { user: { id: 'u' }, recents: { find() {}, remove() {} } },
    });

    it('gives each image of a batch its own route and rank', async () => {
        const menu = image();
        const root = await mount(html.libraryMenu, scope(menu, 'images'));
        root.querySelector('details').open = true;

        const batch = [...root.querySelectorAll('details a')];
        expect(batch.map((a) => a.getAttribute('href'))).toEqual(menu.output_files.map((file) => file.download_url));
        expect(batch.map((a) => a.getAttribute('download'))).toEqual([
            'Mon-Espace_Affiche_2026-11-11_1.png',
            'Mon-Espace_Affiche_2026-11-11_2.png',
            'Mon-Espace_Affiche_2026-11-11_3.png',
        ]);
    });

    it('downloads a video through its route', async () => {
        const menu = video();
        const root = await mount(html.libraryMenu, scope(menu, 'videos'));

        const link = [...root.querySelectorAll('a')].find((a) => a.querySelector('.ti-download'));
        expect(link.getAttribute('href')).toBe(menu.output_file.download_url);
        expect(link.getAttribute('download')).toBe('Mon-Espace_Chien-sur-la-plage_2026-11-11.mp4');
    });

    it('keeps the Library names for files without a route', async () => {
        const menu = image(false);
        const root = await mount(html.libraryMenu, scope(menu, 'images'));

        const batch = [...root.querySelectorAll('details a')];
        expect(batch.map((a) => a.getAttribute('href'))).toEqual(['https://cdn.test/1.png', 'https://cdn.test/2.png', 'https://cdn.test/3.png']);
        expect(batch.map((a) => a.getAttribute('download'))).toEqual(['Affiche-1.png', 'Affiche-2.png', 'Affiche-3.png']);
    });
});

describe('the media card in the chat', () => {
    const card = (routed = true) => ({
        id: VIDEO, kind: 'video', state: 'completed', title: 'Chien sur la plage', url: 'https://cdn.test/1d43335a.mp4',
        ...(routed ? {
            download_url: `/api/library/videos/${VIDEO}/files/01a09792-751a-715f-8dfb-988626000099/content`,
            download_name: 'Mon-Espace_Chien-sur-la-plage_2026-11-11.mp4',
        } : {}),
    });

    it('downloads the creation through its route and hands the route to the viewer', async () => {
        const root = await mount(html.chatCard, { card: card(), montageFrom() {} });

        const link = [...root.querySelectorAll('a')].find((a) => a.querySelector('.ti-download'));
        expect(link.getAttribute('href')).toBe(card().download_url);
        expect(link.getAttribute('download')).toBe('Mon-Espace_Chien-sur-la-plage_2026-11-11.mp4');

        window.preview = { open: vi.fn() };
        const box = root.querySelector('[data-media-item]');
        Alpine.$data(box).preview();
        expect(window.preview.open.mock.calls[0][0].items[0]).toMatchObject({
            src: 'https://cdn.test/1d43335a.mp4',
            downloadUrl: card().download_url,
            downloadName: 'Mon-Espace_Chien-sur-la-plage_2026-11-11.mp4',
        });
    });

    it('takes the route of a creation that finishes while the card is on screen', async () => {
        const { default: api } = await import('../../resources/assets/js/app/api.js');
        const finished = video();
        const get = vi.spyOn(api, 'get').mockResolvedValue({ json: async () => finished });
        const processing = { id: VIDEO, kind: 'video', state: 'processing', title: 'Chien sur la plage', url: null };
        const root = await mount(html.chatCard, { card: processing, montageFrom() {} });
        const link = () => [...root.querySelectorAll('a')].find((a) => a.querySelector('.ti-download'));

        // The poller asks for the item after its first interval (3 s).
        await vi.waitFor(() => expect(link().getAttribute('href')).toBe(finished.output_file.download_url), { timeout: 8000, interval: 100 });
        expect(link().getAttribute('download')).toBe('Mon-Espace_Chien-sur-la-plage_2026-11-11.mp4');
        expect(get).toHaveBeenCalledWith(`/library/${VIDEO}`, {}, { errorHandler: false });
        get.mockRestore();
    }, 15000);

    it('keeps the stored file and the title without a route', async () => {
        const root = await mount(html.chatCard, { card: card(false), montageFrom() {} });

        const link = [...root.querySelectorAll('a')].find((a) => a.querySelector('.ti-download'));
        expect(link.getAttribute('href')).toBe('https://cdn.test/1d43335a.mp4');
        expect(link.getAttribute('download')).toBe('Chien sur la plage');
    });
});

/**
 * The card above is drawn from what message.twig builds out of the tool result
 * and the message's items. That building is the real `groups` getter of the
 * rendered message, evaluated as Alpine would, then drawn by media.twig.
 */
describe('the chat message that builds the media card', () => {
    /** Every element of the rendered markup, template contents included. */
    const deep = (node) => [node, ...[...(node.content ?? node).children].flatMap(deep)];

    const groupsOf = (message) => {
        const holder = document.createElement('div');
        holder.innerHTML = html.chatMessage;
        const scope = deep(holder).find((el) => (el.getAttribute?.('x-data') || '').includes('get groups()'));
        expect(scope, 'message.twig no longer holds the groups getter').toBeTruthy();

        // eslint-disable-next-line no-new-func
        const data = new Function('message', 'isApprovalTool', 'getConnectorView', 'normalizeMessageGroups', `return (${scope.getAttribute('x-data')});`)(
            message, () => false, () => null, normalizeMessageGroups,
        );

        return data.groups;
    };

    const turn = (items) => ({
        id: 'm', role: 'assistant', isProcessing: false,
        parts: [{ id: 'p', type: 'tool', name: 'generate_video', result: JSON.stringify({ id: VIDEO, title: 'Chien sur la plage', url: 'https://cdn.test/old.mp4' }) }],
        items,
    });

    it('gives the card the route and the name of its finished creation', async () => {
        const finished = video();
        const [card] = groupsOf(turn([finished])).find((g) => g.type === 'media').cards;

        expect(card.download_url).toBe(finished.output_file.download_url);
        expect(card.download_name).toBe('Mon-Espace_Chien-sur-la-plage_2026-11-11.mp4');

        const root = await mount(html.chatCard, { card, montageFrom() {} });
        const link = [...root.querySelectorAll('a')].find((a) => a.querySelector('.ti-download'));
        expect(link.getAttribute('href')).toBe(finished.output_file.download_url);
        expect(link.getAttribute('download')).toBe('Mon-Espace_Chien-sur-la-plage_2026-11-11.mp4');
    });

    it('leaves a creation without a route on its stored file', async () => {
        const [card] = groupsOf(turn([video(false)])).find((g) => g.type === 'media').cards;

        expect(card.download_url).toBeUndefined();
        const root = await mount(html.chatCard, { card, montageFrom() {} });
        const link = [...root.querySelectorAll('a')].find((a) => a.querySelector('.ti-download'));
        expect(link.getAttribute('href')).toBe('https://cdn.test/1d43335a.mp4');
    });
});
