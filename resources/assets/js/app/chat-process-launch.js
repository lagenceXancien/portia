'use strict';

import api from './api';
import { __ } from '../base/translate';

/** Clean user message sent into the Chat so WorkflowTool triggers the existing elicitation card. */
export function launchProcessPrompt(process) {
    const name = String(process?.name || '').trim();
    return __('Launch the process « :name »', { ':name': name });
}

const HANDED = 'avatawork:process-launch';

/** « Launch » on the Processes page: the Chat opens and launches it, with its project and its questions. */
export function launchFromPage(process) {
    sessionStorage.setItem(HANDED, JSON.stringify({ id: process.id, name: process.name }));
    window.location.href = '/app/chat';
}

/** The process handed over by that page, once. */
export function takeProcessLaunch() {
    try {
        const handed = JSON.parse(sessionStorage.getItem(HANDED) || 'null');
        sessionStorage.removeItem(HANDED);
        return handed?.name ? handed : null;
    } catch {
        return null;
    }
}

/**
 * Process launcher mixin for the Chat component (UX PR 5):
 * - Loads top launchable processes for max-3 empty-Chat chips + `+ › Launch a process` entry.
 * - Powers the ⌘K-style instant-search modal (debounced server search + pagination for 100+ processes).
 * - Launches by submitting a clear prompt into the Chat so the existing elicitation card asks questions.
 */
export function processLaunchMixin() {
    return {
        launchableProcesses: [],
        launchableProcessesTotal: 0,
        launchableProcessesLoaded: false,
        pendingProcessLaunch: null,
        launchingProcess: null,
        launchTitle: null,
        processLaunchResults: [],
        processLaunchFilteredTotal: 0,
        processLaunchHasMore: false,
        processLaunchLoading: false,
        processLaunchLoadingMore: false,
        processLaunchQuery: '',
        processLaunchActive: 0,
        _processLaunchTimer: null,
        _processLaunchReq: 0,

        async loadLaunchableProcesses(force = false) {
            if (!force && this.launchableProcessesLoaded) {
                return;
            }
            try {
                const response = await api.get('/processes', { launchable: 1, limit: 30, offset: 0 }, { errorHandler: false });
                const payload = response.data || {};
                const rows = payload.data || [];
                this.launchableProcesses = rows;
                this.launchableProcessesTotal = Number(payload.total ?? rows.length);
                if (!this.processLaunchQuery.trim()) {
                    this.processLaunchResults = rows;
                    this.processLaunchFilteredTotal = Number(payload.filtered_total ?? rows.length);
                    this.processLaunchHasMore = Boolean(payload.has_more);
                }
            } catch {
                // Silent fallback: Chat stays completely usable if processes cannot be listed.
            } finally {
                this.launchableProcessesLoaded = true;
            }
        },

        _processLaunchEl(selector) {
            const modal = document.querySelector(`modal-element[name="${this.modalName('process-launch')}"]`);
            return (modal || document).querySelector(selector);
        },

        openProcessLauncher() {
            clearTimeout(this._processLaunchTimer);
            this.processLaunchQuery = '';
            this.processLaunchActive = 0;
            window.modal?.open(this.modalName('process-launch'));
            const focus = () => this._processLaunchEl('[data-testid="process-launch-search"]')?.focus({ preventScroll: true });
            this.$nextTick(focus);
            setTimeout(focus, 250);
            this.searchLaunchableProcesses(true);
        },

        onProcessLaunchInput() {
            clearTimeout(this._processLaunchTimer);
            this._processLaunchTimer = setTimeout(() => this.searchLaunchableProcesses(true), 180);
        },

        clearProcessLaunchQuery() {
            clearTimeout(this._processLaunchTimer);
            this.processLaunchQuery = '';
            this.processLaunchActive = 0;
            this.searchLaunchableProcesses(true);
            this.$nextTick(() => {
                this._processLaunchEl('[data-testid="process-launch-search"]')?.focus({ preventScroll: true });
            });
        },

        async searchLaunchableProcesses(reset = true) {
            const req = ++this._processLaunchReq;
            const offset = reset ? 0 : this.processLaunchResults.length;
            if (reset) {
                this.processLaunchLoading = true;
            } else {
                this.processLaunchLoadingMore = true;
            }
            try {
                const q = this.processLaunchQuery.trim();
                const response = await api.get('/processes', {
                    launchable: 1,
                    q,
                    limit: 30,
                    offset,
                }, { errorHandler: false });
                if (req !== this._processLaunchReq) {
                    return;
                }
                const payload = response.data || {};
                const page = payload.data || [];
                this.processLaunchResults = reset ? page : [...this.processLaunchResults, ...page];
                this.launchableProcessesTotal = Number(payload.total ?? this.processLaunchResults.length);
                this.processLaunchFilteredTotal = Number(payload.filtered_total ?? this.processLaunchResults.length);
                this.processLaunchHasMore = Boolean(payload.has_more);
                if (!q && reset) {
                    this.launchableProcesses = page;
                }
                if (reset) {
                    this.processLaunchActive = 0;
                } else if (this.processLaunchActive >= this.processLaunchResults.length) {
                    this.processLaunchActive = Math.max(0, this.processLaunchResults.length - 1);
                }
            } catch {
                // Silent fallback: keep last results and clear loading state without unhandled rejection.
            } finally {
                if (req === this._processLaunchReq) {
                    this.processLaunchLoading = false;
                    this.processLaunchLoadingMore = false;
                    this.launchableProcessesLoaded = true;
                }
            }
        },

        async loadMoreLaunchableProcesses() {
            if (!this.processLaunchHasMore || this.processLaunchLoading || this.processLaunchLoadingMore) {
                return;
            }
            await this.searchLaunchableProcesses(false);
        },

        moveProcessLaunch(delta) {
            const count = this.processLaunchResults.length;
            if (count === 0) {
                this.processLaunchActive = 0;
                return;
            }
            this.processLaunchActive = (this.processLaunchActive + delta + count) % count;
            this.$nextTick(() => {
                this._processLaunchEl('[data-active="true"]')?.scrollIntoView({ block: 'nearest' });
            });
        },

        confirmProcessLaunch() {
            const picked = this.processLaunchResults[this.processLaunchActive];
            if (picked) {
                this.launchProcessInChat(picked);
            }
        },

        launchProcessInChat(proc) {
            if (!proc?.name || this.isProcessing || this.hasActiveGeneration || this.canContinueConversation === false) {
                return;
            }
            if (!this.selectedWorkFolderId && !window.Alpine?.store?.('privateMode')?.active && typeof this.openWorkFolderPicker === 'function') {
                this.pendingProcessLaunch = proc;
                window.modal?.close();
                this.$nextTick(() => this.openWorkFolderPicker({ keepPending: true }));
                return;
            }
            this.pendingProcessLaunch = null;
            if (this.agentWorking) {
                this.composerRoute = 'chat';
            }
            window.modal?.close();
            this.prompt = launchProcessPrompt(proc);
            // Essai 16/12: a launch names its conversation (project · process) and says what it prepares while it waits.
            this.launchingProcess = { id: proc.id, name: proc.name, prompt: this.prompt };
            // The project already shows beside the title (breadcrumb, list): the process name alone.
            this.launchTitle = (this.conversation?.messages || []).length ? null : proc.name;
            this.$nextTick(() => this.submit());
        },
    };
}
