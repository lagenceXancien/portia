'use strict';

import api from './api';
import { __ } from '../base/translate.js';

/**
 * AX Brain › Settings (AX Brain and SharePoint, lot 1). The workspace
 * switch, and each SharePoint site with its state in one word and the next
 * thing to do: check again, copy the instructions, ask for write access.
 */
export function axBrainSettings(flags = {}) {
    return {
        platform: Boolean(flags.platform),
        enabled: Boolean(flags.workspace),
        switching: false,
        loading: true,
        overview: null,
        busy: null,
        pendingWriteProbe: null,

        get badgeLabel() {
            if (!this.platform) return __('Not available');
            return this.enabled ? __('On') : __('Off');
        },

        get badgeClass() {
            return this.platform && this.enabled ? 'badge-success' : '';
        },

        workspaceId() {
            return this.$store.workspace.id;
        },

        async load() {
            if (!this.platform) {
                this.loading = false;
                return;
            }
            this.loading = true;
            try {
                const response = await api.get(`/workspaces/${this.workspaceId()}/microsoft/ax-brain`, {}, { errorHandler: false });
                this.overview = response.data;
                this.enabled = Boolean(response.data?.switches?.workspace);
            } catch (_) {
                this.overview = this.overview || { sites: [], connection: null, switches: {} };
            } finally {
                this.loading = false;
            }
        },

        async toggle(on) {
            if (this.switching) return;
            this.switching = true;
            try {
                await api.put(`/workspaces/${this.workspaceId()}/rag`, { enabled: on }, { errorHandler: false });
                this.enabled = on;
                window.toast?.success(on ? __('AX Brain is on for this workspace.') : __('AX Brain is off for this workspace.'));
                // The Sources page and the menus read the switch on the server: reload them.
                window.setTimeout(() => window.location.reload(), 350);
            } catch (_) {
                this.enabled = !on;
                window.toast?.error(__('AX Brain can’t be changed right now.'));
            } finally {
                this.switching = false;
            }
        },

        stateLabel(site) {
            return {
                ready: __('Ready'),
                read_only: __('Read only'),
                waiting_consent: __('Waiting for Microsoft’s consent'),
                error: __('Error'),
            }[site.state] || site.state;
        },

        stateClass(site) {
            return { ready: 'badge-success', read_only: 'badge-info', waiting_consent: 'badge-alert', error: 'badge-failure' }[site.state] || '';
        },

        stateHelp(site) {
            if (site.state === 'ready') return __('Members read the documents they are allowed to, and the work done in Avatawork can be filed here.');
            if (site.state === 'read_only') return __('Members read the documents they are allowed to. Writing into this site is not granted yet.');
            if (site.state === 'waiting_consent') {
                const apps = (site.missing || []).map(key => key === 'service' ? 'Avatawork SharePoint Service' : 'Avatawork SharePoint Delegated');
                return __('The Microsoft administrator has not granted this site to: :apps. Copy the instructions, send them, then check again.').replace(':apps', apps.join(', '));
            }
            return {
                connection_inactive: __('The Microsoft organization is no longer connected. Connect it again above.'),
                selected_role_insufficient: __('Microsoft reports a right lower than the one asked. Have the administrator grant the site again, then check again.'),
            }[site.reason] || __('Microsoft reports a problem with this site. Check again, or have the administrator look at it.');
        },

        /** Re-tests every grant Microsoft has not confirmed; a write grant asks first. */
        async verify(site) {
            const pending = (site.grants || []).filter(grant => grant.state !== 'verified');
            if (!pending.length) {
                await this.load();
                return;
            }
            if (pending.some(grant => grant.required_role === 'write')) {
                this.pendingWriteProbe = site;
                window.modal?.open('ax-brain-write-probe');
                return;
            }
            await this.probe(site, pending, {});
        },

        async confirmWriteProbe() {
            const site = this.pendingWriteProbe;
            this.pendingWriteProbe = null;
            window.modal?.close();
            if (!site) return;
            const pending = (site.grants || []).filter(grant => grant.state !== 'verified');
            await this.probe(site, pending, { confirmation: 'VERIFY_WRITE' });
        },

        async probe(site, grants, body) {
            const connectionId = this.overview?.connection?.id;
            if (!connectionId) return;
            this.busy = site.id;
            let verified = 0;
            for (const grant of grants) {
                try {
                    const response = await api.post(
                        `/workspaces/${this.workspaceId()}/microsoft/connections/${connectionId}/grants/${grant.id}/test`,
                        grant.required_role === 'write' ? body : {},
                        { errorHandler: false },
                    );
                    if (response.data?.grant_state === 'verified') verified++;
                } catch (error) {
                    const code = error?.response?.data?.code;
                    if (code === 'DELEGATED_IDENTITY_REQUIRED') {
                        window.toast?.error(__('Link your Microsoft account above before checking a site.'));
                        break;
                    }
                    if (code === 'RATE_LIMITED') {
                        window.toast?.error(__('Too many checks in a row. Wait a minute, then try again.'));
                        break;
                    }
                }
            }
            this.busy = null;
            await this.load();
            if (verified === grants.length) {
                window.toast?.success(__('Microsoft confirmed the access to this site.'));
            } else {
                window.toast?.error(__('Microsoft has not confirmed every access yet. Check the instructions were applied.'));
            }
        },

        /** Declares the write need on the delegated grant; Microsoft still has to grant it. */
        async enableWrite(site) {
            const connectionId = this.overview?.connection?.id;
            const grant = (site.grants || []).find(item => item.mode === 'delegated');
            if (!connectionId || !grant) return;
            this.busy = site.id;
            try {
                await api.post(
                    `/workspaces/${this.workspaceId()}/microsoft/connections/${connectionId}/grants/${grant.id}/enable-write`,
                    { confirmation: 'ENABLE_DELEGATED_WRITE' },
                    { errorHandler: false },
                );
                window.toast?.success(__('Write access asked. Send the instructions to the Microsoft administrator, then check again.'));
            } catch (_) {
                window.toast?.error(__('Write access can’t be asked right now.'));
            } finally {
                this.busy = null;
                await this.load();
            }
        },

        /** What the owner hands to the Microsoft administrator: which app, which site, which right. */
        async copyInstructions(site) {
            const apps = this.overview?.connection?.applications || {};
            const wanted = site.state === 'waiting_consent'
                ? (site.missing || [])
                : ['delegated'];
            const right = site.write?.declared && !site.write?.verified ? 'Write' : 'Read';
            const lines = [
                right === 'Write'
                    ? __('Avatawork asks for write access to a SharePoint site (Sites.Selected permission).')
                    : __('Avatawork asks for read access to a SharePoint site (Sites.Selected permission).'),
                '',
                __('Site: %s', site.web_url),
                ...wanted.filter(key => apps[key]).map(key => __('Application: %s (%s)', key === 'service' ? 'Avatawork SharePoint Service' : 'Avatawork SharePoint Delegated', apps[key])),
                right === 'Write' ? __('Right: write') : __('Right: read'),
                '',
                __('With PnP PowerShell, for each application:'),
                ...wanted.filter(key => apps[key]).map(key => `Grant-PnPEntraIDAppSitePermission -AppId ${apps[key]} -DisplayName "${key === 'service' ? 'Avatawork SharePoint Service' : 'Avatawork SharePoint Delegated'}" -Site ${site.web_url} -Permissions ${right}`),
            ];
            if (right === 'Write') {
                lines.push('', __('If the application already has read access on this site, raise it instead:'));
                lines.push(`Get-PnPEntraIDAppSitePermission -Site ${site.web_url}`);
                lines.push(`Set-PnPEntraIDAppSitePermission -Site ${site.web_url} -PermissionId <id> -Permissions Write`);
            }
            try {
                await navigator.clipboard.writeText(lines.join('\n'));
                window.toast?.success(__('Instructions copied.'));
            } catch (_) {
                window.toast?.error(__('The instructions can’t be copied.'));
            }
        },
    };
}
