'use strict';

import Alpine from 'alpinejs';
import api from './api';
import { toast } from '../base/toast';
import { __ } from '../base/translate';

/** The roles screen of the back-office (custom admin roles, lot 3). */
export function rolesView() {
    Alpine.data('roles', () => ({
        roles: null,
        currentResource: null,
        isDeleting: false,

        init() {
            this.load();
        },

        load() {
            api.get('/roles')
                .then(response => this.roles = response.data.data)
                .catch(() => this.roles = []);
        },

        duplicate(role) {
            api.post(`/roles/${role.id}/duplicate`)
                .then(response => {
                    toast.defer(__('The role has been duplicated.'));
                    window.location = `/admin/roles/${response.data.id}`;
                });
        },

        remove(role) {
            this.isDeleting = true;
            api.delete(`/roles/${role.id}`)
                .then(() => {
                    this.roles = this.roles.filter(item => item.id !== role.id);
                    this.currentResource = null;
                    window.modal.close();
                    toast.success(__('The role has been deleted.'));
                })
                .finally(() => this.isDeleting = false);
        },
    }));

    Alpine.data('role', (role) => {
        const initial = role && typeof role === 'object' && !Array.isArray(role) ? role : {};

        return {
            role: { ...initial, is_system: Boolean(initial.is_system) },
            model: { name: '', description: '', permissions: [] },
            original: [],
            members: null,
            isProcessing: false,
            lossSummary: '',

            init() {
                this.model = {
                    name: this.role.name || '',
                    description: this.role.description || '',
                    permissions: [...(this.role.permissions || [])],
                };
                this.original = [...this.model.permissions];
                if (this.role.id) {
                    api.get(`/roles/${this.role.id}`)
                        .then(response => this.members = response.data.members)
                        .catch(() => this.members = []);
                }
            },

            // The system role holds everything: every box shows checked.
            has(key) {
                return Boolean(this.role.is_system) || this.model.permissions.includes(key);
            },

            // Checking « Manage » checks « View »; unchecking « View » is blocked while « Manage » is on.
            toggle(key, checked, view = null) {
                const keys = new Set(this.model.permissions);
                if (checked) {
                    keys.add(key);
                    if (view) {
                        keys.add(view);
                    }
                } else {
                    keys.delete(key);
                }
                this.model.permissions = [...keys];
            },

            removed() {
                return this.original.filter(key => !this.model.permissions.includes(key));
            },

            save() {
                if (this.isProcessing || this.role.is_system) {
                    return;
                }

                // Taking rights back from accounts that hold the role asks first.
                const count = this.role.accounts || 0;
                const removed = this.removed();
                if (this.role.id && count > 0 && removed.length > 0) {
                    this.lossSummary = __(':count account(s) will lose access to: :rights')
                        .replace(':count', count)
                        .replace(':rights', removed.join(', '));
                    window.modal.open('role-loss-modal');
                    return;
                }

                this.confirmSave();
            },

            confirmSave() {
                this.isProcessing = true;
                const data = { ...this.model };

                const request = this.role.id
                    ? api.patch(`/roles/${this.role.id}`, data)
                    : api.post('/roles', data);

                request
                    .then(response => {
                        if (!this.role.id) {
                            toast.defer(__('The role has been created.'));
                            window.location = `/admin/roles/${response.data.id}`;
                            return;
                        }
                        this.role = {
                            ...this.role,
                            ...response.data,
                            is_system: Boolean(response.data?.is_system ?? this.role.is_system),
                            accounts: this.role.accounts,
                        };
                        this.original = [...this.model.permissions];
                        window.modal.close();
                        toast.success(__('The role has been saved.'));
                    })
                    .finally(() => this.isProcessing = false);
            },
        };
    });
}
