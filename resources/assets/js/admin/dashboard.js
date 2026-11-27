'use strict';

import Alpine from 'alpinejs';
import api from './api';

export function dashboardView() {
    // Which cards the admin role shows (admin roles, lot 2): no call for a hidden one.
    Alpine.data('dashboard', (cards = { analytics: true, users: true, orders: true }) => ({
        isProcessing: false,
        users: null,
        subscriptions: [],
        orders: [],
        datasets: {
            usage: [],
            countries: null
        },

        init() {
            if (cards.analytics) {
                this.getUsageDataset();
                this.getCountryDataset();
            }
            if (cards.users) {
                this.getUsers();
            }
            if (cards.orders) {
                this.getSubscriptions();
                this.getOrders();
            }
        },

        getUsers() {
            api.get(`/users?sort=created_at:desc&limit=5`)
                .then(response => {
                    this.users = response.data.data;
                }).catch(error => {
                    this.users = [];
                });
        },

        getSubscriptions() {
            api.get(`/subscriptions?sort=created_at:desc&limit=5`)
                .then(response => {
                    this.subscriptions = response.data.data;
                });
        },

        getOrders() {
            api.get(`/orders?sort=created_at:desc&limit=5`)
                .then(response => {
                    this.orders = response.data.data;
                });
        },

        getUsageDataset() {
            api.get(`/reports/dataset/usage`)
                .then(response => {
                    this.datasets.usage = response.data;
                });
        },

        getCountryDataset() {
            api.get(`/reports/dataset/country`)
                .then(response => {
                    let list = response.data;
                    list.sort((a, b) => b.value - a.value);

                    this.datasets.countries = list;
                });
        },
    }));

    Alpine.data('stats', () => ({
        isProcessing: false,
        stats: null,
        isCached: false,

        init() {
            this.getStats();
        },

        getStats() {
            api.get(`/reports/stats`)
                .then(response => {
                    this.stats = response.data;
                    this.isCached = response.headers.get('x-is-cached') === 'true';
                });
        },
    }));
}