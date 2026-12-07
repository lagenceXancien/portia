import api from './agent-api.js';
import base from './api.js';
import { __ } from '../base/translate.js';

/**
 * The workspace's API keys, in the Agents tab (verrou 3, 07/12): the owner adds one (a name, the address, the key)
 * and its Agents may then call that API; the key is never shown again, only its last characters.
 */
export function agentApiKeys() {
    const blank = () => ({ name: '', base_url: 'https://', header: 'Authorization', prefix: 'Bearer ', secret: '', read_only: false });
    return {
        keys: [],
        loaded: false,
        adding: false,
        saving: false,
        armed: null,
        removing: null,
        form: blank(),
        async init() {
            try { this.keys = (await api.get('/missions/api-keys')).data.keys || []; } catch (_) { this.keys = []; }
            this.loaded = true;
        },
        async save() {
            if (this.saving) return;
            this.saving = true;
            try {
                this.keys = (await api.post('/missions/api-keys', this.form)).data.keys || [];
                this.form = blank();
                this.adding = false;
                window.toast?.success?.(__('Key saved. Your Agents can now call this API.'));
            } catch (error) {
                window.toast?.error?.(error?.message || __('The key could not be saved.'));
            } finally {
                this.saving = false;
            }
        },
        // A first click arms, a second deletes, as for the savoir-faire.
        async remove(key) {
            if (this.removing) return;
            if (this.armed !== key.id) { this.armed = key.id; return; }
            this.armed = null;
            this.removing = key.id;
            try {
                this.keys = (await base.delete('/missions/api-keys/' + key.id, { errorHandler: false })).data.keys || [];
            } catch (_) {
                window.toast?.error?.(__('The key could not be deleted.'));
            } finally {
                this.removing = null;
            }
        },
    };
}
