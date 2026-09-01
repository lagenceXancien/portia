'use strict';

import Alpine from 'alpinejs';
import api from './api';
import { toast } from '../base/toast';
import { modelParamBindings } from './model-params';
import {
    activeModelConfig as workflowActiveModelConfig,
    adapterDisplayName as workflowAdapterDisplayName,
    adapterMatchesWorkflow as workflowAdapterMatches,
    adapterWorkflows as workflowAdapterWorkflows,
    publicModelNameForKey,
    workflowAdapters as visibleWorkflowAdapters,
    workflowCount as visibleWorkflowCount,
} from './model-workflows';

export function composerView() {
    Alpine.data('composer', (model, services = [], composition = null) => ({
        ...modelParamBindings(),

        adapters: [],
        adapter: null,
        model: null,
        query: '',
        workflow: 'audio.music',
        workflowTabs: [
            { key: 'audio.music', label: 'Musique', icon: 'ti-music' },
            { key: 'audio.sound-effect', label: 'Effets sonores', icon: 'ti-wave-sine' },
            { key: 'all', label: 'Tous', icon: 'ti-layout-grid' },
        ],

        showSettings: false,
        history: [],
        historyLoaded: false,
        isProcessing: false,
        isDeleting: false,
        preview: null,
        error: null,

        prompt: null,
        params: {},
        original: {},
        instrumental: true,
        style: '',

        init() {
            services.forEach(service => {
                if (!service.is_available) {
                    return;
                }

                service.models.forEach(model => {
                    if (model.is_available) {
                        this.adapters.push(this.buildAdapter(service, model));
                    }
                });
            });

            this.workflow = this.defaultWorkflow();
            this.selectModel(this.findModel(model));

            this.$watch('preview', (value) => {
                if (this.history && value) {
                    let index = this.history.findIndex(item => item.id === value.id);
                    if (index >= 0) {
                        this.history[index] = value;
                    }
                }
            });

            this.$watch('model', () => {
                this.selectModel(this.model, true);
            });

            this.$watch('instrumental', value => {
                const enabled = this.normalizeBoolean(value);
                this.instrumental = enabled;
                this.params.instrumental = enabled;
            });

            this.$watch('style', value => {
                if (typeof value !== 'string') {
                    this.style = '';
                    delete this.params.style;
                    return;
                }

                this.params.style = value.trim();
            });

            if (composition) {
                this.select(composition);
            }

            this.fetchHistory();
        },

        buildAdapter(service, model) {
            return {
                service,
                model: {
                    key: model.key,
                    name: model.name,
                    short_name: model.short_name || model.name,
                    description: model.description || '',
                    icon: model.icon || null,
                    provider: model.provider || null,
                    config: model.config || {},
                    granted: Boolean(model.is_enabled),
                    estimation: model.estimation || 0,
                },
                is_available: Boolean(model.is_available),
            };
        },

        adapterWorkflows(adapter = this.adapter) {
            const workflows = adapter?.model?.config?.product?.workflows;
            return Array.isArray(workflows) && workflows.length ? workflows : ['audio.music'];
        },

        adapterMatchesWorkflow(adapter = this.adapter, workflow = this.workflow) {
            if (!adapter) {
                return false;
            }

            if (!workflow || workflow === 'all') {
                return true;
            }

            return workflowAdapterMatches(adapter, workflow, 'audio')
                || this.adapterWorkflows(adapter).includes(workflow);
        },

        workflowAdapters(workflow = this.workflow) {
            const visible = visibleWorkflowAdapters(this.adapters, workflow, 'audio')
                .filter(adapter => this.adapterMatchesWorkflow(adapter, workflow));

            return visible.length ? visible : this.adapters;
        },

        workflowCount(workflow) {
            if (workflow === 'all') {
                return this.adapters.length;
            }

            return Math.max(
                visibleWorkflowCount(this.adapters, workflow, 'audio'),
                this.adapters.filter(adapter => this.adapterWorkflows(adapter).includes(workflow)).length
            );
        },

        visibleWorkflowTabs() {
            return this.workflowTabs.filter(tab => tab.key === 'all' || this.workflowCount(tab.key) > 0);
        },

        defaultWorkflow() {
            return this.workflowTabs.find(tab => tab.key !== 'all' && this.workflowCount(tab.key) > 0)?.key || 'all';
        },

        selectWorkflow(workflow) {
            this.workflow = workflow || 'all';
            const compatible = this.adapter && this.adapterMatchesWorkflow(this.adapter, this.workflow);
            if (!compatible) {
                this.selectModel(this.workflowAdapters(this.workflow)[0]?.model?.key);
            }
        },

        findModel(preferred = null) {
            const adapter = preferred ? this.findAdapter(preferred) : null;
            if (adapter && this.adapterMatchesWorkflow(adapter, this.workflow)) {
                return adapter.model.key;
            }

            return this.workflowAdapters(this.workflow)[0]?.model?.key || preferred;
        },

        findAdapter(key) {
            return this.adapters.find(adapter => adapter.model.key === key) || null;
        },

        selectModel(key, resetParams = true) {
            const requested = this.findAdapter(key);
            const adapter = requested && this.adapterMatchesWorkflow(requested, this.workflow)
                ? requested
                : this.workflowAdapters(this.workflow)[0] || this.adapters[0] || null;
            if (!adapter) {
                this.adapter = null;
                this.model = null;
                return;
            }

            this.adapter = adapter;
            this.model = adapter.model.key;

            if (resetParams) {
                this.resetParamsForAdapter(adapter);
            }
        },

        resetParamsForAdapter(adapter = this.adapter) {
            this.params = {};
            this.original = {};

            const config = this.activeModelConfig(adapter, this.workflow);
            for (const field of [...(config.params || []), ...(config.json_params || [])]) {
                if (field.default !== undefined) {
                    this.params[field.key] = field.default;
                    this.original[field.key] = field.default;
                }
            }

            this.syncLegacyComposerFields();
        },

        activeModelConfig(adapter = this.adapter, workflow = this.workflow) {
            return workflowActiveModelConfig(adapter, workflow, 'audio');
        },

        adapterDisplayName(adapter = this.adapter) {
            return workflowAdapterDisplayName(adapter, this.workflow, this.workflowTabs, 'audio');
        },

        previewModelName(preview = this.preview) {
            return publicModelNameForKey(this.adapters, preview?.model || '');
        },

        optionSummaryCount() {
            return Object.keys(this.params || {})
                .filter(key => this.params[key] !== undefined && this.params[key] !== '' && this.params[key] !== null)
                .length;
        },

        promptPlaceholder() {
            if (this.workflow === 'audio.sound-effect') {
                return 'Décrivez le son, l’action ou l’ambiance à créer...';
            }

            return this.instrumental
                ? 'Tapez une invite pour la musique instrumentale ici...'
                : 'Incluez les paroles pour la musique vocale ici...';
        },

        normalizeBoolean(value) {
            return value === true || value === 1 || value === '1' || value === 'true' || value === 'instrumental';
        },

        configuredParamKeys(adapter = this.adapter, workflow = this.workflow) {
            const config = this.activeModelConfig(adapter, workflow);
            return new Set([...(config.params || []), ...(config.json_params || [])]
                .map(field => field.key)
                .filter(Boolean));
        },

        syncLegacyComposerFields() {
            if (Object.prototype.hasOwnProperty.call(this.params, 'instrumental')) {
                this.instrumental = this.normalizeBoolean(this.params.instrumental);
                this.params.instrumental = this.instrumental;
            } else {
                const config = this.activeModelConfig(this.adapter, this.workflow);
                this.instrumental = config.default_instrumental === undefined
                    ? true
                    : this.normalizeBoolean(config.default_instrumental);
                delete this.params.instrumental;
            }

            const style = this.params.style;
            this.style = typeof style === 'string' ? style : '';
        },

        fetchHistory() {
            let params = { limit: 25 };

            if (this.history && this.history.length > 0) {
                params.starting_after = this.history[this.history.length - 1].id;
            }

            api.get('/library/compositions', params)
                .then(response => response.json())
                .then(list => {
                    let data = list.data;
                    this.history.push(...data);

                    if (data.length < params.limit) {
                        this.historyLoaded = true;
                    }
                });
        },

        submit() {
            if (this.isProcessing || !this.adapter?.model?.granted) {
                return;
            }

            this.isProcessing = true;
            this.error = null;

            let data = {
                ...this.params,
                prompt: this.prompt,
                model: this.adapter.model.key,
            };

            const configuredParams = this.configuredParamKeys();
            if (configuredParams.has('instrumental')) {
                data.instrumental = this.normalizeBoolean(this.instrumental);
            } else {
                delete data.instrumental;
            }

            if (configuredParams.has('style') && typeof this.style === 'string' && this.style.trim() !== '') {
                data.style = this.style.trim();
            }

            api.post('/ai/compositions', data, { errorHandler: false })
                .then(response => response.json())
                .then(compositions => {
                    compositions.forEach(composition => this.history.push(composition));
                    this.select(compositions[0]);
                    this.prompt = null;
                    this.isProcessing = false;
                })
                .catch(error => {
                    this.isProcessing = false;
                    this.preview = null;
                    this.error = this.compositionErrorMessage(error);
                    toast.error(this.error);

                    let url = new URL(window.location.href);
                    url.pathname = '/app/composer/';
                    window.history.pushState({}, '', url);
                });
        },

        compositionErrorMessage(error) {
            const raw = error?.response?.data?.message || error?.message || '';
            const message = this.extractErrorMessage(raw).trim();
            const lower = message.toLowerCase();

            if (
                lower.includes('content_policy_violation')
                || lower.includes('content checker')
                || lower.includes('safety checker')
                || lower.includes('flagged by a content')
                || lower.includes('refusée par le contrôle')
            ) {
                return 'Cette invite a été refusée par le contrôle de sécurité du modèle. Évite les noms d’artistes réels, les paroles protégées ou les demandes d’imitation directe; décris plutôt le genre, l’époque, les instruments et l’ambiance.';
            }

            if (lower.includes('did not return a usable audio file')) {
                return 'Le modèle n’a pas renvoyé de fichier audio utilisable. Essaie avec une invite plus simple ou sélectionne un autre modèle audio.';
            }

            return message || 'Impossible de générer cette composition pour le moment. Essaie de reformuler l’invite ou de choisir un autre modèle audio.';
        },

        extractErrorMessage(value) {
            if (!value) {
                return '';
            }

            if (typeof value !== 'string') {
                return this.extractErrorMessageFromObject(value);
            }

            const trimmed = value.trim();
            if (!trimmed.startsWith('{') && !trimmed.startsWith('[')) {
                return trimmed;
            }

            try {
                return this.extractErrorMessageFromObject(JSON.parse(trimmed));
            } catch {
                return trimmed;
            }
        },

        extractErrorMessageFromObject(value) {
            if (!value) {
                return '';
            }

            if (Array.isArray(value)) {
                return value.map(item => this.extractErrorMessageFromObject(item)).filter(Boolean).join('\n');
            }

            if (typeof value === 'object') {
                const suggestion = value.extra_info?.prompt_suggestion;
                const message = value.msg || value.message || value.error || value.detail || value.status;
                const text = this.extractErrorMessage(message);

                return suggestion ? `${text} Suggestion: ${suggestion}` : text;
            }

            return String(value);
        },

        select(composition) {
            this.preview = composition;

            let url = new URL(window.location.href);
            url.pathname = '/app/composer/' + composition.id;
            window.history.pushState({}, '', url);
        },

        remove(composition) {
            this.isDeleting = true;

            api.delete(`/library/compositions/${composition.id}`)
                .then(() => {
                    this.preview = null;
                    window.modal.close();

                    toast.show(__('La musique a été supprimée.'), 'ti ti-trash');
                    this.isDeleting = false;

                    let url = new URL(window.location.href);
                    url.pathname = '/app/composer/';
                    window.history.pushState({}, '', url);

                    const index = this.history.findIndex(item => item.id === composition.id);
                    if (index >= 0) {
                        this.history.splice(index, 1);
                    }
                })
                .catch(() => this.isDeleting = false);
        },
    }));
}
