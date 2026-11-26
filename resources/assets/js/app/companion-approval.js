import api from './api.js';

/**
 * The Chat's card while Portia waits for the person's computer. Every approval is given here since 24/11, writes
 * and commands alike; the card only lives while the tool runs, so the polling stops with it.
 *
 * What the design reads, per item:
 * - `summary`, `path`, `preview` (a write's content) or `command`;
 * - `choices`: what `decide` accepts for it. Always `approved` and `refused`, plus at most one standing option,
 *   `always_folder` for a write or `conversation_hour` for a command; a checkbox maps to it:
 *   `decide(item, checked ? item.standing : 'approved')`;
 * - `standing`: that option, or null;
 * - `deadline`: when the computer refuses on its own (ms, this browser's clock); `remaining()` gives seconds left;
 * - `final`: null while it waits, then 'done', 'refused', 'failed' or 'expired' once answered (the item stays in
 *   `items`, so the card can fold it into one line), with `error` when there is one.
 */
export function companionApproval() {
    return {
        items: [],
        busy: false,
        timer: null,
        now: Date.now(),

        init() {
            this.load();
            this.timer = setInterval(() => { this.now = Date.now(); this.load(); }, 1500);
        },

        destroy() {
            clearInterval(this.timer);
        },

        /** Items still waiting for an answer, in the order they came. */
        get waiting() {
            return this.items.filter(item => item.final === null);
        },

        remaining(item) {
            return Math.max(0, Math.round((item.deadline - this.now) / 1000));
        },

        async load() {
            let pending;
            try {
                pending = (await api.get('/companion/pending', {}, { errorHandler: false })).data.data || [];
            } catch (_) {
                return; // The card stays as it is: the computer may still answer.
            }

            const known = new Set(this.items.map(item => item.id));
            for (const item of pending) {
                if (!known.has(item.id)) {
                    this.items.push({
                        ...item,
                        standing: item.choices.find(c => c === 'always_folder' || c === 'conversation_hour') || null,
                        deadline: Date.now() + item.expires_in * 1000,
                        final: null,
                        error: null,
                    });
                }
            }

            // An item no longer pending was answered (here, on another tab, or by the clock): read how it ended.
            const still = new Set(pending.map(item => item.id));
            for (const item of this.items.filter(i => i.final === null && !still.has(i.id))) {
                await this.settle(item);
            }
        },

        async settle(item) {
            try {
                const outcome = (await api.get(`/companion/requests/${item.id}`, {}, { errorHandler: false })).data;
                if (['pending', 'claimed'].includes(outcome.status)) {
                    return; // Approved, and the computer is still doing it.
                }
                item.final = outcome.status;
                item.error = outcome.error;
            } catch (_) {
                // Read again on the next round.
            }
        },

        /** approved, always_folder (a write), conversation_hour (a command) or refused: the computer reads it. */
        async decide(item, decision) {
            this.busy = true;
            try {
                await api.post(`/companion/actions/${item.id}/decide`, { decision }, { errorHandler: false });
            } catch (_) {
                // Answered elsewhere meanwhile: its outcome is read below.
            } finally {
                this.busy = false;
                await this.settle(item);
            }
        },

        /** Show the file in the Explorer on the computer. */
        async reveal(item) {
            if (!item.device_id || !item.path) { return; }
            await api.post(`/companion/devices/${item.device_id}/requests`, { kind: 'reveal', params: { path: item.path } }, { errorHandler: false })
                .catch(() => null);
        },
    };
}
