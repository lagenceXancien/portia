'use strict';

import Alpine from 'alpinejs';
import api from './api';

/**
 * Where a download button of an image or a video points, and the name it
 * suggests (#449).
 *
 * An output file of a creation carries `download_url`: the library route, on
 * the page's own origin, that serves it under the server's one name
 * (`project_title_date_rank.ext`, sent as Content-Disposition). Every button
 * follows it, so the name no longer depends on the button. A cover carries
 * one too, its name ending in `cover` (#718).
 *
 * A file without it -- an item serialized before the route, an external file,
 * a sound -- keeps the stored URL and the name the button gave it before
 * (`fallback`).
 */
export function mediaDownloadHref(file) {
    return file?.download_url || file?.url || null;
}

export function mediaDownloadName(file, fallback = '') {
    if (file?.download_url) {
        // The server names the file; the attribute only repeats it.
        return file.download_name || '';
    }

    return fallback;
}

/**
 * Visual Studio's download buttons, which know a media by its URL and the
 * creation it came from (#449): the creation's output file at that URL, by
 * the rule above.
 *
 * A canvas keeps its creations and other members may open it, so the route is
 * taken only for the viewer's own creation, the one it lets them read. Anything
 * else -- someone else's creation, a reference image, a canvas saved before the
 * route -- keeps the stored URL and the browser's name, as before. A click on
 * a creation's file asks the server first (mediaDownloadClick, below, #718).
 *
 * No name is suggested: the route, on the page's origin, names the file itself
 * (Content-Disposition) at download time. A canvas does not store the name,
 * which may hold a work folder other members cannot open, and a name kept in
 * memory would go stale once the creation is renamed.
 */
export function mediaDownloadOf(resource, url, viewerId = Alpine.store('user')?.id) {
    const file = shownFile(resource, url);
    const own = Boolean(viewerId) && String(resource?.user?.id ?? '') === String(viewerId);

    if (!file || !own) {
        return { href: url || null, name: '' };
    }

    return { href: mediaDownloadHref(file), name: '' };
}

/**
 * The click of a Visual Studio download button whose creation the canvas
 * cannot vouch for: someone else's, or one saved without its route (#718).
 * Undefined when there is nothing to ask (the viewer's own route, a reference
 * image, a URL of no creation): the link is followed as it is.
 *
 * The click asks the server for the creation as this viewer sees it. Its
 * resource carries the route only for a viewer it lets read the creation
 * (`routable`, ImageResource and VideoResource), so the file then comes through
 * the route, named by the server; otherwise it is the stored file, as before.
 * Only the route is used, nothing is written to the canvas, no name suggested.
 */
export function mediaDownloadClick(resource, url, viewerId = Alpine.store('user')?.id, read = readCreation) {
    const file = shownFile(resource, url);

    if (!file || !resource?.id || mediaDownloadOf(resource, url, viewerId).href !== url) {
        return undefined;
    }

    return (event) => {
        // A new tab or a window is the browser's own: the stored file, as before.
        if (event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
            return;
        }

        event.preventDefault();

        return readOnce(String(resource.id), read)
            .then((fresh) => {
                const same = outputFiles(fresh).find((candidate) => (file.id && candidate.id === file.id) || candidate.url === url);

                return String(fresh?.id ?? '') === String(resource.id) && same?.download_url ? same.download_url : url;
            })
            .catch(() => url)
            .then((href) => follow(href));
    };
}

function outputFiles(resource) {
    return [resource?.output_file, ...(Array.isArray(resource?.output_files) ? resource.output_files : [])].filter(Boolean);
}

function shownFile(resource, url) {
    return url ? outputFiles(resource).find((candidate) => candidate.url === url) || null : null;
}

// One question per creation and page; a failed one is asked again next time.
const readings = new Map();

function readOnce(id, read) {
    if (!readings.has(id)) {
        readings.set(id, Promise.resolve()
            .then(() => read(id))
            .catch((error) => {
                readings.delete(id);
                throw error;
            }));
    }

    return readings.get(id);
}

async function readCreation(id) {
    const response = await api.get(`/library/${encodeURIComponent(id)}`, {}, { errorHandler: false });

    return response?.data ?? (typeof response?.json === 'function' ? response.json() : null);
}

/** What the button's own click would have done, with the address it settled on. */
function follow(href) {
    const link = document.createElement('a');
    link.href = href;
    link.download = '';
    link.rel = 'noopener';
    document.body.append(link);
    link.click();
    link.remove();
}

/** `$mediaDownload.href(file)` and `$mediaDownload.name(file, fallback)` in Twig. */
export function initMediaDownload() {
    Alpine.magic('mediaDownload', () => ({
        href: mediaDownloadHref,
        name: mediaDownloadName,
    }));
}
