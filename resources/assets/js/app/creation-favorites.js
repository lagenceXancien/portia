'use strict';

import api from './api';
import { toast } from '../base/toast';
import { __ } from '../base/translate';

/**
 * The personal favorite of the Image and Video studios (#451).
 *
 * A star is the member's own (the shared pin of Recents is another thing) and
 * the server holds it: `is_favorite` comes with every image and video, `PUT` and
 * `DELETE /library/{kind}/{id}/favorite` set it, and `?favorite=1` on the feed's
 * request keeps the starred ones. The page keeps no list of its own: the flag is
 * written on every copy of the creation it holds (the feed's row, the open one,
 * its Recents row), so a Twig tile, the head bar and the menu all read one value.
 *
 * Spread into the tools' templates mixin (templates.js), whose `creations`,
 * `preview`, `creationKindOf()` and `resetCreations()` it relies on. Methods
 * only, for the same reason as the mixin.
 */
export const creationFavorites = {
    /** The feed shows the starred creations only. */
    creationsFavoritesOnly: false,

    /** Ids whose request is on its way: a second click waits for the first. */
    _favoritesPending: {},

    /** Only a generated image or video can be starred; a composition or a failed one cannot. */
    canFavorite(item) {
        return ['image', 'video'].includes(item?.object) && !!item.id;
    },

    setCreationsFavoritesOnly(on) {
        if (this.creationsFavoritesOnly !== on) {
            this.creationsFavoritesOnly = on;
            this.resetCreations();
        }
    },

    /**
     * Stars or unstars at once, and puts it back, with a notice, if the save fails.
     * In the starred-only feed an unstarred creation leaves it, and comes back on failure.
     * The open one stays until the feed is shown again: ← → start from its place.
     */
    toggleFavorite(item) {
        if (!this.canFavorite(item) || this._favoritesPending[item.id]) {
            return;
        }

        const id = item.id;
        const wanted = !item.is_favorite;
        const url = `/library/${this.creationKindOf(item)}/${id}/favorite`;
        const options = { errorHandler: false };

        // Copied, never written in place: the mixin's object is shared by every component spread from it.
        this._favoritesPending = { ...this._favoritesPending, [id]: true };
        this.writeFavorite(id, wanted, item);
        const open = !this.activeTab && this.preview?.id === id;
        const leftAt = this.creationsFavoritesOnly && !wanted && !open
            ? this.creations.findIndex(row => row.id === id)
            : -1;
        const left = leftAt >= 0 ? this.creations.splice(leftAt, 1)[0] : null;

        return (wanted ? api.put(url, {}, options) : api.delete(url, options))
            .catch(() => {
                this.writeFavorite(id, !wanted, item);
                if (left) {
                    this.creations.splice(Math.min(leftAt, this.creations.length), 0, left);
                }
                toast.error(wanted
                    ? __('The creation could not be added to your favorites.')
                    : __('The creation could not be removed from your favorites.'));
            })
            .finally(() => {
                const { [id]: _done, ...rest } = this._favoritesPending;
                this._favoritesPending = rest;
            });
    },

    /** The starred-only feed is shown again: what was unstarred while open leaves it. */
    dropUnstarred() {
        if (this.creationsFavoritesOnly) {
            this.creations = this.creations.filter(row => row.is_favorite);
        }
    },

    /** Every copy of the creation this page holds. */
    writeFavorite(id, favorite, clicked = null) {
        const copies = [
            clicked,
            ...(this.creations || []).filter(row => row.id === id),
            this.preview?.id === id ? this.preview : null,
            this.$store?.recents?.find?.(id),
        ];

        for (const copy of copies) {
            if (copy) {
                copy.is_favorite = favorite;
            }
        }
    },
};
