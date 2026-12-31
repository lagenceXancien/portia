// @vitest-environment jsdom
import { afterEach, beforeAll, describe, expect, it, vi } from 'vitest';
import { execFileSync } from 'node:child_process';
import Alpine from 'alpinejs';

/**
 * #718, point 2: the « Download » of an Agent's image or video deliverable and
 * « Download cover image » go through the Library's route, which names the
 * file on the server (one rule, `cover` in a cover's name). A deliverable or a
 * cover the server gave no route keeps its stored file, as before.
 *
 * The markup is the real Twig, rendered by PHP and mounted with Alpine; the
 * deliverables are built by the real `agentMessageFiles` from the API's rows.
 */
const render = String.raw`
require getcwd() . '/vendor/autoload.php';
$twig = new Twig\Environment(new Twig\Loader\FilesystemLoader(getcwd() . '/resources/views'), ['autoescape' => 'html']);
$twig->addFunction(new Twig\TwigFunction('__', fn($text) => $text));
$twig->addFunction(new Twig\TwigFunction('p__', fn($context, $text) => $text));
$twig->addGlobal('option', ['billing' => ['usage_mode' => 'unpaced'], 'features' => ['video' => ['is_enabled' => true], 'chat' => ['name' => 'AI']]]);
echo json_encode([
    'agentCall' => $twig->render('snippets/chat/agent-call.twig', ['ref' => 'message']),
    'libraryMenu' => $twig->render('snippets/library/media-menu.twig', []),
    'musicHead' => $twig->render('snippets/head/composer.twig', []),
]);
`;

const VIDEO = '01a09792-751a-715f-8dfb-988626c00500';
const MUSIC = '01a09792-751a-715f-8dfb-988626c00600';
const IMAGE = '01a09792-751a-715f-8dfb-988626c004e7';
const COVER = '01a09792-751a-715f-8dfb-988626000077';
const route = (type, item, file) => `/api/library/${type}/${item}/files/${file}/content`;

let html;
let agentMessageFiles;
let roots = [];

const tick = async () => {
    for (let i = 0; i < 5; i++) {
        await new Promise((resolve) => setTimeout(resolve, 0));
    }
};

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

const downloadLinks = (root, icon = 'ti-download') => [...root.querySelectorAll('a')].filter((a) => a.querySelector(`.${icon}`));

/** The agent card's deliverables: the real block of agent-call.twig, without the card around it. */
function deliverablesBlock() {
    const doc = document.createElement('template');
    doc.innerHTML = html.agentCall;
    const block = [...doc.content.querySelectorAll('template[x-if]')]
        .find((template) => template.getAttribute('x-if') === '(message.files || []).some(f => f.agent)');

    return block.outerHTML;
}

/** Rows as the missions API gives them (MissionDeliverableSharing::view). */
const rows = () => [
    {
        id: 'a-video', path: '/workspace/out/film.mp4', kind: 'video', library_item_id: VIDEO, url: 'https://cdn.test/film.mp4',
        origin: { id: 'm-1' }, download_url: route('videos', VIDEO, 'f-video'),
    },
    {
        id: 'a-image', path: '/workspace/out/storyboard.png', kind: 'image', library_item_id: IMAGE, url: 'https://cdn.test/storyboard.png',
        origin: { id: 'm-1' }, download_url: route('images', IMAGE, 'f-image'),
    },
    // Saved before the route, and a written document: their stored file, as before.
    { id: 'a-old', path: '/workspace/out/old.png', kind: 'image', library_item_id: IMAGE, url: 'https://cdn.test/old.png', origin: { id: 'm-1' } },
    { id: 'a-doc', path: '/workspace/out/notes.md', document_id: 'd-1', url: '/api/library/documents/d-1/files/f-doc/content', origin: { id: 'm-1' } },
    // What this viewer may not read: no file at all.
    { id: 'a-hidden', status: 'restricted', review_required: true },
];

const cardScope = (files) => ({
    message: { files },
    conversation: { id: 'c-1' },
    openDeliverable() {}, markOpened() {}, confirmShare() {},
    thread() { return null; },
    deliverableType() { return { icon: 'ti-file', label: 'File' }; },
});

beforeAll(async () => {
    vi.stubGlobal('localStorage', { getItem: () => null, setItem() {}, removeItem() {} });
    vi.spyOn(console, 'warn').mockImplementation(() => {});
    html = JSON.parse(execFileSync('php', ['-r', render], { encoding: 'utf8' }));

    const { initMediaDownload } = await import('../../resources/assets/js/app/media-download.js');
    const { initItemState } = await import('../../resources/assets/js/app/item-state.js');
    const { libraryMediaActions } = await import('../../resources/assets/js/app/library-media-actions.js');
    ({ agentMessageFiles } = await import('../../resources/assets/js/app/agent-message.js'));
    window.libraryMediaActions = libraryMediaActions;

    window.Alpine = Alpine;
    initMediaDownload();
    initItemState();
    Alpine.directive('tooltip', () => {});
    Alpine.start();
});

afterEach(() => {
    roots.forEach((root) => root.remove());
    roots = [];
});

