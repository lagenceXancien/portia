'use strict';

import Alpine from 'alpinejs';
import api from './api';
import { toast } from '../base/toast';
import { IpService } from '../ip';

import { __ } from '../base/translate';

export function userView() {
    // canAssign: the administrator manages roles and the page shows the role field (admin roles, lot 3).
    Alpine.data('user', (user, canAssign = false) => ({
        user: {},
        model: {
            role: 0,
            admin_role_id: '',
            workspace_cap: 0,
        },
        isProcessing: false,

        init() {
            this.user = user;
            this.model = this.toModel(this.user);

            if (this.user.ip) {
                this.fetchIpLocation();
            }

            this.$watch(
                `model.workspace_cap`,
                (value) => {
                    this.model.workspace_cap = value < 0 || value === null || value.toString().trim() === "" ? null : value;
                }
            );
        },

        async fetchIpLocation() {
            const locationData = await IpService.getIpInfo(this.user.ip);
            if (locationData) {
                this.user.latitude = locationData.latitude;
                this.user.longitude = locationData.longitude;
            }
        },

        toModel(user) {
            return { ...this.model, ...user, admin_role_id: user.admin_role ? user.admin_role.id : '' };
        },

        submit() {
            if (this.isProcessing) {
                return;
            }

            this.isProcessing = true;
            let data = { ...this.model };
            data.status = data.status ? 1 : 0;
            delete data.admin_role;

            // The role names the access; without the right to assign roles, it is not sent at all.
            if (canAssign) {
                data.admin_role_id = data.admin_role_id || null;
                delete data.role;
            } else {
                delete data.admin_role_id;
            }

            this.user.id ? this.update(data) : this.create(data);
        },

        update(data) {
            api.patch(`/users/${this.user.id}`, data)
                .then(response => {
                    this.user = { ...this.user, ...response.data };
                    this.model = this.toModel(this.user);

                    this.isProcessing = false;

                    toast.success(__('User has been updated successfully!'));
                })
                .catch(error => this.isProcessing = false);
        },

        create(data) {
            api.post('/users', data)
                .then(response => {
                    toast.defer(__('User has been created successfully!'));
                    window.location = `/admin/users/`;
                })
                .catch(error => this.isProcessing = false);
        }
    }))
}