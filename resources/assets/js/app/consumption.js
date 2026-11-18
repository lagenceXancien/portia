'use strict';

import Alpine from 'alpinejs';
import api from './api';
import { __ } from '../base/translate';

/** What each kind of entry is called and drawn with (t29). */
const KINDS = {
    conversation: ['ti-messages', () => __('Conversations')],
    agent: ['ti-robot', () => __('Agent works')],
    routine: ['ti-repeat', () => __('Routines')],
    image: ['ti-photo', () => __('Images')],
    video: ['ti-movie', () => __('Videos')],
    composition: ['ti-music', () => __('Music')],
    speech: ['ti-microphone', () => __('Voice-overs')],
    transcription: ['ti-file-text', () => __('Transcriptions')],
};

/**
 * A project's window gathers the kinds as people say them (lot 6 of « Projets », mockup « Crédits utilisés »): images,
 * videos, texts and conversations, voice and music, the Agents' work. Shades of one colour, darkest first.
 */
const GROUPS = [
    { id: 'image', kinds: ['image'], label: () => __('Images'), shade: 'bg-content' },
    { id: 'video', kinds: ['video'], label: () => __('Videos'), shade: 'bg-content/60' },
    { id: 'text', kinds: ['conversation', 'document', 'transcription'], label: () => __('Texts and conversations'), shade: 'bg-content/35' },
    { id: 'sound', kinds: ['composition', 'speech'], label: () => __('Voice and music'), shade: 'bg-content/20' },
    { id: 'agent', kinds: ['agent', 'routine'], label: () => __('Agents and Routines'), shade: 'bg-content/10' },
];

/** The report's kinds gathered, the largest first, each with its share of the total (whole percents). */
export function kindGroups(byKind = []) {
    const total = byKind.reduce((sum, row) => sum + (Number(row.credits) || 0), 0);
    const known = new Set(GROUPS.flatMap((group) => group.kinds));
    const groups = [...GROUPS, { id: 'other', kinds: null, label: () => __('Other'), shade: 'bg-content/5' }]
        .map((group) => {
            const credits = byKind
                .filter((row) => (group.kinds ? group.kinds.includes(row.kind) : !known.has(row.kind)))
                .reduce((sum, row) => sum + (Number(row.credits) || 0), 0);

            return { id: group.id, label: group.label(), shade: group.shade, credits, percent: total > 0 ? Math.round(credits * 100 / total) : 0 };
        })
        .filter((group) => group.credits > 0);

    return groups.sort((a, b) => b.credits - a.credits);
}

/** « Novembre », or « Octobre 2025 » for another year. */
export function monthLabel(month, now = new Date()) {
    const [year, number] = String(month || '').split('-').map(Number);
    if (!year || !number) return '';
    const text = new Date(year, number - 1, 1).toLocaleDateString(document.documentElement.lang || undefined, year === now.getFullYear() ? { month: 'long' } : { month: 'long', year: 'numeric' });

    return text.charAt(0).toUpperCase() + text.slice(1);
}

/**
 * Where the credits went, for a folder or the workspace (t29): the period's total, the trash, the kinds, the members
 * and the costliest entries. The same report on both pages; the workspace adds what no element accounts for.
 */
export function consumptionView() {
    Alpine.data('consumptionReport', (url, period = 'month') => ({
        period,
        url,
        report: null,
        loading: true,
        failed: false,

        init() {
            this.load();
        },

        async load() {
            this.loading = true;
            this.failed = false;
            try {
                const response = await api.get(url, { period: this.period });
                this.report = response.data;
            } catch {
                this.failed = true;
            } finally {
                this.loading = false;
            }
        },

        choose(period) {
            if (period === this.period || this.loading) return;
            this.period = period;
            this.load();
        },

        /** The period's entries as a file (t29 lot 4); the API falls back on the current workspace without its header. */
        csvHref() {
            return `/api${this.url}?period=${this.period}&format=csv`;
        },

        icon(kind) {
            return KINDS[kind]?.[0] || 'ti-coins';
        },

        label(kind) {
            return KINDS[kind]?.[1]() || kind;
        },

        /** Credits as the page writes numbers: no decimals past a hundred, one below. */
        credits(value) {
            const amount = Number(value) || 0;
            return amount.toLocaleString(document.documentElement.lang || undefined, { maximumFractionDigits: amount >= 100 ? 0 : 1 });
        },

        /** A row's share of the largest row, for its bar. */
        share(value, rows) {
            const max = Math.max(...(rows || []).map((row) => Number(row.credits) || 0), 0);
            return max > 0 ? Math.max(2, Math.round((Number(value) || 0) * 100 / max)) : 0;
        },

        groups() {
            return kindGroups(this.report?.by_kind || []);
        },

        month(value) {
            return monthLabel(value);
        },

        date(timestamp) {
            return timestamp ? new Date(timestamp * 1000).toLocaleDateString(document.documentElement.lang || undefined, { day: 'numeric', month: 'short' }) : '';
        },
    }));
}
