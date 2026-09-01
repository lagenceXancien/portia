'use strict';

import Alpine from 'alpinejs';
import api from './api';
import { toast } from '../base/toast';
import { __ } from '../base/translate';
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

export function videoView() {
    Alpine.data('video', (model, services = [], video = null) => ({
        ...modelParamBindings(),

        adapters: [],
        adapter: null,
        query: '',
        workflow: null,
        workflowTabs: [
            { key: 'video.create', label: 'Créer', icon: 'ti-video-plus', description: 'Créer une vidéo à partir d’une invite, d’une image ou de frames.' },
            { key: 'video.reference', label: 'Référence', icon: 'ti-photo-search', description: 'Guider le style, le sujet ou la continuité avec des références.' },
            { key: 'video.edit', label: 'Modifier', icon: 'ti-cut', description: 'Transformer une vidéo existante avec une instruction ciblée.' },
            { key: 'video.motion', label: 'Mouvement', icon: 'ti-route', description: 'Contrôler la caméra, le mouvement ou la trajectoire.' },
            { key: 'video.upscale', label: 'Améliorer', icon: 'ti-maximize', description: 'Augmenter la netteté, la résolution ou la qualité.' },
            { key: 'video.lipsync', label: __('Lip sync'), icon: 'ti-microphone-2', description: 'Synchroniser une voix, une narration ou un chant clair avec un visage.' },
            { key: 'video.swap', label: __('Swap'), icon: 'ti-replace', description: 'Remplacer un visage ou un élément dans une vidéo.' },
            { key: 'video.sound-effects', label: 'Son', icon: 'ti-wave-sine', description: 'Générer ou ajouter un design sonore à la vidéo.' },
            { key: 'all', label: 'Tous', icon: 'ti-layout-grid', description: 'Voir tous les workflows vidéo disponibles.' },
        ],

        history: [],
        historyLoaded: false,

        isProcessing: false,
        isDeleting: false,
        preview: null,

        prompt: null,
        negativePrompt: null,
        frames: [],
        media: {},
        sourceVideo: null,
        sourceAudio: null,

        params: {},
        original: {},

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

            if (video) {
                this.select(video);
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
                ? lastUsed.getLastUsed(`video.model.${workflow}`)
                : null;

            if (savedWorkflowModel) {
                let adapter = this.findAdapter(savedWorkflowModel);
                if (adapter && this.adapterMatchesWorkflow(adapter, workflow)) {
                    return adapter.model.key;
                }
            }

            // Check for saved model 
            const savedModel = lastUsed.getLastUsed('video.model');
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

            const savedWorkflow = this.normalizeWorkflow(lastUsed.getLastUsed('video.workflow'));
            if (savedWorkflow) {
                return savedWorkflow;
            }

            const savedModel = lastUsed.getLastUsed('video.model');
            const savedAdapter = savedModel ? this.findAdapter(savedModel) : null;
            const savedModelWorkflow = this.findWorkflowForAdapter(savedAdapter);

            return savedModelWorkflow || this.defaultWorkflow();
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
                        lastUsed.setLastUsed(workflow, 'video.workflow');
                    }
                }

                this.adapter = adapter
                this.reset();
                this.syncSourceVideoCompatibility();
                this.syncSourceAudioCompatibility();

                // Save the selected model
                lastUsed.setLastUsed(key, 'video.model');
                if (this.workflow) {
                    lastUsed.setLastUsed(key, `video.model.${this.workflow}`);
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
            lastUsed.setLastUsed(workflow, 'video.workflow');

            const savedModel = workflow !== 'all'
                ? lastUsed.getLastUsed(`video.model.${workflow}`)
                : lastUsed.getLastUsed('video.model');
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
                this.syncSourceVideoCompatibility();
                this.syncSourceAudioCompatibility();
            } else {
                this.syncSourceVideoCompatibility();
                this.syncSourceAudioCompatibility();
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
            return visibleWorkflowCount(this.adapters, key, 'video');
        },

        workflowAdapters() {
            return visibleWorkflowAdapters(this.adapters, this.workflow || this.defaultWorkflow(), 'video');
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
            return workflowAdapterWorkflows(adapter, 'video');
        },

        hasProductWorkflows(adapter) {
            const workflows = adapter?.model?.config?.product?.workflows;
            return Array.isArray(workflows) && workflows.length > 0;
        },

        legacyAdapterWorkflows(adapter) {
            return workflowAdapterWorkflows(adapter, 'video');
        },

        adapterMatchesWorkflow(adapter, workflow = this.workflow) {
            return workflowAdapterMatches(adapter, workflow, 'video');
        },

        findWorkflowForAdapter(adapter) {
            return workflowForAdapter(adapter, this.workflowTabs, 'video');
        },

        workflowLabel(workflow = this.workflow) {
            return visibleWorkflowLabel(workflow, this.workflowTabs);
        },

        isWorkflowVariant(adapter = this.adapter, workflow = this.workflow) {
            return workflowVariant(adapter, workflow, this.workflowTabs, 'video');
        },

        adapterDisplayName(adapter = this.adapter, workflow = this.workflow) {
            return workflowAdapterDisplayName(adapter, workflow, this.workflowTabs, 'video');
        },

        activeModelConfig(adapter = this.adapter, workflow = this.workflow) {
            return workflowActiveModelConfig(adapter, workflow, 'video');
        },

        activeFramesConfig() {
            return this.activeModelConfig()?.frames || null;
        },

        activeMediaInputs() {
            const inputs = this.activeModelConfig()?.media_inputs || [];

            if (!this.sourceVideo && !this.sourceAudio) {
                return inputs;
            }

            return inputs.filter(input => !this.sourceVideoMatchesInput(input) && !this.sourceAudioMatchesInput(input));
        },

        fetchHistory() {
            let params = {
                limit: 25
            };

            if (this.history && this.history.length > 0) {
                params.starting_after = this.history[this.history.length - 1].id;
            }

            api.get('/library/videos', params)
                .then(response => response.json())
                .then(list => {
                    let data = list.data;
                    this.history.push(...data);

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

            this.frames = [];
            this.media = {};
        },

        canSubmit() {
            if (this.isProcessing) {
                return false;
            }

            const requiresPrompt = this.activeModelConfig()?.prompt !== false;

            return (!requiresPrompt || !!this.prompt || !!this.params.multi_prompt)
                && !!this.adapter?.model?.granted
                && !this.hasMissingRequiredInputs();
        },

        hasMissingRequiredInputs() {
            const config = this.activeModelConfig();

            if (config.frames?.required && this.frames.length === 0) {
                return true;
            }

            if (this.workflow === 'video.reference' && this.isWorkflowVariant() && !this.hasAnyReferenceInput()) {
                return true;
            }

            return (config.media_inputs || []).some(input => {
                if (input.required && this.sourceVideoMatchesInput(input)) {
                    return false;
                }

                if (input.required && this.sourceAudioMatchesInput(input)) {
                    return false;
                }

                return input.required && this.mediaInputFiles(input).length === 0;
            });
        },

        hasAnyReferenceInput() {
            if (this.frames.length > 0 || this.mediaTotalCount() > 0) {
                return true;
            }

            const elements = this.params?.elements;
            if (Array.isArray(elements)) {
                return elements.some(element => element && Object.values(element).some(value => {
                    if (Array.isArray(value)) {
                        return value.some(Boolean);
                    }

                    return Boolean(value);
                }));
            }

            return false;
        },

        submit($el) {
            if (this.isProcessing) {
                return;
            }

            this.isProcessing = true;
            this.$nextTick(() => this.preview = null);

            let data = {
                ...this.params,
                prompt: this.prompt,
                negative_prompt: this.negativePrompt,
                model: this.adapter.model.key || null,
            };

            if (this.sourceVideo?.id) {
                data.source_video_id = this.sourceVideo.id;
                data.source_video_target = this.sourceVideoTarget();
            }

            if (this.sourceAudio?.id) {
                data.source_audio_id = this.sourceAudio.id;
                data.source_audio_target = this.sourceAudioTarget();
            }

            const framesConfig = this.activeFramesConfig();

            if (framesConfig?.mode && this.frames.length > 0) {
                data.frame_type = framesConfig.mode;
            }

            let body = new FormData();
            for (let key in data) {
                if (data[key] === undefined || data[key] === null) {
                    continue;
                }

                body.append(key, this.serializeParamValue(data[key]));
            }

            for (let frame of this.frames) {
                body.append('frames[]', frame);
            }

            for (let key in this.media) {
                for (let file of this.media[key]) {
                    body.append(`media_${key}[]`, file);
                }
            }

            api.post(`/ai/videos`, body)
                .then(response => response.json())
                .then(video => {
                    this.history.unshift(video);
                    this.select(video);

                    setTimeout(() => {
                        this.prompt = null;
                        this.isProcessing = false;
                    }, 1000);
                })
                .catch(error => {
                    this.isProcessing = false;
                    this.preview = null;

                    let url = new URL(window.location.href);
                    url.pathname = '/app/video/';
                    window.history.pushState({}, '', url);
                });
        },

        select(video) {
            this.preview = video;
            this.form = false;

            let url = new URL(window.location.href);
            url.pathname = '/app/video/' + video.id;
            window.history.pushState({}, '', url);

            this.checkProgress();
        },

        remove(video) {
            this.isDeleting = true;

            api.delete(`/library/videos/${video.id}`)
                .then(() => {
                    this.preview = null;
                    this.form = true;

                    window.modal.close();

                    toast.show("Vidéo supprimée avec succès.", 'ti ti-trash');
                    this.isDeleting = false;

                    let url = new URL(window.location.href);
                    url.pathname = '/app/video/';
                    window.history.pushState({}, '', url);

                    this.history.splice(this.history.indexOf(video), 1);
                })
                .catch(error => this.isDeleting = false);
        },

        checkProgress() {
            if (this.preview.state >= 3) {
                return;
            }

            api.get(`/library/videos/${this.preview.id}`)
                .then(response => response.json())
                .then(video => {
                    this.preview = video;
                    setTimeout(() => this.checkProgress(), 5000);
                });
        },

        save(video) {
            api.post(`/library/videos/${video.id}`, {
                title: video.title,
            }).then((resp) => {
                // Update the item in the history list
                if (this.history) {
                    let index = this.history.findIndex(item => item.id === resp.data.id);

                    if (index >= 0) {
                        this.history[index] = resp.data;
                    }
                }
            });
        },

        addFrame($event) {
            const files = Array.from($event.target.files);
            const frameConfig = this.activeFramesConfig();

            if (!frameConfig) {
                $event.target.value = null;
                return;
            }

            const limit = frameConfig.limit || 1;

            this.frames = [
                ...this.frames,
                ...files.slice(0, limit - this.frames.length)
            ];

            $event.target.value = null;
            window.modal.open('options');
        },

        removeFrame(frame) {
            this.frames = this.frames.filter(f => f !== frame);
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
            return this.advancedParamKeys().length + this.mediaTotalCount();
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
            return Object.values(this.media).reduce((total, files) => total + files.length, 0)
                + (this.sourceVideo ? 1 : 0)
                + (this.sourceAudio ? 1 : 0);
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

        isSourceVideoInput(input) {
            const accept = input?.mime || input?.accept || [];
            const types = Array.isArray(accept) ? accept : [accept];
            const key = String(input?.key || input?.field || input?.label || '').toLowerCase();

            return types.some(type => String(type).startsWith('video/') || type === 'image/gif')
                || ['video', 'video_url'].includes(key)
                || key.includes('video');
        },

        isSourceAudioInput(input) {
            const accept = input?.mime || input?.accept || [];
            const types = Array.isArray(accept) ? accept : [accept];
            const key = String(input?.key || input?.field || input?.label || '').toLowerCase();

            return types.some(type => String(type).startsWith('audio/'))
                || ['audio', 'audio_url'].includes(key)
                || key.includes('audio');
        },

        sourceVideoTarget(adapter = this.adapter, workflow = this.workflow) {
            const config = this.activeModelConfig(adapter, workflow);
            const input = (config?.media_inputs || []).find(item => this.isSourceVideoInput(item));
            const key = input?.key || input?.field || 'video';

            return `media:${key}`;
        },

        sourceVideoMatchesInput(input) {
            if (!this.sourceVideo || !input || !this.isSourceVideoInput(input)) {
                return false;
            }

            const key = input.key || input.field || 'video';
            const target = this.sourceVideoTarget();

            return target === key || target === `media:${key}`;
        },

        sourceAudioTarget(adapter = this.adapter, workflow = this.workflow) {
            const config = this.activeModelConfig(adapter, workflow);
            const input = (config?.media_inputs || []).find(item => this.isSourceAudioInput(item));
            const key = input?.key || input?.field || 'audio';

            return `media:${key}`;
        },

        sourceAudioMatchesInput(input) {
            if (!this.sourceAudio || !input || !this.isSourceAudioInput(input)) {
                return false;
            }

            const key = input.key || input.field || 'audio';
            const target = this.sourceAudioTarget();

            return target === key || target === `media:${key}`;
        },

        syncSourceVideoCompatibility() {
            if (!this.sourceVideo) {
                return;
            }

            if (!['video.edit', 'video.upscale', 'video.lipsync', 'video.swap', 'video.sound-effects'].includes(this.workflow)) {
                this.sourceVideo = null;
                return;
            }

            const supportsSource = (this.activeModelConfig()?.media_inputs || [])
                .some(input => this.sourceVideoMatchesInput(input));

            if (!supportsSource) {
                this.sourceVideo = null;
            }
        },

        syncSourceAudioCompatibility() {
            if (!this.sourceAudio) {
                return;
            }

            if (this.workflow !== 'video.lipsync') {
                this.sourceAudio = null;
                return;
            }

            const supportsSource = (this.activeModelConfig()?.media_inputs || [])
                .some(input => this.sourceAudioMatchesInput(input));

            if (!supportsSource) {
                this.sourceAudio = null;
            }
        },

        removeSourceVideo() {
            this.sourceVideo = null;
        },

        removeSourceAudio() {
            this.sourceAudio = null;
        },

        createSourceVideo(video) {
            return {
                id: video.id,
                url: video.output_file?.url || null,
                poster: video.cover_image?.url || null,
                title: video.title || video.params?.prompt || 'Vidéo source',
                origin: 'generated',
            };
        },

        grantedWorkflowAdapters(workflow) {
            return visibleWorkflowAdapters(this.adapters, workflow, 'video')
                .filter(adapter => adapter?.model?.granted && this.adapterMatchesWorkflow(adapter, workflow));
        },

        hasGrantedVideoEditModel() {
            return this.grantedWorkflowAdapters('video.edit').length > 0;
        },

        hasGrantedVideoUpscaleModel() {
            return this.grantedWorkflowAdapters('video.upscale').length > 0;
        },

        preferredWorkflowAdapter(workflow, priorityKeys = []) {
            const granted = this.grantedWorkflowAdapters(workflow);

            if (this.preview?.model) {
                const previewAdapter = this.findAdapter(this.preview.model);
                if (previewAdapter?.model?.granted && this.adapterMatchesWorkflow(previewAdapter, workflow)) {
                    return previewAdapter;
                }
            }

            const savedKey = lastUsed.getLastUsed(`video.model.${workflow}`);
            const savedAdapter = savedKey ? this.findAdapter(savedKey) : null;
            if (savedAdapter?.model?.granted && this.adapterMatchesWorkflow(savedAdapter, workflow)) {
                return savedAdapter;
            }

            for (const key of priorityKeys) {
                const adapter = this.findAdapter(key);
                if (adapter?.model?.granted && this.adapterMatchesWorkflow(adapter, workflow)) {
                    return adapter;
                }
            }

            return granted[0] || null;
        },

        sourceVideoFromPreview() {
            if (!this.preview || this.preview.state !== 3 || !this.preview.output_file?.url) {
                toast.show('Cette vidéo n’est pas encore prête à être réutilisée.', 'ti ti-alert-circle');
                return null;
            }

            return this.createSourceVideo(this.preview);
        },

        isImageFile(file) {
            return file?.type?.startsWith('image/');
        },

        actionNew() {
            this.prompt = null;
            this.negativePrompt = null;
            this.params = {};
            this.frames = [];
            this.media = {};
            this.sourceVideo = null;
            this.sourceAudio = null;

            this.form = true;

            let url = new URL(window.location.href);
            url.pathname = '/app/video/';
            window.history.pushState({}, '', url);

            this.$nextTick(() => {
                this.$refs.prompt?.focus();
            });
        },

        actionRevise() {
            this.prompt = this.preview.params?.prompt || null;
            this.negativePrompt = this.preview.params?.negative_prompt || null;
            this.frames = [];
            this.media = {};
            this.sourceVideo = null;
            this.sourceAudio = null;

            let framePromises = (this.preview.params.frames || []).map((frame, index) => {
                return new Promise((resolve) => {
                    this.fileFromUrl(frame, frame, (file) => {
                        resolve({ file, index });
                    });
                });
            });

            Promise.all(framePromises).then(results => {
                // Sort by original index and extract just the files
                this.frames = results
                    .sort((a, b) => a.index - b.index)
                    .map(result => result.file);
            });

            let params = { ...this.preview.params };
            delete params.prompt;
            delete params.negative_prompt;
            delete params.frames;
            Object.keys(params)
                .filter(key => key.startsWith('media_'))
                .forEach(key => delete params[key]);
            Object.keys(params)
                .filter(key => key.startsWith('source_video_'))
                .forEach(key => delete params[key]);
            Object.keys(params)
                .filter(key => key.startsWith('source_audio_'))
                .forEach(key => delete params[key]);

            this.selectModel(this.preview.model);
            this.form = true;

            this.$nextTick(() => {
                this.params = params;
            });

            let url = new URL(window.location.href);
            url.pathname = '/app/video/';
            window.history.pushState({}, '', url);

            this.$nextTick(() => {
                this.$refs.prompt?.focus();
            });
        },

        actionEdit() {
            const source = this.sourceVideoFromPreview();
            if (!source) {
                return;
            }

            const adapter = this.preferredWorkflowAdapter('video.edit', [
                'fal-ai/kling-video/o1/image-to-video',
                'fal-ai/kling-video/o1/standard/image-to-video',
            ]);

            if (!adapter) {
                toast.show('Aucun modèle de modification vidéo n’est disponible dans votre forfait.', 'ti ti-lock');
                return;
            }

            this.workflow = 'video.edit';
            lastUsed.setLastUsed('video.edit', 'video.workflow');
            this.selectModel(adapter.model.key, { keepWorkflow: true });

            this.prompt = null;
            this.negativePrompt = null;
            this.frames = [];
            this.media = {};
            this.sourceVideo = source;
            this.sourceAudio = null;
            this.form = true;

            let url = new URL(window.location.href);
            url.pathname = '/app/video/';
            window.history.pushState({}, '', url);

            this.$nextTick(() => {
                this.$refs.prompt?.focus();
            });
        },

        actionUpscale() {
            const source = this.sourceVideoFromPreview();
            if (!source) {
                return;
            }

            const adapter = this.preferredWorkflowAdapter('video.upscale', [
                'fal-ai/topaz/upscale/video',
            ]);

            if (!adapter) {
                toast.show('Aucun modèle d’amélioration vidéo n’est disponible dans votre forfait.', 'ti ti-lock');
                return;
            }

            this.workflow = 'video.upscale';
            lastUsed.setLastUsed('video.upscale', 'video.workflow');
            this.selectModel(adapter.model.key, { keepWorkflow: true });

            this.prompt = null;
            this.negativePrompt = null;
            this.frames = [];
            this.media = {};
            this.sourceVideo = source;
            this.sourceAudio = null;
            this.form = true;

            let url = new URL(window.location.href);
            url.pathname = '/app/video/';
            window.history.pushState({}, '', url);

            this.$nextTick(() => {
                this.$refs.prompt?.focus();
            });
        },

        fileFromUrl(url, filename, callback) {
            fetch(url)
                .then(response => response.blob())
                .then(blob => new File([blob], filename, { type: blob.type }))
                .then(callback);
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

        enter(e) {
            if (e.key === 'Enter' && !e.shiftKey && this.canSubmit()) {
                e.preventDefault();
                this.submit();
            }
        },
    }));
}
