'use strict';

import '../../css/studio-cinema.css';
import { takeStudioPrompt } from './studio-handoff.js';
import Alpine from 'alpinejs';
import { studioProjectField } from './studio-project.js';
import api from './api';
import { toast } from '../base/toast';
import { __, n__ } from '../base/translate';
import { pins } from '../base/pin';
import { onBrainstormApply } from './brainstorm';
import { reviseNotice, studioModelPickerBindings } from './model-picker';
import { generationFeedbackBindings } from './generation-feedback';
import { PRODUCT_EVENTS, trackGenerationOutcome, trackProductEvent } from './product-events';
import { studioStylesBindings } from './studio-styles';
import { cinemaBindings } from './studio-cinema';
import { libraryWorkFolderLinkBindings } from './library-work-folder-link';
import { lastUsed } from './last-used';
import { isInFlight, isSuccess } from './item-state';
import { askNoticePermission, noticeGenerationEnd } from './generation-notice';
import { toolTemplates } from './templates';
import { promptTools } from './prompt-tools';
import { isMaskReferenceInput, modelParamBindings, referenceMediaKind, releaseReferencePreviewUrl, sendableAttachments } from './model-params';
import { studioBatchBindings } from './studio-batch';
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

/** VideoApi rejects a request carrying more library frames than this. */
const MAX_LIBRARY_FRAMES = 16;

/** The tools that work on a source video picked or carried over. */
const SOURCE_VIDEO_WORKFLOWS = ['video.edit', 'video.upscale', 'video.lipsync', 'video.swap', 'video.sound-effects'];

/** The tools whose reference videos may be the video of the Library that an edit worked on (#440). */
const REFERENCE_VIDEO_WORKFLOWS = ['video.create', 'video.reference'];

