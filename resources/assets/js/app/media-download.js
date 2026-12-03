'use strict';

import Alpine from 'alpinejs';

/**
 * Where a download button of an image or a video points, and the name it
 * suggests (#449).
 *
 * An output file of a creation carries `download_url`: the library route, on
 * the page's own origin, that serves it under the server's one name
 * (`project_title_date_rank.ext`, sent as Content-Disposition). Every button
 * follows it, so the name no longer depends on the button.
 *
 * A file without it -- an item serialized before the route, an external file,
 * a cover, a sound -- keeps the stored URL and the name the button gave it
 * before (`fallback`).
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
 * route -- keeps the stored URL and the browser's name, as before.
 *
 * No name is suggested: the route, on the page's origin, names the file itself
 * (Content-Disposition) at download time. A canvas does not store the name,
 * which may hold a work folder other members cannot open, and a name kept in
 * memory would go stale once the creation is renamed.
 */
export function mediaDownloadOf(resource, url, viewerId = Alpine.store('user')?.id) {
    const files = [resource?.output_file, ...(Array.isArray(resource?.output_files) ? resource.output_files : [])];
    const file = url ? files.find((candidate) => candidate?.url === url) : null;
    const own = Boolean(viewerId) && String(resource?.user?.id ?? '') === String(viewerId);

    if (!file || !own) {
        return { href: url || null, name: '' };
    }

    return { href: mediaDownloadHref(file), name: '' };
}

/** `$mediaDownload.href(file)` and `$mediaDownload.name(file, fallback)` in Twig. */
export function initMediaDownload() {
    Alpine.magic('mediaDownload', () => ({
        href: mediaDownloadHref,
        name: mediaDownloadName,
    }));
}
