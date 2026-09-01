'use strict';

import Alpine from 'alpinejs';
import api from './api';
import * as state from './state.js';
import { EventSourceParserStream } from 'eventsource-parser/stream';
import { pins } from '../base/pin';
import { __ } from '../base/translate';
import { lastUsed } from '../app/last-used';
import { toast } from '../base/toast';
import {
    appendReasoningToFormData,
    createIdempotencyKey,
    initialReasoningForModel,
    isTemporaryConversation as conversationIsTemporary,
    mergeById,
    mergeConversationState,
    normalizeFinishPayload,
    pageCursor,
    reasoningEffortIndex,
    reasoningEffortProgress,
    reasoningEffortValue,
    reasoningEffortValues,
    recordedAudioFileSpec,
    selectMediaRecorderMimeType,
    upsertToolPart,
} from './chat-utils';

const EXTENSION_MIME_MAP = {
    '.pdf': 'application/pdf',
    '.json': 'application/json',
    '.doc': 'application/msword',
    '.docx': 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
    '.odt': 'application/vnd.oasis.opendocument.text',
    '.xml': 'application/xml',
    '.yml': 'application/x-yaml',
    '.yaml': 'application/x-yaml',
    '.csv': 'text/csv',
};

function getFileExtension(file) {
    const name = file.name || '';
    const parts = name.split('.');

    return parts.length > 1 ? parts.pop().toLowerCase() : '';
}

function isHeicFile(file) {
    const extension = getFileExtension(file);

    return ['heic', 'heif'].includes(extension)
        || file.type === 'image/heic'
        || file.type === 'image/heif';
}

function buildFileAccept(fileTypes) {
    const parts = [];

    if (fileTypes.some(type => type.startsWith('image/'))) {
        parts.push('image/*');
    }

    for (const type of fileTypes) {
        if (type.startsWith('image/')) {
            continue;
        }

        parts.push(type.startsWith('.') ? (EXTENSION_MIME_MAP[type] || type) : type);
    }

    return [...new Set(parts)].join(',');
}

function matchesMimeType(fileType, allowedType) {
    if (!allowedType) {
        return false;
    }

    return allowedType.endsWith('/*')
        ? fileType.startsWith(allowedType.slice(0, -1))
        : fileType === allowedType;
}

function isFileTypeAllowed(file, fileTypes) {
    if (!file || fileTypes.length === 0) {
        return false;
    }

    if (isHeicFile(file) && fileTypes.some(type => type.startsWith('image/'))) {
        return true;
    }

    const fileType = file.type || '';
    const extension = getFileExtension(file);

    for (const allowedType of fileTypes) {
        if (allowedType.startsWith('.')) {
            if (extension && `.${extension}` === allowedType.toLowerCase()) {
                return true;
            }

            continue;
        }

        if (fileType && matchesMimeType(fileType, allowedType)) {
            return true;
        }

        if (!fileType && allowedType.startsWith('image/')) {
            const imageMimeTypes = {
                jpeg: 'image/jpeg',
                jpg: 'image/jpeg',
                png: 'image/png',
                webp: 'image/webp',
                gif: 'image/gif',
            };

            if (imageMimeTypes[extension] === allowedType) {
                return true;
            }
        }
    }

    return false;
}

function needsImageNormalization(file) {
    return isHeicFile(file);
}

function normalizeImageFile(file) {
    return new Promise((resolve, reject) => {
        const image = new Image();
        const url = URL.createObjectURL(file);

        image.onload = () => {
            const canvas = document.createElement('canvas');
            canvas.width = image.naturalWidth;
            canvas.height = image.naturalHeight;
            canvas.getContext('2d').drawImage(image, 0, 0);
            URL.revokeObjectURL(url);

            canvas.toBlob((blob) => {
                if (!blob) {
                    reject(new Error('Failed to convert image'));
                    return;
                }

                const baseName = file.name.replace(/\.[^.]+$/, '') || 'image';
                resolve(new File(
                    [blob],
                    `${baseName}.jpg`,
                    { type: 'image/jpeg', lastModified: file.lastModified }
                ));
            }, 'image/jpeg', 0.92);
        };

        image.onerror = () => {
            URL.revokeObjectURL(url);
            reject(new Error('Failed to load image'));
        };

        image.src = url;
    });
}

function generateSummary(text) {
    text = text.trim();
    const match = text.match(/^(.+?[.!?])(?:\s|$)/s);
    if (match && match[1].length <= 100) {
        return match[1];
    }
    if (text.length <= 100) {
        return text;
    }
    let truncated = text.substring(0, 97);
    const lastSpace = truncated.lastIndexOf(' ');
    if (lastSpace > 80) {
        truncated = truncated.substring(0, lastSpace);
    }
    return truncated + '...';
}

function generateReasoningSummary(text) {
    text = String(text || '').trim();
    if (!text) return '';

    const emphasizedTitle = text.match(/^\s*(?:\*\*|__)(.+?)(?:\*\*|__)(?=\s|$)/s);
    if (emphasizedTitle) {
        return generateSummary(reasoningPlainText(emphasizedTitle[1]));
    }

    return generateSummary(reasoningPlainText(text));
}

