'use strict';

import Alpine from 'alpinejs';
import { toast } from '../base/toast';
import { __ } from '../base/translate';

/** The params that tell two takes apart at a glance; anything else stays in the creation's own page. */
const SETTINGS = ['aspect_ratio', 'resolution', 'quality', 'size', 'image_size', 'style', 'orientation'];

/** The pictures of a creation: every output of a multi-image one, the single output otherwise. */
export function imagesOf(item) {
    const files = Array.isArray(item?.output_files) && item.output_files.length
        ? item.output_files
        : (item?.output_file ? [item.output_file] : []);

    return files.filter(file => file?.url);
}

/** The main settings written under a side: the params above, then the picture's size. */
export function settingsOf(item, file) {
    const out = [];

    for (const key of SETTINGS) {
        const value = item?.params?.[key];
        if ((typeof value === 'string' && value) || typeof value === 'number') {
            const text = String(value);
            if (!out.includes(text)) out.push(text);
        }
    }

    if (file?.width && file?.height) out.push(`${file.width} × ${file.height}`);

    return out;
}

/** Creations as one run of pictures, so that stepping goes through a creation's images, then on to the next one. */
function entriesOf(creations) {
    const list = [];

    for (const item of creations) {
        const files = imagesOf(item);
        files.forEach((file, index) => list.push({ key: `${item.id}:${file.id ?? index}`, item, file, n: index + 1, of: files.length }));
    }

    return list;
}

/** Where a creation starts in the run: the picture it shows, else its first. */
function startOf(list, item) {
    const shown = item.output_file;
    const own = list.findIndex(entry => entry.item.id === item.id && shown && (entry.file.id ? entry.file.id === shown.id : entry.file.url === shown.url));

    return own >= 0 ? own : list.findIndex(entry => entry.item.id === item.id);
}

/**
 * « Compare » (#451): two creations of the same kind side by side. Picked from the feed's tiles (two at
 * most, a third replaces the oldest), or taken from a batch row; images for now. ← → move both sides one
 * picture, Tab changes the active side, Escape closes. Picks are kept in memory: they hold the creations
 * themselves, which a page change would only leave stale.
 */
export function creationCompare() {
    Alpine.store('creationCompare', {
        /** The `object` names that can be compared. */
        kinds: ['image'],

        picks: [],
        open: false,
        /** The run of pictures the two sides step through. */
        list: [],
        /** The run's position of the left and the right side. */
        at: [0, 1],
        active: 0,
        returnTo: null,
        /** Said to screen readers when Tab changes the side. */
        announcement: '',

        has(id) { return this.picks.some(pick => pick.id === id); },

        rank(id) { return this.picks.findIndex(pick => pick.id === id) + 1; },

        /** '' when it can be picked, 'kind' for something that cannot be compared, 'type' for another type than the pick's. */
        canPick(item) {
            if (!this.kinds.includes(item?.object) || !imagesOf(item).length) return 'kind';
            if (this.picks.length && !this.has(item.id) && this.picks[0].object !== item.object) return 'type';

            return '';
        },

        toggle(item) {
            if (this.has(item.id)) {
                this.picks = this.picks.filter(pick => pick.id !== item.id);
                return;
            }

            const refusal = this.canPick(item);
            if (refusal === 'type') {
                toast.error(__('Pick two creations of the same type to compare them.'));
                return;
            }
            if (refusal) {
                toast.error(__('Only images can be compared for now.'));
                return;
            }

            // A third pick takes the place of the oldest: the last two clicks are the pair.
            this.picks = [...this.picks, item].slice(-2);
        },

        clear() { this.picks = []; },

        /** A creation deleted from its menu is no longer a pick. */
        forget(id) {
            if (this.has(id)) this.picks = this.picks.filter(pick => pick.id !== id);
        },

        /** The feed changed (another filter, search or type): what it no longer lists is no longer a pick. */
        reconcile(creations) {
            const listed = new Set((creations || []).map(creation => creation.id));
            const kept = this.picks.filter(pick => listed.has(pick.id));
            if (kept.length !== this.picks.length) this.picks = kept;
        },

        /** Whether a batch row has two takes with a picture. */
        rowReady(items) { return (items || []).filter(item => this.kinds.includes(item.object) && imagesOf(item).length).length > 1; },

        /**
         * Opens the two picks, stepping through the feed's pictures from where each one is. A pick the feed
         * no longer lists is dropped rather than shown as a broken picture. `origin` is where the focus goes back.
         */
        compare(feed = [], origin = null) {
            this.reconcile(feed);
            if (this.picks.length !== 2) return false;

            const items = this.picks.map(pick => feed.find(creation => creation.id === pick.id));
            const list = entriesOf(feed.filter(creation => creation.object === items[0].object && imagesOf(creation).length));
            this.show(list, items.map(item => startOf(list, item)), origin);

            return true;
        },

        /** Opens the first two takes of a batch row, stepping through its takes. */
        compareRow(items, origin = null) {
            if (!this.rowReady(items)) return false;

            const takes = items.filter(item => this.kinds.includes(item.object) && imagesOf(item).length);
            const list = entriesOf(takes);
            this.show(list, [startOf(list, takes[0]), startOf(list, takes[1])], origin);

            return true;
        },

        show(list, at, origin = null) {
            this.list = list;
            this.at = at;
            this.active = 0;
            this.announcement = '';
            // The clicked element, not the focused one: some browsers (Safari, Firefox on macOS) do not focus a button on click.
            this.returnTo = origin || (typeof document !== 'undefined' ? document.activeElement : null);
            this.open = true;
        },

        side(index) { return this.list[this.at[index]] || null; },

        settings(index) { const entry = this.side(index); return entry ? settingsOf(entry.item, entry.file) : []; },

        /** Both sides move together, or neither does: the pair keeps its distance. */
        canStep(step) { return this.open && this.at.every(position => !!this.list[position + step]); },

        step(step) {
            if (!this.canStep(step)) return false;
            this.at = this.at.map(position => position + step);

            return true;
        },

        switchSide() {
            this.active = this.active === 0 ? 1 : 0;
            this.announcement = __('Active side: :side').replace(':side', this.active === 0 ? __('Left creation') : __('Right creation'));
        },

        close() {
            if (!this.open) return;
            this.open = false;
            this.list = [];

            const back = this.returnTo;
            this.returnTo = null;
            this.restoreFocus(back);
        },

        /**
         * Back to where the view was opened; when that is gone (the feed polls and draws a row again) or the
         * browser gave it no focus, to the picks bar, else to the feed itself.
         */
        restoreFocus(back) {
            if (typeof document === 'undefined') return;

            const shown = element => element?.isConnected && getComputedStyle(element).display !== 'none';
            const bar = document.querySelector('[data-creation-compare-bar]');
            const target = [back, bar, bar?.parentElement].find(shown);
            if (!target) return;

            if (!target.matches('a, button, input, select, textarea, [tabindex]')) target.setAttribute('tabindex', '-1');
            target.focus({ preventScroll: true });
        },

        /** Keys of the open view: caught before the page's own, which pages through the feed with the same arrows. */
        onKey(event) {
            if (!this.open || event.ctrlKey || event.altKey || event.metaKey) return;

            if (event.key === 'Escape') this.close();
            else if (event.key === 'ArrowRight') this.step(1);
            else if (event.key === 'ArrowLeft') this.step(-1);
            else if (event.key === 'Tab') this.switchSide();
            else return;

            event.preventDefault();
            event.stopPropagation();
        },
    });
}
