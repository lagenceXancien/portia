'use strict';

import Alpine from 'alpinejs';
import api from './api';
import { toast } from '../base/toast';
import { __ } from '../base/translate';
import { IpService } from '../ip';
import { CustomFormData } from '../formdata';

export function accountView() {
    Alpine.data('account', (user) => ({
        isProcessing: false,
        generatingApiKey: false,
        isDeleting: false,
        user: user,
        acknowledged: false,
        password: '',
        emailConfirmation: '',
        deletionConfirmation: '',
        erasurePreview: null,
        erasureReceipt: null,
        isLoadingErasure: false,
        erasurePollTimer: null,

        init() {
            if (this.user.ip) {
                this.fetchIpLocation();
            }
        },

        destroy() {
            clearTimeout(this.erasurePollTimer);
        },

        get canDeleteAccount() {
            if (!this.acknowledged) {
                return false;
            }

            if (this.deletionConfirmation.trim().toUpperCase() !== 'DELETE') {
                return false;
            }

            if (this.user.has_password) {
                return this.password.length > 0;
            }

            return this.emailConfirmation === this.user.email;
        },

        resetDeleteForm() {
            this.acknowledged = false;
            this.password = '';
            this.emailConfirmation = '';
            this.deletionConfirmation = '';
            this.isDeleting = false;
        },

        erasureStatusLabel(status) {
            const labels = {
                blocked_governance: __('Blocked by governance'),
                legal_hold: __('Legal hold'),
                queued: __('Queued'),
                processing: __('Processing'),
                failed_retriable: __('Failed, retry possible'),
                completed: __('Erasure completed'),
            };

            return labels[status] || status;
        },

        erasureCategoryLabel(category) {
            const labels = {
                owned_workspaces: __('Owned workspaces'),
                shared_workspace_memberships: __('Shared workspace memberships'),
                subscriptions_to_cancel: __('Subscriptions to cancel'),
                private_library_items: __('Private library items'),
                shared_library_items_retained: __('Shared library items retained'),
                private_data_units: __('Private data units'),
                files_to_delete: __('Files to delete'),
                files_retained_as_shared: __('Shared files retained'),
                embeddings_to_delete: __('Embeddings to delete'),
                legal_records_to_anonymize: __('Legal records to anonymize'),
            };

            return labels[category] || category;
        },

        openDeleteModal() {
            this.resetDeleteForm();
            this.isLoadingErasure = true;
            window.modal.open('delete-account-modal');

            api.get('/account/erasure')
                .then(response => {
                    this.erasurePreview = response.data.preview;
                    this.erasureReceipt = response.data.receipt;
                    this.scheduleErasurePoll();
                })
                .finally(() => {
                    this.isLoadingErasure = false;
                });
        },

        scheduleErasurePoll() {
            clearTimeout(this.erasurePollTimer);
            const status = this.erasureReceipt?.status;
            if (!status || ['completed', 'blocked_governance', 'legal_hold'].includes(status)) {
                return;
            }

            this.erasurePollTimer = setTimeout(() => {
                api.get('/account/erasure')
                    .then(response => {
                        this.erasurePreview = response.data.preview;
                        this.erasureReceipt = response.data.receipt;
                    })
                    .finally(() => this.scheduleErasurePoll());
            }, 5000);
        },

        async fetchIpLocation() {
            const locationData = await IpService.getIpInfo(this.user.ip);
            if (locationData) {
                this.user.latitude = locationData.latitude;
                this.user.longitude = locationData.longitude;
            }
        },

        generateApiKey() {
            if (this.generatingApiKey) {
                return;
            }

            this.generatingApiKey = true;

            api.post('/account/rest-api-keys')
                .then(response => {
                    this.user = { ...this.user, ...response.data };
                    window.modal.open('api-modal');

                    this.generatingApiKey = false;
                })
                .catch(error => this.generatingApiKey = false);
        },

        submit() {
            if (this.isProcessing) {
                return;
            }

            this.isProcessing = true;

            let data = new CustomFormData(this.$refs.form);

            api.post(`/account${this.$refs.form.dataset.path || ''}`, data)
                .then(response => response.json())
                .then(data => {
                    this.user = { ...this.user, ...data };
                    this.isProcessing = false;

                    toast.success(
                        this.$refs.form.dataset.successMsg || 'Changes saved successfully!'
                    );
                })
                .catch(error => {
                    this.isProcessing = false
                });
        },

        deleteAccount() {
            if (this.isDeleting || !this.canDeleteAccount) {
                return;
            }

            this.isDeleting = true;

            const body = this.user.has_password
                ? {
                    password: this.password,
                    confirmation: this.deletionConfirmation
                }
                : {
                    email_confirmation: this.emailConfirmation,
                    confirmation: this.deletionConfirmation
                };

            api.delete('/account', { body })
                .then(response => {
                    this.erasureReceipt = response.data;
                    this.password = '';
                    this.emailConfirmation = '';
                    this.deletionConfirmation = '';
                    this.acknowledged = false;
                    this.isDeleting = false;
                    this.scheduleErasurePoll();
                    toast.success(__('Your erasure request has been recorded.'));
                })
                .catch(() => {
                    this.isDeleting = false;
                });
        },

        resendIn: 0,
        resendVerificationEmail() {
            if (this.resent) {
                return;
            }

            this.resendIn = 60;

            let interval = setInterval(() => {
                this.resendIn--;

                if (this.resendIn <= 0) {
                    clearInterval(interval);
                }
            }, 1000);

            api.post('/account/verification')
                .then(() => toast.success('Email sent successfully!'));
        }
    }))
}
