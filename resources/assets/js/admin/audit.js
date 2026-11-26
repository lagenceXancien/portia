'use strict';

import Alpine from 'alpinejs';
import api from './api';
import { __ } from '../base/translate';

/** The back-office log (custom admin roles, lot 5): read only, newest first. */
export function auditView() {
    Alpine.data('audit', () => ({
        entries: null,
        next: null,
        event: '',
        isLoading: false,

        init() {
            this.reload();
        },

        reload() {
            this.entries = null;
            this.next = null;
            this.fetch();
        },

        more() {
            if (this.next !== null) {
                this.fetch(this.next);
            }
        },

        fetch(before = null) {
            const params = {};
            if (this.event) {
                params.event = this.event;
            }
            if (before !== null) {
                params.before = before;
            }
            this.isLoading = true;
            api.get('/audit', params)
                .then(response => {
                    this.entries = [...(before === null ? [] : this.entries || []), ...response.data.data];
                    this.next = response.data.next;
                })
                .catch(() => this.entries = this.entries || [])
                .finally(() => this.isLoading = false);
        },

        when(at) {
            const date = new Date(at);

            return Number.isNaN(date.getTime()) ? at : date.toLocaleString();
        },

        eventLabel(entry) {
            const actions = {
                create: __('Role created'),
                update: __('Role changed'),
                delete: __('Role deleted'),
                duplicate: __('Role duplicated'),
            };
            if (entry.event === 'admin.role_changed') {
                return actions[entry.details.action] || __('Role changed');
            }

            return {
                'admin.role_assigned': __('Role given to an account'),
                'admin.account_change': __('Account changed'),
            }[entry.event] || entry.event;
        },

        subjectName(entry) {
            if (entry.subject) {
                return entry.subject.name;
            }
            // A deleted role keeps the name the log wrote with it.
            return (entry.details && entry.details.role) || __('Unknown');
        },

        subjectLabel(entry) {
            return entry.subject_type === 'admin_role' ? __('Role') : __('Account');
        },

        summary(entry) {
            const details = entry.details || {};
            const none = __('No role');
            const lines = [];
            if (entry.event === 'admin.role_changed') {
                if ((details.added || []).length) {
                    lines.push(__('Rights added: :rights').replace(':rights', details.added.join(', ')));
                }
                if ((details.removed || []).length) {
                    lines.push(__('Rights removed: :rights').replace(':rights', details.removed.join(', ')));
                }
            }
            if (entry.event === 'admin.role_assigned') {
                lines.push(__('Previous role: :role').replace(':role', details.previous_role || none));
                lines.push(__('New role: :role').replace(':role', details.new_role || none));
            }
            if (entry.event === 'admin.account_change') {
                if (details.status !== null && details.status !== undefined) {
                    lines.push(__('Status: :status').replace(':status', details.status === 1 ? __('Active') : __('Inactive')));
                }
                if (details.role_changed) {
                    lines.push(__('Back-office access: :role').replace(':role', details.new_role || none));
                }
            }

            return lines;
        },
    }));
}
