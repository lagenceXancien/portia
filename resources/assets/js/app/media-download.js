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

/** `$mediaDownload.href(file)` and `$mediaDownload.name(file, fallback)` in Twig. */
export function initMediaDownload() {
    Alpine.magic('mediaDownload', () => ({
        href: mediaDownloadHref,
        name: mediaDownloadName,
    }));
}
