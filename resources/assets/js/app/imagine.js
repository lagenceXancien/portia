'use strict';

import Alpine from 'alpinejs';
import api from './api';
import { toast } from '../base/toast';
import { pins } from '../base/pin';
import { lastUsed } from './last-used';
import { modelParamBindings } from './model-params';
import {
    activeModelConfig as workflowActiveModelConfig,
    applyAliasGrants,
    adapterDisplayName as workflowAdapterDisplayName,
    adapterMatchesWorkflow as workflowAdapterMatches,
    adapterWorkflows as workflowAdapterWorkflows,
    findWorkflowForAdapter as workflowForAdapter,
    isWorkflowVariant as workflowVariant,
    publicModelNameForKey,
    resolveAdapterAlias,
    workflowAdapters as visibleWorkflowAdapters,
    workflowCount as visibleWorkflowCount,
    workflowLabel as visibleWorkflowLabel,
} from './model-workflows';

export function imagineView() {
    Alpine.data('imagine', (model, services = [], samples = [], image = null) => ({
        ...modelParamBindings(),

        samples: samples,
        adapters: [],
        adapter: null,
        query: '',
        workflow: null,
        workflowTabs: [
            { key: 'image.create', label: 'Créer', icon: 'ti-photo-spark', description: 'Créer une image à partir d’une invite.' },
            { key: 'image.edit', label: 'Modifier', icon: 'ti-wand', description: 'Modifier une image source avec une instruction.' },
            { key: 'image.remove-background', label: 'Fond', icon: 'ti-background', description: 'Retirer ou remplacer l’arrière-plan.' },
            { key: 'image.remove-object', label: 'Objet', icon: 'ti-eraser', description: 'Effacer un élément précis de l’image.' },
            { key: 'image.product-shot', label: 'Produit', icon: 'ti-package', description: 'Créer des visuels produit prêts à présenter.' },
            { key: 'image.face-enhance', label: 'Visage', icon: 'ti-face-id', description: 'Améliorer les visages et portraits.' },
            { key: 'image.virtual-tryon', label: 'Essayage', icon: 'ti-shirt', description: 'Essayer vêtements ou looks sur une image.' },
            { key: 'image.pattern', label: 'Motif', icon: 'ti-texture', description: 'Créer des motifs répétables.' },
            { key: 'image.vector', label: 'Vectoriser', icon: 'ti-vector', description: 'Produire un visuel vectoriel.' },
            { key: 'image.upscale', label: 'Améliorer', icon: 'ti-maximize', description: 'Améliorer la définition ou les détails.' },
            { key: 'all', label: 'Tous', icon: 'ti-layout-grid', description: 'Voir tous les workflows image disponibles.' },
        ],

        showSettings: false,

        history: [],
        historyLoaded: false,

        isProcessing: false,
        isDeleting: false,
        preview: null,
        get previewTitle() {
            return this.preview?.title || '';
        },
        set previewTitle(value) {
            if (this.preview) {
                this.preview.title = value;
            }
        },

        prompt: null,
        negativePrompt: null,
        images: [],
        media: {},
        sourceImage: null,
        targetEditOpen: false,
        targetEditTool: 'brush',
        targetEditBrushSize: 56,
        targetEditDrawing: false,
        targetEditLastPoint: null,
        targetEditHasSelection: false,
        targetEditHistory: [],
        targetEditHistoryIndex: -1,
        targetEditPendingOpen: false,

        params: {},
        original: {},

        placeholder: null,
        timer: 0,
        form: true,

        get currentCost() {
            return Number(this.adapter?.model?.estimation || 0);
        },

        init() {
            services.forEach(service => {
                service.models.forEach(model => {
                    let adapter = this.buildAdapter(service, model);
                    this.adapters.push(adapter)
                });
            });

            applyAliasGrants(this.adapters);
            this.sortAdapters();
            this.workflow = this.findInitialWorkflow();
            this.selectModel(this.findModel());

            this.$watch('preview', (value) => {
                // Update the item in the history list
                if (this.history && value) {
                    let index = this.history.findIndex(item => item.id === value.id);
                    if (index >= 0) {
                        this.history[index] = value;
                    }
                }
            });

            this.$watch('adapter', () => this.reset());
            this.$watch('sourceImage', (value) => {
                if (value && this.targetEditPendingOpen) {
                    this.$nextTick(() => this.openTargetEdit());
                }
            });

            if (image) {
                this.select(image);
            }

            this.fetchHistory();
        },

        findModel() {
            // Parse query parameters and find the parameter 'model'
            let url = new URL(window.location.href);
            let m = url.searchParams.get('model');

            if (m) {
                let adapter = this.findAdapter(m);

                if (adapter) {
                    return adapter.model.key;
                }
            }

            const workflow = this.workflow || this.defaultWorkflow();
            const savedWorkflowModel = workflow && workflow !== 'all'
                ? lastUsed.getLastUsed(`imagine.model.${workflow}`)
                : null;

            if (savedWorkflowModel) {
                let adapter = this.findAdapter(savedWorkflowModel);
                if (adapter && this.adapterMatchesWorkflow(adapter, workflow)) {
                    return adapter.model.key;
                }
            }

            // Check for saved model 
            const savedModel = lastUsed.getLastUsed('imagine.model');
            if (savedModel) {
                let adapter = this.findAdapter(savedModel);
                if (adapter) {
                    return adapter.model.key;
                }
            }

            return this.workflowAdapters()[0]?.model?.key || model;
        },

        findInitialWorkflow() {
            let url = new URL(window.location.href);
            let queryModel = url.searchParams.get('model');
            let queryAdapter = queryModel ? this.findAdapter(queryModel) : null;
            let queryWorkflow = this.findWorkflowForAdapter(queryAdapter);

            if (queryWorkflow) {
                return queryWorkflow;
            }

            const savedWorkflow = this.normalizeWorkflow(lastUsed.getLastUsed('imagine.workflow'));
            if (savedWorkflow) {
                return savedWorkflow;
            }

            const savedModel = lastUsed.getLastUsed('imagine.model');
            const savedAdapter = savedModel ? this.findAdapter(savedModel) : null;
            const savedModelWorkflow = this.findWorkflowForAdapter(savedAdapter);

            return savedModelWorkflow || this.defaultWorkflow();
        },

        enter(e) {
            if (e.key === 'Enter' && !e.shiftKey && this.canSubmit()) {
                e.preventDefault();
                this.submit();
            }
        },

        sortAdapters() {
            // Sort adapters by granted first, then by pinned status and order
            this.adapters.sort((a, b) => {
                const grantedA = a.model.granted || false;
                const grantedB = b.model.granted || false;

                // First sort by granted status (granted models first)
                if (grantedA !== grantedB) {
                    return grantedB - grantedA; // Sort granted models first (true values come before false)
                }

                // If granted status is the same, sort by pinned status
                const pinnedA = a.pinned || false;
                const pinnedB = b.pinned || false;

                if (pinnedA !== pinnedB) {
                    return pinnedB - pinnedA; // Sort pinned models first
                }

                // If both are pinned, sort by pin order (most recently pinned first)
                if (pinnedA && pinnedB) {
                    const orderA = pins.getPinOrder(a.model.key, 'model');
                    const orderB = pins.getPinOrder(b.model.key, 'model');
                    return orderA - orderB; // Lower index (earlier pinned) comes first
                }

                const rankA = Number(a.model.config?.product?.rank ?? 999);
                const rankB = Number(b.model.config?.product?.rank ?? 999);
                if (rankA !== rankB) {
                    return rankA - rankB;
                }

                return String(a.model.name || '').localeCompare(String(b.model.name || ''));
            });
        },

        findAdapter(key) {
            return resolveAdapterAlias(this.adapters, key);
        },

        previewModelName(preview = this.preview) {
            return publicModelNameForKey(this.adapters, preview?.model || '');
        },

        buildAdapter(service, model) {
            let adapter = { ...service };
            adapter.model = model;
            delete adapter.models;

            let t = [];
            if (model.modalities?.input?.includes('image')) {
                t.push('image/jpeg', 'image/png', 'image/webp', 'image/gif');
            }

            adapter.file_types = t;
            adapter.pinned = pins.isPinned(model.key, 'model');
            return adapter;
        },

        togglePin(object) {
            pins.toggle(object.model.key, 'model');
            object.pinned = !object.pinned;
            this.sortAdapters();
        },

        selectModel(key, options = {}) {
            const adapter = this.findAdapter(key);
            if (adapter) {
                if (!options.keepWorkflow) {
                    const workflow = this.findWorkflowForAdapter(adapter);
                    if (workflow) {
                        this.workflow = workflow;
                        lastUsed.setLastUsed(workflow, 'imagine.workflow');
                    }
                }

                this.adapter = adapter
                this.reset();

                // Save the selected model
                lastUsed.setLastUsed(key, 'imagine.model');
                if (this.workflow) {
                    lastUsed.setLastUsed(key, `imagine.model.${this.workflow}`);
                }
            }
        },

        selectWorkflow(key) {
            const workflow = this.normalizeWorkflow(key);
            if (!workflow) {
                return;
            }

            const previousWorkflow = this.workflow;
            this.workflow = workflow;
            lastUsed.setLastUsed(workflow, 'imagine.workflow');

            if (workflow !== 'image.edit') {
                this.sourceImage = null;
                this.resetTargetEditMask();
                this.closeTargetEdit();
                this.targetEditPendingOpen = false;
            }

            const savedModel = workflow !== 'all'
                ? lastUsed.getLastUsed(`imagine.model.${workflow}`)
                : lastUsed.getLastUsed('imagine.model');
            const savedAdapter = savedModel ? this.findAdapter(savedModel) : null;

            if (savedAdapter && this.adapterMatchesWorkflow(savedAdapter, workflow)) {
                this.selectModel(savedModel, { keepWorkflow: true });
                return;
            }

            if (!this.adapterMatchesWorkflow(this.adapter, workflow)) {
                const next = this.workflowAdapters()[0];
                if (next) {
                    this.selectModel(next.model.key, { keepWorkflow: true });
                }
                return;
            }

            if (workflow !== previousWorkflow) {
                this.reset();
            }
        },

        normalizeWorkflow(key) {
            return this.workflowTabs.some(tab => tab.key === key) ? key : null;
        },

        defaultWorkflow() {
            return this.workflowTabs.find(tab => tab.key !== 'all' && this.workflowCount(tab.key) > 0)?.key || 'all';
        },

        visibleWorkflowTabs() {
            return this.workflowTabs.filter(tab => tab.key === 'all' || this.workflowCount(tab.key) > 0);
        },

        workflowCount(key) {
            return visibleWorkflowCount(this.adapters, key, 'image');
        },

        workflowAdapters() {
            return visibleWorkflowAdapters(this.adapters, this.workflow || this.defaultWorkflow(), 'image');
        },

        groupedWorkflowAdapters() {
            const groups = [];
            const index = new Map();

            for (const adapter of this.workflowAdapters()) {
                if (!this.search(this.query, adapter)) {
                    continue;
                }

                const label = this.adapterProviderLabel(adapter);
                const key = this.adapterProviderKey(label);

                if (!index.has(key)) {
                    const group = { key, label, adapters: [] };
                    index.set(key, group);
                    groups.push(group);
                }

                index.get(key).adapters.push(adapter);
            }

            return groups;
        },

        adapterProviderLabel(adapter) {
            return adapter?.model?.config?.product?.family
                || adapter?.model?.provider?.name
                || adapter?.model?.provider
                || adapter?.name
                || 'Autres modèles';
        },

        adapterProviderKey(label) {
            return String(label || 'other').toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '') || 'other';
        },

        adapterWorkflows(adapter) {
            return workflowAdapterWorkflows(adapter, 'image');
        },

        hasProductWorkflows(adapter) {
            const workflows = adapter?.model?.config?.product?.workflows;
            return Array.isArray(workflows) && workflows.length > 0;
        },

        legacyAdapterWorkflows(adapter) {
            return workflowAdapterWorkflows(adapter, 'image');
        },

        adapterMatchesWorkflow(adapter, workflow = this.workflow) {
            return workflowAdapterMatches(adapter, workflow, 'image');
        },

        findWorkflowForAdapter(adapter) {
            return workflowForAdapter(adapter, this.workflowTabs, 'image');
        },

        workflowLabel(workflow = this.workflow) {
            return visibleWorkflowLabel(workflow, this.workflowTabs);
        },

        isWorkflowVariant(adapter = this.adapter, workflow = this.workflow) {
            return workflowVariant(adapter, workflow, this.workflowTabs, 'image');
        },

        adapterDisplayName(adapter = this.adapter, workflow = this.workflow) {
            return workflowAdapterDisplayName(adapter, workflow, this.workflowTabs, 'image');
        },

        activeModelConfig(adapter = this.adapter, workflow = this.workflow) {
            return workflowActiveModelConfig(adapter, workflow, 'image');
        },

        activeImagesConfig() {
            return this.activeModelConfig()?.images || null;
        },

        activeMediaInputs() {
            const inputs = this.activeModelConfig()?.media_inputs || [];
            if (!this.sourceImage) {
                return inputs;
            }

            return inputs.filter(input => !this.isMaskMediaInput(input));
        },

        fetchHistory() {
            let params = {
                limit: 24
            };

            if (this.history && this.history.length > 0) {
                params.starting_after = this.history[this.history.length - 1].id;
            }

            api.get('/library/images', params)
                .then(response => response.json())
                .then(list => {
                    let data = list.data;
                    this.pushHistoryItems(data);

                    if (data.length < params.limit) {
                        this.historyLoaded = true;
                    }
                })
        },

        reset() {
            for (let key in this.params) {
                if (this.original[key] === undefined) {
                    delete this.params[key];
                    continue;
                }

                this.params[key] = this.original[key];
            }

            this.images = [];
            this.media = {};
        },

        canSubmit() {
            if (this.isProcessing) {
                return false;
            }

            const requiresPrompt = this.activeModelConfig()?.prompt !== false;

            return (!requiresPrompt || !!this.prompt)
                && !!this.adapter?.model?.granted
                && !this.hasMissingRequiredInputs();
        },

        hasMissingRequiredInputs() {
            const config = this.activeModelConfig();

            if (
                config.images?.required
                && this.imageInputCount() === 0
            ) {
                return true;
            }

            return (config.media_inputs || []).some(input => {
                return input.required
                    && this.mediaInputFiles(input).length === 0
                    && !this.targetEditMaskMatchesInput(input)
                    && !this.sourceImageMatchesInput(input);
            });
        },

        typeWrite(field, value) {
            let i = 0;
            let speed = 10;

            let typeWriter = () => {
                if (i < value.length) {
                    this[field] += value.charAt(i);
                    i++;

                    clearTimeout(this.timer);
                    this.timer = setTimeout(typeWriter, speed);
                }
            };

            this[field] = '';
            typeWriter();
        },

        surprise() {
            let prompt = this.samples[Math.floor(Math.random() * this.samples.length)];
            this.$refs.prompt?.focus();
            this.typeWrite('prompt', prompt);
        },

        promptPlaceholder() {
            if (this.placeholder) {
                return this.placeholder;
            }

            return this.sourceImage
                ? 'D\u00e9cris la modification \u00e0 apporter \u00e0 cette image'
                : 'Tapez une invite ici...';
        },

        placeholderSurprise() {
            clearTimeout(this.timer);

            if (this.prompt || this.sourceImage) {
                return;
            }

            this.timer = setTimeout(() => {
                let randomPrompt = this.samples[Math.floor(Math.random() * this.samples.length)];
                this.typeWrite('placeholder', randomPrompt);
            }, 2000);
        },

        tab(e) {
            if (this.prompt != this.placeholder && this.placeholder) {
                e.preventDefault();
                this.prompt = this.placeholder;
            }
        },

        blur() {
            this.placeholder = null;
            clearTimeout(this.timer);
        },

        async submit() {
            if (this.isProcessing) {
                return;
            }

            const generatedMask = await this.targetEditMaskFile();

            this.isProcessing = true;
            this.preview = null;

            let data = {
                ...this.params,
                prompt: this.prompt,
                negative_prompt: this.negativePrompt,
                model: this.adapter.model.key || null,
            };

            if (this.sourceImage?.id) {
                data.source_image_id = this.sourceImage.id;
                data.source_image_target = this.sourceImageTarget();
            }

            let body = new FormData();
            for (let key in data) {
                if (data[key] === undefined || data[key] === null) {
                    continue;
                }

                body.append(key, this.serializeParamValue(data[key]));
            }

            for (let image of this.images) {
                body.append('images[]', image);
            }

            const media = { ...this.media };
            if (generatedMask) {
                const input = this.maskMediaInput();
                const key = input?.key || input?.field || 'mask';
                media[key] = [generatedMask];
            }

            for (let key in media) {
                for (let file of media[key]) {
                    body.append(`media_${key}[]`, file);
                }
            }

            api.post(`/ai/images`, body)
                .then(response => response.json())
                .then(image => {
                    this.closeTargetEdit();
                    this.resetTargetEditMask();
                    this.unshiftHistoryItem(image);
                    this.select(image);
                    this.prompt = null;
                })
                .catch(error => {
                    let url = new URL(window.location.href);
                    url.pathname = '/app/imagine/';
                    window.history.pushState({}, '', url);
                }).finally(() => {
                    this.isProcessing = false;
                });
        },

        select(image) {
            this.preview = image;
            this.form = false;

            let url = new URL(window.location.href);
            url.pathname = '/app/imagine/' + image.id;
            window.history.pushState({}, '', url);

            this.checkProgress(image.id);
        },

        remove(image) {
            this.isDeleting = true;

            api.delete(`/library/images/${image.id}`)
                .then(() => {
                    this.preview = null;
                    this.form = true;

                    window.modal.close();

                    toast.show("Image supprimée avec succès.", 'ti ti-trash');
                    this.isDeleting = false;

                    let url = new URL(window.location.href);
                    url.pathname = '/app/imagine/';
                    window.history.pushState({}, '', url);

                    this.history.splice(this.history.indexOf(image), 1);
                })
                .catch(error => this.isDeleting = false);
        },

        copyImgToClipboard(image) {
            fetch(image.output_file.url)
                .then(res => res.blob())
                .then(blob => {
                    let item = new ClipboardItem({
                        [blob.type]: blob,
                    });

                    return navigator.clipboard.write([item])
                })
                .then(() => {
                    toast.success('Image copiée dans le presse-papiers!');
                });
        },

        checkProgress(id = null) {
            if (!this.preview) {
                return;
            }

            const previewId = id || this.preview.id;

            if (!previewId || this.preview.id !== previewId || this.preview.state >= 3) {
                return;
            }

            api.get(`/library/images/${previewId}`)
                .then(response => response.json())
                .then(image => {
                    if (!this.preview || this.preview.id !== previewId) {
                        return;
                    }

                    this.preview = image;

                    if (this.preview.state < 3) {
                        setTimeout(() => this.checkProgress(previewId), 5000);
                    }
                });
        },

        save(resource) {
            if (!resource?.id) {
                return;
            }

            api.post(`/library/images/${resource.id}`, {
                title: resource.title,
            }).then((resp) => {
                // Update the item in the history list
                this.updateHistory(resp.data);
            });
        },

        addImage($event) {
            const files = Array.from($event.target.files);
            const imageConfig = this.activeImagesConfig();

            if (!imageConfig) {
                $event.target.value = null;
                return;
            }

            const limit = imageConfig.limit || 1;
            const remaining = Math.max(0, limit - this.imageInputCount());

            this.images = [
                ...this.images,
                ...files.slice(0, remaining)
            ];

            $event.target.value = null;
            window.modal.open('options');
        },

        removeImage(image) {
            this.images = this.images.filter(f => f !== image);
        },

        removeSourceImage() {
            this.sourceImage = null;
            this.resetTargetEditMask();
            this.closeTargetEdit();
            this.targetEditPendingOpen = false;
        },

        createSourceImage(image) {
            return {
                id: image.id,
                url: image.output_file?.url || null,
                width: image.output_file?.width || null,
                height: image.output_file?.height || null,
                title: image.title || image.params?.prompt || 'Image source',
                origin: 'generated',
            };
        },

        sourceImageTarget(adapter = this.adapter) {
            if (!this.sourceImage) {
                return 'images';
            }

            const config = this.activeModelConfig(adapter, 'image.edit') || {};
            if (config.images) {
                return 'images';
            }

            const input = (config.media_inputs || []).find(input => this.isSourceImageMediaInput(input));
            if (!input) {
                return 'images';
            }

            return `media:${input.key || input.field}`;
        },

        isSourceImageMediaInput(input) {
            const key = String(input?.key || '').toLowerCase();
            const field = String(input?.field || '').toLowerCase();
            const label = String(input?.label || '').toLowerCase();
            const haystack = `${key} ${field} ${label}`;

            return haystack.includes('image')
                && !haystack.includes('mask')
                && !haystack.includes('style')
                && !haystack.includes('moodboard');
        },

        isMaskMediaInput(input) {
            const key = String(input?.key || '').toLowerCase();
            const field = String(input?.field || '').toLowerCase();
            const label = String(input?.label || '').toLowerCase();
            return `${key} ${field} ${label}`.includes('mask');
        },

        maskMediaInput(adapter = this.adapter) {
            const config = this.activeModelConfig(adapter, 'image.edit') || {};
            return (config.media_inputs || []).find(input => this.isMaskMediaInput(input)) || null;
        },

        supportsTargetedEdit(adapter = this.adapter) {
            return !!this.maskMediaInput(adapter);
        },

        hasGrantedMaskEditModel() {
            return this.workflowAdaptersFor('image.edit')
                .some(adapter => adapter.model.granted && this.supportsTargetedEdit(adapter));
        },

        sourceImageUsesImages() {
            return this.sourceImage && this.sourceImageTarget() === 'images';
        },

        sourceImageMatchesInput(input) {
            return this.sourceImage
                && this.sourceImageTarget() === `media:${input.key || input.field}`;
        },

        targetEditMaskMatchesInput(input) {
            return this.targetEditHasSelection
                && this.supportsTargetedEdit()
                && this.isMaskMediaInput(input);
        },

        imageInputCount() {
            return this.images.length + (this.sourceImageUsesImages() ? 1 : 0);
        },

        serializeParamValue(value) {
            return typeof value === 'object' ? JSON.stringify(value) : value;
        },

        advancedParamKeys() {
            return Object.keys(this.params).filter(key => {
                if (key === 'voice_source_id') {
                    return false;
                }

                if (key === 'voice_mode' && !this.isGenerateAudioEnabled()) {
                    return false;
                }

                const value = this.params[key];
                return value !== undefined && value !== null && value !== '';
            });
        },

        optionSummaryCount() {
            return this.advancedParamKeys().length + this.mediaTotalCount() + (this.sourceImage ? 1 : 0);
        },

        paramOptionLabel(key) {
            const field = this.activeModelConfig()?.params?.find(p => p.key === key);
            const option = field?.options?.find(o => o.value == this.params[key]);
            return option?.label || field?.label || key;
        },

        mediaInputFiles(input) {
            return this.media[input.key] || [];
        },

        mediaTotalCount() {
            const uploaded = Object.values(this.media).reduce((total, files) => total + files.length, 0);
            return uploaded + (this.targetEditHasSelection && this.supportsTargetedEdit() ? 1 : 0);
        },

        mediaAccept(input) {
            const accept = input.mime || input.accept || ['image/jpeg', 'image/png', 'image/webp'];
            return Array.isArray(accept) ? accept.join(',') : accept;
        },

        addMedia($event, input) {
            const files = Array.from($event.target.files);
            const limit = input.limit || 1;
            const current = this.media[input.key] || [];

            this.media = {
                ...this.media,
                [input.key]: [
                    ...current,
                    ...files.slice(0, limit - current.length)
                ]
            };

            $event.target.value = null;
        },

        removeMedia(input, file) {
            this.media = {
                ...this.media,
                [input.key]: (this.media[input.key] || []).filter(f => f !== file)
            };
        },

        isImageFile(file) {
            return file?.type?.startsWith('image/');
        },

        updateHistory(image) {
            let index = this.history.findIndex(item => item.id === image.id);

            if (index >= 0) {
                this.history[index] = image;
                return;
            }

            this.history.unshift(image);
        },

        pushHistoryItems(items) {
            const seen = new Set(this.history.map(item => item.id));

            for (const item of items) {
                if (!item?.id || seen.has(item.id)) {
                    continue;
                }

                seen.add(item.id);
                this.history.push(item);
            }
        },

        unshiftHistoryItem(item) {
            if (!item?.id) {
                return;
            }

            const index = this.history.findIndex(existing => existing.id === item.id);
            if (index >= 0) {
                this.history.splice(index, 1);
            }

            this.history.unshift(item);
        },

        actionNew() {
            this.prompt = null;
            this.negativePrompt = null;
            this.params = {};
            this.images = [];
            this.media = {};
            this.sourceImage = null;
            this.resetTargetEditMask();
            this.closeTargetEdit();
            this.targetEditPendingOpen = false;

            this.form = true;

            let url = new URL(window.location.href);
            url.pathname = '/app/imagine/';
            window.history.pushState({}, '', url);

            this.$nextTick(() => {
                this.$refs.prompt?.focus();
            });
        },

        actionRevise() {
            this.prompt = this.preview.params?.prompt || null;
            this.negativePrompt = this.preview.params?.negative_prompt || null;
            this.sourceImage = null;
            this.resetTargetEditMask();
            this.closeTargetEdit();
            this.targetEditPendingOpen = false;

            let params = { ...this.preview.params };
            delete params.prompt;
            delete params.negative_prompt;
            delete params.images;
            Object.keys(params)
                .filter(key => key.startsWith('media_'))
                .forEach(key => delete params[key]);

            this.selectModel(this.preview.model);
            this.form = true;

            this.$nextTick(() => {
                this.params = params;
            });

            let url = new URL(window.location.href);
            url.pathname = '/app/imagine/';
            window.history.pushState({}, '', url);

            this.$nextTick(() => {
                this.$refs.prompt?.focus();
            });
        },

        actionEdit() {
            if (!this.preview?.output_file?.url) {
                toast.show('Cette image n\u2019est pas encore pr\u00eate \u00e0 \u00eatre modifi\u00e9e.', 'ti ti-alert-circle');
                return;
            }

            const adapter = this.editAdapterForPreview();
            if (!adapter) {
                toast.show('Aucun mod\u00e8le de modification d\u2019image n\u2019est disponible dans votre forfait.', 'ti ti-lock');
                return;
            }

            this.workflow = 'image.edit';
            lastUsed.setLastUsed('image.edit', 'imagine.workflow');
            this.selectModel(adapter.model.key, { keepWorkflow: true });

            this.prompt = null;
            this.negativePrompt = null;
            this.images = [];
            this.media = {};
            this.sourceImage = this.createSourceImage(this.preview);
            this.form = true;
            this.resetTargetEditMask();
            this.closeTargetEdit();
            this.targetEditPendingOpen = false;

            let url = new URL(window.location.href);
            url.pathname = '/app/imagine/';
            window.history.pushState({}, '', url);
        },

        editAdapterForPreview() {
            const current = this.preview?.model ? this.findAdapter(this.preview.model) : null;
            if (
                current?.model?.granted
                && this.adapterMatchesWorkflow(current, 'image.edit')
                && (this.supportsTargetedEdit(current) || !this.hasGrantedMaskEditModel())
            ) {
                return current;
            }

            const maskAdapters = this.workflowAdaptersFor('image.edit')
                .filter(adapter => adapter.model.granted && this.supportsTargetedEdit(adapter));
            const gptImage = maskAdapters.find(adapter => adapter.model.key === 'openai/gpt-image-2');
            if (gptImage) {
                return gptImage;
            }

            if (maskAdapters.length > 0) {
                return maskAdapters[0];
            }

            const saved = lastUsed.getLastUsed('imagine.model.image.edit');
            const savedAdapter = saved ? this.findAdapter(saved) : null;
            if (savedAdapter?.model?.granted && this.adapterMatchesWorkflow(savedAdapter, 'image.edit')) {
                return savedAdapter;
            }

            return this.workflowAdaptersFor('image.edit').find(adapter => adapter.model.granted) || null;
        },

        workflowAdaptersFor(workflow) {
            return visibleWorkflowAdapters(this.adapters, workflow, 'image');
        },

        hasGrantedEditModel() {
            return this.workflowAdaptersFor('image.edit').some(adapter => adapter.model.granted);
        },

        openTargetEdit() {
            if (!this.sourceImage?.url) {
                return;
            }

            this.targetEditPendingOpen = false;
            this.targetEditOpen = true;
            this.$nextTick(() => {
                this.syncTargetEditCanvas();
                this.$refs.targetEditPrompt?.focus();
            });
        },

        closeTargetEdit() {
            this.targetEditOpen = false;
            this.targetEditDrawing = false;
            this.targetEditLastPoint = null;
            this.targetEditPendingOpen = false;
        },

        sourceImageAspectStyle() {
            const width = Number(this.sourceImage?.width || 0);
            const height = Number(this.sourceImage?.height || 0);

            if (width > 0 && height > 0) {
                const ratio = width / height;
                return `aspect-ratio: ${width} / ${height}; max-width: min(100%, calc(68vh * ${ratio}));`;
            }

            return 'aspect-ratio: 1 / 1;';
        },

        setTargetEditTool(tool) {
            this.targetEditTool = tool === 'eraser' ? 'eraser' : 'brush';
        },

        syncTargetEditCanvas() {
            const canvas = this.$refs.targetEditMaskCanvas;
            const image = this.$refs.targetEditSourceImage;
            if (!canvas || !image) {
                return;
            }

            const width = Number(this.sourceImage?.width || image.naturalWidth || 0);
            const height = Number(this.sourceImage?.height || image.naturalHeight || 0);
            if (width <= 0 || height <= 0) {
                return;
            }

            if (canvas.width === width && canvas.height === height) {
                return;
            }

            const previous = canvas.width && canvas.height
                ? this.canvasToImage(canvas)
                : null;

            canvas.width = width;
            canvas.height = height;

            if (previous) {
                const ctx = canvas.getContext('2d');
                const img = new Image();
                img.onload = () => {
                    ctx.clearRect(0, 0, width, height);
                    ctx.drawImage(img, 0, 0, width, height);
                    this.updateTargetEditSelectionState();
                };
                img.src = previous;
            } else {
                this.ensureTargetEditHistory();
            }
        },

        beginTargetEditStroke(event) {
            if (!this.supportsTargetedEdit()) {
                return;
            }

            this.syncTargetEditCanvas();
            const canvas = this.$refs.targetEditMaskCanvas;
            if (!canvas) {
                return;
            }

            canvas.setPointerCapture?.(event.pointerId);
            this.targetEditDrawing = true;
            this.targetEditLastPoint = this.targetEditPoint(event);
            this.drawTargetEditStroke(this.targetEditLastPoint, this.targetEditLastPoint);
        },

        moveTargetEditStroke(event) {
            if (!this.targetEditDrawing || !this.supportsTargetedEdit()) {
                return;
            }

            const point = this.targetEditPoint(event);
            this.drawTargetEditStroke(this.targetEditLastPoint || point, point);
            this.targetEditLastPoint = point;
        },

        endTargetEditStroke() {
            if (!this.targetEditDrawing) {
                return;
            }

            this.targetEditDrawing = false;
            this.targetEditLastPoint = null;
            this.updateTargetEditSelectionState();
            this.pushTargetEditHistory();
        },

        targetEditPoint(event) {
            const canvas = this.$refs.targetEditMaskCanvas;
            const rect = canvas.getBoundingClientRect();

            return {
                x: ((event.clientX - rect.left) / rect.width) * canvas.width,
                y: ((event.clientY - rect.top) / rect.height) * canvas.height,
            };
        },

        drawTargetEditStroke(from, to) {
            const canvas = this.$refs.targetEditMaskCanvas;
            if (!canvas || !from || !to) {
                return;
            }

            const ctx = canvas.getContext('2d');
            ctx.save();
            ctx.lineCap = 'round';
            ctx.lineJoin = 'round';
            ctx.lineWidth = Number(this.targetEditBrushSize || 56);
            const radius = Number(this.targetEditBrushSize || 56) / 2;

            if (this.targetEditTool === 'eraser') {
                ctx.globalCompositeOperation = 'destination-out';
                ctx.strokeStyle = 'rgba(0,0,0,1)';
                ctx.fillStyle = 'rgba(0,0,0,1)';
            } else {
                ctx.globalCompositeOperation = 'source-over';
                ctx.strokeStyle = 'rgba(59, 130, 246, 0.72)';
                ctx.fillStyle = 'rgba(59, 130, 246, 0.72)';
            }

            ctx.beginPath();
            ctx.moveTo(from.x, from.y);
            ctx.lineTo(to.x, to.y);
            ctx.stroke();

            ctx.beginPath();
            ctx.arc(to.x, to.y, radius, 0, Math.PI * 2);
            ctx.fill();

            ctx.restore();
        },

        ensureTargetEditHistory() {
            if (this.targetEditHistoryIndex >= 0) {
                return;
            }

            this.pushTargetEditHistory();
        },

        pushTargetEditHistory() {
            const canvas = this.$refs.targetEditMaskCanvas;
            if (!canvas) {
                return;
            }

            const snapshot = this.canvasToImage(canvas);
            if (this.targetEditHistory[this.targetEditHistoryIndex] === snapshot) {
                return;
            }

            this.targetEditHistory = this.targetEditHistory.slice(0, this.targetEditHistoryIndex + 1);
            this.targetEditHistory.push(snapshot);

            if (this.targetEditHistory.length > 24) {
                this.targetEditHistory.shift();
            }

            this.targetEditHistoryIndex = this.targetEditHistory.length - 1;
        },

        restoreTargetEditHistory(index) {
            const canvas = this.$refs.targetEditMaskCanvas;
            const snapshot = this.targetEditHistory[index];
            if (!canvas || !snapshot) {
                return;
            }

            const ctx = canvas.getContext('2d');
            const image = new Image();
            image.onload = () => {
                ctx.clearRect(0, 0, canvas.width, canvas.height);
                ctx.drawImage(image, 0, 0, canvas.width, canvas.height);
                this.targetEditHistoryIndex = index;
                this.updateTargetEditSelectionState();
            };
            image.src = snapshot;
        },

        undoTargetEditMask() {
            if (this.targetEditHistoryIndex <= 0) {
                return;
            }

            this.restoreTargetEditHistory(this.targetEditHistoryIndex - 1);
        },

        redoTargetEditMask() {
            if (this.targetEditHistoryIndex >= this.targetEditHistory.length - 1) {
                return;
            }

            this.restoreTargetEditHistory(this.targetEditHistoryIndex + 1);
        },

        clearTargetEditMask() {
            const canvas = this.$refs.targetEditMaskCanvas;
            if (!canvas) {
                return;
            }

            canvas.getContext('2d').clearRect(0, 0, canvas.width, canvas.height);
            this.targetEditHasSelection = false;
            this.pushTargetEditHistory();
        },

        resetTargetEditMask() {
            this.targetEditHasSelection = false;
            this.targetEditDrawing = false;
            this.targetEditLastPoint = null;
            this.targetEditHistory = [];
            this.targetEditHistoryIndex = -1;

            const canvas = this.$refs?.targetEditMaskCanvas;
            if (canvas) {
                canvas.getContext('2d').clearRect(0, 0, canvas.width, canvas.height);
            }
        },

        updateTargetEditSelectionState() {
            const canvas = this.$refs.targetEditMaskCanvas;
            if (!canvas || !canvas.width || !canvas.height) {
                this.targetEditHasSelection = false;
                return;
            }

            const data = canvas.getContext('2d').getImageData(0, 0, canvas.width, canvas.height).data;
            let hasSelection = false;
            for (let i = 3; i < data.length; i += 4) {
                if (data[i] > 0) {
                    hasSelection = true;
                    break;
                }
            }

            this.targetEditHasSelection = hasSelection;
        },

        canvasToImage(canvas) {
            return canvas.toDataURL('image/png');
        },

        async targetEditMaskFile() {
            if (!this.sourceImage || !this.targetEditHasSelection || !this.supportsTargetedEdit()) {
                return null;
            }

            const canvas = this.$refs.targetEditMaskCanvas;
            if (!canvas || !canvas.width || !canvas.height) {
                return null;
            }

            const maskCanvas = document.createElement('canvas');
            maskCanvas.width = canvas.width;
            maskCanvas.height = canvas.height;

            const sourceCtx = canvas.getContext('2d');
            const maskCtx = maskCanvas.getContext('2d');
            const source = sourceCtx.getImageData(0, 0, canvas.width, canvas.height);
            const target = maskCtx.createImageData(canvas.width, canvas.height);

            for (let i = 0; i < source.data.length; i += 4) {
                const selected = source.data[i + 3] > 0;
                target.data[i] = selected ? 255 : 0;
                target.data[i + 1] = selected ? 255 : 0;
                target.data[i + 2] = selected ? 255 : 0;
                target.data[i + 3] = 255;
            }

            maskCtx.putImageData(target, 0, 0);

            const blob = await new Promise(resolve => maskCanvas.toBlob(resolve, 'image/png'));
            if (!blob) {
                return null;
            }

            return new File([blob], 'selection-mask.png', { type: 'image/png' });
        },

        submitTargetEdit() {
            this.submit();
        },

        // Helper function to safely get nested property values
        getNestedValue(obj, path) {
            if (!obj || !path) return null;

            // Handle optional chaining syntax (?.)
            const cleanPath = path.replace(/\?\./g, '.');
            const keys = cleanPath.split('.');

            let current = obj;
            for (let key of keys) {
                if (current === null || current === undefined) {
                    return null;
                }
                current = current[key];
            }

            return current;
        },

        search(query, object) {
            query = query.trim().toLowerCase();

            if (!query) {
                return true;
            }

            let fields = [];
            fields = ['name', 'model.name', 'model.description'];

            for (let field of fields) {
                const value = this.getNestedValue(object, field);
                if (value && typeof value === 'string' && value.toLowerCase().includes(query)) {
                    return true;
                }
            }

            return false;
        },

        chooseAdapter(adapter) {
            this.selectModel(adapter.model.key, {
                keepWorkflow: this.adapterMatchesWorkflow(adapter, this.workflow),
            })
            window.modal.close();
        },
    }));
}
