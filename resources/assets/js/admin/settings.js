'use strict';

import Alpine from 'alpinejs';
import api from './api';
import { listResources } from './helpers';
import { toast } from '../base/toast';
import { CustomFormData } from '../formdata';
import {
    applyReasoningModeDefaults,
    normalizeReasoningForEditing,
    setReasoningProfileEnabled,
    toggleReasoningEffortOption,
} from './model-reasoning';
import { normalizeModelConfigurationForSubmission } from './model-configuration';

import { __ } from '../base/translate';

export function settingsView() {
    Alpine.data('settings', (path) => ({
        required: [],
        isProcessing: false,
        plans: [],
        plansFetched: false,

        init() {
            // Try to find the form and set up price inputs
            this.setupPriceInputs();

            listResources('/plans')
                .then(plans => {
                    this.plans = plans;
                    this.plansFetched = true;
                });
        },

        setupPriceInputs() {
            this.priceInputs();
            this.watchForNewPriceInputs();
        },

        priceInputs() {
            const targetForm = this.$refs.form;
            if (!targetForm) return;

            const inputs = targetForm.querySelectorAll('[data-format="price"]') || [];

            inputs.forEach(input => {
                this.formatPriceInput(input);
            });
        },

        formatPriceInput(input) {
            let fractionDigits = input.dataset.fractionDigits || 0;

            if (input.value && input.value !== '') {
                const formattedValue = (input.value / Math.pow(10, fractionDigits)).toFixed(fractionDigits);
                input.value = formattedValue;
            }
        },

        watchForNewPriceInputs() {
            const targetForm = this.$refs.form;
            if (!targetForm) return;

            // Watch for DOM changes to catch template-rendered inputs
            const observer = new MutationObserver((mutations) => {
                mutations.forEach((mutation) => {
                    if (mutation.type === 'childList') {
                        mutation.addedNodes.forEach((node) => {
                            if (node.nodeType === Node.ELEMENT_NODE) {
                                // Check if the added node is a price input
                                if (node.matches && node.matches('[data-format="price"]')) {
                                    this.formatPriceInput(node);
                                }
                                // Check for price inputs within the added node
                                const priceInputs = node.querySelectorAll && node.querySelectorAll('[data-format="price"]');
                                if (priceInputs && priceInputs.length > 0) {
                                    priceInputs.forEach(input => this.formatPriceInput(input));
                                }
                            }
                        });
                    }
                });
            });

            observer.observe(targetForm, {
                childList: true,
                subtree: true
            });

            // Clean up observer when component is destroyed
            this.$cleanup = () => {
                observer.disconnect();
            };
        },

        /** Provider balances (t23): an admin says an account was topped up; the alert is cleared. */
        recharged(provider) {
            api.delete(`/provider-alerts/${provider}`)
                .then(() => window.location.reload())
                .catch(() => {});
        },

        submit(event = null) {
            if (this.isProcessing) {
                return;
            }

            // A settings page can contain several independent forms. Using a
            // shared x-ref made a submit from one card serialize another card.
            const form = event?.currentTarget instanceof HTMLFormElement
                ? event.currentTarget
                : this.$refs.form;
            if (!form) {
                return;
            }

            this.isProcessing = true;

            let data = new CustomFormData(form);

            api.post(`/options${form.dataset.path || ''}`, data)
                .then(response => {
                    this.isProcessing = false;

                    toast.show(
                        __('Changes saved successfully!'),
                        'ti ti-square-rounded-check-filled'
                    );

                    if (form.dataset.reload === 'true') {
                        window.setTimeout(() => window.location.reload(), 350);
                    }
                })
                .catch(error => this.isProcessing = false);
        },

        clearCache() {
            if (this.isProcessing) {
                return;
            }

            this.isProcessing = true;

            api.delete(`/cache`)
                .then(() => {
                    this.isProcessing = false;

                    toast.show(
                        __('Cache cleared successfully!'),
                        'ti ti-square-rounded-check-filled'
                    );
                })
                .catch(error => this.isProcessing = false);
        }
    }));

    /**
     * The Microsoft settings switches (22/10). The sign-in button follows the
     * sign-in switch, and turning sign-in off while accounts only have
     * Microsoft asks for a confirmation before the form is sent.
     */
    Alpine.data('microsoftSettings', (state = {}) => ({
        sso: Boolean(state.sso),
        login: Boolean(state.login),
        graph: Boolean(state.graph),
        wasSsoOn: Boolean(state.sso),
        lockedOut: Number(state.lockedOut) || 0,
        confirmed: false,

        init() {
            this.$watch('sso', (on) => {
                if (!on) {
                    this.login = false;
                }
            });
        },

        needsConfirmation() {
            return this.wasSsoOn && !this.sso && this.lockedOut > 0 && !this.confirmed;
        },

        confirmSignInOff() {
            this.confirmed = true;
            window.modal.close();
            document.getElementById('microsoft-settings-form')?.requestSubmit();
        },
    }));

    Alpine.data('models', (directory = [], enabled = [], types = {}) => ({
        directory: [],
        enabled: enabled,
        types: types,
        searchQuery: '',
        addedService: '',
        addedType: '',
        selectedModels: [],
        fusionModelSearch: '',

        isProcessing: false,
        isDeleting: false,
        isImporting: false,
        isEditMode: false,

        currentResource: null,
        service: null,
        step: 1,
        stepCount: 1,
        model: {
            config: {},
            specs: {},
            attributes: {},
            provider: {},
            capabilities: {}
        },

        showResults: false,
        results: [],
        tab: 'added',

        init() {
            this.directory = directory;

            this.$watch('model.service', (value) => {
                this.service = this.directory.find(service => service.key == value);
                // Only seed the key with the prefix when creating — edit mode must keep the saved key.
                if (this.service?.custom && !this.isEditMode) {
                    this.model.key = this.service.name.toLowerCase().replace(/ /g, '-') + '/';
                }
            });

            this.$watch('model.key', (value) => {
                if (!this.service?.custom) {
                    return;
                }
                const prefix = this.service.name.toLowerCase().replace(/ /g, '-') + '/';
                if (value.startsWith(prefix)) {
                    return;
                }

                if (value === '' || prefix.startsWith(value)) {
                    // Cannot delete or edit the prefix — only the part after it.
                    this.model.key = prefix;
                    return;
                }

                this.model.key = prefix + value;
            });

            this.$watch('model.type', (value) => {
                this.stepCount = this.modelStepCount(value);
                this.step = Math.min(this.step, this.stepCount);
            });
        },

        modelStepCount(type) {
            switch (type) {
                case 'llm':
                    return 5;
                case 'embedding':
                case 'rerank':
                    return 3;
                default:
                    return 1;
            }
        },

        selectionKey(serviceKey, modelKey) {
            return JSON.stringify([serviceKey, modelKey]);
        },

        selectionEntry(key) {
            try {
                const [service, model] = JSON.parse(key);
                if (!service || !model) {
                    return null;
                }

                return { service, model };
            } catch {
                return null;
            }
        },

        canDeleteModel(model) {
            return !!model?.custom;
        },

        get visibleModels() {
            const source = this.showResults ? this.results : this.directory;

            return source.flatMap(service => (service.models || []).map(model => ({
                service,
                model,
            })));
        },

        get visibleCustomModels() {
            return this.visibleModels.filter(({ model }) => this.canDeleteModel(model));
        },

        get selectableModelCount() {
            return this.visibleCustomModels.length;
        },

        get selectionCount() {
            return this.selectedModels.length;
        },

        get allVisibleSelected() {
            if (this.visibleCustomModels.length === 0) {
                return false;
            }

            return this.visibleCustomModels.every(({ service, model }) =>
                this.isModelSelected(service.key, model.key)
            );
        },

        isModelSelected(serviceKey, modelKey) {
            return this.selectedModels.includes(this.selectionKey(serviceKey, modelKey));
        },

        toggleModelSelection(serviceKey, modelKey, checked = null) {
            const key = this.selectionKey(serviceKey, modelKey);
            const isSelected = this.selectedModels.includes(key);
            const shouldSelect = checked === null ? !isSelected : checked;

            if (shouldSelect && !isSelected) {
                this.selectedModels = [...this.selectedModels, key];
                return;
            }

            if (!shouldSelect && isSelected) {
                this.selectedModels = this.selectedModels.filter(item => item !== key);
            }
        },

        clearSelection() {
            this.selectedModels = [];
        },

        selectAllVisibleModels() {
            if (this.visibleCustomModels.length === 0) {
                return;
            }

            if (this.allVisibleSelected) {
                const visibleKeys = new Set(
                    this.visibleCustomModels.map(({ service, model }) =>
                        this.selectionKey(service.key, model.key)
                    )
                );

                this.selectedModels = this.selectedModels.filter(key => !visibleKeys.has(key));
                return;
            }

            const selected = new Set(this.selectedModels);
            this.visibleCustomModels.forEach(({ service, model }) => {
                selected.add(this.selectionKey(service.key, model.key));
            });

            this.selectedModels = Array.from(selected);
        },

        getSelectedResources() {
            return this.selectedModels
                .map(key => this.selectionEntry(key))
                .filter(Boolean)
                .map(({ service, model }) => {
                    const serviceResource = this.directory.find(item => item.key === service);
                    const modelResource = serviceResource?.models?.find(item => item.key === model);

                    if (!serviceResource || !modelResource || !this.canDeleteModel(modelResource)) {
                        return null;
                    }

                    return {
                        service: serviceResource,
                        model: modelResource,
                    };
                })
                .filter(Boolean);
        },

        get selectedPreview() {
            const names = this.getSelectedResources()
                .slice(0, 4)
                .map(({ model }) => model.name);

            return names.join(', ');
        },

        refreshResults() {
            if (this.showResults) {
                this.search();
            }
        },

        removeModelsLocally(entries = []) {
            if (!Array.isArray(entries) || entries.length === 0) {
                return;
            }

            const grouped = new Map();
            entries.forEach(({ service, model }) => {
                if (!grouped.has(service)) {
                    grouped.set(service, new Set());
                }

                grouped.get(service).add(model);
            });

            this.directory.forEach((service) => {
                const models = grouped.get(service.key);
                if (!models) {
                    return;
                }

                service.models = service.models.filter(model => !models.has(model.key));
            });

            this.selectedModels = this.selectedModels.filter((key) => {
                const entry = this.selectionEntry(key);
                if (!entry) {
                    return false;
                }

                return !grouped.get(entry.service)?.has(entry.model);
            });

            this.refreshResults();
        },

        /** The added models, by provider, words and type, as the Catalogs tab filters (06/12). */
        search(query = this.searchQuery) {
            this.searchQuery = query;
            query = query.trim().toLowerCase();
            this.showResults = query.length > 0 || this.addedType !== '';

            if (this.showResults) {
                this.results = this.directory
                    .filter(service => !this.addedService || service.key === this.addedService)
                    .map(service => {
                        const models = service.models.filter(model => !this.addedType || model.type === this.addedType);
                        const filtered = query && !(service.name && service.name.toLowerCase().includes(query))
                            ? models.filter(model => this.matchModel(query, model))
                            : models;
                        return filtered.length > 0 ? { ...service, models: filtered } : null;
                    })
                    .filter(Boolean);
            } else {
                this.results = [];
            }
        },

        get addedTypes() {
            return [...new Set(this.directory.flatMap(service => service.models.map(model => model.type)))].filter(Boolean).sort();
        },

        matchModel(query, model) {
            if (model.name && model.name.toLowerCase().includes(query)) {
                return true;
            }

            if (model.description && model.description.toLowerCase().includes(query)) {
                return true;
            }

            if (model.provider?.name && model.provider.name.toLowerCase().includes(query)) {
                return true;
            }

            return false;
        },

        isFusionModel(model = this.model) {
            return model?.config?.openrouter_model === 'openrouter/fusion'
                || (model?.key || '').startsWith('openrouter/fusion');
        },

        fusionPresetForModel(model = this.model) {
            return (model?.key || '').includes('general-high')
                ? 'general-high'
                : 'general-budget';
        },

        providerModelKey(model) {
            if (!model) {
                return '';
            }

            if (model.config?.openrouter_model && model.config.openrouter_model !== 'openrouter/fusion') {
                return model.config.openrouter_model;
            }

            if ((model.key || '').startsWith('openrouter/')) {
                return model.key.substring('openrouter/'.length);
            }

            return model.key || '';
        },

        get fusionModelOptions() {
            const selected = [
                ...(this.model?.config?.fusion_analysis_models || []),
                this.model?.config?.fusion_judge_model || null,
            ].filter(Boolean);

            const options = new Map();
            (this.service?.models || [])
                .filter(model => model.type === 'llm' && !this.isFusionModel(model))
                .forEach(model => {
                    const key = this.providerModelKey(model);
                    if (key) {
                        options.set(key, model.name || key);
                    }
                });

            selected.forEach(key => {
                if (!options.has(key)) {
                    options.set(key, key);
                }
            });

            return Array.from(options, ([key, name]) => ({ key, name }));
        },

        get selectedFusionModelOptions() {
            const selected = this.parseFusionModelList(this.model?.config?.fusion_analysis_models || []);

            return selected.map(key => {
                return this.fusionModelOptions.find(option => option.key === key)
                    || { key, name: key };
            });
        },

        get filteredFusionModelOptions() {
            const query = this.fusionModelSearch.trim().toLowerCase();

            if (!query) {
                return this.fusionModelOptions.slice(0, 50);
            }

            return this.fusionModelOptions
                .filter(option =>
                    option.key.toLowerCase().includes(query)
                    || option.name.toLowerCase().includes(query)
                )
                .slice(0, 50);
        },

        normalizeFusionConfig(model = this.model) {
            if (!model || !this.isFusionModel(model)) {
                return;
            }

            if (!model.config) {
                model.config = {};
            }

            model.config.openrouter_model = 'openrouter/fusion';
            model.config.premium = model.config.premium ?? true;

            if (!model.config.fusion_preset) {
                model.config.fusion_preset = this.fusionPresetForModel(model);
            }

            if (!Array.isArray(model.config.fusion_analysis_models)) {
                model.config.fusion_analysis_models = this.parseFusionModelList(model.config.fusion_analysis_models);
            }

            if (!model.config.fusion_mode) {
                model.config.fusion_mode = model.config.fusion_analysis_models.length > 0 || model.config.fusion_judge_model
                    ? 'custom'
                    : 'preset';
            }

            if (model.config.fusion_judge_model === '') {
                delete model.config.fusion_judge_model;
            }

            if (model.config.fusion_max_tool_calls === '' || model.config.fusion_max_tool_calls === null) {
                delete model.config.fusion_max_tool_calls;
            }
        },

        parseFusionModelList(value) {
            if (Array.isArray(value)) {
                return value.map(item => `${item}`.trim()).filter(Boolean);
            }

            if (typeof value === 'string') {
                return value.split(/[\r\n,]+/).map(item => item.trim()).filter(Boolean);
            }

            return [];
        },

        setFusionMode(mode) {
            this.normalizeFusionConfig(this.model);
            this.model.config.fusion_mode = mode;
            this.fusionModelSearch = '';

            if (mode === 'preset') {
                this.model.config.fusion_preset = this.model.config.fusion_preset || this.fusionPresetForModel(this.model);
                this.model.config.fusion_analysis_models = [];
                this.model.config.fusion_judge_model = '';
                delete this.model.config.fusion_max_tool_calls;
                return;
            }

            if (mode === 'custom') {
                this.model.config.fusion_analysis_models = this.parseFusionModelList(this.model.config.fusion_analysis_models);
                this.model.config.fusion_max_tool_calls = this.model.config.fusion_max_tool_calls || 8;
            }
        },

        isFusionAnalysisModelSelected(key) {
            return this.parseFusionModelList(this.model?.config?.fusion_analysis_models || []).includes(key);
        },

        toggleFusionAnalysisModel(key) {
            this.normalizeFusionConfig(this.model);

            const selected = this.parseFusionModelList(this.model.config.fusion_analysis_models);
            if (selected.includes(key)) {
                this.model.config.fusion_analysis_models = selected.filter(item => item !== key);
                return;
            }

            if (selected.length >= 8) {
                return;
            }

            this.model.config.fusion_analysis_models = [...selected, key];
        },

        removeFusionAnalysisModel(key) {
            this.normalizeFusionConfig(this.model);
            this.model.config.fusion_analysis_models = this.parseFusionModelList(this.model.config.fusion_analysis_models)
                .filter(item => item !== key);
        },

        openNewModelModal() {
            this.isEditMode = false;
            this.step = 1;
            this.stepCount = 1;
            this.fusionModelSearch = '';
            this.service = null;
            this.model = { config: {}, specs: {}, attributes: {}, provider: {}, capabilities: {} };
            window.modal.open('model-modal');
        },

        edit(service, model) {
            this.isEditMode = true;

            if (!model.specs) {
                model.specs = {};
            }

            if (!model.attributes) {
                model.attributes = {};
            }

            if (!model.config) {
                model.config = {};
            }

            if (!model.provider) {
                model.provider = {};
            }

            if (!model.capabilities) {
                model.capabilities = {};
            }

            model.capabilities.reasoning = normalizeReasoningForEditing(
                model.capabilities.reasoning
            );

            model.service = service.key;
            model.vision = model.modalities?.input?.includes('image') ?? false;

            this.step = 1;
            this.stepCount = this.modelStepCount(model.type);
            this.fusionModelSearch = '';
            this.model = model;
            this.service = service;
            this.normalizeFusionConfig(this.model);

            window.modal.open('model-modal');
        },

        canProceedModelStep() {
            if (this.step === 1) {
                return this.isEditMode || (!!this.model.service && !!this.model.type);
            }

            if (this.step === 2 && !this.isEditMode && ['llm', 'embedding', 'rerank'].includes(this.model.type)) {
                return !!this.model.key;
            }

            return true;
        },

        nextModelStep() {
            if (!this.canProceedModelStep()) {
                return;
            }

            this.step = Math.min(this.step + 1, this.stepCount);
        },

        setModelName(value, model) {
            let modelString = value.includes('/') ? value.split('/').slice(1).join('/') : value;
            modelString = modelString.split(':')[0];
            modelString = modelString.replace(/-/g, ' ');
            modelString = modelString.replace(/_/g, '.');
            modelString = modelString.replace(/(\d+(?:\.\d+)?)/g, ' $1 ');
            modelString = modelString
                .split('/')
                .map(part =>
                    part
                        .trim()
                        .split(' ')
                        .filter(word => word)
                        .map(word =>
                            word.charAt(0).toUpperCase() +
                            (word.slice(1).match(/[A-Z]/) ? word.slice(1) : word.slice(1).toLowerCase())
                        )
                        .join(' ')
                )
                .join('/');

            model.name = modelString;
        },

        onReasoningModeChange() {
            applyReasoningModeDefaults(this.model.capabilities.reasoning);
        },

        toggleReasoningProfile(enabled) {
            setReasoningProfileEnabled(
                this.model.capabilities,
                enabled,
                this.model.specs
            );
        },

        toggleReasoningEffort(value) {
            toggleReasoningEffortOption(this.model.capabilities.reasoning, value);
        },

        save(event = null) {
            const form = event?.currentTarget?.closest?.('form');
            if (form && !form.checkValidity()) {
                form.reportValidity();
                return;
            }

            normalizeModelConfigurationForSubmission(this.model);
            this.normalizeFusionConfig(this.model);
            return this.isEditMode ? this.update(this.service, this.model, this.model) : this.create();
        },

        create() {
            if (this.isProcessing) {
                return;
            }

            this.isProcessing = true;

            api.post(`/models`, this.model)
                .then(response => {
                    let service = this.directory.find(s => s.key === this.model.service);
                    if (service) {
                        service.models.push(response.data);
                    }

                    window.modal.close();
                    toast.success(__('Model created successfully!'));
                    this.isProcessing = false;
                })
                .catch(error => {
                    this.isProcessing = false;
                    toast.error(__('Failed to create model!'));
                });
        },

        update(service, model, data) {
            if (this.isProcessing) {
                return;
            }

            this.isProcessing = true;

            let body = {
                service: service.key,
                model: model.key,
                ...data
            };

            api.patch(`/models`, body)
                .then(response => {
                    let svc = this.directory.find(s => s.key === service.key);
                    if (svc) {
                        let index = svc.models.findIndex(m => m.key === model.key);
                        if (index !== -1) {
                            svc.models[index] = response.data;
                        }
                    }

                    window.modal.close();
                    toast.success(__('Model updated successfully!'));
                    this.isProcessing = false;
                })
                .catch(error => {
                    this.isProcessing = false;
                    toast.error(__('Failed to update model!'));
                });;
        },

        deleteResource() {
            this.isDeleting = true;

            let serviceKey = this.currentResource.service.key;
            let modelKey = this.currentResource.model.key;

            api.delete(`/models`, {
                body: {
                    service: serviceKey,
                    model: modelKey
                }
            })
                .then(() => {
                    let service = this.directory.find(s => s.key === serviceKey);
                    if (service) {
                        let index = service.models.findIndex(m => m.key === modelKey);
                        if (index !== -1) {
                            service.models.splice(index, 1);
                        }
                    }

                    this.isDeleting = false;
                    window.modal.close();
                    toast.success(__('Model deleted successfully!'));
                })
                .catch(error => {
                    this.isDeleting = false;
                    toast.error(__('Failed to delete model!'));
                });
        },

        importModels() {
            if (this.isImporting) return;
            this.isImporting = true;

            api.post('/models/import')
                .then(() => {
                    toast.defer(__('Models imported successfully!'));
                    location.reload();
                })
                .catch(() => {
                    this.isImporting = false;
                    toast.error(__('Failed to import models'));
                });
        },

        // A model the catalog put on shows in « Added models » at once (06/12).
        catalogAdded(serviceKey, model) {
            const service = this.directory.find(s => s.key === serviceKey);
            if (!service) {
                return;
            }
            const index = service.models.findIndex(m => m.key === model.key);
            if (index === -1) {
                service.models.push(model);
            } else {
                service.models[index] = model;
            }
            this.refreshResults();
        }
    }));

    // Each provider's own list of models; the admin picks which Portia offers (06/12).
    Alpine.data('modelCatalog', () => ({
        providers: [],
        service: '',
        models: [],
        readAt: null,
        creditsPerUsd: '',
        query: '',
        type: '',
        limit: 50,
        isLoading: false,
        error: null,
        adding: null,

        init() {
            api.get('/models/catalog').then(response => {
                this.providers = response.data.providers || [];
                const first = this.providers.find(p => p.ready) || this.providers[0];
                if (first) {
                    this.select(first.key);
                }
            });
        },

        select(service, refresh = false) {
            this.service = service;
            this.isLoading = true;
            this.error = null;
            this.limit = 50;
            if (!refresh) {
                this.models = [];
            }
            api.get('/models/catalog', { service, refresh: refresh ? 1 : 0 }, { errorHandler: false })
                .then(response => {
                    this.models = response.data.models || [];
                    this.readAt = response.data.read_at;
                    this.creditsPerUsd = response.data.credits_per_usd ?? '';
                })
                .catch(error => {
                    this.error = __(error.response?.data?.message || 'The catalog could not be read.');
                })
                .finally(() => this.isLoading = false);
        },

        get types() {
            return [...new Set(this.models.map(m => m.type))].sort();
        },

        get filtered() {
            const words = this.query.trim().toLowerCase().split(/\s+/).filter(Boolean);
            return this.models.filter(m => {
                if (this.type && m.type !== this.type) {
                    return false;
                }
                const text = `${m.name} ${m.id} ${m.description || ''}`.toLowerCase();
                return words.every(w => text.includes(w));
            });
        },

        get online() {
            return this.providers.find(p => p.key === this.service)?.catalog !== false;
        },

        get readAtLabel() {
            return this.readAt ? new Date(this.readAt * 1000).toLocaleString() : '';
        },

        price(m) {
            if (m.input === null && m.output === null) {
                return '';
            }
            const usd = v => v === null ? '—' : `${Number(v.toPrecision(3))} $`;
            return __('input :in · output :out per million tokens').replace(':in', usd(m.input)).replace(':out', usd(m.output));
        },

        add(m) {
            if (this.adding) {
                return;
            }
            this.adding = m.id;
            api.post('/models/catalog', { service: this.service, id: m.id }, { errorHandler: false })
                .then(response => {
                    m.state = 'active';
                    m.key = response.data.model.key;
                    this.$dispatch('catalog-added', { service: this.service, model: response.data.model });
                    if (response.data.priced) {
                        toast.success(__('Model added and active.'));
                    } else {
                        toast.show(__('Model added. Set its price in credits on the Credit ratios page before anyone can use it.'), 'ti ti-alert-triangle');
                    }
                })
                .catch(error => {
                    toast.error(__(error.response?.data?.message || 'The model could not be added.'));
                })
                .finally(() => this.adding = null);
        },

        saveCredits() {
            api.post('/models/catalog/credits', { credits_per_usd: this.creditsPerUsd === '' ? null : Number(this.creditsPerUsd) })
                .then(() => toast.success(__('Saved.')))
                .catch(() => toast.error(__('Failed to save.')));
        }
    }));

    Alpine.data('llm', (llm = {}) => ({
        isProcessing: false,
        llmKey: '',
        currentResource: null,
        isDeleting: false,
        llm: {
            key: null,
            models: [],
            headers: [],
            name: null,
            server: '',
            api_key: '',
        },

        init() {
            this.llm = { ...this.llm, ...llm };
            if (Array.isArray(this.llm.models)) {
                this.llm.models.forEach(model => {
                    if (typeof model.provider !== 'object' || model.provider === null) {
                        model.provider = {};
                    }
                });
            }
        },

        submit() {
            if (this.isProcessing) {
                return;
            }

            this.isProcessing = true;

            api.post(`/options/llms/${this.llm.key}`, this.llm)
                .then(response => {
                    if (llm.models?.length > 0 || llm.key == 'ollama') {
                        this.isProcessing = false;
                        toast.success(
                            __('Changes saved successfully!'),
                            'ti ti-square-rounded-check-filled'
                        );
                    } else {
                        toast.defer(
                            __('New LLM server added successfully!'),
                            'ti ti-square-rounded-check-filled'
                        );

                        window.location = '/admin/settings';
                    }
                })
                .catch(error => this.isProcessing = false);
        },

        deleteLlmServer(id) {
            this.isDeleting = true;

            api.delete(`/options/llms/${id}`)
                .then(() => {
                    this.isDeleting = false;
                    window.modal.close();
                    toast.success(__('Deleted successfully!'));

                    this.$refs[`llm-${id}`].remove();
                });
        },

        setLlmKey(value) {
            if (!value) {
                this.llmKey = '';
                return;
            }

            this.llmKey = value.toLowerCase().replace(/[^a-z0-9]/g, '');
        },

        maskAuthKey(key, first = 3, last = 0, prefix = 'Bearer ') {
            key = key.trim();

            return key.length > first + last
                ? `${prefix}${key.slice(0, first)}${'*'.repeat(key.length - first - last)}${last > 0 ? key.slice(-last) : ''}`
                : `${prefix}${key}`;
        },

        addHeader() {
            this.llm.headers.push({ key: '', value: '' });
        },

        removeHeader(index) {
            this.llm.headers.splice(index, 1);
        }
    }));

    Alpine.data('colorSchemes', (light, dark, def) => ({
        light: light,
        dark: dark,
        def: def,

        init() {
            ['light', 'dark'].forEach((scheme) => {
                this.$watch(scheme, (val) => {
                    if (!val) {
                        scheme == 'light' ? this.dark = true : this.light = true;

                        if (this.def == scheme) {
                            this.def = 'system';
                        }
                    }
                });
            });
        },
    }))
}
