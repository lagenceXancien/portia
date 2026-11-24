import api from './api.js';

/**
 * The Chat's card while Portia waits for the person's computer (lot 1 bis, 24/11). It reads what waits for an
 * approval, and lets a write be approved or refused here. The card only lives while the tool runs, so the
 * polling stops with it.
 */
export function companionApproval() {
    return {
        items: [],
        busy: false,
        timer: null,

        init() {
            this.load();
            this.timer = setInterval(() => this.load(), 1500);
        },

        destroy() {
            clearInterval(this.timer);
        },

        async load() {
            try {
                const response = await api.get('/companion/pending', {}, { errorHandler: false });
                this.items = response.data.data || [];
            } catch (_) {
                // The card stays on « waiting »: the computer may still answer.
            }
        },

        async decide(item, approve) {
            this.busy = true;
            try {
                await api.post(`/companion/actions/${item.id}/decide`, { approve }, { errorHandler: false });
            } catch (_) {
                // Answered on the computer meanwhile: nothing to do.
            } finally {
                this.items = this.items.filter(i => i.id !== item.id);
                this.busy = false;
            }
        },
    };
}
