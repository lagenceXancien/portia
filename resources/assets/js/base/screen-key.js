`use strict`;

/**
 * Side panels are remembered per screen — the first two path segments, so
 * app/chat/<id> and app/chat share one memory and app/editor has its own —
 * the way a panel folded on one screen stays open on the others. The inline
 * scripts in layouts/base.twig and layouts/main.twig build the same key.
 */
export function screenKey(name) {
    return name + ':' + location.pathname.split('/').filter(Boolean).slice(0, 2).join('/');
}