export function videoView() {
    Alpine.data('video', (model, services = [], video = null, templates = {}) => ({
        // V5: templates shelf/tab, community feed, Enhance and Surprise me.
        // Spread first so the studio's own definitions below win where both
        // exist (canSubmit, which folds the template rules in).
        ...toolTemplates,
        ...promptTools,

        /** The prompt tools write for video, not stills. */
        promptTool: 'video',

        ...modelParamBindings(),
        ...studioModelPickerBindings(),
        ...studioBatchBindings(),
        ...generationFeedbackBindings('video'),
        ...studioStylesBindings(),
        ...cinemaBindings(api, templates.color_palettes || []),
        ...libraryWorkFolderLinkBindings(),

        adapters: [],
        adapter: null,
        query: '',
        workflow: null,

        /** The params surfaced as composer chips, in display order (V5): resolution, format, duration (#439). */
        quickKeys: ['resolution', 'aspect_ratio', 'duration'],

        // Getters: labels are translated when shown, once the catalogue has loaded.
        workflowTabs: [
            { key: 'video.create', get label() { return __('Create'); }, icon: 'ti-video-plus', get description() { return __('Create a video from a prompt, an image or frames.'); } },
            { key: 'video.reference', get label() { return __('Reference'); }, icon: 'ti-photo-search', get description() { return __('Guide style, subject or continuity with references.'); } },
            { key: 'video.edit', get label() { return __('Edit'); }, icon: 'ti-cut', get description() { return __('Transform an existing video with a targeted instruction.'); } },
            { key: 'video.motion', get label() { return __('Motion'); }, icon: 'ti-route', get description() { return __('Control the camera, motion or path.'); } },
            { key: 'video.upscale', get label() { return __('Upscale'); }, icon: 'ti-maximize', get description() { return __('Increase sharpness, resolution or quality.'); } },
            { key: 'video.lipsync', get label() { return __('Lip sync'); }, icon: 'ti-microphone', get description() { return __('Sync a voice, narration or clear singing to a face.'); } },
            { key: 'video.swap', get label() { return __('Swap'); }, icon: 'ti-replace', get description() { return __('Replace a face or an element in a video.'); } },
            { key: 'video.sound-effects', get label() { return __('Sound'); }, icon: 'ti-wave-sine', get description() { return __('Generate or add sound design to the video.'); } },
            { key: 'all', get label() { return __('All'); }, icon: 'ti-layout-grid', get description() { return __('See all available video workflows.'); } },
        ],

        isProcessing: false,
        isDeleting: false,
        preview: null,

        prompt: null,
        negativePrompt: null,

        /**
         * The frames, in the order the provider will receive them.
         *
         * One ordered list rather than two, because frame order is not
         * cosmetic: on the eleven two-frame models it decides which image is the
         * start and which is the end, and the models exposing `@image1 … @imageN`
         * are addressed by index from the prompt. Two parallel lists made that
         * order accidental — library picks were always assembled first.
         *
         * Entries are `{ source: 'file', file }` or `{ source: 'library',
         * resource }`. A library pick still travels as an id: VideoApi reads the
         * stored file itself, so nothing is downloaded client-side.
         */
        frameItems: [],

        media: {},
        sourceVideo: null,
        // The video to edit's length, read by the browser: Seedance 2.5's edit is priced on it (#444).
        sourceSeconds: null,
        sourceAudio: null,

        libraryPicker: {
            // 'images' (frames) or 'videos' (the video an edit or upscale works on).
            kind: 'images',
            slotKey: null,
            label: '',
            multiple: true,
            remaining: 1,
            items: [],
            selected: [],
            loading: false,
            loaded: false,
        },

        params: {},
        original: {},

        // Whether the prompt under a finished generation is showing in full,
        // and whether it is long enough to be worth a toggle at all (V5).
        promptExpanded: false,
        promptOverflows: false,

        // Whether the composer's pile of references is opened out (V5).
        attachmentsExpanded: false,

        form: true,

        init() {
            // Avatawork: a prompt handed over by the head bar's studio menu,
            // applied once the rest of init() has set the composer up.
            // Embarqué dans le chat (mode Studio) : le prompt en attente est pour la page du Studio.
            const handedPrompt = templates.embedded ? null : takeStudioPrompt();

            if (handedPrompt) {
                this.$nextTick(() => this.prompt = handedPrompt);
            }

            // Le mode Studio du chat n'ouvre pas le module : il ne se compte pas comme tel.
            if (!templates.embedded) {
                trackProductEvent(PRODUCT_EVENTS.MODULE_OPENED, '', 'video');
            }

            // The floating brainstorm panel hands its answer back by event, so
            // this works whether the panel sits inside our Alpine scope or not.
            onBrainstormApply('prompt', (content) => {
                this.prompt = content;
                this.$nextTick(() => this.$refs.prompt?.focus());
            });

            this.initTemplates({
                shelf: templates.shelf || [],
                count: templates.count || 0,
                presetType: 'video-generation',
                itemType: 'videos',
                communityAvailable: templates.community_available || false,
                communityEnabled: templates.community_enabled || false,
                labels: templates.labels || {},
                embedded: !!templates.embedded,
            });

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

            this.$watch('sourceVideo', (video) => {
                this.sourceSeconds = null;
                if (!video?.url) return;
                const probe = document.createElement('video');
                probe.preload = 'metadata';
                probe.onloadedmetadata = () => {
                    if (this.sourceVideo === video && Number.isFinite(probe.duration)) this.sourceSeconds = probe.duration;
                };
                probe.src = video.url;
            });
            this.$watch('preview', (value) => {
                if (value) {
                    if (!templates.embedded) this.$store.recents?.upsert(value);
                }

                this.promptExpanded = false;
                this.$nextTick(() => this.measurePrompt());
            });

            // A narrower column clamps at a different point (V5).
            this.onResize = () => {
                clearTimeout(this.resizeTimer);
                this.resizeTimer = setTimeout(() => this.measurePrompt(), 150);
            };

            window.addEventListener('resize', this.onResize);
            document.fonts?.ready.then(() => this.measurePrompt());

            if (video) {
                this.select(video);
            }

            // Image → vidéo sans détour : le Studio Image ouvre
            // `/app/video?image=<id>`. Le paramètre est consommé une fois,
            // pour qu'un rafraîchissement ne rattache pas l'image en boucle.
            const handoffUrl = new URL(window.location.href);
            const handoffImageId = handoffUrl.searchParams.get('image');
            if (handoffImageId) {
                handoffUrl.searchParams.delete('image');
                window.history.replaceState({}, '', handoffUrl);
                this.attachHandoffImage(handoffImageId);
            }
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

                // En retrait : après tous les autres du même forfait.
                const retiredA = Boolean(a.model.attributes?.deprecated);
                const retiredB = Boolean(b.model.attributes?.deprecated);

                if (retiredA !== retiredB) {
                    return retiredA - retiredB;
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
                    }
                }

                this.adapter = adapter
                this.reset();
            }
        },

        /** V5 name used by templates.js: point the studio at a model. */
        applyModel(key) {
            this.selectModel(key);
        },

        /**
         * Record the model (and the tool it served) as last used, when
         * something is generated with it, never on a mere look (V5).
         */
        rememberModel() {
            if (!this.adapter) {
                return;
            }

            lastUsed.setLastUsed(this.adapter.model.key, 'video.model');

            if (this.workflow) {
                lastUsed.setLastUsed(this.workflow, 'video.workflow');
                lastUsed.setLastUsed(this.adapter.model.key, `video.model.${this.workflow}`);
            }
        },

        /**
         * What the shared template code counts against a requirement: the
         * frames this model is sent, not the ones kept for another (02/11).
         */
        inputCount() {
            return this.referencePlan().frames?.sent.length || 0;
        },

        /**
         * Which reference tag names the selected model accepts (V5).
         *
         * Follows FalAi\VideoService::normalizeReferenceTags for models that declare a
         * frames.reference_tag (without one it returns no tag at all). If the two
         * disagree, the composer styles a tag the backend will not honour, or
         * leaves a working one looking like plain text.
         */
        tagNames() {
            const frames = this.activeFramesConfig();

            if (!frames?.reference_tag) {
                return [];
            }

            const mode = frames.reference_mode;
            const also = !!frames.elements_also;
            const names = [];

            if (this.rewritesMediaTags(frames)) {
                names.push('image');
            }

            if (mode === 'elements' || frames.reference_tag === 'Element' || also) {
                names.push('element');

                // In elements mode @image1 is accepted too, and rewritten to
                // @Element1 on the way out.
                if (mode === 'elements' && !names.includes('image')) {
                    names.push('image');
                }
            }

            for (const name of this.mediaTagNames()) {
                if (!names.includes(name)) {
                    names.push(name);
                }
            }

            return names;
        },

        /**
         * The rewrite condition of VideoService::normalizeReferenceTags: @image1 and the tag
         * of a media zone (@video1) are rewritten in the image_urls family only.
         */
        rewritesMediaTags(frames) {
            return frames?.reference_mode === 'image_urls'
                || frames?.reference_tag === 'Image'
                || !!frames?.elements_also;
        },

        /** Lower-cased tag names of the active media zones that carry a `reference_tag`, where the server rewrites them. */
        mediaTagNames() {
            if (!this.rewritesMediaTags(this.activeFramesConfig())) {
                return [];
            }

            return this.activeMediaInputs()
                .map(input => String(input.reference_tag || '').toLowerCase())
                .filter((name, index, all) => name && all.indexOf(name) === index);
        },

        /** The `@image1` tag pattern as a regex source for <x-composer-input>. */
        tagPattern() {
            const names = this.tagNames();

            return names.length
                ? `[@#](?:${names.join('|')})\\d+`
                : '';
        },

        selectWorkflow(key) {
            const workflow = this.normalizeWorkflow(key);
            if (!workflow) {
                return;
            }

            const previousWorkflow = this.workflow;
            this.workflow = workflow;

            // Before the model-resolution branches below, all of which return
            // early: the acknowledgement is about the click, not about which
            // model the choice settles on.
            this.acknowledgeWorkflowChange(workflow, previousWorkflow);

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
            }
        },

        /**
         * Make a workflow choice visibly do something.
         *
         * Testers reported that picking an option changed nothing on screen, so
         * they had to guess that "Paramètres" held the settings that came with
         * it. The inline pills and the references zone now redraw for the chosen
         * workflow; moving the caret into the prompt is what says the app
         * registered the click and is ready for the next step.
         */
        acknowledgeWorkflowChange(workflow, previousWorkflow) {
            if (workflow === previousWorkflow) {
                return;
            }

            this.$nextTick(() => this.$refs.prompt?.focus());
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

        adapterWorkflows(adapter) {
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
            const config = this.activeModelConfig() || {};
            let inputs = config.media_inputs || [];

            // Deux zones pour une seule entrée du fournisseur : sur Kling O3, la
            // zone frames route déjà vers l'endpoint références sur ce champ, et
            // une entrée média visait le même. Les deux chemins restent valides
            // côté serveur ; l'écran n'en montre qu'un, celui qui sait aussi
            // piocher dans la bibliothèque.
            const referenceField = config.frames?.reference_mode;
            if (referenceField) {
                inputs = inputs.filter(input => input.field !== referenceField);
            }

            if (!this.sourceVideo && !this.sourceAudio) {
                return inputs;
            }

            return inputs.filter(input => !this.sourceVideoMatchesInput(input) && !this.sourceAudioMatchesInput(input));
        },

        reset() {
            for (let key in this.params) {
                if (this.original[key] === undefined) {
                    delete this.params[key];
                    continue;
                }

                this.params[key] = this.original[key];
            }

            // The references stay (recette 02/11): a wipe calls clearAttachments().
            this.refreshQuickParams();
        },

        /** Frames from both sources: uploads and library picks. */
        frameCount() {
            return this.frameItems.length;
        },

        /** The uploaded files, in list order — what leaves as `frames[]`. */
        frameFiles() {
            return this.frameItems
                .filter(item => item.source === 'file')
                .map(item => item.file);
        },

        /**
         * Every reference held, per zone, whatever the model (recette 02/11).
         *
         * A model switch keeps them all; sendableAttachments() decides what
         * the current one gets. Frames keep their list order.
         */
        referenceZones() {
            const zones = {};

            if (this.frameItems.length) {
                zones.frames = this.frameItems.map((entry, index) => (entry.source === 'library'
                    ? {
                        key: `frames:library:${entry.resource.id}`,
                        name: entry.resource.title,
                        url: entry.resource.output_file?.url || null,
                        source: 'library',
                        resource: entry.resource,
                        position: index,
                    }
                    : {
                        key: `frames:file:${index}:${entry.file.name}`,
                        name: entry.file.name,
                        file: entry.file,
                        source: 'file',
                        position: index,
                    }));
            }

            for (const [inputKey, files] of Object.entries(this.media)) {
                if (files.length) {
                    zones[`media:${inputKey}`] = files.map((file, index) => ({
                        key: `media:${inputKey}:file:${index}:${file.name}`,
                        name: file.name,
                        file,
                        source: 'file',
                    }));
                }
            }

            return zones;
        },

        /**
         * How many references each zone of the current model takes. A source
         * video or voice fills one place of the input it goes to.
         */
        referenceLimits() {
            const config = this.activeModelConfig() || {};
            const limits = {};

            if (config.frames) {
                limits.frames = config.frames.limit || 1;
            }

            for (const input of (config.media_inputs || [])) {
                const taken = (this.sourceVideoMatchesInput(input) ? 1 : 0)
                    + (this.sourceAudioMatchesInput(input) ? 1 : 0);

                limits[`media:${input.key}`] = Math.max(0, (input.limit || 1) - taken);
            }

            return limits;
        },

        /**
         * The references as the current model sees them (#440): what is kept
         * for a zone this model lacks moves to a zone of the same kind it
         * has, and goes back home when the zone exists again. Nothing is
         * copied or removed from memory: referenceZones() stays the home of
         * every file, and a moved item carries it as `home`.
         *
         * A video goes to the first video input shown (the video to edit
         * for a reference video, and back), an image to the key frames, else
         * to the first image input shown. The target takes only what its
         * accept list allows, and a Library frame stays home where the zone
         * is files-only. Moved files come after the zone's own ones, so the
         * limit holds back the moved ones first. The video of the Library is
         * the exception: it comes first, where the server puts it, and can
         * hold back the zone's last own file. It never moves to a zone the
         * card prices per reference: the server would not price a video sent
         * by id, so it stays held there, with the missing-zone notice.
         *
         * @return {{zones: Object, moved: string[]}} `moved` lists the keys of the items moved.
         */
        referencePlacement() {
            const limits = this.referenceLimits();
            const has = zone => Object.prototype.hasOwnProperty.call(limits, zone);
            const framesConfig = this.activeFramesConfig();
            const inputs = this.activeMediaInputs().filter(input => !isMaskReferenceInput(input) && !this.isSourceAudioInput(input));
            // By the first type an input lists: an image zone may take a gif, which is not a video zone.
            const kindOf = (input) => {
                const type = String([].concat(input.mime || input.accept || [])[0] || '').split('/')[0];

                return type === 'video' || type === 'image' ? type : (this.isSourceVideoInput(input) ? 'video' : 'image');
            };
            const videoInput = inputs.find(input => kindOf(input) === 'video');
            const imageInput = inputs.find(input => kindOf(input) === 'image');
            const targets = {
                video: videoInput && { key: `media:${videoInput.key}`, accept: this.mediaAccept(videoInput) },
                image: framesConfig
                    ? { key: 'frames', accept: (framesConfig.mime || ['image/jpeg', 'image/png', 'image/webp']).join(',') }
                    : imageInput && { key: `media:${imageInput.key}`, accept: this.mediaAccept(imageInput) },
            };
            const zones = {};
            const moved = [];
            const own = Object.entries(this.referenceZones());

            // What belongs here first, so what moves in never displaces it.
            for (const [zone, items] of own) {
                if (has(zone)) {
                    zones[zone] = [...items];
                }
            }

            for (const [zone, items] of own.filter(([zone]) => !has(zone))) {
                for (const item of items) {
                    const target = targets[referenceMediaKind(item, zone)];
                    // A Library frame leaves by id, which only the key frames read.
                    const fits = target && (item.file ? this.fileMatchesAccept(item.file, target.accept) : target.key === 'frames');
                    const key = fits ? target.key : zone;

                    zones[key] = [...(zones[key] || []), fits ? { ...item, home: zone } : item];
                    if (fits) {
                        moved.push(item.key);
                    }
                }
            }

            // The video of the Library an edit works on, left over by a tool that takes reference videos. It
            // goes first: the server puts it first in the input, whose files follow it.
            if (this.sourceVideo && REFERENCE_VIDEO_WORKFLOWS.includes(this.workflow) && targets.video) {
                // Priced as referenceExtra() and sourcePriced() see it: the card's reference_pricing, or the input's pricing.
                const priced = !!(this.activeModelConfig()?.reference_pricing || videoInput.pricing);
                if (priced) {
                    zones['source-video'] = [{
                        key: `source-video:${this.sourceVideo.id}`,
                        name: this.sourceVideo.title,
                        url: this.sourceVideo.url,
                        kind: 'video',
                        source: 'library',
                        resource: this.sourceVideo,
                    }];

                    return { zones, moved };
                }

                (zones[targets.video.key] = zones[targets.video.key] || []).unshift({
                    key: `source-video:${this.sourceVideo.id}`,
                    name: this.sourceVideo.title,
                    url: this.sourceVideo.url,
                    kind: 'video',
                    source: 'library',
                    isSourceVideo: true,
                    resource: this.sourceVideo,
                    home: 'source-video',
                });
                moved.push(`source-video:${this.sourceVideo.id}`);
            }

            return { zones, moved };
        },

        referencePlan() {
            return sendableAttachments(this.referencePlacement().zones, this.referenceLimits());
        },

        /** What moved to a zone it was not loaded in and will be sent, one sentence per zone and kind (#440). */
        referenceMovedNotices() {
            const { moved } = this.referencePlacement();
            const plan = this.referencePlan();
            const notices = [];

            for (const slot of this.referenceSlots()) {
                const items = (plan[slot.key]?.sent || []).filter(item => moved.includes(item.key));

                for (const kind of ['video', 'image']) {
                    const count = items.filter(item => referenceMediaKind(item, slot.key) === kind).length;
                    if (!count) {
                        continue;
                    }

                    const replace = { ':n': count, ':zone': slot.label };
                    notices.push(kind === 'video'
                        ? n__(':n video is used in “:zone”.', ':n videos are used in “:zone”.', count, replace)
                        : n__(':n image is used in “:zone”.', ':n images are used in “:zone”.', count, replace));
                }
            }

            return notices;
        },

        /**
         * The uploads that leave, per input, and the count of key frames: what the price reads, as
         * CostCalculator::referenceExtra reads the request (#440). The video of the Library leaves by id,
         * which the server does not price as a reference upload either.
         */
        sentReferenceFiles() {
            const plan = this.referencePlan();
            const media = {};

            for (const [zone, { sent }] of Object.entries(plan)) {
                if (zone.startsWith('media:')) {
                    media[zone.slice('media:'.length)] = sent.filter(item => !item.isSourceVideo).map(item => item.file);
                }
            }

            return { media, frames: plan.frames?.sent.length || 0 };
        },

        /** Whether the video from the Library is sent: as the video to edit, or moved to a reference video. */
        sourceVideoSent() {
            return this.sourceVideoInUse()
                || Object.values(this.referencePlan()).some(zone => zone.sent.some(item => item.isSourceVideo));
        },

        /** A zone's items, the ones past the limit marked as held. */
        referenceZoneItems(plan, key) {
            const zone = plan[key] || { sent: [], held: [] };

            return [
                ...zone.sent,
                ...zone.held.map(item => ({ ...item, held: true })),
            ];
        },

        /**
         * The references zone, normalised for snippets/studio-options-fields.twig
         * and composer-attachments.twig.
         *
         * Frames come first, then every non-mask media input, so the zone shows
         * everything the model will look at with a thumbnail and a counter.
         *
         * Uploaded and library frames share one ordered `frameItems` list.
         * `frame_library_item_positions[]` carries that exact order to VideoApi;
         * the library-first assembly is kept only as a fallback for older
         * clients that do not send positions.
         */
        referenceSlots() {
            const config = this.activeModelConfig() || {};
            const slots = [];
            const framesConfig = config.frames;
            const plan = this.referencePlan();

            if (framesConfig) {
                const limit = framesConfig.limit || 1;
                const items = this.referenceZoneItems(plan, 'frames');

                // Ce que chaque frame est, déclaré par la carte : « Image de
                // départ », « Image de fin ». L'ordre décidait déjà du départ et
                // de la fin, mais rien ne le disait.
                const positions = Array.isArray(framesConfig.labels) ? framesConfig.labels : [];

                items.forEach((item, index) => {
                    item.positionLabel = positions[index]?.short || null;
                    item.positionTitle = positions[index]?.label || null;
                });

                slots.push({
                    key: 'frames',
                    ...this.referenceMeta({
                        key: 'frames',
                        label: framesConfig.label || __('Keyframes'),
                        short_label: framesConfig.short_label || null,
                    }),
                    limit,
                    accept: (framesConfig.mime || ['image/jpeg', 'image/png', 'image/webp']).join(','),
                    multiple: limit > 1,
                    required: !!framesConfig.required,
                    canAdd: items.length < limit,
                    // Provider-agnostic: VideoApi turns the library item into a
                    // real upload whoever the provider is.
                    supportsLibrary: items.length < limit,
                    // Order decides start vs end frame, and indexes the @image
                    // placeholders a prompt can address. Only worth a control
                    // where more than one frame fits.
                    orderable: limit > 1,
                    // The frames loaded here, first in the zone: the arrows reorder them only.
                    // A file moved in from another zone stays in its own order (#440).
                    ownCount: items.filter(item => !item.home).length,
                    referenceTag: framesConfig.reference_tag || null,
                    // La tuile d'ajout annonce la frame qu'elle attend : on
                    // ajoute « une image de fin », pas « une image » de plus.
                    nextLabel: positions[items.length]?.short || null,
                    nextTitle: positions[items.length]?.label || null,
                    positions,
                    heldCount: items.filter(item => item.held).length,
                    items,
                });
            }

            for (const input of this.activeMediaInputs()) {
                const limit = input.limit || 1;
                const items = this.referenceZoneItems(plan, `media:${input.key}`);

                slots.push({
                    key: `media:${input.key}`,
                    ...this.referenceMeta(input),
                    inputKey: input.key,
                    limit,
                    accept: this.mediaAccept(input),
                    multiple: limit > 1,
                    required: !!input.required,
                    canAdd: items.length + (this.sourceVideoMatchesInput(input) ? 1 : 0) < limit,
                    // The video an edit or an upscale works on can come from the
                    // Library: it leaves by id as the source video (27/10). Other
                    // media leave as media_<key>[], with no id-based route.
                    supportsLibrary: this.takesLibraryVideo(input) && !this.sourceVideo && items.length < limit,
                    orderable: false,
                    referenceTag: this.mediaTagNames().includes(String(input.reference_tag || '').toLowerCase())
                        ? input.reference_tag
                        : null,
                    heldCount: items.filter(item => item.held).length,
                    items,
                });
            }

            return slots;
        },

        /** The frames slot, for the views that still address frames directly. */
        framesSlot() {
            return this.referenceSlots().find(slot => slot.key === 'frames') || null;
        },

        /**
         * Files dropped on the references zone.
         *
         * Routed to the first slot that still has room and accepts the type, so
         * dragging an image straight from the desktop lands where it belongs
         * instead of opening a dialog first.
         */
        dropOnReferences($event) {
            const files = Array.from($event.dataTransfer?.files || []);
            if (!files.length) {
                return;
            }

            for (const slot of this.referenceSlots()) {
                if (!slot.canAdd) {
                    continue;
                }

                const accepted = files.filter(file => this.fileMatchesAccept(file, slot.accept));
                if (!accepted.length) {
                    continue;
                }

                this.attachReferenceFiles(slot, accepted);
                return;
            }

            toast.show(
                __('No reference slot can take this file with the selected model.'),
                'ti ti-alert-square-rounded'
            );
        },

        referenceTotal() {
            return this.referenceSlots().reduce((total, slot) => total + slot.items.length, 0);
        },

        referenceLimit() {
            return this.referenceSlots().reduce((total, slot) => total + slot.limit, 0);
        },

        addReferenceFiles(slot, $event) {
            const files = Array.from($event.target?.files || []);
            $event.target.value = null;

            this.attachReferenceFiles(slot, files);
        },

        attachReferenceFiles(slot, files) {
            if (!files.length) {
                return;
            }

            const remaining = Math.max(0, slot.limit - slot.items.length);
            const accepted = files.slice(0, remaining);

            if (!accepted.length) {
                toast.show(
                    (slot.limit > 1
                        ? __('This reference accepts up to :count files.')
                        : __('This reference accepts up to :count file.')).replace(':count', slot.limit),
                    'ti ti-alert-square-rounded'
                );
                return;
            }

            if (slot.key === 'frames') {
                this.frameItems = [
                    ...this.frameItems,
                    ...accepted.map(file => ({ source: 'file', file })),
                ];
                return;
            }

            const inputKey = slot.inputKey;
            this.media = {
                ...this.media,
                [inputKey]: [...(this.media[inputKey] || []), ...accepted],
            };
        },

        removeReferenceItem(slot, item) {
            if (item.isSourceVideo) {
                this.removeSourceVideo();
                return;
            }

            // A moved item is removed from the zone it was loaded in (#440).
            const home = item.home || slot.key;

            if (home === 'frames') {
                if (item.source === 'file') {
                    releaseReferencePreviewUrl(item.file);
                }

                this.frameItems = this.frameItems.filter(entry => (
                    item.source === 'library'
                        ? entry.resource?.id !== item.resource?.id
                        : entry.file !== item.file
                ));
                return;
            }

            releaseReferencePreviewUrl(item.file);

            const inputKey = home.slice('media:'.length);
            this.media = {
                ...this.media,
                [inputKey]: (this.media[inputKey] || []).filter(file => file !== item.file),
            };
        },

        /**
         * Move a frame one slot earlier or later.
         *
         * Operates on the single ordered list, so a library pick and an upload
         * can be interleaved freely; `submit()` then tells the API where each
         * library frame sits.
         */
        moveReferenceItem(slot, item, direction) {
            if (slot.key !== 'frames') {
                return;
            }

            const from = this.frameItems.findIndex(entry => (
                item.source === 'library'
                    ? entry.resource?.id === item.resource?.id
                    : entry.file === item.file
            ));

            const to = from + direction;
            if (from < 0 || to < 0 || to >= this.frameItems.length) {
                return;
            }

            const next = [...this.frameItems];
            [next[from], next[to]] = [next[to], next[from]];
            this.frameItems = next;
        },

        /** A video input fed by a Library video: the source of an edit, an upscale... */
        takesLibraryVideo(input) {
            const workflows = ['video.edit', 'video.upscale', 'video.lipsync', 'video.swap', 'video.sound-effects'];
            return this.isSourceVideoInput(input) && workflows.includes(this.workflow);
        },

        openReferenceLibrary(slot) {
            const kind = slot.key === 'frames' ? 'images' : 'videos';
            if (this.libraryPicker.kind !== kind) {
                this.libraryPicker.kind = kind;
                this.libraryPicker.items = [];
                this.libraryPicker.loaded = false;
            }

            this.libraryPicker.slotKey = slot.key;
            this.libraryPicker.label = slot.label;
            this.libraryPicker.multiple = slot.limit > 1;
            // VideoApi accepts at most sixteen library frames per request.
            this.libraryPicker.remaining = Math.min(
                MAX_LIBRARY_FRAMES,
                Math.max(0, slot.limit - slot.items.length)
            );
            this.libraryPicker.selected = [];

            window.modal.open('reference-library');

            if (!this.libraryPicker.loaded) {
                this.fetchReferenceLibrary();
            }
        },

        fetchReferenceLibrary(more = false) {
            if (this.libraryPicker.loading) {
                return;
            }

            const params = { limit: 24 };
            const items = this.libraryPicker.items;

            if (more && items.length > 0) {
                params.starting_after = items[items.length - 1].id;
            }

            this.libraryPicker.loading = true;

            api.get(`/library/${this.libraryPicker.kind || 'images'}`, params)
                .then(response => response.json())
                .then(list => {
                    const data = list.data || [];
                    const seen = new Set(this.libraryPicker.items.map(item => item.id));

                    for (const item of data) {
                        if (!item?.id || seen.has(item.id) || !isSuccess(item.state) || !item.output_file?.url) {
                            continue;
                        }

                        seen.add(item.id);
                        this.libraryPicker.items.push(item);
                    }

                    if (data.length < params.limit) {
                        this.libraryPicker.loaded = true;
                    }
                })
                .finally(() => {
                    this.libraryPicker.loading = false;
                });
        },

        isReferenceLibrarySelected(resource) {
            return this.libraryPicker.selected.some(item => item.id === resource.id);
        },

        toggleReferenceLibraryItem(resource) {
            if (this.isReferenceLibrarySelected(resource)) {
                this.libraryPicker.selected = this.libraryPicker.selected
                    .filter(item => item.id !== resource.id);
                return;
            }

            if (!this.libraryPicker.multiple) {
                this.libraryPicker.selected = [resource];
                return;
            }

            if (this.libraryPicker.selected.length >= this.libraryPicker.remaining) {
                toast.show(
                    (this.libraryPicker.remaining > 1
                        ? __('You can choose up to :count images.')
                        : __('You can choose up to :count image.')).replace(':count', this.libraryPicker.remaining),
                    'ti ti-alert-square-rounded'
                );
                return;
            }

            this.libraryPicker.selected = [...this.libraryPicker.selected, resource];
        },

        confirmReferenceLibrary() {
            const selected = this.libraryPicker.selected;
            if (selected.length === 0) {
                return;
            }

            if (this.libraryPicker.kind === 'videos') {
                this.sourceVideo = { ...this.createSourceVideo(selected[0]), origin: 'library' };
                this.libraryPicker.selected = [];
                window.modal.close();
                return;
            }

            const known = new Set(
                this.frameItems
                    .filter(entry => entry.source === 'library')
                    .map(entry => entry.resource.id)
            );
            const added = selected.filter(resource => !known.has(resource.id));

            this.frameItems = [
                ...this.frameItems,
                ...added.map(resource => ({ source: 'library', resource })),
            ];
            this.libraryPicker.selected = [];

            window.modal.close();
        },

        /**
         * Une image générée devient l'image de départ de la vidéo (exigence 13).
         *
         * Même contrat qu'un choix dans le sélecteur de bibliothèque : la frame
         * voyage par id, VideoApi vérifie les droits et lit le fichier stocké —
         * rien n'est téléchargé ni réimporté. Si le modèle courant n'accepte
         * aucune frame, on bascule vers le premier modèle accordé qui en accepte,
         * en le disant, plutôt que de perdre l'image en silence.
         *
         * La frame est posée au tick suivant, une fois la bascule de modèle
         * passée.
         */
        attachHandoffImage(id) {
            trackProductEvent(PRODUCT_EVENTS.RESULT_REUSED, 'animate', 'video');

            return api.get(`/library/images/${id}`)
                .then(response => response.json())
                .then(resource => {
                    if (!resource?.id || !resource.output_file?.url) {
                        throw new Error('Image indisponible');
                    }

                    let switched = null;
                    if (!this.activeFramesConfig()) {
                        const adapter = [...this.workflowAdapters(), ...this.adapters].find(candidate => (
                            candidate.model.granted
                            && this.activeModelConfig(candidate, this.findWorkflowForAdapter(candidate) || this.workflow)?.frames
                        ));

                        if (!adapter) {
                            toast.show(__('No video model in your plan accepts a start image.'), 'ti ti-lock');
                            return;
                        }

                        this.selectModel(adapter.model.key);
                        switched = this.adapterDisplayName(adapter);
                    }

                    this.$nextTick(() => {
                        this.frameItems = [
                            { source: 'library', resource },
                            ...this.frameItems.filter(entry => entry.resource?.id !== resource.id),
                        ].slice(0, this.activeFramesConfig()?.limit || 1);

                        toast.show(
                            switched
                                ? __(':model selected: it accepts a start image. “:title” is in place.', { ':model': switched, ':title': resource.title })
                                : __('“:title” is the video’s start image.', { ':title': resource.title }),
                            'ti ti-video-plus'
                        );
                        this.$refs?.prompt?.focus();
                    });
                })
                .catch(() => {
                    toast.show(__('This image can’t be found or is no longer accessible.'), 'ti ti-alert-square-rounded');
                });
        },

        /**
         * Drop every attachment, releasing the thumbnail URLs they pinned.
         *
         * A cached object URL keeps its blob alive until revoked, so emptying
         * the lists without this leaks one blob per file for the rest of the
         * page session. Library frames hold no blob — they are ids.
         */
        clearAttachments() {
            for (const file of this.frameFiles()) {
                releaseReferencePreviewUrl(file);
            }

            for (const files of Object.values(this.media)) {
                for (const file of files) {
                    releaseReferencePreviewUrl(file);
                }
            }

            this.frameItems = [];
            this.media = {};
            this.attachmentsExpanded = false;
        },

        canSubmit() {
            if (this.isProcessing) {
                return false;
            }

            // A locked template carries its own instructions.
            const requiresPrompt = this.activeModelConfig()?.prompt !== false && !this.isTemplateLocked();

            return (!requiresPrompt || !!this.prompt || !!this.params.multi_prompt)
                && !!this.adapter?.model?.granted
                && !this.hasMissingRequiredInputs()
                && this.referenceConflicts().length === 0
                && this.inputsMissing(this.inputCount()) === 0;
        },

        /**
         * The required inputs the model is still waiting for, by name.
         *
         * Named rather than counted, because this list is what tells the user
         * which reference is missing instead of leaving them with a disabled
         * button and no explanation.
         */
        missingRequiredInputs() {
            const config = this.activeModelConfig();
            const missing = [];

            if (config.frames?.required && this.inputCount() === 0) {
                missing.push(config.frames.label || 'Frames');
            }

            if (
                this.workflow === 'video.reference'
                && this.isWorkflowVariant()
                && !this.hasAnyReferenceInput()
            ) {
                missing.push(__('at least one reference'));
            }

            for (const input of (config.media_inputs || [])) {
                if (!input.required) {
                    continue;
                }

                if (
                    this.sourceVideoMatchesInput(input)
                    || this.sourceAudioMatchesInput(input)
                    || this.sentMediaCount(input) > 0
                ) {
                    continue;
                }

                missing.push(this.referenceMeta(input).label);
            }

            return missing;
        },

        hasMissingRequiredInputs() {
            return this.missingRequiredInputs().length > 0;
        },

        /**
         * What the references endpoint would refuse (09/11, MiniMax H3): more
         * files than it takes in all, or key frames next to references.
         * VideoService says the same if a request gets past this.
         */
        referenceConflicts() {
            const config = this.activeModelConfig() || {};
            const conflicts = [];
            const mediaCount = (config.media_inputs || []).reduce((total, input) => total
                + this.sentMediaCount(input)
                + (this.sourceVideoMatchesInput(input) ? 1 : 0)
                + (this.sourceAudioMatchesInput(input) ? 1 : 0), 0);

            if (config.media_inputs_limit && mediaCount > config.media_inputs_limit) {
                conflicts.push(__('Keep :count references at most', { ':count': config.media_inputs_limit }));
            }

            if (config.frames?.excludes_media_inputs && mediaCount > 0 && this.inputCount() > 0) {
                conflicts.push(__('Use key frames or references, not both'));
            }

            return conflicts;
        },

        /**
         * Why the generation cannot start yet, in the user's words.
         *
         * Same conditions `canSubmit()` applies — one source, so the button and
         * the explanation can never disagree.
         */
        submitBlockers() {
            const blockers = [];
            const config = this.activeModelConfig();

            if (config?.prompt !== false && !this.isTemplateLocked() && !this.prompt && !this.params.multi_prompt) {
                blockers.push(__('Write a prompt'));
            }

            for (const label of this.missingRequiredInputs()) {
                blockers.push(__('Add: :label', { ':label': label }));
            }

            blockers.push(...this.referenceConflicts());

            const templateHint = this.templateInputsHint(this.inputsMissing(this.inputCount()));
            if (templateHint) {
                blockers.push(templateHint);
            }

            return blockers;
        },

        /** Why the send button is not available yet: the first blocker (V5 tooltip). */
        submitHint() {
            return this.canSubmit() ? '' : (this.submitBlockers()[0] || '');
        },

        /** The composer placeholder: a locked template's, else the tag hint (V5). */
        promptPlaceholder() {
            if (this.isTemplateLocked()) {
                return this.allowsExtraPrompt()
                    ? __('Ready — add a note if you want to change something')
                    : __('Ready — this template has everything it needs');
            }

            const frames = this.activeFramesConfig();

            if (!frames?.reference_tag) {
                return __('Describe the video to create');
            }

            if (this.mediaTagNames().length) {
                const tags = this.tagNames().map(name => `@${name}1`).join(', ');

                return __('Use :tags to refer to the added files', { ':tags': tags });
            }

            if (frames.elements_also) {
                return __('Use @image1 or @element1 to reference the added images');
            }

            return frames.reference_tag === 'Element'
                ? __('Use @element1 to reference the added images')
                : __('Use @image1 to reference the added images');
        },

        hasAnyReferenceInput() {
            // What leaves with the request: a reference kept for another
            // model does not satisfy this one (recette 02/11).
            const sent = Object.values(this.referencePlan()).reduce((total, zone) => total + zone.sent.length, 0);
            if (sent > 0 || this.sourceVideoInUse() || this.sourceAudioInUse()) {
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

            // The send button and Enter already hold back what the references
            // endpoint refuses; any other caller of submit() gets the same hint.
            const conflicts = this.referenceConflicts();
            if (conflicts.length > 0) {
                toast.error(conflicts[0]);
                return;
            }

            // From the click on Generate, the only moment the browser accepts it.
            askNoticePermission();

            this.isProcessing = true;
            this.$nextTick(() => this.preview = null);

            let data = {
                ...this.params,
                // Le style choisi complète l'invite à l'envoi, sans toucher au texte saisi.
                prompt: this.cinemaPrompt(this.styledPrompt(this.prompt)),
                negative_prompt: this.negativePrompt,
                model: this.adapter.model.key || null,
                // The project chosen on the page (lot 2 of « Projets »).
                ...studioProjectField(Alpine.store('studioProject')),
            };

            // A source the model has no input for stays on screen, not in the request.
            if (this.sourceVideo?.id && this.sourceVideoInUse()) {
                data.source_video_id = this.sourceVideo.id;
                data.source_video_target = this.sourceVideoTarget();
            }

            if (this.sourceAudio?.id && this.sourceAudioInUse()) {
                data.source_audio_id = this.sourceAudio.id;
                data.source_audio_target = this.sourceAudioTarget();
            }

            if (this.selectedTemplate) {
                data.preset = this.selectedTemplate.id;

                if (this.selectedTemplate.is_locked) {
                    // A locked template's prompt, model and pinned params live
                    // on the server (PresetRequestComposer); ours would be
                    // discarded, so they are not sent.
                    delete data.model;
                    // Le texte libre accepté par le modèle emporte aussi les
                    // réglages cinéma ; sinon rien de l'utilisateur ne passe.
                    data.prompt = this.allowsExtraPrompt() ? (this.cinemaPrompt(this.prompt) || '') : '';

                    (this.selectedTemplate.pinned_params || [])
                        .forEach(key => delete data[key]);
                }
            }

            const framesConfig = this.activeFramesConfig();
            // Only what this model takes leaves; the rest stays for another
            // model (recette 02/11).
            const plan = this.referencePlan();
            const sentFrames = plan.frames?.sent || [];

            if (framesConfig?.mode && sentFrames.length > 0) {
                data.frame_type = framesConfig.mode;
            }

            let body = new FormData();
            for (let key in data) {
                if (data[key] === undefined || data[key] === null) {
                    continue;
                }

                body.append(key, this.serializeParamValue(data[key]));
            }

            // Library frames travel as ids — VideoApi reads the stored file and
            // hands the provider a real upload, so nothing is downloaded
            // client-side. Their positions say where they sit in the final list,
            // so the order shown in the references zone is the order generated.
            sentFrames.forEach((item) => {
                if (item.source !== 'library') {
                    return;
                }

                body.append('frame_library_item_ids[]', item.resource.id);
                body.append('frame_library_item_positions[]', item.position);
            });

            for (const item of sentFrames) {
                if (item.source === 'file') {
                    body.append('frames[]', item.file);
                }
            }

            for (const [zone, { sent }] of Object.entries(plan)) {
                if (!zone.startsWith('media:')) {
                    continue;
                }

                for (const item of sent) {
                    // The Library's video leaves by id, as the source video, aimed at this input (#440).
                    if (item.isSourceVideo) {
                        body.append('source_video_id', item.resource.id);
                        body.append('source_video_target', zone);
                        continue;
                    }

                    body.append(`media_${zone.slice('media:'.length)}[]`, item.file);
                }
            }

            if (!this.isTemplateLocked()) {
                this.rememberModel();
            }

            trackProductEvent(
                PRODUCT_EVENTS.GENERATION_STARTED,
                this.adapter?.model?.key || '',
                'video',
            );

            this.postBatch(`/ai/videos`, body)
                .then(([video, ...extras]) => {
                    // The page stays put and the box keeps its prompt and
                    // references, ready for another model or a tweak (27/10).
                    this.showBatch([video, ...extras]);
                    this.isProcessing = false;
                })
                .catch(error => {
                    trackProductEvent(PRODUCT_EVENTS.GENERATION_FAILED, 'unknown', 'video');

                    this.isProcessing = false;
                    this.preview = null;

                    // Hosted in another page, the address stays that page's.
                    if (templates.embedded) {
                        return;
                    }

                    let url = new URL(window.location.href);
                    url.pathname = '/app/video/';
                    window.history.pushState({}, '', url);
                });
        },

        select(video) {
            // An open tab covers the content column (V5).
            this.closeTab();

            this.preview = video;
            this.loadGenerationFeedback(video);

            let url = new URL(window.location.href);
            url.pathname = '/app/video/' + video.id;
            window.history.pushState({}, '', url);

            this.checkProgress();
        },

        /**
         * Follow the open generation until it settles (V5), and count its
         * outcome once, when it leaves the in-flight states.
         */
        checkProgress() {
            if (!isInFlight(this.preview?.state)) {
                return;
            }

            const id = this.preview.id;

            // Quietly, and stop on failure: after private mode is turned off
            // a private video answers 404.
            api.get(`/library/videos/${id}`, {}, { errorHandler: false })
                .then(response => response.json())
                .then(video => {
                    if (this.preview?.id !== id) {
                        return;
                    }

                    this.preview = video;

                    if (isInFlight(video.state)) {
                        setTimeout(() => this.checkProgress(), 5000);
                        return;
                    }

                    trackGenerationOutcome(video, 'video');
                    noticeGenerationEnd(video);
                })
                .catch(() => {});
        },

        remove(video) {
            this.isDeleting = true;

            api.delete(`/library/videos/${video.id}`)
                .then(() => {
                    this.preview = null;
                    this.form = true;

                    window.modal.close();

                    toast.show(__('Video deleted.'), 'ti ti-trash');
                    this.isDeleting = false;

                    let url = new URL(window.location.href);
                    url.pathname = '/app/video/';
                    window.history.pushState({}, '', url);

                    this.$store.recents?.remove(video.id);
                })
                .catch(error => this.isDeleting = false);
        },

        save(video) {
            api.post(`/library/videos/${video.id}`, {
                title: video.title,
            }).then((resp) => {
                this.$store.recents?.upsert(resp.data);
            });
        },

        /**
         * A remix puts back every picture the old generation was made from, but
         * the model now chosen may take fewer (Veo 3.1 Fast went from ten to
         * two). Keep the first ones and say how many were left out.
         */
        capRestoredFrames(files) {
            const limit = this.activeFramesConfig()?.limit || 1;

            if (files.length <= limit) {
                return files;
            }

            toast.show(
                __('This model takes :count image(s) at most: :left were left out.', {
                    ':count': limit,
                    ':left': files.length - limit,
                }),
                'ti ti-alert-square-rounded'
            );

            return files.slice(0, limit);
        },

        addFrame($event) {
            const files = Array.from($event.target.files);
            const frameConfig = this.activeFramesConfig();

            if (!frameConfig) {
                $event.target.value = null;
                return;
            }

            const limit = frameConfig.limit || 1;

            this.frameItems = [
                ...this.frameItems,
                ...files
                    .slice(0, Math.max(0, limit - this.frameCount()))
                    .map(file => ({ source: 'file', file })),
            ];

            $event.target.value = null;
            // No longer opens the options modal: the references zone shows the
            // thumbnails on the prompt bar, so the forced detour is gone.
        },

        serializeParamValue(value) {
            return typeof value === 'object' ? JSON.stringify(value) : value;
        },




        /** What leaves in this input, the files moved there from another zone included (#440). */
        sentMediaCount(input) {
            return this.referencePlan()[`media:${input.key}`]?.sent.length || 0;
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
            if (!this.sourceVideo || !input || !this.isSourceVideoInput(input) || !SOURCE_VIDEO_WORKFLOWS.includes(this.workflow)) {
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
            if (!this.sourceAudio || !input || !this.isSourceAudioInput(input) || this.workflow !== 'video.lipsync') {
                return false;
            }

            const key = input.key || input.field || 'audio';
            const target = this.sourceAudioTarget();

            return target === key || target === `media:${key}`;
        },

        /**
         * Whether the source video goes to this model. Another model keeps it
         * (recette 02/11): it is only left out of the request.
         */
        sourceVideoInUse() {
            return (this.activeModelConfig()?.media_inputs || [])
                .some(input => this.sourceVideoMatchesInput(input));
        },

        sourceAudioInUse() {
            return (this.activeModelConfig()?.media_inputs || [])
                .some(input => this.sourceAudioMatchesInput(input));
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
                title: video.title || video.params?.prompt || __('Source video'),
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
            if (!this.preview || !isSuccess(this.preview.state) || !this.preview.output_file?.url) {
                toast.show(__('This video isn’t ready to reuse yet.'), 'ti ti-alert-square-rounded');
                return null;
            }

            return this.createSourceVideo(this.preview);
        },

        isImageFile(file) {
            return file?.type?.startsWith('image/');
        },

        /** Revenir à la grille des créations sans toucher au formulaire. */
        actionNew() {
            this.prompt = null;
            this.negativePrompt = null;
            this.params = {};
            this.clearAttachments();
            this.sourceVideo = null;
            this.sourceAudio = null;

            this.promptExpanded = false;
            this.form = true;

            let url = new URL(window.location.href);
            url.pathname = '/app/video/';
            window.history.pushState({}, '', url);

            this.$nextTick(() => {
                this.$refs.prompt?.focus();
            });
        },

        /**
         * Restores the whole generation -- prompt, model, params, every file
         * it was made from and the video or voice it worked on -- so the user
         * can adjust and run it again (V5 Remix, recette 02/11).
         */
        actionRemix() {
            trackProductEvent(PRODUCT_EVENTS.RESULT_REUSED, 'revise', 'video');

            // La phrase « Cinematic: … » redevient des réglages : envoyée telle
            // quelle, elle partirait deux fois.
            this.prompt = this.cinemaRestoreFromPrompt(this.preview.params?.prompt || '') || null;
            this.negativePrompt = this.preview.params?.negative_prompt || null;

            // A remix is a new creation, not one more of the old batch.
            // The model now chosen may take fewer pictures than the old
            // generation sent (Veo 3.1 Fast, #433): keep the first ones.
            const restoring = this.restoreGeneration(this.preview).then(() => {
                this.frameItems = this.capRestoredFrames(this.frameItems);
            });

            const notice = reviseNotice(this.findAdapter(this.preview.model), this.preview.model, this.adapterDisplayName());
            if (notice) {
                toast.show(notice, 'ti ti-info-square-rounded');
            }
            this.form = true;

            if (!templates.embedded) {
                let url = new URL(window.location.href);
                url.pathname = '/app/video/';
                window.history.pushState({}, '', url);
            }

            this.$nextTick(() => {
                this.$refs.prompt?.focus();
            });

            return restoring;
        },

        // Whether the clamped prompt is actually hiding anything (V5).
        measurePrompt() {
            if (this.promptExpanded) {
                return;
            }

            const el = this.$refs.promptText;
            this.promptOverflows = !!el && el.scrollHeight > el.clientHeight + 1;
        },

        destroy() {
            window.removeEventListener('resize', this.onResize);
            clearTimeout(this.resizeTimer);
        },

        actionEdit() {
            const source = this.sourceVideoFromPreview();
            if (!source) {
                return;
            }

            // Kling first, as before; Seedance 2.5 (25/11) when the plan gives no Kling O1.
            const adapter = this.preferredWorkflowAdapter('video.edit', [
                'fal-ai/kling-video/o1/image-to-video',
                'fal-ai/kling-video/o1/standard/image-to-video',
                'bytedance/seedance-2.5',
            ]);

            if (!adapter) {
                toast.show(__('No video editing model is available in your plan.'), 'ti ti-lock');
                return;
            }

            this.workflow = 'video.edit';
            lastUsed.setLastUsed('video.edit', 'video.workflow');
            this.selectModel(adapter.model.key, { keepWorkflow: true });

            this.prompt = null;
            this.negativePrompt = null;
            this.clearAttachments();
            this.sourceVideo = source;
            this.sourceAudio = null;
            this.form = true;

            if (!templates.embedded) {
                let url = new URL(window.location.href);
                url.pathname = '/app/video/';
                window.history.pushState({}, '', url);
            }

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
                toast.show(__('No video enhancement model is available in your plan.'), 'ti ti-lock');
                return;
            }

            this.workflow = 'video.upscale';
            lastUsed.setLastUsed('video.upscale', 'video.workflow');
            this.selectModel(adapter.model.key, { keepWorkflow: true });

            this.prompt = null;
            this.negativePrompt = null;
            this.clearAttachments();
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
            trackProductEvent(PRODUCT_EVENTS.MODEL_SELECTED, adapter.model.key, 'video');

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