describe('an Agent\'s deliverables', () => {
    it('take the route the server gave for a Library image or video, and keep the stored file otherwise', async () => {
        const files = agentMessageFiles(rows());
        const root = await mount(deliverablesBlock(), cardScope(files));

        const links = downloadLinks(root);
        expect(links.map((link) => link.getAttribute('href'))).toEqual([
            route('videos', VIDEO, 'f-video'),
            route('images', IMAGE, 'f-image'),
            'https://cdn.test/old.png',
            // A text leaves as Word or PDF (25/12).
            '/api/editor/documents/d-1/export/docx',
            '/api/editor/documents/d-1/export/pdf',
        ]);
        // The route names the file: the link suggests nothing of its own.
        expect(links.every((link) => link.getAttribute('download') === '')).toBe(true);
    });

    it('still play and show from the stored file', async () => {
        const root = await mount(deliverablesBlock(), cardScope(agentMessageFiles(rows())));

        expect(root.querySelector('video').getAttribute('src')).toBe('https://cdn.test/film.mp4');
        expect([...root.querySelectorAll('img')].map((img) => img.getAttribute('src'))).toEqual(['https://cdn.test/storyboard.png', 'https://cdn.test/old.png']);
    });

    it('carry the route only from the server\'s row, never made up', () => {
        const files = agentMessageFiles(rows());

        expect(files.map((file) => file.downloadUrl ?? null)).toEqual([route('videos', VIDEO, 'f-video'), route('images', IMAGE, 'f-image'), null, null]);
    });
});

describe('Download cover image', () => {
    const cover = (routed, type, item) => ({
        id: COVER, object: 'image_file', url: 'https://cdn.test/cover.png', extension: 'png', width: 512, height: 512,
        ...(routed ? { download_name: 'Mon-Espace_Chien_2026-11-11_cover.png', download_url: route(type, item, COVER) } : {}),
    });
    const access = { scope: 'WORKSPACE', capabilities: { read: true, download: true, use: true, edit: true, share: true, trash: true } };
    const videoItem = (routed) => ({
        id: VIDEO, object: 'video', title: 'Chien', state: 3, user: { id: 'u' }, access, params: {}, meta: {}, input_files: [],
        created_at: '2026-11-11T08:00:00Z', output_file: { id: 'f-video', url: 'https://cdn.test/film.mp4', extension: 'mp4' },
        cover_image: cover(routed, 'videos', VIDEO),
    });
    const music = (routed) => ({
        id: MUSIC, object: 'composition', title: 'Chien', state: 3, user: { id: 'u' }, access, params: {}, meta: {},
        created_at: '2026-11-11T08:00:00Z', output_file: { id: 'f-sound', url: 'https://cdn.test/sound.mp3', extension: 'mp3' },
        cover_image: cover(routed, 'compositions', MUSIC),
    });
    const libraryScope = (menu, type) => ({
        ...window.libraryMediaActions(`/library/${type}`),
        resources: [menu], menu, menuX: 0, menuY: 0, menuEnd: false,
        $store: { user: { id: 'u' }, recents: { find() {}, remove() {} } },
    });
    const headScope = (item) => ({ item, closeMenu() {}, fileIntoSharePoint() {} });

    it('in the Library menu, goes through the route under the server\'s name, for a video and a music', async () => {
        for (const [item, type] of [[videoItem(true), 'videos'], [music(true), 'compositions']]) {
            const [link] = downloadLinks(await mount(html.libraryMenu, libraryScope(item, type)), 'ti-photo-down');

            expect(link.getAttribute('href')).toBe(item.cover_image.download_url);
            expect(link.getAttribute('download')).toBe('Mon-Espace_Chien_2026-11-11_cover.png');
        }
    });

    it('in the Library menu, keeps the stored file and the Library\'s name without a route', async () => {
        const item = videoItem(false);
        const [link] = downloadLinks(await mount(html.libraryMenu, libraryScope(item, 'videos')), 'ti-photo-down');

        expect(link.getAttribute('href')).toBe('https://cdn.test/cover.png');
        expect(link.getAttribute('download')).not.toContain('_cover');
        expect(link.getAttribute('download')).toMatch(/\.png$/);
    });

    it('in the music studio\'s menu, goes through the route; the sound keeps its stored file', async () => {
        const root = await mount(html.musicHead, headScope(music(true)), (inner) => `<ul>${inner}</ul>`);
        const [coverLink] = downloadLinks(root, 'ti-photo-down');
        const [soundLink] = downloadLinks(root);

        expect(coverLink.getAttribute('href')).toBe(route('compositions', MUSIC, COVER));
        expect(coverLink.getAttribute('download')).toBe('Mon-Espace_Chien_2026-11-11_cover.png');
        expect(soundLink.getAttribute('href')).toBe('https://cdn.test/sound.mp3');
    });

    it('in the music studio\'s menu, keeps the stored cover without a route', async () => {
        const root = await mount(html.musicHead, headScope(music(false)), (inner) => `<ul>${inner}</ul>`);
        const [coverLink] = downloadLinks(root, 'ti-photo-down');

        expect(coverLink.getAttribute('href')).toBe('https://cdn.test/cover.png');
        expect(coverLink.getAttribute('download')).toBe('');
    });
});
