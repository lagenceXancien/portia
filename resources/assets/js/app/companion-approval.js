import api from './api.js';
import { listening } from './realtime.js';

/** Where a parked action has ended: the Chat's turn can resume. */
const PARKED_OVER = ['done', 'refused', 'failed', 'expired'];

/**
 * The Chat's card while Portia waits for the person's computer. Every approval is given here since 24/11, writes
 * and commands alike.
 *
 * It reads Portia when it appears, and again each time the page is rung (`realtime:jobs`) or reconnects
 * (`realtime:connected`): never on a timer (decision of 10/12). A page that does not listen on the event server is
 * never rung, so there, and only there, it keeps reading every 1.5 s as before 14/12: the turn then holds the request
 * while the computer works, and nothing else would show the approval. It switches when the page starts listening
 * (`realtime:connected`) or stops for good (`realtime:stopped`).
 *
 * `messageId` names the Chat message parked on the change (lot 5b, 14/12): the card then also reads where that
 * message's action stands, to say « Running on your computer… » once the computer took it, and to offer « Stop
 * waiting » until then. On a page that reads on its timer (it does not listen, or no longer), nothing rings the Chat
 * when that action is over, so the card tells it once: `companion:parked-over` with `{ messageId }` (round 3, 14/12).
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
export function companionApproval({ messageId = null } = {}) {
    return {
        items: [],
        busy: false,
        timer: null,
        poll: null,
        now: Date.now(),
        messageId,
        /** The action the parked message waits for: `{ id, kind, status, decision }`, or null. */
        action: null,
        /** The Chat was told the parked action is over (a page that reads on its timer only). */
        told: false,

        init() {
            this.load();
            // The countdown is this browser's own clock: it asks Portia nothing.
            this.timer = setInterval(() => { this.now = Date.now(); }, 1000);
            if (!listening()) {
                this.readEvery();
            }
            this._onSignal = () => this.load();
            // Connected: rung from now on, so the timer stops. Stopped for good: nothing will ring, so it reads again.
            this._onConnected = () => { this.readOnRing(); this.load(); };
            this._onStopped = () => this.readEvery();
            window.addEventListener('realtime:jobs', this._onSignal);
            window.addEventListener('realtime:connected', this._onConnected);
            window.addEventListener('realtime:stopped', this._onStopped);
        },

        destroy() {
            clearInterval(this.timer);
            this.readOnRing();
            window.removeEventListener('realtime:jobs', this._onSignal);
            window.removeEventListener('realtime:connected', this._onConnected);
            window.removeEventListener('realtime:stopped', this._onStopped);
        },

        /** The page does not listen (or no longer): read Portia every 1.5 s, as before 14/12. */
        readEvery() {
            if (this.poll === null) {
                this.poll = setInterval(() => this.load(), 1500);
            }
        },

        /** The page listens: read Portia only when rung. */
        readOnRing() {
            clearInterval(this.poll);
            this.poll = null;
        },

        /** Items still waiting for an answer, in the order they came. */
        get waiting() {
            return this.items.filter(item => item.final === null);
        },

        /**
         * The computer took the parked action and has not been told no: it is doing it, or asking for the approval
         * this card shows. A write one of the person's rules covers is taken with no decision and runs at once, so
         * « taken » is what counts, not « allowed » (review of 14/12). Stopping now would not stop it.
         */
        get running() {
            return this.action?.status === 'claimed' && this.action?.decision !== 'refused';
        },

        /** The parked turn can still be let go: the computer has not taken the action. */
        get stoppable() {
            return this.messageId !== null && !this.running;
        },

        remaining(item) {
            return Math.max(0, Math.round((item.deadline - this.now) / 1000));
        },

        async load() {
            if (this.messageId !== null) {
                try {
                    this.action = (await api.get(`/companion/messages/${this.messageId}/action`, {}, { errorHandler: false })).data;
                } catch (_) {
                    // Not sent yet, or gone: the card keeps waiting.
                }
                this.tellWhenOver();
            }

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

        /**
         * The parked action is over and this page reads on its timer: nothing will ring the Chat, so the card tells it
         * once to resume the turn. A page that listens is rung instead (no read on a timer there, decision of 10/12).
         */
        tellWhenOver() {
            if (this.told || this.poll === null || !PARKED_OVER.includes(this.action?.status)) {
                return;
            }
            this.told = true;
            window.dispatchEvent(new CustomEvent('companion:parked-over', { detail: { messageId: this.messageId } }));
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
