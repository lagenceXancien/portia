'use strict';

import Alpine from 'alpinejs';
import api from './api';
import { toast } from '../base/toast';
import { listResources } from './helpers';

export function planView() {
    Alpine.data('plan', (currency, plan = null, isDuplicate = false) => ({
        tab: 'overview',
        isDuplicate: isDuplicate,
        plan: plan || {},
        currency: currency,
        model: {
            billing_cycle: 'monthly',
            config: {
                writer: {},
                coder: {},
                video: {},
                visual_studio: {
                    is_enabled: true
                },
                imagine: {},
                transcriber: {},
                voiceover: {
                    clone_cap: null
                },
                chat: {
                    custom_assistants_cap: null
                },
                coach: {
                    is_enabled: true,
                    monthly_cost_cap: null
                },
                voice_isolator: {},
                classifier: {},
                composer: {},
                titler: {},
                models: null,
                tools: {},
                assistants: null,
                presets: null,
                extensions: {},
            },
            update_snapshots: false,
        },
        isProcessing: false,

        init() {
            if (this.isDuplicate) {
                this.applyDuplicate();
            } else {
                this.setModel({ ...this.plan });
            }
            this.watch();
        },

        applyDuplicate() {
            const data = JSON.parse(JSON.stringify(this.plan));

            delete data.id;
            delete data.created_at;
            delete data.updated_at;

            if (data.billing_cycle === 'monthly') {
                data.billing_cycle = 'yearly';
            } else if (data.billing_cycle === 'yearly') {
                data.billing_cycle = 'monthly';
            }

            data.status = 0;

            this.setModel(data);
        },

        setModel(model) {
            // Preserve current extensions before merging
            const currentExtensions = this.model.config?.extensions || {};

            this.model = { ...this.model, ...model };
            this.model.price = (model.price / Math.pow(10, currency.fraction_digits)).toFixed(currency.fraction_digits);
            this.model.status = parseInt(model.status) || 0;
            this.model.is_featured = model.is_featured == 1;

            if (this.model.config.models != null && Object.keys(this.model.config.models).length === 0) {
                this.model.config.models = {};
            }

            // Ensure extensions is an object and merge with current extensions
            const responseExtensions = Array.isArray(this.model.config.extensions) ? {} : (this.model.config.extensions || {});
            this.model.config.extensions = { ...currentExtensions, ...responseExtensions };

            const event = new Event("input", { bubbles: true });
            this.$refs.price.dispatchEvent(event);
        },

        watch() {
            this.$watch(
                `model.credit_count`,
                (value) => {
                    this.model.credit_count = value < 0 || value === null || value.toString().trim() === "" ? null : value;
                }
            );

            this.$watch(
                `model.member_cap`,
                (value) => {
                    this.model.member_cap = value < 0 || value === null || value.toString().trim() === "" ? null : value;
                }
            );

            this.$watch(
                `model.config.voiceover.clone_cap`,
                (value) => {
                    this.model.config.voiceover.clone_cap = value < 0 || value === null || value.toString().trim() === "" ? null : value;
                }
            );

            this.$watch(
                `model.config.chat.custom_assistants_cap`,
                (value) => {
                    this.model.config.chat.custom_assistants_cap = value < 0 || value === null || value.toString().trim() === "" ? null : value;
                }
            );

            this.$watch(
                `model.config.coach.monthly_cost_cap`,
                (value) => {
                    this.model.config.coach.monthly_cost_cap = value < 0 || value === null || value.toString().trim() === "" ? null : value;
                }
            );
        },

        submit() {
            if (this.isProcessing) {
                return;
            }

            let data = { ...this.model }

            data.is_featured = data.is_featured ? 1 : 0;
            data.price = (data.price.replaceAll(' ', '') * Math.pow(10, currency.fraction_digits)).toFixed(0);

            this.isProcessing = true;
            this.plan.id && !this.isDuplicate ? this.update(data) : this.create(data);
        },

        update(data) {
            api.patch(`/plans/${this.plan.id}`, data)
                .then(response => {
                    this.plan = response.data;
                    this.setModel({ ...this.plan });

                    this.isProcessing = false;

                    toast.success('Plan has been updated successfully!');
                })
                .catch(error => this.isProcessing = false);
        },

        create(data) {
            api.post('/plans', data)
                .then(response => {
                    toast.defer('Plan has been created successfully!');
                    window.location = `/admin/plans/`;
                })
                .catch(error => this.isProcessing = false);
        },

        assistants: null,
        async fetchAssistants() {
            if (this.assistants == null) {
                this.assistants = await listResources('/assistants', { scope: 'system' });
            }

            return this.assistants;
        },

        presets: null,
        async fetchPresets() {
            if (this.presets == null) {
                this.presets = await listResources('/presets');
            }
        }
    }))
}
