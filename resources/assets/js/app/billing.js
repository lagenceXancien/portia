'use strict';

import Alpine from 'alpinejs';
import api from './api';
import { getPlanList } from './helpers';
import { toast } from '../base/toast';

import { __ } from '../base/translate';

function createPackList() {
    return {
        state: 'initial',
        packs: [],

        async init() {
            try {
                const plans = await getPlanList();
                this.packs = (plans || []).filter(plan => plan.billing_cycle === 'one-time');
            } catch {
                this.packs = [];
            }

            this.state = this.packs.length > 0 ? 'normal' : 'empty';
        }
    };
}

function createUsageCredits(options = {}) {
    return {
        isProcessing: false,
        currency: null,
        amount: 0,
        value: '',
        min: null,
        max: null,
        rate: 0,
        packs: null,
        invalidValue: false,
        selected: null,

        async init() {
            this.currency = typeof options.currency === 'string'
                ? JSON.parse(options.currency)
                : options.currency || { fraction_digits: 0 };

            this.rate = parseFloat(options.rate || 0);
            this.min = parseFloat(options.min || 0);
            this.max = parseFloat(options.max || 0);

            this.$watch('value', () => {
                this.invalidValue = false;
                let val = (this.value || '').toString().replace(/,/g, '').replace(/ /g, '').trim();

                if (val.length > 0) {
                    val = Math.round(parseFloat(val) * Math.pow(10, this.currency?.fraction_digits || 0));
                    this.amount = val;

                    if (this.min !== 0 && val < this.min || this.max !== 0 && val > this.max) {
                        this.invalidValue = true;
                    }

                    return;
                }

                this.amount = 0;
            });

            try {
                const plans = await getPlanList();
                this.packs = (plans || []).filter(plan => plan.billing_cycle === 'one-time');
            } catch {
                this.packs = [];
            }

            if (options.custom && this.packs.length === 0) {
                this.selected = 'custom';
            }
        }
    };
}

export function billingView() {
    Alpine.data('billing', () => ({
        orders: [],
        creditAlertsLoaded: false,
        creditAlertsSaving: false,
        creditAlertsSaved: null,
        creditAlerts: {
            enabled: true,
            threshold_mode: 'percent',
            threshold_value: 20,
            has_plan_quota: true,
        },

        init() {
            this.getOrders();
            this.loadCreditAlerts();
        },

        async loadCreditAlerts() {
            const ws = this.$store.workspace;
            const user = this.$store.user;
            if (!ws?.id || !user?.id || ws.owner?.id !== user.id) {
                return;
            }
            try {
                const response = await api.get(`/workspaces/${ws.id}/credit-alerts`, {}, { errorHandler: false });
                const data = response.data || {};
                const next = {
                    enabled: data.enabled !== false,
                    threshold_mode: data.threshold_mode === 'fixed' ? 'fixed' : 'percent',
                    threshold_value: Number(data.threshold_value || (data.threshold_mode === 'fixed' ? 200 : 20)),
                    has_plan_quota: data.has_plan_quota === true,
                };
                this.creditAlerts = { ...next };
                this.creditAlertsSaved = JSON.stringify({
                    enabled: next.enabled,
                    threshold_mode: next.threshold_mode,
                    threshold_value: Number(next.threshold_value),
                });
            } catch {
                // Keep defaults quietly if endpoint is unavailable.
            } finally {
                this.creditAlertsLoaded = true;
            }
        },

        creditAlertsDirty() {
            if (!this.creditAlertsSaved) return false;
            return JSON.stringify({
                enabled: Boolean(this.creditAlerts.enabled),
                threshold_mode: this.creditAlerts.threshold_mode,
                threshold_value: Number(this.creditAlerts.threshold_value),
            }) !== this.creditAlertsSaved;
        },

        async saveCreditAlerts() {
            const ws = this.$store.workspace;
            if (!ws?.id || this.creditAlertsSaving) return;
            this.creditAlertsSaving = true;
            try {
                const payload = {
                    enabled: Boolean(this.creditAlerts.enabled),
                    threshold_mode: this.creditAlerts.threshold_mode,
                    threshold_value: Number(this.creditAlerts.threshold_value),
                };
                const response = await api.put(`/workspaces/${ws.id}/credit-alerts`, payload, { errorHandler: false });
                const data = response.data || payload;
                this.creditAlerts = {
                    enabled: data.enabled !== false,
                    threshold_mode: data.threshold_mode === 'fixed' ? 'fixed' : 'percent',
                    threshold_value: Number(data.threshold_value || payload.threshold_value),
                    has_plan_quota: data.has_plan_quota === true,
                };
                this.creditAlertsSaved = JSON.stringify({
                    enabled: this.creditAlerts.enabled,
                    threshold_mode: this.creditAlerts.threshold_mode,
                    threshold_value: Number(this.creditAlerts.threshold_value),
                });
                toast.success(__('Credit alert settings saved.'));
            } catch (error) {
                toast.error(error?.response?.data?.message || __('The request didn’t go through. Your input has been kept: you can try again.'));
            } finally {
                this.creditAlertsSaving = false;
            }
        },

        cancelSubscription() {
            api.delete(`/billing/subscription`)
                .then(() => {
                    toast.success(__('Subscription cancelled!'));

                    window.modal.close();

                    // Reload the page to reflect the changes
                    window.location.reload();
                });
        },

        getOrders() {
            api.get(`/billing/orders`, {
                sort: 'created_at:desc',
                limit: 3
            })
                .then(response => response.json())
                .then(list => this.orders = list.data);
        }
    }));

    Alpine.data('plans', () => ({
        state: 'initial',
        plans: {
            monthly: [],
            yearly: [],
            lifetime: []
        },
        freePlan: null,
        cycle: null,
        showSwitch: false,

        init() {
            getPlanList().then(plans => {
                if (!plans) {
                    this.state = 'empty';
                    return;
                }

                let free = plans.filter(
                    plan =>
                        plan.price === 0 && ['monthly', 'yearly'].includes(plan.billing_cycle)
                );

                if (free.length == 1) {
                    this.freePlan = free[0];
                }

                ['monthly', 'yearly', 'lifetime'].forEach(cycle => {
                    this.plans[cycle] = plans.filter(
                        plan =>
                            plan.billing_cycle === cycle && (!this.freePlan || plan.id !== this.freePlan.id)
                    );
                });

                // Set cycle to the first available cycle
                if (this.plans.monthly.length > 0) {
                    this.cycle = 'monthly';
                } else if (this.plans.yearly.length > 0) {
                    this.cycle = 'yearly';
                } else if (this.plans.lifetime.length > 0) {
                    this.cycle = 'lifetime';
                }

                if (!this.$store.workspace.is_eligible_for_free_plan) {
                    this.freePlan = null;
                }

                this.state = this.freePlan || this.plans.monthly.length > 0 || this.plans.yearly.length > 0 || this.plans.lifetime.length > 0 ? 'normal' : 'empty';

                // Show the switcher if at least two cycles are available

                // Set showSwitch to true if at least two plans have a non-zero length
                this.showSwitch = Object.values(this.plans).map(plan => plan.length).filter(length => length > 0).length >= 2;
            });
        }
    }));

    Alpine.data('packs', () => createPackList());
    Alpine.data('usageCredits', options => createUsageCredits(options));
    Alpine.data('customCredits', options => createUsageCredits({
        ...options,
        custom: true
    }));
}