function reasoningPlainText(markdown) {
    return String(markdown || '')
        .replace(/!\[([^\]]*)\]\([^)]*\)/g, '$1')
        .replace(/\[([^\]]+)\]\([^)]*\)/g, '$1')
        .replace(/^\s{0,3}(?:#{1,6}|>|[-+*]\s|\d+[.)]\s)\s*/gm, '')
        .replace(/```|\*\*|__|~~|`/g, '')
        .replace(/<[^>]*>/g, '')
        .replace(/\s+/g, ' ')
        .trim();
}

export function chat() {
    Alpine.data('chat', (
        model,
        services = [],
        assistant = null,
        conversation = null,
        types = [],
        toolLabels = {},
        toolProcessingLabels = {},
        thinkingLabel = 'Thinking...',
        processingLabel = 'Processing...',
        options = {},
        currentUser = null,
    ) => ({
        // services: services,
        adapters: [],
        adapter: null,
        modelCategoryFilter: 'all',
        modelPickerOpen: false,
        modelPickerCategory: 'standard',
        modelPickerQuery: '',
        modelCategoryDefinitions: [
            {
                key: 'instant',
                label: 'Instant',
                description: __('Rapide pour les questions simples.'),
            },
            {
                key: 'standard',
                label: 'Standard',
                description: __('Équilibre recommandé pour le quotidien.'),
            },
            {
                key: 'pro',
                label: 'Pro',
                description: __('Meilleure qualité pour documents et analyses.'),
            },
            {
                key: 'expert',
                label: 'Expert',
                description: __('Raisonnement fort pour demandes complexes.'),
            },
        ],

        conversation: null,
        assistant: assistant,
        workFolderId: null,

        history: [],
        historyLoaded: false,
        historyCursor: null,
        historyLoading: false,
        loadingConversationId: null,

        assistants: null,
        assistantsCursor: null,
        assistantsLoading: false,
        assistantsLoadFailed: false,

        tree: [],
        map: null,

        files: [],
        maxFiles: 10,
        prompt: null,
        isProcessing: false,
        activeRun: null,
        runCounter: 0,
        parent: null,
        quote: null,
        contentElement: null,
        isDeleting: false,
        isSavingConversation: false,
        query: '',
        workFolders: [],
        workFoldersLoaded: false,
        workFoldersLoading: false,
        workFolderQuery: '',
        workFolder: null,
        workFolderLoading: false,
        memorySaveDraft: null,
        workFolderOutputSaving: false,

        isTemporary: false,
        attachmentsExpanded: false,
        reasoning: false,

        options: null,
        generationControllers: [],
        isStoppingGeneration: false,

        recording: null,
        isRecording: false,
        mediaRecorder: null,
        recordingTime: '00:00',
        recordingTimer: null,
        audioChunks: [],
        visualizerBars: Array.from({ length: 3 }, (_, i) => ({
            id: i,
            active: false,
            height: 20 // default height
        })),
        audioContext: null,
        decodingAudioContext: null,
        mediaStream: null,
        audioSource: null,
        analyser: null,
        dataArray: null,
        animationFrame: null,
        previewUrls: new Map(),

        toolIcons: {
            'generate_image': 'ti-photo',
            'generate_document': 'ti-file-download',
            'generate_pdf': 'ti-file-type-pdf',
            'web_scrap': 'ti-world-www',
            'web_read': 'ti-world-www',
            'web_extract': 'ti-schema',
            'site_map': 'ti-sitemap',
            'site_crawl': 'ti-route',
            'web_monitor': 'ti-radar',
            'google_search': 'ti-brand-google',
            'youtube': 'ti-brand-youtube',
            'web_search': 'ti-world-search',
            'embedding_search': 'ti-file-search',
            'key_facts': 'ti-list-check',
            'get_memory': 'ti-brain',
            'save_memory': 'ti-brain',
            'chat_history': 'ti-history',
            'knowledge_base': 'ti-database-search',
            'work_folder_context': 'ti-folders',
            'editor_document_context': 'ti-file-text-spark',
        },

        toolLabels,
        toolProcessingLabels,
        thinkingLabel,
        processingLabel,
        currentUser,
        embedded: Boolean(options.embedded),
        preserveCurrentUrl: Boolean(options.preserveCurrentUrl),
        disableHistory: Boolean(options.disableHistory),
        conversationEndpoint: options.conversationEndpoint || '/ai/conversations',
        historyOpen: false,

        toolDisplayParam: {
            'google_search': 'query',
            'web_search': 'query',
            'web_extract': 'prompt',
            'embedding_search': 'query',
            'knowledge_base': 'query',
            'web_scrap': 'url',
            'web_read': 'url',
            'site_map': 'url',
            'site_crawl': 'url',
            'web_monitor': 'url',
            'youtube': 'id',
            'generate_image': 'prompt',
            'generate_pdf': 'title',
        },

        get hasActiveGeneration() {
            return Boolean(this.activeRun)
                || this.isProcessing
                || this.generationControllers.length > 0
                || (this.conversation?.messages || []).some(message => message.isProcessing);
        },

        getToolParamDetail(p) {
            if (p.name === 'generate_document') {
                const details = [];

                if (p.params?.title) {
                    details.push(String(p.params.title).trim());
                }

                if (p.params?.format) {
                    details.push(String(p.params.format).trim().toUpperCase());
                }

                return details.length > 0 ? details.join(' - ') : null;
            }

            const paramKey = this.toolDisplayParam[p.name];
            const val = paramKey && p.params?.[paramKey];
            return val != null ? String(val).trim() : null;
        },

        getToolLabel(p, isProcessing) {
            if (isProcessing && p.result === null) {
                return this.toolProcessingLabels[p.name] || p.name + '...';
            }
            return this.toolLabels[p.name] || p.name;
        },

        parseToolMarkup(text = '') {
            const calls = [];
            const pattern = /<tool\b([^>]*)>(?:[\s\S]*?<\/tool>)?/gi;
            let match;

            while ((match = pattern.exec(String(text || ''))) !== null) {
                const attrs = match[1] || '';
                const name = this.extractToolMarkupAttribute(attrs, 'name') || '';
                if (!name) continue;

                calls.push({
                    name,
                    params: this.extractToolMarkupParams(attrs),
                });
            }

            return calls;
        },

        stripToolMarkup(text = '') {
            return String(text || '')
                .replace(/<tool\b[^>]*>[\s\S]*?<\/tool>/gi, '')
                .replace(/<tool\b[^>]*>[\s\S]*$/gi, '')
                .replace(/<\/tool>/gi, '');
        },

        extractToolMarkupAttribute(attrs = '', name = '') {
            const escapedName = String(name).replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
            const doubleQuoted = new RegExp(`\\b${escapedName}="([^"]*)"`, 'i').exec(attrs);
            if (doubleQuoted) return doubleQuoted[1];

            const singleQuoted = new RegExp(`\\b${escapedName}='([^']*)'`, 'i').exec(attrs);
            if (singleQuoted) return singleQuoted[1];

            return null;
        },

        extractToolMarkupParams(attrs = '') {
            const singleQuoted = /\bparams='([\s\S]*)'\s*$/i.exec(attrs);
            const doubleQuoted = /\bparams="([\s\S]*)"\s*$/i.exec(attrs);
            const raw = singleQuoted?.[1] || doubleQuoted?.[1] || '';

            if (!raw.trim()) return {};

            try {
                const textarea = document.createElement('textarea');
                textarea.innerHTML = raw;
                const decoded = textarea.value;
                const parsed = JSON.parse(decoded);
                return parsed && typeof parsed === 'object' && !Array.isArray(parsed) ? parsed : {};
            } catch {
                return {};
            }
        },

        ensureToolPart(message, call, result = null) {
            if (!message || !call?.name || message.silent) {
                return null;
            }

            message.parts = message.parts || [];
            const id = call.id || `legacy-${call.name}-${message.parts.length}`;
            const payload = {
                id,
                name: call.name,
                params: call.params || {},
            };

            if (arguments.length >= 3) {
                payload.result = result;
            }

            return upsertToolPart(message.parts, payload).part;
        },

        getGroupSummary(g, isProcessing) {
            if (g.type === 'error') {
                const message = g.part?.message || '';
                return message || __('Error');
            }

            if (g.type === 'sources') {
                return `${__('Sources')} (${g.parts?.length || 0})`;
            }

            if (!g.parts || !g.parts.length) return this.processingLabel;

            if (isProcessing) {
                const last = g.parts[g.parts.length - 1];
                if (!last) return this.processingLabel;
                if (['thinking', 'reasoning'].includes(last.type)) {
                    return this.getReasoningSummary(last);
                }
                if (['tool', 'tool_call'].includes(last.type)) {
                    return this.getToolLabel(last, isProcessing);
                }
                return this.processingLabel;
            }

            const lastTool = [...g.parts].reverse().find(p => ['tool', 'tool_call'].includes(p.type));
            if (lastTool) return this.getToolLabel(lastTool, isProcessing);
            const lastThinking = [...g.parts].reverse().find(p => ['thinking', 'reasoning'].includes(p.type));
            if (lastThinking) return this.getReasoningSummary(lastThinking);
            return this.processingLabel;
        },

        getReasoningSummary(part) {
            const sections = part.sections || [];
            const lastSection = sections[sections.length - 1];
            if (lastSection?.title) return generateReasoningSummary(lastSection.title);

            const text = lastSection?.text || part.text || part.content || '';
            return text ? generateReasoningSummary(text) : this.thinkingLabel;
        },

        reasoningContent(part) {
            const sections = Array.isArray(part?.sections) ? part.sections : [];
            const content = sections
                .map(section => [section?.title, section?.text].filter(Boolean).join('\n\n'))
                .filter(Boolean)
                .join('\n\n');

            return content || part?.text || part?.content || '';
        },

        generationPhaseLabel(phase, fallback = null) {
            if (fallback && String(fallback).trim() !== '') {
                return fallback;
            }

            const labels = {
                accepted: __('Message envoyé.'),
                preparing: __('Préparation de la réponse...'),
                context: __('Lecture du contexte...'),
                model: __('Connexion au modèle...'),
                reasoning: this.thinkingLabel,
                tool: __('Consultation des outils...'),
                writing: __('Rédaction de la réponse...'),
                finalizing: __('Finalisation...'),
                failed: __('La réponse n’a pas pu être générée.'),
            };

            return labels[phase] || this.processingLabel;
        },

        createTemporaryId(type) {
            this.runCounter += 1;
            return `tmp-${type}-${Date.now()}-${this.runCounter}`;
        },

        createOptimisticConversation() {
            const conversation = this.normalizeConversation({
                id: this.createTemporaryId('conversation'),
                object: 'conversation',
                title: null,
                cost: 0,
                meta: {},
                messages: [],
                user: this.currentUser,
                temporary: true,
            });

            this.conversation = conversation;
            this.map = new Map();
            this.generateTree();

            return conversation;
        },

        ensureConversationForRun() {
            if (this.conversation) {
                if (!this.map) {
                    this.map = new Map();
                    (this.conversation.messages || []).forEach(message => {
                        this.map.set(message.id, message);
                    });
                }

                return this.conversation;
            }

            return this.createOptimisticConversation();
        },

        createOptimisticMessage({ role, content = '', parentId = null, quote = null }) {
            const text = String(content || '');

            return {
                object: 'message',
                id: this.createTemporaryId(role),
                role,
                content: text,
                parts: text ? [{ type: 'text', text }] : [],
                quote,
                cost: 0,
                created_at: new Date().toISOString(),
                parent_id: parentId,
                user: role === 'user' ? this.currentUser : null,
                assistant: role === 'assistant' ? this.assistant : null,
                files: [],
                speech: null,
                items: [],
                conversation: this.conversation?.id || null,
                isProcessing: role === 'assistant',
                temporary: true,
                status_label: role === 'assistant'
                    ? this.generationPhaseLabel('preparing')
                    : null,
            };
        },

        addOptimisticMessage(message) {
            const conversation = this.ensureConversationForRun();
            message.conversation = conversation.id;
            conversation.messages.push(message);
            this.map.set(message.id, message);
            return message;
        },

        startActiveRun({
            prompt = '',
            parentId = null,
            quote = null,
            addUser = true,
            restorePrompt = true,
        } = {}) {
            const conversation = this.ensureConversationForRun();
            const run = {
                id: this.createTemporaryId('run'),
                idempotencyKey: createIdempotencyKey(),
                originalPrompt: String(prompt || ''),
                restorePrompt,
                parentId,
                userTempId: null,
                assistantTempId: null,
                userAccepted: false,
                assistantAccepted: false,
                conversationId: conversation.id,
                phase: 'preparing',
            };

            let assistantParentId = parentId;
            if (addUser) {
                const userMessage = this.addOptimisticMessage(this.createOptimisticMessage({
                    role: 'user',
                    content: prompt,
                    parentId,
                    quote,
                }));
                run.userTempId = userMessage.id;
                assistantParentId = userMessage.id;
            }

            const assistantMessage = this.addOptimisticMessage(this.createOptimisticMessage({
                role: 'assistant',
                parentId: assistantParentId,
            }));
            run.assistantTempId = assistantMessage.id;

            this.activeRun = run;
            this.generateTree(assistantMessage.id);
            this.scrollToBottom();

            return run;
        },

        activeRunMessageIds() {
            if (!this.activeRun) {
                return [];
            }

            return [
                this.activeRun.userTempId,
                this.activeRun.assistantTempId,
            ].filter(Boolean);
        },

        activeRunAssistantMessage() {
            if (!this.activeRun?.assistantTempId && !this.activeRun?.assistantMessageId) {
                return null;
            }

            return this.findMessage(this.activeRun.assistantMessageId || this.activeRun.assistantTempId);
        },

        setActiveRunPhase(phase, label = null) {
            if (!this.activeRun) {
                return;
            }

            this.activeRun.phase = phase;
            const message = this.activeRunAssistantMessage();
            if (message) {
                message.status_label = this.generationPhaseLabel(phase, label);
                message.isProcessing = true;
                message.silent = false;
            }
        },

        applyGenerationPhase(chunk) {
            const phase = chunk?.data?.phase || null;
            if (!phase) {
                return;
            }

            const label = chunk.data.label || null;
            const messageId = chunk.attributes?.message_id || null;
            const message = messageId ? this.findMessage(messageId) : null;

            if (message?.role === 'assistant') {
                message.status_label = this.generationPhaseLabel(phase, label);
                message.isProcessing = true;
                message.silent = false;
            }

            if (this.activeRun) {
                if (phase === 'accepted') {
                    this.activeRun.userAccepted = true;
                    return;
                }

                this.setActiveRunPhase(phase, label);
            }
        },

        markActiveRunWriting(message = null) {
            const target = message || this.activeRunAssistantMessage();
            if (!target) {
                return;
            }

            target.status_label = null;
            target.isProcessing = true;
            target.silent = false;
        },

        stopActiveRun({ failed = false, restorePrompt = false } = {}) {
            const run = this.activeRun;
            if (!run) {
                return;
            }

            const assistantMessage = this.activeRunAssistantMessage();
            if (assistantMessage) {
                assistantMessage.isProcessing = false;
                assistantMessage.call = null;
                assistantMessage.silent = false;

                if (failed && !assistantMessage.content && (!assistantMessage.parts || assistantMessage.parts.length === 0)) {
                    assistantMessage.status_label = this.generationPhaseLabel('failed');
                    assistantMessage.generation_failed = true;
                } else if (!failed) {
                    assistantMessage.status_label = null;
                }
            }

            if (
                restorePrompt
                && run.restorePrompt
                && !run.userAccepted
                && !run.assistantAccepted
                && run.originalPrompt
            ) {
                this.prompt = run.originalPrompt;
            }

            this.activeRun = null;
        },

        normalizeConversation(conversation) {
            if (!conversation) {
                return conversation;
            }

            const messagesLoaded = Array.isArray(conversation.messages);
            conversation.messages = conversation.messages || [];
            conversation.messages_loaded = conversation.messages_loaded ?? messagesLoaded;
            conversation.is_temporary = Boolean(
                conversation.is_temporary || conversation.temporary
            );
            conversation.temporary = conversation.is_temporary;
            conversation.is_pinned = Boolean(conversation.is_pinned);
            conversation.pinned_at = conversation.pinned_at || null;

            return conversation;
        },

        async openConversation(conversation) {
            if (!conversation?.id || this.hasActiveGeneration || this.loadingConversationId) {
                return;
            }

            if (conversation.messages_loaded) {
                this.select(conversation);
                return;
            }

            this.loadingConversationId = conversation.id;
            try {
                const response = await api.get(
                    `/library/conversations/${conversation.id}`,
                    {},
                    { errorHandler: false, cache: 'no-store' }
                );
                const loaded = this.normalizeConversation({
                    ...response.data,
                    messages_loaded: true,
                });
                this.applyConversationUpdate(loaded);
                this.select(loaded);
            } catch (error) {
                console.error('Unable to load conversation.', error);
                toast.error(__('Impossible de charger cette conversation.'));
            } finally {
                this.loadingConversationId = null;
            }
        },

        isTemporaryConversation(conversation) {
            return conversationIsTemporary(conversation);
        },

        mergeConversation(target, source) {
            if (!target || !source) {
                return;
            }

            mergeConversationState(
                target,
                this.normalizeConversation({ ...source })
            );
        },

        compareConversations(a, b) {
            const pinnedDelta = Number(Boolean(b?.is_pinned)) - Number(Boolean(a?.is_pinned));
            if (pinnedDelta !== 0) {
                return pinnedDelta;
            }

            const pinnedAtDelta = (b?.pinned_at || 0) - (a?.pinned_at || 0);
            if (pinnedAtDelta !== 0) {
                return pinnedAtDelta;
            }

            const activityDelta = (b?.updated_at || b?.created_at || 0) - (a?.updated_at || a?.created_at || 0);
            if (activityDelta !== 0) {
                return activityDelta;
            }

            return String(b?.id || '').localeCompare(String(a?.id || ''));
        },

        sortHistory() {
            if (!this.history) {
                return;
            }

            this.history.sort((a, b) => this.compareConversations(a, b));
        },

        applyConversationUpdate(source) {
            const incoming = this.normalizeConversation({ ...source });
            if (!this.history) {
                this.history = [];
            }

            let historyConversation = this.history.find(item => item.id === incoming.id);
            if (historyConversation) {
                this.mergeConversation(historyConversation, incoming);
            } else {
                historyConversation = incoming;
                this.history.unshift(historyConversation);
            }

            if (
                this.conversation
                && this.conversation.id === incoming.id
                && this.conversation !== historyConversation
            ) {
                this.mergeConversation(this.conversation, incoming);
            }

            this.sortHistory();

            return historyConversation;
        },

        get pinnedHistory() {
            return (this.history || []).filter(conversation => conversation.is_pinned);
        },

        get recentHistory() {
            return (this.history || []).filter(conversation => !conversation.is_pinned);
        },

        showScrollButton: false,
        scrollThreshold: 100,

        init() {
            // Prepare audio context early when the browser supports it.
            this.ensureAudioContext();

            services.forEach(service => {
                service.models.forEach(model => {
                    let adapter = this.buildAdapter(service, model);
                    this.adapters.push(adapter)
                });
            });

            this.sortAdapters();

            this.contentElement = this.$refs.messages || document.getElementById('content');
            this._onContentScroll = () => this.updateScrollButton();
            this.contentElement?.addEventListener('scroll', this._onContentScroll, { passive: true });
            this.selectModel(this.findModel());

            if (conversation) {
                this.select(conversation);
                setTimeout(() => this.scrollToBottom(), 500);
            }

            if (!this.disableHistory) {
                this.fetchHistory();
            }
            this.getAssistants();
            this.$watch('workFolderQuery', () => this.fetchWorkFolders(true));

            if (this.embedded) {
                this._onEditorAskChat = event => this.receiveEditorPrompt(event.detail || {});
                window.addEventListener('editor-ask-chat', this._onEditorAskChat);
            }

            this._onDocumentMouseDown = (e) => {
                if (!this.$refs.quote) return;
                if (this.$refs.quote.contains(e.target)) return;
                this.$refs.quote.classList.add('hidden');
                this.$refs.quote.classList.remove('flex');
            };
            document.addEventListener('mousedown', this._onDocumentMouseDown);

            this._onDocumentMouseUp = (e) => {
                if (!this.$refs.quote) return;
                if (this.$refs.quote.contains(e.target)) return;
                setTimeout(() => this.handleTextSelection(), 0);
            };
            document.addEventListener('mouseup', this._onDocumentMouseUp);

            // Parse query parameters and find the parameter 'q'
            let url = new URL(window.location.href);
            let query = url.searchParams.get('q');
            let workFolderId = url.searchParams.get('work_folder_id');

            if (workFolderId) {
                this.workFolderId = workFolderId;
                this.resolveWorkFolderSelection(workFolderId);
            }

            if (query) {
                this.prompt = query;
                this.submit();
            }
        },

        destroy() {
            this.generationControllers.forEach(controller => controller.abort());
            this.generationControllers = [];
            this.contentElement?.removeEventListener('scroll', this._onContentScroll);
            if (this._onEditorAskChat) {
                window.removeEventListener('editor-ask-chat', this._onEditorAskChat);
            }
            document.removeEventListener('mousedown', this._onDocumentMouseDown);
            document.removeEventListener('mouseup', this._onDocumentMouseUp);
            this.stopRecording({ discard: true });
            this.cleanupAudioResources(true);
            if (this.decodingAudioContext) {
                this.decodingAudioContext.close().catch(() => {});
                this.decodingAudioContext = null;
            }
            for (const url of this.previewUrls.values()) {
                URL.revokeObjectURL(url);
            }
            this.previewUrls.clear();
        },

        previewUrl(file) {
            if (!file) {
                return '';
            }

            if (!this.previewUrls.has(file)) {
                this.previewUrls.set(file, URL.createObjectURL(file));
            }

            return this.previewUrls.get(file);
        },

        revokePreview(file) {
            const url = this.previewUrls.get(file);
            if (url) {
                URL.revokeObjectURL(url);
                this.previewUrls.delete(file);
            }
        },

        receiveEditorPrompt(detail = {}) {
            const prompt = String(detail.prompt || '').trim();

            if (!prompt) {
                return;
            }

            this.prompt = prompt;

            if (detail.quote) {
                this.quote = String(detail.quote || '').trim();
            }

            this.$nextTick(() => {
                this.$refs.prompt?.focus?.();
            });
        },

        get selectedWorkFolderId() {
            return this.workFolder?.id || this.workFolderId || this.conversation?.meta?.work_folder_id || null;
        },

        hasTaskDocumentContext() {
            return this.embedded
                && typeof this.conversation?.meta?.work_folder_task_id === 'string'
                && this.conversation.meta.work_folder_task_id.trim() !== '';
        },

        assistantInsertLabel() {
            return this.hasTaskDocumentContext()
                ? __('Ajouter au document de tâche')
                : __('Insert below');
        },

        assistantReplaceLabel() {
            return this.hasTaskDocumentContext()
                ? __('Remplacer dans le document de tâche')
                : __('Replace selection');
        },

        resolveWorkFolderSelection(folderId) {
            if (!folderId) {
                this.workFolder = null;
                this.workFolderId = null;
                return;
            }

            this.workFolderId = folderId;

            if (this.workFolder?.id === folderId && this.workFolder?.name) {
                return;
            }

            if (this.workFolderLoading && this.workFolder?.id === folderId) {
                return;
            }

            this.workFolder = {
                ...(this.workFolder || {}),
                id: folderId,
                name: this.workFolder?.id === folderId ? this.workFolder?.name : '',
                href: `/app/work-folders/${folderId}`,
            };
            this.workFolderLoading = true;
            api.get(`/work-folders/${folderId}`, {}, { errorHandler: false })
                .then((response) => {
                    this.workFolder = response.data;
                    this.workFolderId = response.data?.id || folderId;
                })
                .catch(() => {
                    this.workFolder = {
                        id: folderId,
                        name: __('Work folder'),
                        href: `/app/work-folders/${folderId}`,
                    };
                })
                .finally(() => {
                    this.workFolderLoading = false;
                });
        },

        workFolderDisplayName() {
            if (this.workFolder?.name) {
                return this.workFolder.name;
            }

            if (this.workFolderLoading) {
                return __('Chargement du dossier...');
            }

            if (this.selectedWorkFolderId) {
                return __('Dossier sélectionné');
            }

            return __('Aucun dossier');
        },

        workFolderDisplayLabel() {
            if (!this.selectedWorkFolderId) {
                return __('Aucun dossier');
            }

            if (this.workFolderLoading && !this.workFolder?.name) {
                return __('Contexte en cours de chargement');
            }

            return this.workFolderContextLabel(this.workFolder);
        },

        workFolderDisplayDescription() {
            if (!this.selectedWorkFolderId) {
                return __('Conversation sans contexte de dossier.');
            }

            return this.workFolderContextDescription(this.workFolder);
        },

        fetchWorkFolders(force = false) {
            if (this.workFoldersLoading || (this.workFoldersLoaded && !force && !this.workFolderQuery)) {
                return;
            }

            this.workFoldersLoading = true;

            const params = {
                limit: 100,
                status: 'active',
                sort: 'created_at:desc',
            };

            if (this.workFolderQuery && this.workFolderQuery.trim() !== '') {
                params.query = this.workFolderQuery.trim();
            }

            api.get('/work-folders', params)
                .then((response) => {
                    this.workFolders = response.data.data || [];
                    this.workFoldersLoaded = true;

                    if (this.selectedWorkFolderId) {
                        const selected = this.workFolders.find(folder => folder.id === this.selectedWorkFolderId);
                        if (selected) {
                            this.workFolder = selected;
                            this.workFolderId = selected.id;
                        }
                    }
                })
                .finally(() => {
                    this.workFoldersLoading = false;
                });
        },

        openWorkFolderPicker() {
            this.fetchWorkFolders();
            window.modal.open('work-folder-context');
        },

        chooseWorkFolder(folder) {
            this.workFolder = folder;
            this.workFolderId = folder.id;

            if (this.conversation) {
                this.conversation.meta = {
                    ...(this.conversation.meta || {}),
                    work_folder_id: folder.id,
                };
                this.save(this.conversation);
            }

            window.modal.close();
        },

        clearWorkFolder() {
            this.workFolder = null;
            this.workFolderId = null;

            if (this.conversation) {
                this.conversation.meta = {
                    ...(this.conversation.meta || {}),
                    work_folder_id: '',
                };
                this.save(this.conversation);
            }

            window.modal.close();
        },

        workFolderContextLabel(folder = null) {
            if (!folder) {
                return __('Dossier');
            }

            return folder.type_label || (folder.type === 'client' ? __('Dossier client') : __('Dossier projet'));
        },

        workFolderContextDescription(folder = null) {
            if (!folder) {
                return '';
            }

            if (folder.parent?.name) {
                return folder.parent.name;
            }

            return folder.summary || folder.client_profile?.industry || '';
        },

        openMemorySaveModal(message) {
            const folderId = this.selectedWorkFolderId;
            const body = this.messagePlainText(message).trim();

            if (!folderId) {
                toast.error(__('Sélectionnez d’abord un dossier de travail.'));
                this.openWorkFolderPicker();
                return;
            }

            if (!body) {
                toast.error(__('Aucune production IA à enregistrer.'));
                return;
            }

            const currentUrl = new URL(window.location.href);
            const action = currentUrl.searchParams.get('action') || null;
            const sourceContext = currentUrl.searchParams.get('source') || null;
            const model = message?.model || this.adapter?.model?.key || null;
            const assistantId = this.assistant?.id || this.options?.assistant?.id || null;

            this.memorySaveDraft = {
                message,
                type: 'note',
                title: this.memoryOutputTitle(message, body, action),
                body,
                isSaving: false,
                target: 'work_folder',
                metadata: {
                    record_kind: 'work_folder_artifact',
                    artifact_type: this.memoryArtifactType(action, body),
                    context_role: 'work_folder_memory',
                    indexable: true,
                    source: 'ai_generation',
                    tool: this.embedded ? 'editor' : 'chat',
                    source_context: sourceContext,
                    action,
                    action_label: action ? this.memoryActionLabel(action) : null,
                    work_folder_id: folderId,
                    conversation_id: this.conversation?.id || null,
                    message_id: message?.id || null,
                    model,
                    assistant_id: assistantId,
                    saved_from_path: currentUrl.pathname,
                },
            };

            window.modal.open('save-memory-output');
        },

        memorySaveModalTitle() {
            return __('Enregistrer dans la mémoire du dossier');
        },

        memoryArtifactType(action = null, body = '') {
            if (action) {
                return action;
            }

            const text = String(body || '').toLowerCase();

            if (
                text.includes('recherche')
                || text.includes('research')
                || text.includes('benchmark')
                || text.includes('analyse')
            ) {
                return 'research';
            }

            return 'knowledge';
        },

        memoryOutputTitle(message, body, action = null) {
            const actionLabel = action ? this.memoryActionLabel(action) : null;

            if (actionLabel) {
                return actionLabel;
            }

            if (this.conversation?.title && this.conversation.title !== 'Untitled') {
                return this.conversation.title.substring(0, 255);
            }

            const firstLine = body
                .split(/\n+/)
                .map(line => line.trim())
                .find(Boolean);

            return generateSummary(firstLine || body).substring(0, 255);
        },

        workFolderOutputTitle(message, body) {
            if (this.conversation?.title && this.conversation.title !== 'Untitled') {
                return this.conversation.title.substring(0, 255);
            }

            const firstLine = body
                .split(/\n+/)
                .map(line => line.trim())
                .find(Boolean);

            return generateSummary(firstLine || body).substring(0, 255);
        },

        memoryActionLabel(action) {
            return {
                follow_up: __('Suivi client'),
                meeting_brief: __('Note de réunion'),
                relationship_summary: __('Synthèse de relation'),
                action_plan: __('Plan d’action'),
            }[action] || __('Production IA');
        },

        memorySaveTypeLabel(type) {
            return {
                follow_up: __('Suivi'),
                meeting_brief: __('Note de réunion'),
                relationship_summary: __('Synthèse de relation'),
                action_plan: __('Plan d’action'),
                research: __('Recherche'),
                knowledge: __('Connaissance dossier'),
            }[type] || __('Connaissance dossier');
        },

        saveMemoryOutput() {
            if (!this.memorySaveDraft || this.memorySaveDraft.isSaving) {
                return;
            }

            const folderId = this.selectedWorkFolderId;
            const title = String(this.memorySaveDraft.title || '').trim();
            const body = String(this.memorySaveDraft.body || '').trim();

            if (!folderId) {
                toast.error(__('Sélectionnez d’abord un dossier de travail.'));
                return;
            }

            if (!title || !body) {
                toast.error(__('Le titre et le contenu sont obligatoires.'));
                return;
            }

            this.memorySaveDraft.isSaving = true;

            const payload = {
                type: 'artifact',
                title: title.substring(0, 255),
                body,
                is_done: true,
                metadata: this.memorySaveDraft.metadata || {},
            };

            const endpoint = `/work-folders/${folderId}/items`;

            api.post(endpoint, payload)
                .then((response) => {
                    if (this.memorySaveDraft?.message && response.data?.id) {
                        this.memorySaveDraft.message.work_folder_saved_item_id = response.data.id;
                        this.memorySaveDraft.message.work_folder_saved_at = Date.now();
                    }

                    window.dispatchEvent(new CustomEvent('work-folder-item-saved', {
                        detail: {
                            folder_id: folderId,
                            item: response.data || null,
                            conversation_id: this.conversation?.id || null,
                            message_id: this.memorySaveDraft?.message?.id || null,
                        },
                    }));

                    toast.success(__('La production a été enregistrée dans la mémoire du dossier.'));
                    window.modal.close();
                })
                .finally(() => {
                    if (this.memorySaveDraft) {
                        this.memorySaveDraft.isSaving = false;
                    }
                });
        },

        saveWorkFolderOutput(message) {
            const folderId = this.selectedWorkFolderId;
            const body = this.messagePlainText(message).trim();

            if (!folderId) {
                toast.error(__('Sélectionnez d’abord un dossier de travail.'));
                return;
            }

            if (!body) {
                toast.error(__('Aucune production IA à enregistrer.'));
                return;
            }

            if (message.work_folder_saving || this.workFolderOutputSaving) {
                return;
            }

            message.work_folder_saving = true;
            this.workFolderOutputSaving = true;

            const currentUrl = new URL(window.location.href);
            const payload = {
                type: 'artifact',
                title: this.workFolderOutputTitle(message, body),
                body,
                is_done: true,
            };

            api.post(`/work-folders/${folderId}/items`, payload)
                .then((response) => {
                    if (response.data?.id) {
                        message.work_folder_saved_item_id = response.data.id;
                        message.work_folder_saved_at = Date.now();
                    }

                    window.dispatchEvent(new CustomEvent('work-folder-item-saved', {
                        detail: {
                            folder_id: folderId,
                            item: response.data || null,
                            conversation_id: this.conversation?.id || null,
                            message_id: message?.id || null,
                            saved_from_path: currentUrl.pathname,
                        },
                    }));

                    toast.success(__('La production a été enregistrée dans la mémoire du dossier.'));
                })
                .finally(() => {
                    message.work_folder_saving = false;
                    this.workFolderOutputSaving = false;
                });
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

            // Check for saved model 
            let namespace = 'chat.model';
            if (this.assistant) {
                namespace += '.' + this.assistant.id;
            }
            const savedModel = lastUsed.getLastUsed(namespace);
            if (savedModel) {
                let adapter = this.findAdapter(savedModel);
                if (adapter) {
                    return adapter.model.key;
                }
            }

            const preferredModel = this.assistant?.model || model;
            if (preferredModel) {
                const adapter = this.findAdapter(preferredModel);
                if (adapter) {
                    return adapter.model.key;
                }
            }

            const grantedAdapter = this.adapters.find(adapter => adapter.model.granted);
            if (grantedAdapter) {
                return grantedAdapter.model.key;
            }

            return this.adapters[0]?.model?.key || preferredModel;
        },

        normalizeModelCategory(category) {
            category = String(category || '').trim().toLowerCase();
            return this.modelCategoryDefinitions.some(item => item.key === category)
                ? category
                : 'standard';
        },

        modelCategoryDefinition(category = null) {
            const key = this.normalizeModelCategory(category);
            return this.modelCategoryDefinitions.find(item => item.key === key)
                || this.modelCategoryDefinitions.find(item => item.key === 'standard')
                || this.modelCategoryDefinitions[0];
        },

        adapterCategory(adapter = null) {
            return this.modelCategoryDefinition(adapter?.model?.chat_category || adapter?.chat_category);
        },

        modelCategoryLabel(adapter = this.adapter) {
            return this.adapterCategory(adapter)?.label || adapter?.model?.name || '';
        },

        modelCategoryDescription(adapter = this.adapter) {
            return this.adapterCategory(adapter)?.description || adapter?.model?.description || '';
        },

        toggleModelPicker() {
            if (this.modelPickerOpen) {
                this.closeModelPicker();
                return;
            }

            this.modelPickerCategory = this.adapterCategory(this.adapter).key;
            this.modelPickerQuery = '';
            this.modelPickerOpen = true;
        },

        closeModelPicker() {
            this.modelPickerOpen = false;
            this.modelPickerQuery = '';
        },

        focusModelCategory(categoryKey) {
            this.modelPickerCategory = this.modelCategoryDefinition(categoryKey).key;
        },

        modelCategoryAdapters(categoryKey = null) {
            const category = this.modelCategoryDefinition(categoryKey || this.modelPickerCategory);

            return this.adapters.filter(adapter =>
                this.adapterCategory(adapter).key === category.key
            );
        },

        modelPickerAdapters(categoryKey = null) {
            const query = this.modelPickerQuery.trim();

            return this.modelCategoryAdapters(categoryKey).filter(adapter =>
                this.search(query, adapter, 'adapter')
            );
        },

        selectModelCategory(categoryKey) {
            const category = this.modelCategoryDefinition(categoryKey);
            this.modelPickerCategory = category.key;

            const adapters = this.modelCategoryAdapters(category.key)
                .filter(adapter => adapter.model.granted);

            if (adapters.length === 0) {
                return;
            }

            const selected = adapters.find(adapter => adapter.model.key === this.adapter?.model?.key)
                || adapters.find(adapter => adapter.pinned)
                || adapters[0];

            this.selectModel(selected.model.key);
            this.closeModelPicker();
        },

        modelCategoryActiveModel(categoryKey) {
            const category = this.modelCategoryDefinition(categoryKey);
            const adapters = this.modelCategoryAdapters(category.key);

            return adapters.find(adapter => adapter.model.key === this.adapter?.model?.key)
                || adapters.find(adapter => adapter.model.granted)
                || adapters[0]
                || null;
        },

        chooseAdapterFromModelPicker(adapter) {
            if (!adapter?.model?.granted) {
                window.location.href = '/app/billing';
                return;
            }

            this.selectModel(adapter.model.key);
            this.closeModelPicker();
        },

        chooseOptionsAdapter(adapter) {
            if (!adapter?.model?.granted) {
                window.location.href = '/app/billing';
                return;
            }

            if (!this.options) {
                this.chooseAdapterFromModelPicker(adapter);
                return;
            }

            this.options.adapter = adapter;
            this.modelPickerCategory = this.adapterCategory(adapter).key;
            this.modelPickerQuery = '';
        },

        get modelCategoryTabs() {
            return [
                {
                    key: 'all',
                    label: __('Tous'),
                    description: __('Tous les modèles disponibles.'),
                    count: this.adapters.length,
                },
                ...this.modelCategoryDefinitions.map(item => ({
                    ...item,
                    count: this.adapters.filter(adapter => this.adapterCategory(adapter).key === item.key).length,
                })),
            ];
        },

        get groupedModelAdapters() {
            const query = (this.query || '').trim();

            return this.modelCategoryDefinitions
                .map(category => ({
                    ...category,
                    adapters: this.adapters.filter(adapter => {
                        if (this.modelCategoryFilter !== 'all' && category.key !== this.modelCategoryFilter) {
                            return false;
                        }

                        if (this.adapterCategory(adapter).key !== category.key) {
                            return false;
                        }

                        return this.search(query, adapter, 'adapter');
                    }),
                }))
                .filter(group => group.adapters.length > 0);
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

                const categoryA = this.modelCategoryDefinitions.findIndex(item => item.key === this.adapterCategory(a).key);
                const categoryB = this.modelCategoryDefinitions.findIndex(item => item.key === this.adapterCategory(b).key);
                if (categoryA !== categoryB) {
                    return categoryA - categoryB;
                }

                return 0; // Both unpinned, maintain original order
            });
        },

        findAdapter(key) {
            for (let i = 0; i < this.adapters.length; i++) {
                const adapter = this.adapters[i];

                if (adapter.model.key == key) {
                    return adapter;
                }
            }

            return null;
        },

        isModelGranted(key) {
            const adapter = this.findAdapter(key);

            if (adapter) {
                return adapter.model.granted;
            }

            return false;
        },

        firstGrantedAdapter() {
            return this.adapters.find(adapter => adapter.model.granted) || null;
        },

        resolveRunnableModel(preferred = null, notifyFallback = false) {
            const preferredAdapter = preferred ? this.findAdapter(preferred) : null;

            if (preferredAdapter?.model?.granted) {
                return preferredAdapter.model.key;
            }

            if (this.adapter?.model?.granted) {
                if (notifyFallback && preferred) {
                    toast.show(__('Le modèle utilisé par ce message n’est plus disponible. Avatawork utilise le modèle sélectionné.'));
                }

                return this.adapter.model.key;
            }

            const grantedAdapter = this.firstGrantedAdapter();
            if (grantedAdapter) {
                this.selectModel(grantedAdapter.model.key);

                if (notifyFallback && preferred) {
                    toast.show(__('Le modèle utilisé par ce message n’est plus disponible. Avatawork utilise le modèle sélectionné.'));
                }

                return grantedAdapter.model.key;
            }

            this.error(__('Aucun modèle de chat n’est disponible dans votre forfait.'));
            return null;
        },

        selectModel(key) {
            const adapter = this.findAdapter(key);
            if (!adapter || !adapter.model.granted) {
                const grantedAdapter = this.firstGrantedAdapter();
                if (grantedAdapter && grantedAdapter.model.key !== key) {
                    this.selectModel(grantedAdapter.model.key);
                    return;
                }

                return;
            }

            this.adapter = adapter;
            this.reasoning = initialReasoningForModel(adapter.model);
            this.modelPickerCategory = this.adapterCategory(adapter).key;

            if (this.embedded) {
                window.dispatchEvent(new CustomEvent('avatawork:embedded-chat-model-selected', {
                    detail: {
                        model: adapter.model.key,
                        adapter,
                    },
                }));
            }

            // Save the selected model
            let namespace = 'chat.model';
            if (this.assistant) {
                namespace += '.' + this.assistant.id;
            }

            lastUsed.setLastUsed(key, namespace);
        },

        buildAdapter(service, model) {
            let adapter = { ...service };
            adapter.model = model;
            delete adapter.models;

            adapter.chat_category = this.normalizeModelCategory(model.chat_category);
            adapter.model.chat_category = adapter.chat_category;
            adapter.model.chat_category_label = adapter.model.chat_category_label || this.adapterCategory(adapter).label;
            adapter.model.chat_category_description = adapter.model.chat_category_description || this.adapterCategory(adapter).description;

            let t = [];
            if (model.modalities?.input?.includes('image')) {
                t.push('image/jpeg', 'image/png', 'image/webp', 'image/gif');
            }

            if (model.capabilities?.function_calling) {
                t.push(...types);
            }

            adapter.file_types = t;
            adapter.file_accept = buildFileAccept(t);
            adapter.pinned = pins.isPinned(model.key, 'model');
            return adapter;
        },

        formatEffortLabel(value) {
            return options.effortLabel?.[value] || value;
        },

        reasoningEffortValues() {
            return reasoningEffortValues(this.adapter?.model);
        },

        reasoningEffortIndex() {
            return reasoningEffortIndex(this.adapter?.model, this.reasoning);
        },

        reasoningEffortProgress() {
            return reasoningEffortProgress(this.adapter?.model, this.reasoning);
        },

        setReasoningEffortIndex(index) {
            this.reasoning = reasoningEffortValue(this.adapter?.model, index);
        },

        togglePin(object, type = 'model') {
            if (type == 'model') {
                pins.toggle(object.model.key, type);
                object.pinned = !object.pinned;
                this.sortAdapters();
            } else if (type == 'assistant') {
                pins.toggle(object.id, type);
                object.pinned = !object.pinned;
                this.sortAssistants();
            }
        },

        getLastMessage() {
            if (this.tree.length === 0) {
                return null;
            }

            let lastNode = this.tree[this.tree.length - 1];
            let lastMessage = lastNode.children[lastNode.index];

            return lastMessage;
        },

        select(conversation) {
            conversation = this.normalizeConversation(conversation);
            if (conversation.is_temporary) {
                this.setIncognitoState(true, false);
            } else {
                this.setIncognitoState(false, false);
            }
            this.conversation = conversation;

            this.map = new Map();
            this.conversation.messages.forEach(message => {
                this.map.set(message.id, message);
            });

            let msgId = conversation.meta?.last_message_id || null;
            this.generateTree(msgId);

            if (!this.preserveCurrentUrl) {
                let url = new URL(window.location.href);
                url.pathname = '/app/chat/' + conversation.id;
                url.search = '';
                window.history.pushState({}, '', url);
            }

            // Find the last message in the last tree node
            let lastMessage = this.getLastMessage();
            if (lastMessage) {
                // Set the assistant for the conversation based on the last message
                this.selectAssistant(lastMessage.assistant);
                this.selectModel(lastMessage.model);
            }

            this.resolveWorkFolderSelection(conversation.meta?.work_folder_id || this.workFolderId || null);
        },

        generateTree(msgId = null) {
            if (msgId && !this.map.has(msgId)) {
                return;
            }

            this.tree.splice(0);
            let parentId = null;
            let save = false;

            while (true) {
                let node = {
                    index: 0,
                    children: []
                }

                this.map.forEach(message => {
                    if (parentId === message.parent_id) {
                        node.children.push(message);
                    }
                });

                let ids = node.children.map(msg => msg.id);

                if (node.children.length > 0) {
                    if (msgId) {
                        let msg = this.map.get(msgId);

                        // Update indices to ensure the selected message is visible
                        while (msg) {
                            if (ids.indexOf(msg.id) >= 0) {
                                save = true;
                                node.index = ids.indexOf(msg.id);
                                break;
                            }

                            if (msg.parent_id) {
                                msg = this.map.get(msg.parent_id);

                                continue;
                            }

                            break;
                        }
                    }

                    this.tree.push(node);
                    parentId = node.children[node.index].id;
                    continue;
                }

                break;
            }

            let lastMessage = this.getLastMessage();

            if (
                save
                && lastMessage?.id !== this.conversation.meta?.last_message_id
                && lastMessage?.role == 'assistant'
                && !lastMessage?.temporary
                && !this.isTemporaryConversation(this.conversation)
            ) {
                this.conversation.meta = {
                    ...this.conversation.meta ?? {},
                    last_message_id: msgId
                };

                this.save(this.conversation);
            }

            this.updateScrollButton();
        },

        findMessage(id) {
            if (this.map.has(id)) {
                return this.map.get(id);
            }

            if (!this.history) {
                return null;
            }

            for (const conversation of this.history) {
                let message = conversation.messages.find(m => m.id === id);

                if (message) {
                    return message;
                }
            }

            return null;
        },

        reconcileActiveRunMessage(conversation, msg) {
            const run = this.activeRun;
            if (!run || msg.temporary) {
                return { message: msg, replaced: false };
            }

            const tempId = msg.role === 'user'
                ? run.userTempId
                : (msg.role === 'assistant' ? run.assistantTempId : null);

            if (!tempId) {
                return { message: msg, replaced: false };
            }

            const index = conversation.messages.findIndex(message => message.id === tempId);
            if (index < 0) {
                return { message: msg, replaced: false };
            }

            const temp = conversation.messages[index];
            const merged = {
                ...temp,
                ...msg,
                temporary: false,
                parts: msg.parts || [],
                content: msg.content || '',
            };

            if (
                merged.role === 'assistant'
                && !merged.content
                && (!merged.parts || merged.parts.length === 0)
            ) {
                merged.isProcessing = true;
                merged.status_label = temp.status_label || this.generationPhaseLabel(run.phase);
            }

            conversation.messages[index] = merged;

            if (this.map) {
                this.map.delete(tempId);
                this.map.set(merged.id, merged);
            }

            if (msg.role === 'user') {
                run.userAccepted = true;
                run.userTempId = null;
                run.userMessageId = merged.id;

                if (run.assistantTempId) {
                    const assistantTemp = this.findMessage(run.assistantTempId);
                    if (assistantTemp && assistantTemp.parent_id === tempId) {
                        assistantTemp.parent_id = merged.id;
                    }
                }
            } else if (msg.role === 'assistant') {
                run.assistantAccepted = true;
                run.assistantTempId = null;
                run.assistantMessageId = merged.id;
            }

            return { message: merged, replaced: true, tempId };
        },

        addMessage(msg) {
            let conversation = this.findConversation(msg.conversation.id || msg.conversation);

            if (!conversation) {
                return;
            }

            let regen = this.isMessageVisible(msg.id);
            const reconciled = this.reconcileActiveRunMessage(conversation, msg);
            msg = reconciled.message;
            regen = regen || reconciled.replaced;

            if (msg.conversation.id) {
                // A streamed message only carries conversation metadata. Some
                // providers/legacy clients still include `messages: []` in
                // that nested object; merging it as a fully loaded
                // conversation would erase the local parent chain and make
                // edit/regenerate silently stop.
                const {
                    messages: _nestedMessages,
                    messages_loaded: _nestedMessagesLoaded,
                    ...conversationMetadata
                } = msg.conversation;
                this.mergeConversation(conversation, {
                    ...conversationMetadata,
                    messages_loaded: false,
                });
                this.sortHistory();
            }

            if (!conversation.messages.find(m => m.id === msg.id)) {
                conversation.messages.push(msg);
                if (conversation.id == this.conversation.id) {
                    regen = true;
                }
            } else {
                let index = conversation.messages.findIndex(m => m.id === msg.id);
                let existing = conversation.messages[index];

                if (existing.parts && existing.parts.length > 0
                    && (!msg.parts || msg.parts.length === 0)) {
                    msg.parts = existing.parts;
                }

                if (!msg.parts) {
                    msg.parts = [];
                }

                conversation.messages[index] = msg;
            }

            if (!this.conversation || conversation.id != this.conversation.id) {
                return;
            }

            this.map.set(msg.id, msg);

            if (regen) {
                this.generateTree(msg.id);
            }
        },

        findConversation(id) {
            if (this.conversation && this.conversation.id === id) {
                return this.conversation;
            }

            if (this.history) {
                return this.history.find(conversation => conversation.id === id);
            }

            return null;
        },

        markAsSilent(exceptIds = []) {
            const keepVisible = new Set(exceptIds);

            // Mark processing messages as silent in both current conversation and history
            if (this.history) {
                this.history.forEach(conversation => {
                    conversation.messages.forEach(message => {
                        if (message.isProcessing && !keepVisible.has(message.id)) message.silent = true;
                    });
                });
            }

            if (this.conversation?.messages) {
                this.conversation.messages.forEach(message => {
                    if (message.isProcessing && !keepVisible.has(message.id)) message.silent = true;
                });
            }
        },

        isMessageVisible(messageId) {
            return this.tree.some(node => {
                // Check if the message at current node's index matches the messageId
                return node.children[node.index]?.id === messageId;
            });
        },

        fetchHistory() {
            if (this.historyLoading || this.historyLoaded) {
                return;
            }

            let params = {
                limit: 25
            };

            if (this.historyCursor) {
                params.starting_after = this.historyCursor;
            }

            this.historyLoading = true;
            return api.get('/library/conversations', params)
                .then(response => response.json())
                .then(list => {
                    const rawData = Array.isArray(list.data) ? list.data : [];
                    const data = rawData.map(conversation =>
                        this.normalizeConversation({ ...conversation })
                    );
                    this.historyCursor = pageCursor(rawData) || this.historyCursor;

                    if (this.history === null) {
                        this.history = [];
                    }

                    for (const conversation of data.filter(item => !item.is_temporary)) {
                        const existing = this.history.find(item => item.id === conversation.id);
                        if (existing) {
                            this.mergeConversation(existing, conversation);
                        } else {
                            this.history.push(conversation);
                        }
                    }
                    this.history = mergeById([], this.history);

                    this.sortHistory();

                    if (rawData.length < params.limit || !this.historyCursor) {
                        this.historyLoaded = true;
                    }
                })
                .catch(error => {
                    console.error('Unable to load conversation history.', error);
                    toast.error(__('Impossible de charger l’historique des conversations.'));
                })
                .finally(() => {
                    this.historyLoading = false;
                });
        },

        getAssistants(cursor = null) {
            if (this.assistantsLoading) {
                return;
            }

            let params = {
                limit: 250,
                all: true
            };

            const requestedCursor = cursor || this.assistantsCursor;
            if (requestedCursor) {
                params.starting_after = requestedCursor;
            }

            this.assistantsLoading = true;
            this.assistantsLoadFailed = false;

            return api.get('/assistants', params)
                .then(response => response.json())
                .then(list => {
                    if (!this.assistants) {
                        this.assistants = [];
                    }

                    const data = Array.isArray(list.data) ? list.data : [];
                    const nextCursor = pageCursor(data);
                    data.forEach(a => {
                        a.granted = !(
                            this.$store.workspace.subscription?.plan.config.assistants != null
                            && !this.$store.workspace.subscription?.plan.config.assistants.includes(a.id)
                        );

                        a.pinned = pins.isPinned(a.id, 'assistant');
                    });

                    this.assistants = mergeById(this.assistants, data);
                    this.sortAssistants();
                    this.assistantsCursor = nextCursor || this.assistantsCursor;

                    if (data.length > 0 && data.length === params.limit && nextCursor) {
                        return nextCursor;
                    } else {
                        let lastMessage = this.getLastMessage();
                        if (lastMessage) {
                            this.selectAssistant(lastMessage.assistant);
                            this.selectModel(lastMessage.model);
                        }
                    }
                    return null;
                })
                .then(nextCursor => {
                    this.assistantsLoading = false;
                    if (nextCursor) {
                        return this.getAssistants(nextCursor);
                    }
                    return null;
                })
                .catch(error => {
                    this.assistantsLoading = false;
                    this.assistantsLoadFailed = true;
                    if (!this.assistants) {
                        this.assistants = [];
                    }
                    console.error('Unable to load assistants.', error);
                    toast.error(__('Impossible de charger les assistants.'));
                });
        },

        sortAssistants() {
            // Sort assistants by granted first, then by pinned status and order (same as models)
            this.assistants.sort((a, b) => {
                const grantedA = a.granted || false;
                const grantedB = b.granted || false;

                // First sort by granted status (granted assistants first)
                if (grantedA !== grantedB) {
                    return grantedB - grantedA;
                }

                // If granted status is the same, sort by pinned status
                const pinnedA = a.pinned || false;
                const pinnedB = b.pinned || false;

                if (pinnedA !== pinnedB) {
                    return pinnedB - pinnedA;
                }

                // If both are pinned, sort by pin order (most recently pinned first)
                if (pinnedA && pinnedB) {
                    const orderA = pins.getPinOrder(a.id, 'assistant');
                    const orderB = pins.getPinOrder(b.id, 'assistant');
                    return orderA - orderB;
                }

                return 0;
            });
        },

        stopProcessing() {
            this.isProcessing = false;
        },

        markProcessingMessagesStopped() {
            const stopMessage = (message) => {
                if (!message?.isProcessing) {
                    return;
                }

                message.isProcessing = false;
                message.silent = false;
                message.call = null;
            };

            if (this.history) {
                this.history.forEach(conversation => {
                    (conversation.messages || []).forEach(stopMessage);
                });
            }

            (this.conversation?.messages || []).forEach(stopMessage);

            if (this.map) {
                this.generateTree();
            }
        },

        async stopAllGenerations() {
            if (this.isStoppingGeneration) {
                return;
            }

            this.isStoppingGeneration = true;

            for (const controller of this.generationControllers) {
                controller.abort();
            }

            this.generationControllers = [];
            this.stopProcessing();
            this.stopActiveRun();
            this.markProcessingMessagesStopped();
            toast.success(__('Génération arrêtée.'));
            this.isStoppingGeneration = false;
        },

        async submit() {
            if (this.hasActiveGeneration) {
                return;
            }

            const runnableModel = this.resolveRunnableModel(this.adapter?.model?.key);
            if (!runnableModel) {
                return;
            }

            if (!this.adapter?.model?.granted) {
                this.error(__('Aucun modèle de chat n’est disponible dans votre forfait.'));
                return;
            }

            const promptText = this.prompt || '';
            const quote = this.quote;
            const selectedWorkFolderId = this.selectedWorkFolderId;
            let parentId = null;
            let msgs = document.getElementsByClassName('message');
            if (msgs.length > 0) {
                let pid = msgs[msgs.length - 1].dataset.id;

                if (pid && !String(pid).startsWith('tmp-')) {
                    parentId = pid;
                }
            }

            this.isProcessing = true;
            this.startActiveRun({
                prompt: promptText,
                parentId,
                quote,
                addUser: Boolean(promptText || this.recording),
                restorePrompt: Boolean(promptText),
            });
            this.prompt = null;
            this.quote = null;

            if (!this.conversation || String(this.conversation.id || '').startsWith('tmp-')) {
                try {
                    await this.createConversation();
                } catch (error) {
                    this.stopProcessing();
                    this.stopActiveRun({ failed: true, restorePrompt: true });
                    return;
                }
            }

            let data = new FormData();
            data.append('content', promptText);
            data.append('model', runnableModel);
            appendReasoningToFormData(data, this.reasoning);

            if (this.recording) {
                data.append('recording', this.recording);
            }

            if (this.assistant?.id) {
                data.append('assistant_id', this.assistant.id);
            }

            if (quote) {
                data.append('quote', quote);
            }

            if (selectedWorkFolderId) {
                data.append('work_folder_id', selectedWorkFolderId);
            }

            if (parentId) {
                data.append('parent_id', parentId);
            }

            for (const file of this.files) {
                data.append('files[]', file);
            }

            await this.ask(data);
        },

        async ask(data, url = null) {
            const run = this.activeRun;
            if (!run) {
                return;
            }

            const controller = new AbortController();
            this.generationControllers.push(controller);
            let reader = null;
            let msg = null;
            let terminal = null;

            try {
                let response = await api.post(
                    url || '/ai/conversations/' + this.conversation.id + '/messages',
                    data,
                    {
                        signal: controller.signal,
                        headers: {
                            'Idempotency-Key': run.idempotencyKey,
                        },
                        errorHandler: false,
                    }
                );

                // Get the readable stream from the response body
                const stream = response.body
                    .pipeThrough(new TextDecoderStream())
                    .pipeThrough(new EventSourceParserStream());

                // Get the reader from the stream
                reader = stream.getReader();

                this.files.forEach(file => this.revokePreview(file));
                this.files = [];
                this.removeRecording();
                let index = 0;
                while (true) {
                    index++;
                    if (index >= 100) {
                        this.updateScrollButton();
                        index = 0;
                    }

                    const { value, done } = await reader.read();
                    if (done) {
                        if (!terminal) {
                            const reconciled = await this.refreshConversationAfterStreamError();
                            const pending = msg || this.activeRunAssistantMessage();
                            if (pending) {
                                pending.isProcessing = false;
                                pending.call = null;
                                pending.generation_incomplete = true;
                                pending.status_label = reconciled
                                    ? null
                                    : __('Réponse interrompue. Vous pouvez réessayer.');
                            }
                            this.stopActiveRun({ failed: true });
                            toast.error(__('La connexion a été interrompue avant la confirmation de la réponse.'));
                            break;
                        }

                        if (terminal.status === 'completed' && terminal.persisted) {
                            if (msg) {
                                msg.call = null;
                                msg.isProcessing = false;
                                msg.status_label = null;
                                if (this.isMessageVisible(msg.id)) {
                                    this.generateTree(msg.id);
                                }
                            }
                            this.stopActiveRun();
                        } else {
                            const failureMessage = terminal.message
                                || this.activeRun?.streamError
                                || __('La réponse n’a pas pu être générée.');
                            await this.refreshConversationAfterStreamError();
                            this.stopActiveRun({ failed: terminal.status === 'failed' });
                            if (terminal.status === 'failed') {
                                toast.error(failureMessage);
                            }
                        }
                        break;
                    }

                    if (value.event == 'phase') {
                        let chunk = JSON.parse(value.data);
                        this.applyGenerationPhase(chunk);
                        await this.$nextTick();
                        continue;
                    }

                    if (value.event === 'text-delta' || value.event === 'token') {
                        const chunk = JSON.parse(value.data);
                        msg = this.findMessage(chunk.attributes.message_id);

                        if (msg) {
                            if (!msg.silent) {
                                const rawDelta = String(chunk.delta ?? chunk.data ?? '');
                                const toolCalls = this.parseToolMarkup(rawDelta);
                                toolCalls.forEach(call => this.ensureToolPart(msg, call));
                                const delta = this.stripToolMarkup(rawDelta);

                                if (delta !== '') {
                                    const parts = msg.parts || (msg.parts = []);
                                    if (parts.length === 0 || parts[parts.length - 1].type !== 'text') {
                                        parts.push({ type: 'text', text: '' });
                                    }
                                    parts[parts.length - 1].text = (parts[parts.length - 1].text || '') + delta;
                                    msg.content = (msg.content || '') + delta;
                                    msg.call = null;
                                    this.markActiveRunWriting(msg);
                                }
                            }

                            msg.isProcessing = true;
                        }

                        await this.$nextTick();
                        continue;
                    }

                    if (
                        value.event === 'reasoning-section-start'
                        || value.event === 'reasoning-delta'
                        || value.event === 'reasoning-token'
                    ) {
                        const chunk = JSON.parse(value.data);
                        msg = this.findMessage(chunk.attributes.message_id);

                        if (msg) {
                            if (!msg.silent) {
                                const parts = msg.parts || (msg.parts = []);
                                if (parts.length === 0 || !['reasoning', 'thinking'].includes(parts[parts.length - 1].type)) {
                                    parts.push({ type: 'reasoning', text: '', sections: [] });
                                }
                                const part = parts[parts.length - 1];
                                part.type = 'reasoning';
                                part.text = part.text || part.content || '';
                                part.sections = part.sections || [];

                                if (value.event === 'reasoning-section-start') {
                                    part.sections.push({ title: chunk.title || null, text: '' });
                                } else {
                                    const delta = String(chunk.delta ?? chunk.data ?? '');
                                    part.text += delta;
                                    const sectionIndex = chunk.sectionIndex
                                        ?? Math.max(0, part.sections.length - 1);
                                    while (part.sections.length <= sectionIndex) {
                                        part.sections.push({ title: null, text: '' });
                                    }
                                    if (chunk.title && !part.sections[sectionIndex].title) {
                                        part.sections[sectionIndex].title = chunk.title;
                                    }
                                    part.sections[sectionIndex].text += delta;
                                }

                                msg.call = { name: 'reasoning' };
                                this.setActiveRunPhase('reasoning');
                            }

                            msg.isProcessing = true;
                        }

                        await this.$nextTick();
                        continue;
                    }

                    if (value.event === 'call' || value.event === 'tool-call') {
                        const chunk = JSON.parse(value.data);
                        msg = this.findMessage(chunk.attributes.message_id);

                        if (msg) {
                            const call = value.event === 'tool-call'
                                ? { id: chunk.id, name: chunk.name, params: chunk.params }
                                : chunk.data;
                            msg.call = call;
                            this.ensureToolPart(msg, call, null);
                            this.setActiveRunPhase('tool', this.getToolLabel({ ...call, result: null }, true));

                            if (this.isMessageVisible(msg.id)) {
                                this.generateTree(msg.id);
                            }
                        }

                        await this.$nextTick();
                        continue;
                    }

                    if (value.event === 'call-result' || value.event === 'tool-result') {
                        const chunk = JSON.parse(value.data);
                        msg = this.findMessage(chunk.attributes.message_id);

                        if (msg && !msg.silent) {
                            const result = value.event === 'tool-result' ? chunk.result : chunk.data.result;
                            const name = value.event === 'tool-result' ? chunk.name : chunk.data.name;
                            const id = chunk.id || chunk.data?.id;
                            let parts = msg.parts || (msg.parts = []);
                            if (id) {
                                upsertToolPart(parts, {
                                    id,
                                    name,
                                    params: chunk.params || chunk.data?.params || {},
                                    result,
                                });
                            }
                        }

                        continue;
                    }

                    if (value.event == 'message') {
                        msg = JSON.parse(value.data);

                        if (!msg.parts) {
                            msg.parts = [];
                        }

                        msg.content = msg.content || '';
                        if (!msg.content) {
                            msg.isProcessing = true;
                        }

                        this.addMessage(msg);

                        if (msg.role === 'user') {
                            this.scrollToMessage(msg.id);
                        }

                        continue;
                    }

                    if (value.event === 'source') {
                        const chunk = JSON.parse(value.data);
                        msg = this.findMessage(chunk.attributes.message_id);

                        if (msg && !msg.silent) {
                            msg.parts.push({
                                type: 'source',
                                url: chunk.url,
                                title: chunk.title || null,
                                snippet: chunk.snippet || null,
                            });
                            msg.isProcessing = true;
                        }

                        await this.$nextTick();
                        continue;
                    }

                    if (value.event === 'finish') {
                        const raw = JSON.parse(value.data);
                        terminal = normalizeFinishPayload(raw.data || raw);
                        if (!terminal) {
                            throw new Error('Invalid terminal generation event.');
                        }

                        if (terminal.runId && this.activeRun) {
                            this.activeRun.serverRunId = terminal.runId;
                        }
                        if (terminal.messageId) {
                            msg = this.findMessage(terminal.messageId) || msg;
                        }
                        continue;
                    }

                    if (value.event == 'error') {
                        let payload = {};
                        try {
                            payload = JSON.parse(value.data);
                        } catch {
                            payload = { message: __('La réponse n’a pas pu être générée.') };
                        }
                        if (this.activeRun) {
                            this.activeRun.streamError = payload.message
                                || __('La réponse n’a pas pu être générée.');
                        }
                        const target = msg || this.activeRunAssistantMessage();
                        if (target) {
                            target.parts = target.parts || [];
                            target.parts.push({
                                type: 'error',
                                code: payload.code || 'generation_failed',
                                message: payload.message || __('La réponse n’a pas pu être générée.'),
                                retryable: payload.retryable === true,
                            });
                        }
                        await this.$nextTick();
                        continue;
                    }
                }
            } catch (error) {
                if (error?.name === 'AbortError') {
                    this.stopProcessing();
                    this.stopActiveRun();
                    this.markProcessingMessagesStopped();
                    return;
                }

                this.stopActiveRun({ failed: true, restorePrompt: true });
                await this.refreshConversationAfterStreamError();
                this.error(error);
            } finally {
                this.isProcessing = false;
                if (reader) {
                    try {
                        reader.releaseLock();
                    } catch {
                        // Stream may already have released its lock.
                    }
                }
                this.generationControllers = this.generationControllers.filter(item => item !== controller);
            }
        },

        updateScrollButton() {
            if (!this.contentElement) return;

            const { scrollHeight, scrollTop, clientHeight } = this.contentElement;
            const atBottom = scrollHeight - scrollTop - clientHeight < this.scrollThreshold;
            this.showScrollButton = !atBottom && !!this.conversation && this.tree.length > 0;
        },

        getScrollOffset() {
            let offset = 16;

            if (this.isTemporary && this.$refs.incognitoBar) {
                offset += this.$refs.incognitoBar.offsetHeight;
            }

            return offset;
        },

        scrollToMessage(messageId, behavior = 'smooth') {
            if (!this.contentElement) return;

            this.$nextTick(() => {
                const el = document.querySelector(`.message[data-id="${messageId}"]`);

                if (!el) return;

                const offset = this.getScrollOffset();
                const elTop = el.getBoundingClientRect().top;
                const containerTop = this.contentElement.getBoundingClientRect().top;
                const scrollTop = this.contentElement.scrollTop + (elTop - containerTop) - offset;

                this.contentElement.scrollTo({ top: scrollTop, behavior });
                setTimeout(() => this.updateScrollButton(), behavior === 'smooth' ? 300 : 0);
            });
        },

        scrollToBottom() {
            const target = this.$refs.messages || this.contentElement;

            if (!target) return;

            this.$nextTick(() => {
                target.scrollTo({
                    top: target.scrollHeight,
                    behavior: 'smooth'
                });

                setTimeout(() => this.updateScrollButton(), 300);
            });
        },

        errorMessage(error) {
            if (!error) {
                return __('Une erreur inattendue est survenue.');
            }

            if (typeof error === 'string') {
                return error;
            }

            if (typeof error?.response?.data?.message === 'string') {
                return error.response.data.message;
            }

            if (typeof error?.data?.message === 'string') {
                return error.data.message;
            }

            if (typeof error?.message === 'string' && error.message.trim() !== '') {
                return error.message;
            }

            return __('Une erreur inattendue est survenue.');
        },

        error(error) {
            this.stopProcessing();
            toast.error(this.errorMessage(error));
            console.error(error);
            this.generateTree();
        },

        async createConversation() {
            const pendingWorkFolder = this.workFolder;
            const pendingModel = this.adapter?.model?.key || null;
            const pendingReasoning = this.reasoning;
            const pendingRunMessages = this.activeRun
                ? (this.conversation?.messages || []).filter(message => message.temporary)
                : [];
            const temporary = this.isTemporary
                || document.documentElement.dataset.temporary === 'true';
            const data = temporary ? { temporary: true } : {};
            let resp = await api.post(this.conversationEndpoint || '/ai/conversations', data);
            let conversation = this.normalizeConversation(resp.data);

            if (pendingRunMessages.length > 0) {
                conversation.messages.push(...pendingRunMessages.map(message => ({
                    ...message,
                    conversation: conversation.id,
                })));
            }

            if (!this.disableHistory && !conversation.is_temporary) {
                this.applyConversationUpdate(conversation);
            }
            this.select(conversation);
            if (pendingModel) {
                this.selectModel(pendingModel);
                if (this.adapter?.model?.key === pendingModel) {
                    this.reasoning = pendingReasoning;
                }
            }
            if (this.activeRun) {
                this.activeRun.conversationId = conversation.id;
            }

            if (pendingWorkFolder) {
                this.chooseWorkFolder(pendingWorkFolder);
            }
        },

        async saveTemporaryConversation() {
            if (
                !this.conversation?.id
                || !this.isTemporaryConversation(this.conversation)
                || this.isSavingConversation
                || this.hasActiveGeneration
            ) {
                return;
            }

            this.isSavingConversation = true;

            try {
                const resp = await api.post(
                    `/library/conversations/${this.conversation.id}`,
                    { temporary: false }
                );
                const conversation = this.normalizeConversation(resp.data);

                if (!this.disableHistory) {
                    this.applyConversationUpdate(conversation);
                }

                this.select(conversation);
            } catch (error) {
                toast.error(this.errorMessage(error));
                console.error(error);
            } finally {
                this.isSavingConversation = false;
            }
        },

        async refreshConversationAfterStreamError() {
            const conversationId = this.conversation?.id;
            if (!conversationId || String(conversationId).startsWith('tmp-')) {
                return false;
            }

            try {
                const response = await api.get(
                    `/library/conversations/${conversationId}`,
                    {},
                    { errorHandler: false, cache: 'no-store' }
                );
                const conversation = this.normalizeConversation(response.data);
                if (!conversation?.id) {
                    return false;
                }

                if (!this.disableHistory && !conversation.is_temporary) {
                    this.applyConversationUpdate(conversation);
                }

                this.select(conversation);
                return true;
            } catch (refreshError) {
                console.error('Unable to refresh conversation after stream failure.', refreshError);
                return false;
            }
        },

        messagePlainText(message) {
            if (!message) {
                return '';
            }

            if (Array.isArray(message.parts) && message.parts.length > 0) {
                const text = message.parts
                    .filter(part => part.type === 'text')
                    .map(part => part.text ?? part.content ?? '')
                    .join('');

                if (text.trim() !== '') {
                    return text;
                }
            }

            return message.content || '';
        },

        save(conversation, attempt = 0) {
            if (!conversation?.id || this.isTemporaryConversation(conversation)) {
                return;
            }

            let data = {};

            // Only include title if it's not null
            if (typeof conversation.title === 'string') {
                data.title = conversation.title;
            }

            let meta = {};
            let lastMessage = this.getLastMessage();
            if (typeof lastMessage?.id === 'string' && lastMessage.id.trim() !== '') {
                meta.last_message_id = lastMessage.id;
            }

            const selectedWorkFolderId = this.selectedWorkFolderId;

            if (typeof selectedWorkFolderId === 'string' && selectedWorkFolderId.trim() !== '') {
                meta.work_folder_id = selectedWorkFolderId;
            } else if (Object.prototype.hasOwnProperty.call(conversation.meta || {}, 'work_folder_id')) {
                meta.work_folder_id = '';
            }

            if (Object.keys(meta).length > 0) {
                data.meta = meta;
            }

            if (Object.keys(data).length === 0) {
                return;
            }

            api.post(`/library/conversations/${conversation.id}`, data, { errorHandler: false })
                .then((resp) => {
                    this.applyConversationUpdate(resp.data);
                })
                .catch((error) => {
                    console.error('Unable to save conversation metadata.', error);

                    if (attempt < 2) {
                        window.setTimeout(() => {
                            this.save(conversation, attempt + 1);
                        }, 800 * (attempt + 1));
                    } else {
                        toast.error(__('Impossible d’enregistrer le contexte de la conversation.'));
                    }
                });
        },

        async toggleConversationPin(conversation) {
            const previous = {
                is_pinned: Boolean(conversation.is_pinned),
                pinned_at: conversation.pinned_at || null,
            };
            conversation.is_pinned = !previous.is_pinned;
            conversation.pinned_at = conversation.is_pinned
                ? Math.floor(Date.now() / 1000)
                : null;
            this.sortHistory();

            try {
                const response = await api.post(`/library/conversations/${conversation.id}`, {
                    is_pinned: conversation.is_pinned,
                });

                this.applyConversationUpdate(response.data);
            } catch (error) {
                conversation.is_pinned = previous.is_pinned;
                conversation.pinned_at = previous.pinned_at;
                this.sortHistory();
                toast.error(__('Impossible de mettre à jour l’épinglage de la conversation.'));
                console.error(error);
            }
        },

        enter(e) {
            if (e.key === 'Enter' && !e.shiftKey && !this.hasActiveGeneration && this.prompt && this.prompt.trim() !== '') {
                e.preventDefault();
                this.submit();
            }
        },

        async paste(e) {
            if (!this.adapter || this.adapter.file_types.length === 0) {
                return; // Allow default paste behavior if no file types are supported
            }

            const files = [];
            const items = e.clipboardData.items;

            for (let i = 0; i < items.length; i++) {
                if (items[i].kind === 'file') {
                    const file = items[i].getAsFile();

                    if (file) {
                        files.push(file);
                    }
                }
            }

            if (files.length > 0) {
                e.preventDefault();
                await this.addFiles(files);
            }
        },

        async addFiles(fileList) {
            for (const f of fileList) {
                if (this.files.length >= this.maxFiles) {
                    break;
                }

                let file = f;

                if (needsImageNormalization(file)) {
                    try {
                        file = await normalizeImageFile(file);
                    } catch {
                        // Failed to process image. Continue with next file.
                        continue;
                    }
                }

                if (!isFileTypeAllowed(file, this.adapter?.file_types || [])) {
                    // This file type is not supported. Continue with next file.
                    continue;
                }

                file.extension = file.name.split('.').pop();
                file.id = file.name + file.lastModified + file.size;

                if (!this.files.some(existing => existing.id === file.id)) {
                    this.files.push(file);
                }
            }
        },

        removeFile(index) {
            const [file] = this.files.splice(index, 1);
            this.revokePreview(file);
            if (this.files.length === 0) {
                this.attachmentsExpanded = false;
            }
        },

        removeRecording() {
            this.revokePreview(this.recording);
            this.recording = null;
        },

        copy(message) {
            const content = this.messagePlainText(message);

            if (navigator.clipboard?.writeText) {
                navigator.clipboard.writeText(content)
                    .then(() => {
                        toast.success(__('Copied to clipboard!'));
                    });
                return;
            }

            const textarea = document.createElement('textarea');
            textarea.value = content;
            textarea.style.position = 'fixed';
            textarea.style.opacity = '0';
            document.body.appendChild(textarea);
            textarea.select();
            document.execCommand('copy');
            textarea.remove();
            toast.success(__('Copied to clipboard!'));
        },

        openMessageInEditor(message) {
            if (!message?.id) {
                return;
            }

            api.post('/editor/documents/from-message', { message_id: message.id })
                .then(response => {
                    if (response.data?.id) {
                        window.location.href = `/app/editor/${response.data.id}`;
                    }
                });
        },

        handleTextSelection() {
            if (!this.$refs.quote) return;

            this.$refs.quote.classList.add('hidden');
            this.$refs.quote.classList.remove('flex');

            let selection = window.getSelection();

            if (selection.rangeCount <= 0) {
                return;
            }

            let range = selection.getRangeAt(0);
            let text = range.toString();

            if (text.trim() == '') {
                return;
            }

            // Verify selection is within an assistant message's content div
            let ancestor = range.commonAncestorContainer;
            let contentEl = ancestor.nodeType === Node.TEXT_NODE
                ? ancestor.parentElement
                : ancestor;
            contentEl = contentEl?.closest?.('.content');
            if (!contentEl) return;

            let messageEl = contentEl.closest('.message[data-role="assistant"]');
            if (!messageEl) return;

            let startNode = range.startContainer;
            let startOffset = range.startOffset;

            let rect;
            if (startNode.nodeType === Node.TEXT_NODE) {
                let tempRange = document.createRange();
                tempRange.setStart(startNode, startOffset);
                let endOffset = Math.min(startOffset + 1, startNode.length);
                tempRange.setEnd(startNode, endOffset);
                rect = tempRange.getBoundingClientRect();
            } else if (startNode.nodeType === Node.ELEMENT_NODE) {
                rect = startNode.getBoundingClientRect();
            }

            if (!rect) return;

            let container = this.$refs.quote.parentElement;
            let containerRect = container.getBoundingClientRect();
            let x = rect.left - containerRect.left + container.scrollLeft;
            let y = rect.top - containerRect.top + container.scrollTop;

            this.$refs.quote.style.top = y + 'px';
            this.$refs.quote.style.left = x + 'px';

            this.$refs.quote.classList.add('flex');
            this.$refs.quote.classList.remove('hidden');

            this.$refs.quote.dataset.value = range.toString();
        },

        selectQuote() {
            this.quote = this.$refs.quote.dataset.value;
            this.$refs.quote.dataset.value = null;

            this.$refs.quote.classList.add('hidden');
            this.$refs.quote.classList.remove('flex');

            // Clear selection
            window.getSelection().removeAllRanges();
        },

        regenerate(message, model = null, assistant = null) {
            if (this.hasActiveGeneration) {
                return;
            }

            if (!message.parent_id) {
                return;
            }

            let parentMessage = this.conversation.messages.find(
                msg => msg.id === message.parent_id
            );

            if (!parentMessage) {
                return;
            }

            const runnableModel = this.resolveRunnableModel(model || message.model, true);
            if (!runnableModel) {
                return;
            }

            let data = new FormData();
            data.append('parent_id', parentMessage.id);
            data.append('model', runnableModel);
            appendReasoningToFormData(data, this.reasoning);

            if (assistant) {
                data.append('assistant_id', assistant.id);
            }

            this.isProcessing = true;
            this.startActiveRun({
                parentId: parentMessage.id,
                addUser: false,
                restorePrompt: false,
            });
            return this.ask(data);
        },

        edit(message, content) {
            if (this.hasActiveGeneration) {
                return;
            }

            const runnableModel = this.resolveRunnableModel(message.model, true);
            if (!runnableModel) {
                return;
            }

            let data = new FormData();

            data.append('model', runnableModel);
            data.append('content', content);
            appendReasoningToFormData(data, this.reasoning);

            if (message.parent_id) {
                data.append('parent_id', message.parent_id);
            }

            if (message.assistant?.id) {
                data.append('assistant_id', message.assistant.id);
            }

            if (message.quote) {
                data.append('quote', message.quote);
            }

            this.isProcessing = true;
            this.startActiveRun({
                prompt: content,
                parentId: message.parent_id || null,
                quote: message.quote || null,
                addUser: true,
                restorePrompt: true,
            });
            return this.ask(data);
        },

        remove(conversation) {
            this.isDeleting = true;

            api.delete(`/library/conversations/${conversation.id}`)
                .then(() => {
                    this.conversation = false;
                    window.modal.close();

                    toast.show(__('Conversation has been deleted successfully.'), 'ti ti-trash');
                    this.isDeleting = false;

                    if (!this.preserveCurrentUrl) {
                        let url = new URL(window.location.href);
                        url.pathname = '/app/chat/';
                        window.history.pushState({}, '', url);
                    }

                    this.history = (this.history || []).filter(item => item.id !== conversation.id);

                    setTimeout(() => this.conversation = null, 100);
                })
                .catch(error => this.isDeleting = false);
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

        search(query, object, type) {
            query = query.trim().toLowerCase();

            if (!query) {
                return true;
            }

            let fields = [];

            if (type == 'assistant') {
                fields = ['name', 'expertise', 'description'];
            } else if (type == 'adapter') {
                fields = [
                    'name',
                    'model.name',
                    'model.description',
                    'model.chat_category_label',
                    'model.chat_category_description',
                ];
            }

            for (let field of fields) {
                const value = this.getNestedValue(object, field);
                if (value && typeof value === 'string' && value.toLowerCase().includes(query)) {
                    return true;
                }
            }

            return false;
        },

        selectAssistant(assistant) {
            this.assistant = assistant;
            window.modal.close();

            if (!this.conversation && !this.preserveCurrentUrl) {
                let url = new URL(window.location.href);
                url.pathname = '/app/chat/' + (assistant?.id || '');
                window.history.pushState({}, '', url);
            }

            if (
                !assistant
                || !this.assistants
                || this.assistants.length === 0
                || !this.assistants.find(a => a.id === assistant.id)
            ) {
                return;
            }

            if (this.assistant.model) {
                this.selectModel(this.assistant.model);
            }
        },

        toolKey(item) {
            switch (item.object) {
                case 'image':
                    return 'imagine';

                case 'video':
                    return 'video';

                case 'speech':
                    return 'voiceover';

                case 'composition':
                    return 'composer';

                case 'document':
                    return 'writer';

                default:
                    return 'library';
            }
        },

        chooseAdapter(adapter) {
            if (this.options) {
                this.options.adapter = adapter;

                if (this.assistants?.length > 0) {
                    window.modal.open('options');
                } else {
                    this.applyOptions();
                }
            } else {
                this.selectModel(adapter.model.key)
                window.modal.close();
            }
        },

        chooseAssistant(asssitant) {
            if (this.options) {
                this.options.assistant = asssitant;
                this.options.model = asssitant?.model || this.options.model;
                window.modal.open('options');
            } else {
                this.selectAssistant(asssitant)
                window.modal.close();
            }
        },

        showOptions(message) {
            if (message) {
                let adapter = this.findAdapter(message.model) || this.adapter;

                this.options = {
                    assistant: message.assistant,
                    message: message,
                    adapter: adapter,
                };

                this.modelPickerCategory = this.adapterCategory(adapter).key;
                this.modelPickerQuery = '';

                window.modal.open('options');
                return;
            } else {
                this.options = null;
                window.modal.open('assistant-list-modal');
            }
        },

        applyOptions() {
            if (this.hasActiveGeneration || !this.options?.message || !this.options?.adapter?.model?.key) {
                return;
            }

            this.regenerate(
                this.options.message,
                this.options.adapter.model.key,
                this.options.assistant
            );

            this.options = null;
            window.modal.close();
        },

        getMicrophoneUnavailableMessage() {
            if (!window.isSecureContext) {
                return __('L’enregistrement micro nécessite un contexte sécurisé. Utilisez HTTPS ou localhost en développement local.');
            }

            if (!navigator.mediaDevices?.getUserMedia || !window.MediaRecorder) {
                return __('L’enregistrement audio n’est pas pris en charge par ce navigateur.');
            }

            return null;
        },

        ensureAudioContext() {
            if (this.audioContext) {
                return true;
            }

            const AudioContextClass = window.AudioContext || window.webkitAudioContext;
            if (!AudioContextClass) {
                return false;
            }

            this.audioContext = new AudioContextClass();
            return true;
        },

        startRecording() {
            const unavailableMessage = this.getMicrophoneUnavailableMessage();
            if (unavailableMessage) {
                this.error(unavailableMessage);
                return;
            }

            if (!this.ensureAudioContext()) {
                this.error(__('L’enregistrement audio n’est pas pris en charge par ce navigateur.'));
                return;
            }

            navigator.mediaDevices.getUserMedia({ audio: true })
                .then(stream => {
                    this.mediaStream = stream;
                    const mimeType = selectMediaRecorderMimeType(window.MediaRecorder);
                    const recorderOptions = { audioBitsPerSecond: 128000 };
                    if (mimeType) {
                        recorderOptions.mimeType = mimeType;
                    }

                    try {
                        this.mediaRecorder = new MediaRecorder(stream, recorderOptions);
                    } catch (error) {
                        stream.getTracks().forEach(track => track.stop());
                        this.mediaStream = null;
                        throw error;
                    }
                    this.isRecording = true;

                    this.audioChunks = [];

                    // Resume the pre-initialized audio context if suspended
                    if (this.audioContext.state === 'suspended') {
                        this.audioContext.resume();
                    }

                    this.audioSource = this.audioContext.createMediaStreamSource(stream);
                    this.analyser = this.audioContext.createAnalyser();
                    this.analyser.fftSize = 32;
                    this.audioSource.connect(this.analyser);

                    this.dataArray = new Uint8Array(this.analyser.frequencyBinCount);
                    this.updateVisualizer();

                    this.mediaRecorder.ondataavailable = (event) => {
                        this.audioChunks.push(event.data);
                    };

                    this.mediaRecorder.onstop = async () => {
                        const recordedBlob = new Blob(
                            this.audioChunks,
                            { type: this.mediaRecorder?.mimeType || mimeType || 'audio/webm' }
                        );
                        const fileSpec = recordedAudioFileSpec(recordedBlob.type);

                        try {
                            if (!fileSpec.needsTranscoding) {
                                this.recording = new File(
                                    [recordedBlob],
                                    `voice_sample.${fileSpec.extension}`,
                                    { type: fileSpec.mimeType }
                                );
                            } else {
                                const AudioContextClass = window.AudioContext || window.webkitAudioContext;
                                this.decodingAudioContext = new AudioContextClass();
                                const arrayBuffer = await recordedBlob.arrayBuffer();
                                const audioBuffer = await this.decodingAudioContext.decodeAudioData(arrayBuffer);
                                const wavBlob = await this.audioBufferToWav(audioBuffer);

                                this.recording = new File([wavBlob], 'voice_sample.wav', {
                                    type: 'audio/wav'
                                });
                            }
                        } catch (error) {
                            console.error('Unable to decode microphone recording.', error);
                            this.error(__('Une erreur inattendue est survenue. Veuillez réessayer plus tard.'));
                        } finally {
                            if (this.decodingAudioContext) {
                                await this.decodingAudioContext.close().catch(() => {});
                                this.decodingAudioContext = null;
                            }
                            this.cleanupAudioResources(false);
                        }
                    };

                    this.mediaRecorder.start();

                    let seconds = 0;
                    this.recordingTimer = setInterval(() => {
                        seconds++;
                        const minutes = Math.floor(seconds / 60);
                        const remainingSeconds = seconds % 60;
                        this.recordingTime = `${minutes.toString().padStart(2, '0')}:${remainingSeconds.toString().padStart(2, '0')}`;

                        // Stop recording after 600 seconds
                        if (seconds >= 600) {
                            this.stopRecording();
                        }
                    }, 1000);
                })
                .catch(error => {
                    console.error(error);
                    this.cleanupAudioResources(false);
                    this.error(__('Impossible d’accéder au micro. Vérifiez les autorisations du navigateur.'));
                });
        },

        updateVisualizer() {
            if (!this.isRecording) return;

            this.analyser.getByteFrequencyData(this.dataArray);

            // Get average volume level
            const average = Array.from(this.dataArray).slice(0, 10).reduce((a, b) => a + b, 0) / 10;
            const normalizedValue = average / 255;

            // Calculate how many bars should be active based on volume
            const activeBars = Math.floor(normalizedValue * this.visualizerBars.length);

            // Update bars active state and heights
            this.visualizerBars.forEach((bar, index) => {
                bar.active = index < activeBars;

                // Create wave-like pattern
                let baseHeight = 20; // minimum height
                let maxVariation = 12; // maximum additional height

                // Create a wave pattern using sine function
                let waveHeight = Math.sin((Date.now() / 200) + (index * 0.8)) * maxVariation;

                // If bar is active, add the wave height
                if (bar.active) {
                    bar.height = baseHeight + Math.abs(waveHeight);
                } else {
                    // Inactive bars maintain minimum height
                    bar.height = baseHeight;
                }
            });

            this.animationFrame = requestAnimationFrame(() => this.updateVisualizer());
        },

        stopRecording({ discard = false } = {}) {
            if (this.mediaRecorder && this.mediaRecorder.state !== 'inactive') {
                if (discard) {
                    this.mediaRecorder.onstop = null;
                    this.audioChunks = [];
                }
                this.mediaRecorder.stop();
            }

            this.cleanupAudioResources(false);
        },

        cleanupAudioResources(closeContext = false) {
            this.mediaStream?.getTracks().forEach(track => track.stop());
            this.mediaStream = null;

            if (this.animationFrame) {
                cancelAnimationFrame(this.animationFrame);
                this.animationFrame = null;
            }

            clearInterval(this.recordingTimer);
            this.recordingTimer = null;
            this.recordingTime = '00:00';
            this.isRecording = false;

            this.visualizerBars = this.visualizerBars.map(bar => ({
                ...bar,
                active: false,
                height: 20,
            }));

            this.audioSource?.disconnect();
            this.audioSource = null;
            this.analyser?.disconnect();
            this.analyser = null;
            this.dataArray = null;

            if (closeContext && this.audioContext) {
                this.audioContext.close().catch(() => {});
                this.audioContext = null;
            }
        },

        audioBufferToWav(buffer) {
            const numberOfChannels = buffer.numberOfChannels;
            const sampleRate = buffer.sampleRate;
            const length = buffer.length * numberOfChannels * 2;
            const arrayBuffer = new ArrayBuffer(44 + length);
            const view = new DataView(arrayBuffer);

            // Write WAV header
            const writeString = (view, offset, string) => {
                for (let i = 0; i < string.length; i++) {
                    view.setUint8(offset + i, string.charCodeAt(i));
                }
            };

            writeString(view, 0, 'RIFF');                     // RIFF identifier
            view.setUint32(4, 36 + length, true);            // File length
            writeString(view, 8, 'WAVE');                     // WAVE identifier
            writeString(view, 12, 'fmt ');                    // fmt chunk
            view.setUint32(16, 16, true);                    // Length of fmt chunk
            view.setUint16(20, 1, true);                     // Format type (1 = PCM)
            view.setUint16(22, numberOfChannels, true);      // Number of channels
            view.setUint32(24, sampleRate, true);            // Sample rate
            view.setUint32(28, sampleRate * numberOfChannels * 2, true); // Byte rate
            view.setUint16(32, numberOfChannels * 2, true);  // Block align
            view.setUint16(34, 16, true);                    // Bits per sample
            writeString(view, 36, 'data');                   // data chunk
            view.setUint32(40, length, true);                // Data length

            // Write audio data
            const channelData = [];
            for (let channel = 0; channel < numberOfChannels; channel++) {
                channelData[channel] = buffer.getChannelData(channel);
            }

            let position = 44;  // Starting position after WAV header
            for (let i = 0; i < buffer.length; i++) {
                for (let channel = 0; channel < numberOfChannels; channel++) {
                    const sample = Math.max(-1, Math.min(1, channelData[channel][i]));
                    view.setInt16(position, sample < 0 ? sample * 0x8000 : sample * 0x7FFF, true);
                    position += 2;
                }
            }

            return new Blob([view], { type: 'audio/wav' });
        },

        toggleIncognito() {
            if (this.hasActiveGeneration) {
                return;
            }

            this.isTemporary ? this.turnOffIncognito() : this.turnOnIncognito();
        },

        turnOnIncognito() {
            if (this.hasActiveGeneration) {
                return;
            }

            this.setIncognitoState(true, true);
        },

        turnOffIncognito() {
            if (this.hasActiveGeneration) {
                return;
            }

            this.setIncognitoState(false, true);
        },

        setIncognitoState(enabled, clearConversation = true) {
            if (enabled) {
                document.documentElement.dataset.temporary = 'true';
                this.isTemporary = true;

                document.body.style.setProperty(
                    '--color-main',
                    getComputedStyle(document.body).getPropertyValue('--color-line-super-dimmed')
                );
            } else {
                delete document.documentElement.dataset.temporary;
                this.isTemporary = false;
                document.body.style.removeProperty('--color-main');
            }

            if (clearConversation) {
                this.conversation = null;
                this.map = new Map();
                this.tree.splice(0);
            }
        },
    }));
}
