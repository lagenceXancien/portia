'use strict';

import '../../css/citation.css';
import Alpine from 'alpinejs';
import api from './api';
import * as state from './state.js';
import { EventSourceParserStream } from 'eventsource-parser/stream';
import { pins } from '../base/pin';
import { __ } from '../base/translate';
import { agentModeLabel, agentModes, PLAN_MODE } from './agent-modes.js';
import { normalizeMessageGroups, quoteText, linkAgentMentions, linkProcessMentions, launchedWorkflowRun, deliverableTitle, deliverableType } from './agent-message.js';
import { workspaceKnowledgePresentation, microsoftConnectionReturnNotice } from './workspace-knowledge.js';
import { toast } from '../base/toast';
import { bindCitationCardPositioning } from './citations';
import { storeHandoff, takeHandoff } from './chat-handoff';
import { TOOLS, prettifyToolName } from './tool-labels';
import { friendlyError } from './missions.js';
import { libraryAttachmentsMethods, libraryAttachmentsState } from './library-attachments.js';
import { modelPicker } from './model-picker.js';
import { cinemaWheelView } from './cinema-wheel.js';
import { selectionText } from '../base/selection';
import { ItemState, isInFlight } from './item-state';
import { accessSummary } from './access-summary.js';
import { readProjectStyle } from './studio-project.js';
import { libraryWorkFolderLinkBindings } from './library-work-folder-link.js';
import { processLaunchMixin, takeProcessLaunch } from './chat-process-launch.js';
import { followUpsMixin } from './chat-follow-ups.js';
import { laterSheet } from './chat-sheets.js';
import { createdBeside, createdIn } from './chat-created.js';
import { missionTotals } from './agent-thread.js';
import { dayBreakLabel } from './day-break.js';
import { personalNames } from './projects-list.js';
import {
    appendReasoningToFormData,
    conversationPath,
    createIdempotencyKey,
    isTemporaryConversation as conversationIsTemporary,
    mergeById,
    mergeConversationState,
    normalizeFinishPayload,
    pageCursor,
    recordedAudioFileSpec,
    selectMediaRecorderMimeType,
    upsertToolPart,
} from './chat-utils';

/**
 * Tools the user resolves rather than the server -- the turn parks on one of
 * these until a card is answered. Kept beside the mirror of it in PHP,
 * InteractiveToolInterface.
 */
const INTERACTIVE_TOOLS = ['ask_questions', 'pick_voice', 'propose_conversation'];
/**
 * Connector tools (5.1), named by the server with this prefix (ToolKey in
 * PHP). Any of them can be waiting on the user's approval. mcp__ (two
 * underscores) named the tools of our former MCP module (removed, k06): past
 * conversations still show them, but none is waiting on anyone.
 */
const isConnectorTool = (name) => typeof name === 'string' && name.startsWith('mcp_') && !name.startsWith('mcp__');
/**
 * A Composio action left at « ask » waits on the same card (k07). Those
 * that run without asking always come back with a result, so a pending
 * composio__ call at the end of a turn is one waiting for the person.
 */
const isComposioTool = (name) => typeof name === 'string' && name.startsWith('composio__');
const isApprovalTool = (name) => isConnectorTool(name) || isComposioTool(name);
const isInteractiveTool = (name) => INTERACTIVE_TOOLS.includes(name) || isApprovalTool(name);

/** An Agent out of budget reads nothing before credits are added, nor one being stopped: what is typed is not for it. */
const hears = thread => thread.executionStatus?.() !== 'waiting_budget' && thread.mission?.hears !== false;

/** One key per file joined while an Agent works, so that a second try does not file it twice. */
const uploadKeys = new WeakMap();

/** Streamed tool parts are `tool_call`, stored ones `tool`: both are tools. */
const isToolPart = part => part?.type === 'tool' || part?.type === 'tool_call';
/** The Agent a message calls. A process step's card names none: after it, one speaks to the chat again. */
const calledAgent = message => [...(message.parts || [])].reverse()
    .find(part => part?.name === 'call_agent' && part.params?.agent_id)?.params.agent_id;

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

const IMAGE_TYPES = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];

/** What an Agent opens itself, whatever the chat's model reads (MissionUploads and UploadPolicy accept them). */
export const AGENT_TYPES = [
    'image/jpeg', 'image/png', 'image/webp',
    '.pdf', '.docx', '.xlsx', '.pptx', '.odt', '.ods', '.txt', '.md', '.csv', '.json', '.xml',
];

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

// Mirrors UploadPolicy::CHAT_MAX_BYTES / CHAT_MAX_TOTAL_BYTES: over these
// the server answers 413 with a non-JSON body the client cannot explain.
const CHAT_MAX_FILE_BYTES = 25 * 1024 * 1024;
const CHAT_MAX_TOTAL_BYTES = 50 * 1024 * 1024;

const CHAT_SESSION_CACHE_TTL = 5 * 60 * 1000;
let assistantSessionCache = null;

export function chat() {
    bindCitationCardPositioning();
    cinemaWheelView();

    Alpine.data('chat', (
        model,
        services = [],
        assistant = null,
        conversation = null,
        types = [],
        thinkingLabel = 'Thinking...',
        processingLabel = 'Processing...',
        options = {},
        currentUser = null,
    ) => ({
        // V5's model selection: findModel, applyModel, rememberModel, the
        // grid's search and sort. Spread first so this component's own
        // togglePin (models and assistants) wins.
        ...modelPicker,

        adapters: [],
        adapter: null,

        conversation: null,
        assistant: assistant,
        workFolderId: options.workFolderId || null,
        isCompacting: false,
        expandedCompactions: {},

        get canCompactConversation() {
            const id = this.conversation?.id;
            return Boolean(
                id
                && !String(id).startsWith('tmp-')
                && (this.conversation?.messages?.length || 0) >= 4
                && !this.hasActiveGeneration
                && !this.isCompacting
            );
        },

        compactionForMessage(messageId) {
            if (!messageId || !Array.isArray(this.conversation?.compactions)) {
                return null;
            }
            const matches = this.conversation.compactions.filter(
                row => row && row.up_to_message_id === messageId
            );
            return matches.length > 0 ? matches[matches.length - 1] : null;
        },

        toggleCompactionExpanded(compactionId) {
            if (!compactionId) return;
            this.expandedCompactions = {
                ...this.expandedCompactions,
                [compactionId]: !this.expandedCompactions[compactionId],
            };
        },

        async compactConversation() {
            if (!this.canCompactConversation) {
                return;
            }
            this.isCompacting = true;
            try {
                const leaf = this.getLastMessage?.() || null;
                const response = await api.post(`/ai/conversations/${this.conversation.id}/compact`, {
                    leaf_message_id: leaf?.id || null,
                    model: this.adapter?.model?.key || null,
                });
                const compaction = response?.data?.compaction || null;
                if (compaction) {
                    const existing = Array.isArray(this.conversation.compactions)
                        ? this.conversation.compactions.filter(c => c.id !== compaction.id)
                        : [];
                    this.conversation.compactions = [...existing, compaction];
                    toast.success(__('Conversation compacted.'));
                } else {
                    toast.show(__('This conversation is already compact enough.'));
                }
            } catch (error) {
                this.error(friendlyError(error) || __('Unable to compact this conversation right now.'));
            } finally {
                this.isCompacting = false;
            }
        },

        /**
         * Les Agents de l'administration ouverts à cet espace : le chat peut
         * les mobiliser, et la personne peut en choisir un elle-même.
         */
        agents: [],
        /** « Talk to this Agent », from its own page: chosen once the Agents are there (lot 6). */
        askedAgentId: null,
        selectedAgentId: null,

        async loadAgents() {
            try { this.agents = (await api.get('/missions/catalogue')).data.agents || []; }
            catch { this.agents = []; }
            // Calm Claude-style static placeholder on empty Chat (no auto-typing @Agent hint).
            this.resumeAgent();
        },

        /**
         * Reopened, a conversation goes on with the Agent it was with (14/11 for a project's, 23/12 for all): the next
         * message is for it, as when it was chosen by hand; its chip's cross hands back to the chat. Decided once per
         * opening, when both the messages and the Agents are there: a chip taken off does not come back by itself.
         */
        resumeAgent() {
            if (this.askedAgentId && this.agents.some(agent => agent.id === this.askedAgentId)) {
                this.chooseAgent(this.askedAgentId);
                this.askedAgentId = null;
                return;
            }
            const conversation = this.conversation;
            if (!conversation?.messages?.length || conversation.is_temporary || !this.agents.length || this._agentResumedIn === conversation.id) return;
            this._agentResumedIn = conversation.id;
            // Only when that Agent's work is the last thing said (essai 15/12): after other exchanges, or for the Agent
            // a process step started, the next message is for the chat, as with Claude.
            const last = [...conversation.messages].reverse().find(message => message.role === 'assistant');
            if (this.selectedAgentId || !last) return;
            const id = calledAgent(last);
            // Outside a project, an Agent the chat called on its own leaves the chat in charge.
            const chosen = conversation.meta?.work_folder_id || last.process_handoff
                || conversation.messages.find(message => message.id === last.parent_id)?.agent_id === id;
            if (id && chosen && this.agents.some(agent => agent.id === id)) this.chooseAgent(id);
        },


        /**
         * Le texte indicatif d'un chat vide nomme les Agents, lettre à lettre,
         * comme l'accueil d'Atoms (25/09) : on apprend qui fait quoi, et la mention.
         */
        agentHint: '',
        startAgentHints() {
            const lines = this.agents.map(agent => {
                const about = String(agent.description || agent.usage || '').trim().replace(/\.$/, '');
                const line = '@' + agent.name + (about ? ' ' + about.charAt(0).toLocaleLowerCase() + about.slice(1) : '');
                return line.length > 72 ? line.slice(0, 71) + '…' : line;
            });
            if (!lines.length || this._hintTimer) return;
            const still = window.matchMedia?.('(prefers-reduced-motion: reduce)').matches;
            let line = 0, shown = 0, erasing = false;
            const tick = () => {
                const text = lines[line];
                if (still) { this.agentHint = text; line = (line + 1) % lines.length; this._hintTimer = setTimeout(tick, 4000); return; }
                shown += erasing ? -1 : 1;
                this.agentHint = text.slice(0, shown);
                if (!erasing && shown >= text.length) { erasing = true; this._hintTimer = setTimeout(tick, 2200); return; }
                if (erasing && shown <= 0) { erasing = false; line = (line + 1) % lines.length; }
                this._hintTimer = setTimeout(tick, erasing ? 18 : 42);
            };
            tick();
        },

        selectedAgent() {
            return this.agents.find(agent => agent.id === this.selectedAgentId) || null;
        },

        /** Les réglages d'Agent se montrent dès qu'un Agent peut travailler ici. */
        showsAgentControls() {
            return this.agents.length > 0 && !Alpine.store('privateMode')?.active;
        },

        /** The chip beside the field: an Agent was chosen, or how far any of them may go alone. */
        showsAgentChip() {
            return this.showsAgentControls() && Boolean(this.selectedAgentId || this.agentPlanning || this.agentMode);
        },

        /** Les modes que l'Agent choisi, ou au moins un Agent, autorise. */
        allowedAgentModes() {
            const pool = this.selectedAgent() ? [this.selectedAgent()] : this.agents;
            const allowed = new Set(pool.flatMap(agent => agent.modes || []));
            return allowed.size === 0 ? null : allowed;
        },

        chooseAgent(id) {
            this.selectedAgentId = id;
            // Handed back to the chat while the Agent still works: what is typed next is for the chat.
            if (!id) this.composerRoute = 'chat';
            // Le mode choisi doit rester permis par l'Agent retenu.
            const allowed = this.allowedAgentModes();
            if (allowed && !allowed.has(this.agentModeId())) {
                this.agentPlanning = false;
                this.agentMode = this.selectedAgent()?.default_mode || [...allowed][0];
            }
        },

        /**
         * Ce que l'agent pourra faire sans redemander, pour la demande en cours
         * d'écriture. Vide tant que la personne n'a rien changé : c'est alors
         * l'assistant qui décide, et son réglage suit s'il est modifié ailleurs.
         */
        agentMode: null,

        /** Préparer un plan est une décision à part, comme chez Codex. */
        agentPlanning: false,

        /** A mode chosen while the request is still on its way: the work it starts takes it as soon as it is there. */
        modeToPass: null,

        agentModeId() {
            if (this.agentPlanning) {
                return PLAN_MODE;
            }
            // Nothing chosen: the Agent at work shows what it goes by, a plan too.
            const now = !this.agentMode && this.ownWorkHere?.mission?.authorization_mode;
            if (now) return now;

            const chosen = this.agentMode || this.selectedAgent()?.default_mode || 'manual';

            return chosen === PLAN_MODE ? 'manual' : chosen;
        },

        agentModeLabel() {
            return agentModeLabel(this.agentModeId());
        },

        /** L'Agent surligné dans le menu « @ » (chantier 5, lot 5.3) : ↑ ↓ le déplacent, Entrée le prend. */
        mentionIndex: 0,

        mentionStep(delta) {
            const count = this.mentionMatches().length;
            if (count) this.mentionIndex = (Math.min(this.mentionIndex, count - 1) + delta + count) % count;
        },

        mentionPicked() {
            const matches = this.mentionMatches();
            return matches[Math.min(this.mentionIndex, matches.length - 1)];
        },

        /**
         * « @Rap » en fin de saisie propose les Agents, comme chez Atoms (25/09), puis les dossiers de mon ordinateur
         * rangés dans le projet de la conversation (24/11) : le Chat les connaît déjà, la mention dit lequel.
         */
        mentionMatches() {
            const query = this.mentionQuery();
            if (query === null) return [];
            const lower = query.toLocaleLowerCase();
            // In a project its folders come first (25/11): « @Ess » meant the folder « Essai Portia ».
            const folders = this.projectLocalFolders()
                .filter(folder => folder.available && folder.label.toLocaleLowerCase().includes(lower))
                .map(folder => ({ id: 'local-' + folder.id, name: folder.label, role: folder.device_name, folder }));
            // A space only goes on inside a folder's name (« @Essai P »); an Agent's mention stops at it.
            const agents = this.showsAgentControls() && !/\s/.test(query)
                ? this.agents.filter(agent => agent.name.toLocaleLowerCase().includes(lower)).slice(0, 6)
                : [];
            return [...folders, ...agents].slice(0, 8);
        },

        /** What follows the last « @ » typed at the end (spaces allowed, one line, 40 signs), or null. */
        mentionQuery() {
            const typed = /(?:^|\s)@([^\n@]{0,40})$/u.exec(this.prompt || '');
            if (!typed) return null;
            if (/\s/.test(typed[1]) && !this.projectLocalFolders().length) return null;
            return typed[1];
        },

        /** The project's folders on my computers, read once per project (24/11). */
        localFolders: [],
        localFoldersFor: null,

        projectLocalFolders() {
            const projectId = this.workFolderId || this.conversation?.meta?.work_folder_id || null;
            if (projectId !== this.localFoldersFor) {
                this.localFoldersFor = projectId;
                this.localFolders = [];
                if (projectId) {
                    api.get(`/companion/projects/${projectId}/local-folders`, {}, { errorHandler: false })
                        .then(response => { if (this.localFoldersFor === projectId) this.localFolders = response.data?.data || []; })
                        .catch(() => {});
                }
            }
            return this.localFolders;
        },

        /** La mention choisit l'Agent, comme le menu, et s'efface du texte ; un dossier reste écrit, « @DOSSIER TEST ». */
        pickMention(item) {
            this.mentionIndex = 0;
            if (item.folder) {
                this.prompt = (this.prompt || '').replace(/@[^\n@]{0,40}$/u, '@' + item.folder.label + ' ');
            } else {
                this.chooseAgent(item.id);
                this.prompt = (this.prompt || '').replace(/@[^\n@]{0,40}$/u, '');
            }
            // The caret after the mention, not at the start: what is typed next follows it (24/11, « @Essai Portia »
            // went to the end of the message).
            // Picked with the mouse, $refs is the list's, not the composer's: the composer keeps the focus, find it there.
            const input = this.$refs.prompt || document.activeElement?.closest?.('x-composer-input');
            this.$nextTick(() => {
                if (input?.setValueAndFocus) input.setValueAndFocus(this.prompt);
                else input?.focus();
                // Once the click is over, the caret at the end again.
                setTimeout(() => input?.caretToEnd?.(), 120);
            });
        },

        /** Le menu Agent du composeur (25/09) : les modes permis, à choisir plutôt qu'à faire défiler. */
        agentModeChoices() {
            const allowed = this.allowedAgentModes();
            return agentModes().filter(mode => !allowed || allowed.has(mode.id));
        },

        chooseAgentMode(id) {
            this.agentPlanning = false;
            this.agentMode = id;
        },

        /**
         * The notches of the mode wheel beside the chosen agent (01/10): what it may do without asking, then
         * « Plan first » when the agent allows it -- turned one notch at a time, as the Studios' Cinéma.
         */
        agentModeWheel() {
            return [...this.agentModeChoices(), ...(this.planningAllowed()
                ? [{ id: PLAN_MODE, label: __('Plan first'), help: __('It prepares a plan and changes nothing.') }] : [])];
        },

        /**
         * An agent's description as the field's hint (01/10): its first clause only, at most one line -- the
         * whole of it ran over two lines of the field and under the text typed.
         */
        shortHint(text) {
            const first = String(text || '').split(/\s[:;—–]\s|\.\s/)[0].trim();
            return first.length > 64 ? `${first.slice(0, 63).trimEnd()}…` : first;
        },

        /** A mode, or planning first: for the next requests, and at once for the Agent the person set to work here. */
        async setAgentModeValue(id) {
            const thread = this.ownWorkHere;
            if (id === PLAN_MODE) this.agentPlanning = true;
            else this.chooseAgentMode(id);
            this.modeToPass = !thread && this.activeRun ? { id, run: this.activeRun } : null;
            if (!thread || thread.mission?.authorization_mode === id) return;
            if (await thread.command('mode', { authorization_mode: id })) return;
            if (thread.errorCode === 'create_new_mission_for_completed_work') {
                // It just ended, or it leads a team that started with another.
                thread.error = '';
                toast.show(__('This choice applies from your next request.'));
            }
        },

        passModeOn() {
            if (this.ownWorkHere && this.modeToPass?.run.conversationId === this.conversation?.id) {
                this.setAgentModeValue(this.modeToPass.id);
            }
        },

        /** Planifier n'apparaît que si un Agent l'autorise. */
        planningAllowed() {
            const allowed = this.allowedAgentModes();
            return !allowed || allowed.has(PLAN_MODE);
        },

        /**
         * Reprendre un plan déjà rendu : la demande revient dans le composeur,
         * sur le mode habituel de l'assistant, et la personne l'envoie. Rien ne
         * part sans elle.
         */
        /**
         * Approving a plan starts the work at once, by the Agent that planned it
         * (decision of 26/09): the approval is the message.
         */
        approvePlan(thread) {
            if (this.hasActiveGeneration || this.agentWorking) return;
            const agentId = thread?.mission?.agent_id;
            if (agentId && this.agents.some(agent => agent.id === agentId)) this.chooseAgent(agentId);
            this.agentPlanning = false;
            this.agentMode = null;
            this.planDeclined = false;
            this.prompt = __('Plan approved: carry it out as planned.');
            this.$nextTick(() => this.submit());
        },

        /** Declining a plan hands the floor back, with a composer that asks for the other idea. */
        planDeclined: false,

        declinePlan() {
            this.planDeclined = true;
            this.$nextTick(() => this.$refs.prompt?.focus());
        },

        acceptPlan(detail) {
            this.agentPlanning = false;
            this.agentMode = null;
            this.prompt = detail?.prompt
                ? `${detail.prompt}\n\n${__('Apply the plan above.')}`
                : __('Apply the plan above.');
            this.$refs.prompt?.focus();
        },

        // The conversation list lives in the shared Recents store (V5), which
        // the sidebar renders. `history` reads and writes it so the pinning,
        // sorting and merging below keep working on the same rows. Hosts that
        // are not the Chat page (editor, floating panel) keep a private list:
        // the store there belongs to another tool.
        localHistory: [],

        get recentsStore() {
            const store = this.$store?.recents;

            return !this.disableHistory && !this.embedded && !this.brainstorm
                && store && store.type === 'conversations'
                ? store
                : null;
        },

        get history() {
            return this.recentsStore ? this.recentsStore.items : this.localHistory;
        },

        set history(items) {
            if (this.recentsStore) {
                this.recentsStore.items = items;
            } else {
                this.localHistory = items;
            }
        },

        get historyLoaded() {
            return this.recentsStore ? this.recentsStore.loaded : true;
        },

        // V5's `config`: media cards read `apps`, the thread reads `tools`,
        // modelPicker.findModel() falls back on `model`.
        config: {
            model,
            apps: options.apps || null,
            tools: TOOLS,
            mediaTypes: options.mediaTypes || [],
            // The connector approval card reads names and icons here.
            connectorTools: options.connectorTools || {},
        },
        tools: TOOLS,
        skippedLabel: options.skippedLabel || __('Skipped'),
        pickedVoiceFallback: options.pickedVoiceFallback || __('Voice chosen'),

        // Le panneau droit, à plusieurs usages comme dans Codex : l'onglet
        // ouvert reste en mémoire quand on ferme, pour rouvrir au même endroit.
        panelTab: 'work',
        panelDeliverables: [],
        /** Les travaux d'Agent de la conversation, pour l'onglet Tâches. */
        panelMissions: [],
        panelDeliverablesFor: null,
        panelAutomations: [],
        panelAutomationsLoaded: false,
        panelBusy: false,
        agentThreadSeen: {},
        historyCursor: null,
        historyLoading: false,
        historyRequest: null,
        loadingConversationId: null,

        assistants: null,
        assistantsCursor: null,
        assistantsLoading: false,
        assistantsLoadFailed: false,
        assistantsRequest: null,

        tree: [],
        map: null,

        files: [],
        maxFiles: 10,
        // Des images de la Bibliothèque jointes par identifiant (library-attachments.js).
        ...libraryAttachmentsState(),
        ...libraryAttachmentsMethods,
        // « Ranger ailleurs » under what a message made (mockup « Chat », lot 2 of « Projets »).
        ...libraryWorkFolderLinkBindings(),

        // Le mode Studio : les pastilles du Studio Image ou Vidéo dans le composeur. Leurs
        // réglages partent avec le message ; l'outil du chat ou l'Agent les applique.
        studioMode: null,
        studioServices: {},
        studioLoading: false,
        /** The Studio settings chosen on another page, for the one message they came with. */
        handedStudio: null,

        async setStudioMode(kind) {
            if (!kind || kind === this.studioMode) {
                this.studioMode = null;
                return;
            }

            this.studioLoading = true;
            try {
                if (!this.studioServices[kind]) {
                    // Le composant du Studio n'est pas dans la page du chat : on le charge ici.
                    const [services] = await Promise.all([
                        api.get(`/studio-models/${kind}`).then(response => response.json()).then(list => list.data || []),
                        kind === 'video'
                            ? import('./video.js').then(({ videoView }) => videoView())
                            : import('./imagine.js').then(({ imagineView }) => imagineView()),
                    ]);
                    this.studioServices = { ...this.studioServices, [kind]: services };
                }
                this.studioMode = kind;
            } catch {
                toast.error(__('Studio mode couldn’t open.'));
            } finally {
                this.studioLoading = false;
            }
        },

        /** Les réglages de l'îlot Studio, dans la forme que le serveur relit (StudioBrief). */
        studioBrief() {
            const island = this.studioMode && this.$root.querySelector('[data-studio-island]');
            const studio = island ? Alpine.$data(island) : null;
            if (!studio?.adapter?.model?.key) {
                return null;
            }

            const params = {};
            for (const [key, value] of Object.entries(studio.params || {})) {
                if (value === null || value === undefined || value === '' || (typeof value === 'object' && !Array.isArray(value))) {
                    continue;
                }
                params[key] = value;
            }

            const { on, ...cinema } = studio.cinema || {};

            return {
                kind: this.studioMode,
                model: studio.adapter.model.key,
                params,
                style: studio.style?.title ? `#${studio.style.title}` : '',
                style_template: studio.style?.template || '',
                cinema: this.studioMode === 'video' && on ? cinema : {},
                negative_prompt: studio.negativePrompt || '',
            };
        },
        prompt: null,
        isProcessing: false,
        activeRun: null,
        runCounter: 0,
        parent: null,
        quote: null,
        contentElement: null,
        isDeleting: false,
        query: '',
        workFolders: [],
        workFoldersLoaded: false,
        workFoldersLoading: false,
        // The search asked last: an answer to an older one is dropped (15/11, typing « Budget » kept the list for « B »).
        workFoldersAsk: 0,
        workFolderQuery: '',
        workFolderTab: 'projects',
        workFolderCreateOpen: false,
        workFolderCreateName: '',
        workFolderCreating: false,
        workFolderCreateError: '',
        // Putting a conversation already under way in a folder moves it there (access may change): previewed, then confirmed.
        folderMove: null,
        folderSettled: null,
        workFolder: null,
        workFolderLoading: false,
        memorySaveDraft: null,
        ...processLaunchMixin(),
        ...followUpsMixin(),

        connectorTools: options.connectorTools || {},
        connectorInterfaces: Boolean(options.connectorInterfaces),
        connectorLabels: options.connectorLabels || {},
        attachmentsExpanded: false,
        reasoning: false,

        /**
         * Height of what the layout already pins above the conversation, a
         * workspace notice for instance. The chat header sits under it rather
         * than on it, and lands at the very top when there is nothing.
         */
        pinnedBarOffset: 0,

        options: null,
        generationControllers: [],
        /** The conversation whose answer the server is writing without this page: opened again, or another tab. */
        answeringOnServer: null,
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

        thinkingLabel,
        processingLabel,
        currentUser,
        embedded: Boolean(options.embedded),
        workspaceKnowledge: {
            details: null,
            enabled: Boolean(options.workspaceKnowledgeEnabled),
            status: 'disabled',
            label: '',
            action: null,
            actionLabel: '',
            actionHint: '',
            actionUrl: options.workspaceKnowledgeLinkEndpoint || null,
        },
        workspaceKnowledgeTimer: null,
        workspaceKnowledgeController: null,
        workspaceKnowledgeDestroyed: false,
        // Hosted outside the Chat: post the message for real, then join the
        // conversation where the answer is written.
        handoff: Boolean(options.handoff),
        // Words put before the message handed to the Chat (14/11: « Make an Agent: » from the Agent's page).
        handoffPrefix: options.handoffPrefix || '',
        placeholderText: options.placeholder || '',
        preserveCurrentUrl: Boolean(options.preserveCurrentUrl),
        disableHistory: Boolean(options.disableHistory),
        // Inside the floating brainstorm panel an answer goes to the host
        // module's field, so that surface swaps the editor's insert/replace
        // pair for a single « use this ». Declared here rather than probed with
        // `typeof` in the template: an identifier missing from the scope throws
        // a ReferenceError that Alpine logs on every single message.
        brainstorm: Boolean(options.brainstorm),
        conversationEndpoint: options.conversationEndpoint || '/ai/conversations',
        historyOpen: false,

        // window.modal.open() resolves a name against the whole document, so two
        // chat instances on one page — the Chat itself plus the floating side
        // panel — would both answer to "attachments" and the first in the DOM
        // would always win. Each instance therefore owns a namespace.
        modalPrefix: options.modalPrefix || '',

        /** The date line above the message at this place of the thread, '' when none is due (18/12). */
        dayBreak(index) {
            const sentAt = at => this.tree[at]?.children?.[this.tree[at].index]?.created_at;

            return dayBreakLabel(index > 0 ? sentAt(index - 1) ?? '' : null, sentAt(index), new Date(), document.documentElement.lang || undefined);
        },

        get hasActiveGeneration() {
            return this.isStreaming || (this.answeringOnServer !== null && this.answeringOnServer === this.conversation?.id);
        },

        /** An answer arrives in this page. */
        get isStreaming() {
            return Boolean(this.activeRun)
                || this.isProcessing
                || this.generationControllers.length > 0
                || (this.conversation?.messages || []).some(message => message.isProcessing && !message.agent);
        },

        messageController(message) {
            const thread = Alpine.store('agentThreads')?.threads?.[message?.id];
            return thread && !thread.disposed && thread.conversationId === this.conversation?.id ? thread : null;
        },

        /**
         * Read from the store, not through the messages: when the chat's live
         * answer is swapped for its saved copy, the Agent's thread is unbound
         * for a render, and "no Agent working" flushed the queue while it
         * still worked (recette 26/09). The thread object survives the swap.
         */
        get activeAgentThreads() {
            const bound = (this.conversation?.messages || []).map(message => this.messageController(message));
            const stored = Object.values(Alpine.store('agentThreads')?.threads || {})
                .filter(thread => thread && !thread.disposed && thread.conversationId === this.conversation?.id);
            return [...new Set([...bound, ...stored])].filter(thread => thread?.isRunning() && thread.canAnswer());
        },

        /** Those the person may stop: the ones they launched. The team speaks to an Agent, its owner ends it (A.1.4). */
        get ownAgentThreads() {
            return this.activeAgentThreads.filter(thread => thread.canSteer());
        },

        /**
         * An Agent hears what is typed now: at work, held, or waiting for a word of the person (essai 15/12).
         * One out of budget still blocks automatic queue delivery until it resolves.
         */
        get agentWorking() {
            return this.activeAgentThreads.some(hears);
        },

        /** What may be joined: what the Agent opens when the message is for one, else what the model reads. */
        get fileTypes() {
            const forAgent = this.agentListens ? this.composerRoute !== 'chat' : this.selectedAgentId;
            return forAgent ? AGENT_TYPES : this.adapter?.file_types || [];
        },

        get fileAccept() {
            return buildFileAccept(this.fileTypes);
        },

        /** The Agent at work is the one the composer writes to: the one chosen here, or any when none is. */
        get agentListens() {
            return this.agentWorking && (!this.selectedAgentId
                || this.activeAgentThreads.some(thread => hears(thread) && this.agentOf(thread)?.id === this.selectedAgentId));
        },

        /** Who hears it: the Agent chosen here, else any at work; among them the last to ask, whose question is on screen (essai 17/12). */
        get listeningThread() {
            const heard = this.activeAgentThreads.filter(hears);
            const chosen = heard.filter(thread => this.selectedAgentId && this.agentOf(thread)?.id === this.selectedAgentId);
            const pool = chosen.length ? chosen : heard;
            return pool.findLast(thread => thread.pendingQuestions?.().length) || pool.at(-1) || null;
        },

        /** The Agent the composer writes to, when this person set it to work: how far it goes alone is theirs to change. */
        get ownWorkHere() {
            const thread = this.agentListens ? this.listeningThread : null;
            return thread?.canSteer?.() ? thread : null;
        },

        /** What the empty composer says while it writes to an Agent at work. */
        agentPlaceholder() {
            const thread = this.listeningThread;
            if (this.pausedThreads.includes(thread)) return __('Write to it and it goes on');
            if (thread?.pendingApprovals?.().length) return __('Allow it, or say what to change');
            if (thread?.pendingQuestions?.().length) return __('Answer here, or on the card');
            return __('Add details to the ongoing work');
        },

        /** While an Agent works, where the words being typed will go is chosen beside them. */
        get composerShowsRoute() {
            return this.agentWorking && !this.queue.length && Boolean(this.prompt?.trim());
        },

        /** An Agent the person may stop is at work: Stop stays within reach, beside Send while they type. */
        get canStopAgent() {
            return this.ownAgentThreads.some(hears);
        },

        /** One familiar Stop button in the composer for both Chat streaming and active Agent work (switches to Send as soon as the user types). */
        get composerShowsStop() {
            return this.hasActiveGeneration || (this.canStopAgent && !this.canSend);
        },

        /** True once stop has been requested on every active Agent thread in this conversation. */
        get isStoppingAgent() {
            return Boolean(
                !this.hasActiveGeneration
                && this.canStopAgent
                && this.ownAgentThreads.every(row => row.isStopping?.())
            );
        },

        get pausableThreads() {
            return this.activeAgentThreads.filter(row => row.canPause?.());
        },

        get pausedThreads() {
            return this.activeAgentThreads.filter(row => row.executionStatus?.() === 'paused');
        },

        /** Held, not ended: « Resume », or any word to it, sets it going again where it was. */
        pauseActiveWork() {
            return Promise.all(this.pausableThreads.map(row => row.pause()));
        },

        resumeActiveWork() {
            return Promise.all(this.pausedThreads.map(row => row.resume()));
        },

        /** Unified Stop handler: cancels the Chat stream when generating, otherwise stops the active Agent. */
        stopActiveWork() {
            if (this.hasActiveGeneration) {
                return this.stopAllGenerations();
            }
            const candidates = this.ownAgentThreads.filter(row => !row.isStopping?.());
            const thread = candidates.find(row => ['queued', 'running', 'reconciliation'].includes(row.executionStatus?.()))
                || candidates[0];
            if (thread) {
                // No window first (audit 22/12): « Resume » undoes it, and the work could end behind the question.
                thread.stop();
            }
        },

        composerRoute: 'chat',
        sendingAgentMessage: false,

        queue: [],
        queuePaused: false,
        queueOpen: true,
        queueDrag: null,
        queueDispatching: false,

        /**
         * La file survit à un rechargement : elle est gardée dans ce navigateur,
         * conversation par conversation (une commodité locale, pas un envoi).
         */
        /**
         * What is being typed survives a reload (essai 17/12: a page reloaded lost it): kept in this tab,
         * conversation by conversation, until it is sent or erased.
         */
        draftKey() { return 'chat-draft:' + (this.conversation?.id || 'new'); },
        restoreDraft() {
            try {
                const kept = sessionStorage.getItem(this.draftKey());
                if (kept && !this.prompt) this.prompt = kept;
            } catch { /* private mode: nothing kept */ }
        },
        keepDraft(text) {
            try {
                if (text && String(text).trim()) sessionStorage.setItem(this.draftKey(), text);
                else sessionStorage.removeItem(this.draftKey());
            } catch { /* private mode */ }
        },

        restoreQueue(was = null) {
            // A new conversation just got its real id: what was queued during its first answer is still waiting.
            if (String(was || '').startsWith('tmp-') && this.queue.length) { this.saveQueue(); return; }
            const id = this.conversation?.id;
            let stored = [];
            try { stored = id ? JSON.parse(localStorage.getItem('chat-queue:' + id) || '[]') : []; } catch { stored = []; }
            this.queue = Array.isArray(stored) ? stored.filter(item => item && typeof item.text === 'string')
                .map(item => ({ id: item.id || crypto.randomUUID(), text: item.text,
                    ...(item.chatKey ? { chatKey: item.chatKey } : {}),
                    ...(item.agentMissionId && item.commandKey ? {
                        agentMissionId: item.agentMissionId, commandKey: item.commandKey,
                        source: item.source === 'composer' ? 'composer' : 'queue',
                        // Sent again, it must be the same gesture word for word, or its key is refused.
                        ...(Array.isArray(item.sources) && item.sources.length ? { sources: item.sources } : {}),
                        ...(item.interrupt === true ? { interrupt: true } : {}),
                    } : {}),
                })) : [];
            // Revenue d'un rechargement, elle attend un geste : le suivi de l'Agent n'est
            // pas encore relu, et rien ne doit partir pendant qu'il travaille peut-être encore.
            this.queuePaused = this.queue.length > 0;
        },

        saveQueue() {
            const id = this.conversation?.id;
            if (!id) return;
            try {
                if (this.queue.length) localStorage.setItem('chat-queue:' + id, JSON.stringify(this.queue.map(
                    ({ id, text, chatKey, agentMissionId, commandKey, source, sources, interrupt }) =>
                        ({ id, text, chatKey, agentMissionId, commandKey, source, sources, interrupt }))));
                else localStorage.removeItem('chat-queue:' + id);
            } catch { /* navigation privée : la file reste dans la page */ }
        },

        /**
         * An Agent of this conversation last seen working and not yet seen done.
         * Thread objects come and go when the chat's answer is saved (the old
         * one is destroyed before the new one reads its mission), so the queue
         * trusts what the threads last reported instead (recette 26/09: it sent
         * a message meant for after the work while the Agent still worked).
         */
        get agentMissionUnsettled() {
            return Object.values(this.agentThreadSeen).some(seen => seen.running && seen.conversationId === this.conversation?.id);
        },

        /** Un message en file part seul quand plus rien ne travaille, dans l'ordre. */
        flushQueue() {
            if (this.queueDispatching || this.queuePaused || !this.queue.length || this.activeAgentThreads.length || this.agentMissionUnsettled || this.hasActiveGeneration || this.prompt?.trim()) return;
            // A precision whose HTTP answer was lost still belongs to its
            // original Agent. Never turn it into a fresh chat request on reload.
            if (this.queue[0].agentMissionId) { this.queuePaused = true; return; }
            // A click on "send now" may still be waiting for the server while
            // the Agent finishes. Never let the automatic flush send it too.
            if (this.queue[0].sending) return;
            const item = this.queue[0];
            item.chatKey ||= crypto.randomUUID();
            item.sending = true;
            this.queueDispatching = true;
            this.saveQueue();
            this.prompt = item.text;
            this.queuedChatItemId = item.id;
            this.$nextTick(async () => {
                try { await this.submit(); }
                finally {
                    item.sending = false;
                    this.queueDispatching = false;
                    this.queuedChatItemId = null;
                    if (this.queue.includes(item)) {
                        if (this.prompt === item.text) this.prompt = '';
                        this.queuePaused = true;
                    }
                    this.saveQueue();
                    this.flushQueue();
                }
            });
        },

        /** « Envoyer maintenant » : à l'Agent qui travaille, comme une précision ; sinon au chat. False: it ended first. */
        async sendQueuedNow(item) {
            // The queue's own row: Alpine tells it from the object it was made of, and a message sent stayed listed.
            item = this.queue.find(row => row.id === item.id);
            if (!item || item.sending || this.queueDispatching) return;
            const thread = item.agentMissionId
                ? (this.conversation?.messages || []).map(message => this.messageController(message))
                    .find(candidate => candidate?.missionId === item.agentMissionId)
                : this.listeningThread;
            if (!thread) {
                if (item.agentMissionId) {
                    this.queuePaused = true;
                    toast.show(__('Where this detail went must be checked before sending again.'));
                    return;
                }
                this.queue = [item, ...this.queue.filter(row => row !== item)];
                this.queuePaused = false;
                this.flushQueue();
                return;
            }
            this.queueDispatching = true;
            item.sending = true;
            try {
                item.agentMissionId ||= thread.missionId;
                item.commandKey ||= crypto.randomUUID();
                this.saveQueue();
                thread.say?.(item);
                if (await thread.command('message', {
                    text: item.text,
                    ...(item.sources?.length ? { sources: item.sources } : {}),
                    ...(item.interrupt ? { interrupt: true } : {}),
                }, { idempotencyKey: item.commandKey })) {
                    this.queue = this.queue.filter(row => row !== item);
                    // Written just now, it is read in the thread; from the queue, one is told where it went.
                    if (item.source !== 'composer') toast.success(__('Sent to the Agent.'));
                } else if (thread.errorCode === 'create_new_mission_for_completed_work') {
                    // The Agent crossed the finish line during the request. A
                    // fresh chat turn is the only truthful destination now.
                    thread.error = '';
                    await thread.refresh();
                    item.sending = false;
                    for (const field of ['agentMissionId', 'commandKey', 'sources', 'documents', 'interrupt']) delete item[field];
                    if (item.source === 'composer') {
                        if (!this.prompt?.trim()) {
                            this.queue = this.queue.filter(row => row !== item);
                            this.composerRoute = 'chat';
                        } else {
                            this.queuePaused = true;
                            toast.show(__('The Agent has finished. Your message stays in the chat’s queue.'));
                        }
                    } else {
                        this.queue = [item, ...this.queue.filter(row => row !== item)];
                        this.queuePaused = false;
                        toast.show(__('The Agent has finished. Your message will be sent in the chat.'));
                    }
                    return false;
                } else {
                    // The request may have reached the server even if its reply
                    // was lost. Keep the text and require a deliberate retry.
                    this.queuePaused = true;
                }
            } finally {
                thread.say?.(null);
                item.sending = false;
                this.queueDispatching = false;
                this.saveQueue();
                this.flushQueue();
            }
        },

        /** What waits. A message on its way to the Agent is read in the thread: it is listed only if it did not get there. */
        get waitingQueue() {
            return this.queue.filter(item => !(item.sending && item.agentMissionId));
        },

        /** Modifier un message en file : il revient dans le composeur. */
        editQueued(item) {
            if (item.commandKey || item.chatKey) return;
            this.queue = this.queue.filter(row => row !== item);
            this.prompt = item.text;
            this.$nextTick(() => this.$refs.prompt?.focus());
        },

        removeQueued(item) {
            if (item.commandKey || item.chatKey) return;
            this.queue = this.queue.filter(row => row !== item);
        },

        clearQueue() {
            // A sent precision may already be accepted despite a lost reply.
            // Keep its receipt key visible until the original destination resolves.
            this.queue = this.queue.filter(item => item.commandKey || item.chatKey);
        },

        moveQueued(from, to) {
            if (from === null || from === to) return;
            const [item] = this.queue.splice(from, 1);
            this.queue.splice(to, 0, item);
            this.queueDrag = null;
        },

        resumingMessageId: null,

        prepareMessageResume(message) {
            const thread = this.messageController(message);
            if (!thread?.canSteer()) return;
            this.resumingMessageId = message.id;
            this.prompt = thread.resumeInstruction();
            this.$nextTick(() => this.$refs.prompt?.focus());
        },

        messageRequests(message) {
            const thread = this.messageController(message);
            if (!thread) return message.requests || [];
            // Every pending question of the Agent goes in one card, as in Atoms' Goal mode (26/09).
            const questions = thread.pendingQuestions();
            return [
                ...(questions.length ? [{ id: 'questions:' + questions.map(operation => operation.id).join(','), type: 'questions', operations: questions }] : []),
                ...thread.pendingApprovals().map(operation => ({ id: operation.id, type: 'approval', operation })),
            ];
        },

        /**
         * True while an Agent attached to this message is running, loading, or waiting on
         * an approval/question card, keeping footer actions and ↳ follow-ups out of the way.
         */
        hasPendingAgentWork(message) {
            if (!message) return false;
            if (this.messageRequests(message).length > 0) return true;
            const thread = this.messageController(message);
            if (!thread) return false;
            if (thread.isRunning()) return true;
            return Boolean(thread.missionId && !thread.mission && !thread.gone && !thread.error && thread.state !== 'unavailable' && thread.state !== 'continued');
        },

        /**
         * An agent's questions in the shape of an ask_questions tool part, so
         * V5's questions card (cards/questions.twig) renders and pages them.
         * Nothing is preselected, and an answer of one's own is always possible.
         */
        agentQuestionPart(message, operations) {
            const thread = this.messageController(message);

            return {
                params: {
                    questions: operations.flatMap(operation => thread.askedIn(operation)).map(asked => ({
                        id: asked.key,
                        question: asked.question,
                        options: asked.options.map(label => ({ label })),
                        multiple: asked.multiple,
                        allow_other: true,
                    })),
                },
                result: null,
            };
        },

        /**
         * « Allow all » (17/11): one sentence gave twelve cards to click one by one. Allows exactly the cards
         * shown, one after the other; unlike « Always for this work », later actions still ask.
         */
        async allowAllRequests(message) {
            const thread = this.messageController(message);
            if (!thread?.canAnswer() || thread.busy) return;
            for (const operation of [...thread.pendingApprovals()]) {
                thread.refusals[operation.id] = '';
                thread.blanket[operation.id] = false;
                await thread.decide(operation, true);
            }
        },

        async respondToMessage(message, request, response) {
            const thread = this.messageController(message);
            if (!thread?.canAnswer() || thread.busy) return;
            if (request.type === 'questions') {
                // A skipped question still needs an answer, or the Agent keeps waiting.
                const reply = key => {
                    const answer = (response.answers || []).find(row => row.id === key) || {};
                    return { selected: answer.selected || [],
                        text: answer.other || ((answer.selected || []).length ? '' : __('No preference: use your judgment.')) };
                };
                for (const operation of request.operations) {
                    const [first, ...more] = thread.askedIn(operation).map(asked => reply(asked.key));
                    await thread.answer(operation, first.selected, first.text, more);
                }
            } else if (request.type === 'approval') {
                thread.refusals[request.id] = response.reason || '';
                thread.blanket[request.id] = response.always === true;
                await thread.decide(request.operation, response.approve === true, response.edits || null);
            }
        },

        get canContinueConversation() {
            if (!this.conversation || this.conversation.is_temporary) {
                return true;
            }

            return this.conversation.access?.capabilities?.edit !== false;
        },

        get canShareConversation() {
            return this.conversation?.access?.capabilities?.share !== false;
        },

        get canTrashConversation() {
            return this.conversation?.access?.capabilities?.trash !== false;
        },

        getToolParamDetail(p) {
            if (p.detail) return String(p.detail);
            if (isConnectorTool(p.name)) {
                return null;
            }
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

            const paramKey = this.tools[p.name]?.display_param;
            const val = paramKey && (p.params?.[paramKey] || p.params?.file);
            return val != null ? String(val).trim() : null;
        },

        getToolLabel(p, isProcessing) {
            if (p.label) return String(p.label);
            // An answered Composio approval reads like a connector's: « — declined ».
            if (isConnectorTool(p.name) || (isComposioTool(p.name) && this.getApprovalResult(p))) {
                return this.getConnectorToolLabel(p, isProcessing);
            }
            // A creation for a page that waits for the price to be agreed made nothing yet (e12).
            if (typeof p.result === 'string' && p.result.includes('"needs_approval":true')) {
                return __('Price given, waiting for your go-ahead');
            }
            if (isProcessing && p.result === null) {
                return this.tools[p.name]?.processing_label || prettifyToolName(p.name, true);
            }
            return this.tools[p.name]?.label || prettifyToolName(p.name, false);
        },

        getToolIcon(p) {
            return isConnectorTool(p.name)
                ? 'ti-plug-connected'
                : (this.tools[p.name]?.icon || 'ti-tool');
        },

        isConnectorTool(name) {
            return isConnectorTool(name);
        },

        isApprovalTool(name) {
            return isApprovalTool(name);
        },

        /**
         * "Linear · Search issues" for a connector tool. A tool whose
         * connection has since been removed is no longer in the map, and
         * falls back to a generic name rather than its generated key.
         */
        getConnectorToolName(p) {
            if (isComposioTool(p.name)) {
                return prettifyToolName(p.name, false);
            }

            const tool = this.connectorTools?.[p.name];

            return tool
                ? `${tool.connector} · ${tool.name}`
                : (this.connectorLabels.tool || p.name);
        },

        getConnectorToolLabel(p, isProcessing) {
            const name = this.getConnectorToolName(p);
            const labels = this.connectorLabels;

            if (p.result === null || p.result === undefined) {
                return isProcessing && labels.using ? labels.using.replace(':name', name) : name;
            }

            const result = this.getApprovalResult(p);

            if (result?.approved === false && labels.declined) {
                return labels.declined.replace(':name', name);
            }

            if (result?.error && labels.failed) {
                return labels.failed.replace(':name', name);
            }

            return name;
        },

        /**
         * The id of the connector interface that shows this call's result,
         * if it has one: carried on the fenced result the model read, as
         * view="…", also inside an approved call's answer.
         */
        getConnectorView(p) {
            if (!this.connectorInterfaces || !isConnectorTool(p.name) || typeof p.result !== 'string') {
                return null;
            }

            const text = this.getApprovalResult(p)?.result ?? p.result;
            const match = typeof text === 'string'
                ? text.match(/^<connector_result source="[^"]*" view="([0-9a-f-]{36})">/)
                : null;

            return match ? match[1] : null;
        },

        /**
         * The outcome of an approved or denied connector call, or null for
         * one that ran without asking -- its result is the tool's own text.
         */
        getApprovalResult(p) {
            try {
                const result = JSON.parse(p.result);
                return result && typeof result === 'object' && 'approved' in result ? result : null;
            } catch (e) {
                return null;
            }
        },

        /**
         * A connector's interface writing a message for the user
         * (ui/message). Put in the composer, not sent: the user reads it,
         * finishes it and sends it themselves, so an interface can never
         * speak for them. Refused while a reply is being written or while the
         * user has something of their own in the composer.
         */
        sendFromInterface({ text, resolve, reject }) {
            if (this.hasActiveGeneration) {
                reject('A reply is still being written.');
                return;
            }

            if (this.prompt && this.prompt.trim()) {
                reject('The user is writing a message.');
                return;
            }

            this.prompt = text;
            this.$nextTick(() => this.$refs.prompt?.focus?.());
            resolve();
        },

        /**
         * Whether there is anything to send. Text is the usual case, but an
         * attachment, a recording or a set of Canvas comments is a message in
         * its own right and needs no prompt to go with it.
         */
        get canSend() {
            return !!(this.prompt && this.prompt.trim())
                || this.files.length > 0
                || !!this.recording
                || (this.$store?.canvas?.comments?.length || 0) > 0
                // To an Agent at work, a document of the Library goes without a word.
                || (this.agentWorking && this.composerRoute !== 'chat' && (this.libraryAttachments?.length || 0) > 0);
        },

        /**
         * Opens a Canvas document from its card. The contents are fetched here
         * rather than carried in the tool result, which keeps the document out
         * of the history the model re-reads on every turn.
         */
        async openCanvas(card) {
            if (!card?.id) {
                return;
            }

            const store = this.$store?.canvas;

            // Turning Canvas off leaves the cards of past conversations in
            // place; without this the click would do nothing at all.
            if (!store?.isAvailable) {
                toast.error(__('Canvas is not available.'));
                return;
            }

            store.openPending(card.title);

            try {
                // The card is the document as it stood at that turn, so it
                // opens at its own revision rather than at the latest.
                const path = card.version
                    ? `/library/artifacts/${card.id}/versions`
                    : `/library/artifacts/${card.id}`;

                const res = await api.get(path);
                store.open(res.data, card.version);
            } catch (err) {
                store.close();
                toast.error(__('Could not open the document.'));
            }
        },

        /**
         * A text deliverable opens in this chat as it stands today, corrections made in the editor included. Someone
         * who may only read the conversation opens the chat's copy.
         */
        async openAgentCanvas(file) {
            const store = this.$store?.canvas;
            if (!file?.id || !store?.isAvailable) return;
            const title = file.name || file.path?.split('/').pop();
            const missionId = file.missionId || file.mission_id;
            let shown = { id: file.canvasArtifactId || file.canvas_artifact_id, version: file.canvasVersion || file.canvas_version };
            if (missionId) {
                store.openPending(title);
                shown = await api.post(`/missions/${missionId}/artifacts/${file.id}/canvas`, {},
                    { headers: { 'Idempotency-Key': crypto.randomUUID() }, errorHandler: false })
                    .then(response => response.data, () => shown);
            }
            if (!shown.id) {
                store.close();
                toast.error(__('Could not open the document.'));
                return;
            }
            await this.openCanvas({ id: shown.id, version: shown.version, title });
        },

        openAgentMedia(file) {
            this.$store?.canvas?.openMedia(file);
        },

        /* ---- staged Canvas comments -------------------------------------- */

        removeComment(id) {
            this.$store?.canvas?.unstage(id);

            // Unwrap the marks so the passage returns to plain text. A passage
            // that crossed element boundaries is several marks.
            for (const mark of this.commentMarks(id)) {
                mark.replaceWith(...mark.childNodes);
            }
        },

        clearComments() {
            for (const note of [...(this.$store?.canvas?.comments || [])]) {
                this.removeComment(note.id);
            }
        },

        commentMarks(id) {
            return document.querySelectorAll(
                `.canvas-highlight[data-comment-id="${CSS.escape(String(id))}"]`
            );
        },

        /** Ties a row in the stack to its passage in the document. */
        emphasizeComment(id, on) {
            for (const mark of this.commentMarks(id)) {
                mark.classList.toggle('is-active', on);
            }
        },

        revealComment(id) {
            this.commentMarks(id)[0]
                ?.scrollIntoView({ behavior: 'smooth', block: 'center' });
        },

        /**
         * The clarifying-questions (or voice) call the turn is parked on.
         *
         * Derived rather than stored: it follows whichever branch is on
         * screen. Only the last message on the visible branch can be answered.
         */
        get pendingQuestions() {
            if (this.hasActiveGeneration) {
                return null;
            }

            const msg = this.getLastMessage();

            if (!msg || msg.role !== 'assistant' || msg.isProcessing) {
                return null;
            }

            const part = (msg.parts || []).find(
                p => isToolPart(p)
                    && isInteractiveTool(p.name)
                    && !p.result
            );

            return part ? { messageId: msg.id, part } : null;
        },

        /** The answers already given to the actions of one message that wait for a yes or a no together. */
        approvalAnswers: {},

        /**
         * Actions asked together are answered together, in one go: each answer is held here until the last one.
         * Returns what leaves, or null while some still wait.
         */
        gatherAnswers(messageId, callId, payload) {
            const waiting = (this.findMessage(messageId)?.parts || [])
                .filter(part => isToolPart(part) && isApprovalTool(part.name) && !part.result);
            if (!callId || waiting.length < 2) return payload;
            this.approvalAnswers = { ...this.approvalAnswers, [callId]: payload };
            if (waiting.some(part => !this.approvalAnswers[part.id])) return null;
            const calls = Object.fromEntries(waiting.map(part => [part.id, this.approvalAnswers[part.id]]));
            this.approvalAnswers = {};
            return { calls };
        },

        reconsiderAnswer({ callId }) {
            const { [callId]: _, ...others } = this.approvalAnswers;
            this.approvalAnswers = others;
        },

        isAnswerable(msg) {
            return !!msg && this.pendingQuestions?.messageId === msg.id;
        },

        /** Which card is open, so the message can name what it is waiting on. */
        get pendingPrompt() {
            const name = this.pendingQuestions?.part?.name || null;
            return isApprovalTool(name) ? 'approval' : name;
        },

        /** The voice the user picked, read back from the resolved call. */
        pickedVoiceName(part) {
            try {
                return JSON.parse(part.result)?.name || this.pickedVoiceFallback;
            } catch (e) {
                return this.pickedVoiceFallback;
            }
        },

        /** True when the user closed the card instead of answering it. */
        isDeclined(part) {
            try {
                return JSON.parse(part.result)?.declined === true;
            } catch (e) {
                return false;
            }
        },

        /** Question -> answer rows for an answered call. */
        summarize(part) {
            let result;

            try {
                result = JSON.parse(part.result);
            } catch (e) {
                return [];
            }

            return (result?.answers || []).map(answer => {
                const picked = [...(answer.selected || [])];

                if (answer.other) {
                    picked.push(/^\d{4}-\d{2}-\d{2}$/.test(answer.other)
                        ? new Date(`${answer.other}T12:00`).toLocaleDateString(document.documentElement.lang || undefined, { day: 'numeric', month: 'long', year: 'numeric' })
                        : answer.other);
                }

                return {
                    question: answer.question,
                    answer: picked.length ? picked.join(', ') : this.skippedLabel,
                };
            });
        },

        /**
         * Send the answers back as the pending call's result. Not a new user
         * message: it resumes the parked turn, so it goes out with parent_id
         * pointing at the message that asked, and no content.
         */
        async submitAnswers({ messageId, callId = null, payload: given }) {
            if (this.hasActiveGeneration || !this.conversation || !messageId) {
                return;
            }
            const payload = this.gatherAnswers(messageId, callId, given);
            if (!payload) return;

            const runnableModel = this.resolveRunnableModel(this.adapter?.model?.key);
            if (!runnableModel) {
                return;
            }

            const data = new FormData();
            data.append('model', runnableModel);
            this.rememberModel();
            data.append('parent_id', messageId);
            data.append('answers', JSON.stringify(payload));
            appendReasoningToFormData(data, this.reasoning);

            if (this.assistant?.id) {
                data.append('assistant_id', this.assistant.id);
            }

            this.isProcessing = true;
            this.startActiveRun({
                parentId: messageId,
                addUser: false,
                restorePrompt: false,
            });

            return this.ask(data);
        },

        /**
         * Close a questions card without answering it. The pending call is
         * resolved server-side (a call with no output is invalid history on
         * every provider) but nothing is generated.
         */
        async dismissQuestions({ messageId }) {
            if (this.hasActiveGeneration || !this.conversation || !messageId) {
                return;
            }

            const msg = this.findMessage(messageId);

            try {
                const response = await api.post(
                    `/ai/conversations/${this.conversation.id}/messages/${messageId}/dismiss`
                );

                // Swapping in the resolved parts clears pendingQuestions, which
                // is what brings the composer back.
                if (msg && response.data?.parts) {
                    msg.parts = response.data.parts;
                }

                this.setConversationState(this.conversation, ItemState.UNREAD);
                this.$nextTick(() => this.$refs.prompt?.focus());
            } catch (error) {
                this.error(error);
            }
        },

        /**
         * A linked child answers on the server, not in this tab (16/12): read
         * it again until it has, so the answer appears without a reload.
         */
        followServerRun(id, missed = 0) {
            clearTimeout(this._serverRunTimer);
            this.answeringOnServer = id;
            this.markAnswering(true);
            this._serverRunTimer = setTimeout(async () => {
                if (this.conversation?.id !== id || this.isStreaming) {
                    this.answeringOnServer = null;
                    return;
                }

                try {
                    const response = await api.get(`/library/conversations/${id}`, {}, { errorHandler: false, cache: 'no-store' });
                    // Stopped by the person while this page was reading it.
                    if (this.answeringOnServer !== id) return;
                    if (this.conversation?.id !== id || this.isStreaming) {
                        this.answeringOnServer = null;
                        return;
                    }

                    const loaded = this.normalizeConversation({ ...response.data, messages_loaded: true });
                    this.applyConversationUpdate(loaded);

                    const keepUrl = this.preserveCurrentUrl;
                    this.preserveCurrentUrl = true;
                    try {
                        this.select(loaded);
                    } finally {
                        this.preserveCurrentUrl = keepUrl;
                    }

                    if (this.$store.recents?.find(id)) {
                        this.$store.recents.upsert(response.data);
                    }

                    if (isInFlight(loaded.state)) {
                        this.followServerRun(id);
                    } else {
                        this.answeringOnServer = null;
                    }
                } catch (_) {
                    // A connection lost for a moment is not the end of the answer.
                    if (missed < 5 && this.conversation?.id === id) return this.followServerRun(id, missed + 1);
                    this.answeringOnServer = null;
                    this.markAnswering(false);
                }
            }, 3000);
        },

        /**
         * An answer the server is writing without this page reads as under way, never as one that failed (essai
         * 25/12). Kept on the message: a condition that also reads the thread would show the state before.
         */
        markAnswering(underWay) {
            const last = this.getLastMessage();
            if (last?.role === 'assistant' && !last.agent) last.answering = underWay;
        },

        /**
         * « New conversation » on a linked-conversation card (16/12). The
         * choice resolves the card without resuming this turn; the server
         * creates the child and starts it on the brief. The child joins the
         * sidebar at once, under this conversation.
         */
        async startLinkedConversation({ messageId }) {
            if (this.hasActiveGeneration || !this.conversation || !messageId) {
                return;
            }

            const msg = this.findMessage(messageId);

            try {
                const response = await api.post(
                    `/ai/conversations/${this.conversation.id}/messages/${messageId}/dismiss`,
                    { answers: { choice: 'new', model: this.resolveRunnableModel(this.adapter?.model?.key) } }
                );

                if (msg && response.data?.parts) {
                    msg.parts = response.data.parts;
                }

                this.setConversationState(this.conversation, ItemState.COMPLETED);

                const part = (response.data?.parts || []).find(p => p.name === 'propose_conversation' && p.result);
                const childId = JSON.parse(part?.result || '{}').conversation_id;

                if (childId) {
                    const child = await api.get(`/library/conversations/${childId}`, {}, { cache: 'no-store' });
                    this.$store.recents?.upsert(child.data);
                }
            } catch (error) {
                this.error(error);
            }
        },

        /**
         * Mirror the state the server puts on the conversation while a message
         * streams, so the Recents dot tracks it without a refetch.
         */
        setConversationState(conversation, state) {
            if (!conversation || String(conversation.id || '').startsWith('tmp-')) {
                return;
            }

            conversation.state = state;

            const row = (this.history || []).find(item => item.id === conversation.id);

            if (row && row !== conversation) {
                row.state = state;
            }
        },

        /**
         * True for the first turn of a conversation the preset wizard started:
         * a user message nobody typed, whose body is the wizard's answers.
         */
        isPresetSeed(message) {
            return (message?.parts || []).some(part => part.type === 'preset');
        },

        /** A preset conversation whose seed turn was never answered. */
        get canResumePreset() {
            if (this.hasActiveGeneration) {
                return false;
            }

            const last = this.getLastMessage();

            return !!last && last.role === 'user' && this.isPresetSeed(last);
        },

        /** Generate a reply to an existing message (the regenerate path). */
        generateFrom(messageId) {
            if (this.hasActiveGeneration || !messageId) {
                return;
            }

            const runnableModel = this.resolveRunnableModel(this.adapter?.model?.key);
            if (!runnableModel) {
                return;
            }

            const data = new FormData();
            data.append('parent_id', messageId);
            data.append('model', runnableModel);
            this.rememberModel();
            appendReasoningToFormData(data, this.reasoning);

            this.isProcessing = true;
            this.startActiveRun({
                parentId: messageId,
                addUser: false,
                restorePrompt: false,
            });

            return this.ask(data);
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
                // Failure texts are stored in English and read in the person's language.
                const message = g.part?.message || '';
                return message ? __(message) : __('Error');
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
                    // Done, but the answer still works: never the past tense on a line that says « now » (audit 22/12).
                    if (last.result != null) return this.thinkingLabel;
                    return this.getToolLabel(last, isProcessing);
                }
                return this.processingLabel;
            }

            // Once done, the group is named by what was done, not by « Thinking… ».
            const lastTool = [...g.parts].reverse().find(p => ['tool', 'tool_call'].includes(p.type));
            if (lastTool) return this.getToolLabel(lastTool, isProcessing);
            const lastReasoning = [...g.parts].reverse().find(p => ['thinking', 'reasoning'].includes(p.type));
            if (lastReasoning) return this.getReasoningSummary(lastReasoning);
            return this.processingLabel;
        },

        // The model's reasoning notes are not shown (11/12): they come in English whatever the user's
        // language. A neutral label says the model is at work.
        getReasoningSummary() {
            return this.thinkingLabel;
        },

        generationPhaseLabel(phase, fallback = null) {
            if (this.launchingProcess && ['accepted', 'preparing', 'context', 'model', 'reasoning', 'tool'].includes(phase)) {
                return __('Preparing « :name »…', { ':name': this.launchingProcess.name });
            }
            if (fallback && String(fallback).trim() !== '') {
                return fallback;
            }

            const labels = {
                accepted: __('Message sent.'),
                preparing: __('Preparing the response...'),
                context: __('Reading the context...'),
                compacting: __('Summarizing earlier conversation...'),
                model: this.thinkingLabel,
                reasoning: this.thinkingLabel,
                tool: __('Checking tools...'),
                writing: __('Writing the response...'),
                finalizing: __('Finalizing...'),
                failed: __('The response couldn’t be generated.'),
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
            idempotencyKey = null,
            queuedItemId = null,
            files = [],
            libraryAttachments = [],
            recording = null,
        } = {}) {
            const conversation = this.ensureConversationForRun();
            const run = {
                id: this.createTemporaryId('run'),
                idempotencyKey: idempotencyKey || createIdempotencyKey(),
                queuedItemId,
                originalPrompt: String(prompt || ''),
                quote,
                files,
                libraryAttachments,
                recording,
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
            this.modeToPass = null;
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

        stopActiveRun({ failed = false } = {}) {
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
                    if (Array.isArray(assistantMessage.parts)) {
                        for (const p of assistantMessage.parts) {
                            if ((p?.type === 'tool' || p?.type === 'tool_call') && p?.name === 'workflow' && typeof p?.result === 'string') {
                                try {
                                    const parsed = JSON.parse(p.result);
                                    if (parsed?.run?.id && ['saved_document', 'retried', 'stopped', 'answered'].includes(parsed?.status)) {
                                        window.dispatchEvent(new CustomEvent('process-run-updated', {
                                            detail: { runId: parsed.run.id, folderId: parsed.run.folder_id || this.selectedWorkFolderId || '' },
                                        }));
                                    }
                                } catch {
                                    // Non-JSON workflow output ignored.
                                }
                            }
                        }
                    }
                }
            }

            // Optimistic bubbles the server never acknowledged are dropped:
            // left in place they hid the real thread behind a second root on
            // the next send. The failed assistant bubble is kept only when it
            // has a persisted parent to retry from.
            // A refresh may already have replaced the thread with the server
            // copy; only what is still in the map is ours to remove.
            // Received, then lost before it was saved: the thread read again after the failure does not have it.
            const saved = run.userAccepted && (!run.userMessageId || Boolean(this.findMessage(run.userMessageId)));
            const keptId = failed && saved ? run.assistantTempId : null;
            const orphaned = this.activeRunMessageIds().filter(id => id !== keptId && this.map?.has(id));
            const anchor = this.map?.has(keptId) ? keptId : this.lastPersistedMessageId();
            if (orphaned.length > 0) {
                const conversation = this.findConversation(run.conversationId) || this.conversation;
                if (conversation?.messages) {
                    conversation.messages = conversation.messages.filter(message => !orphaned.includes(message.id));
                }
                orphaned.forEach(id => this.map?.delete(id));
            }

            if (run.restorePrompt && !saved && !run.queuedItemId) {
                this.prompt = [run.originalPrompt, this.prompt].filter(Boolean).join('\n\n');
                this.files = [...new Set([...run.files, ...this.files])];
                this.libraryAttachments = [...new Set([...run.libraryAttachments, ...this.libraryAttachments])];
                this.recording ||= run.recording;
                this.quote ||= run.quote;
            }

            if (run.queuedItemId && saved) {
                this.queue = this.queue.filter(item => item.id !== run.queuedItemId);
                this.saveQueue();
            }

            this.activeRun = null;

            if (orphaned.length > 0 && this.map) {
                this.generateTree(anchor);
            }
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

                if (isInFlight(loaded.state)) {
                    this.followServerRun(loaded.id);
                }
            } catch (error) {
                console.error('Unable to load conversation.', error);
                toast.error(__('Couldn’t load this conversation.'));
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

        showScrollButton: false,
        scrollThreshold: 180,

        init() {
            services.forEach(service => {
                service.models.forEach(model => {
                    let adapter = this.buildAdapter(service, model);
                    this.adapters.push(adapter)
                });
            });

            this.sortAdapters();

            this.contentElement = this.$refs.messages || document.getElementById('content');
            // Qui lit en bas reste en bas quand un Agent ajoute une étape ou une création : sa ligne
            // en direct restait sous le pli pendant les longues attentes (recette 27/09). Qui est
            // remonté lire n'est jamais déplacé.
            this._followBottom = true;
            this._onContentScroll = () => {
                this.followAfterScroll();
                this.updateScrollButton();
            };
            this.contentElement?.addEventListener('scroll', this._onContentScroll, { passive: true });
            // Qui agit dans le fil (menu d'une carte d'accord, champ à modifier) n'est plus suivi : le minuteur
            // redescendait le fil chaque seconde et le clic tombait à côté (recette 27/09). Redescendre en bas le reprend.
            // Writing under the thread is not acting in it: the answer went on out of sight (audit 22/12).
            this._pauseFollow = event => { if (!this.$refs.dock?.contains(event?.target)) this._followBottom = false; };
            this.contentElement?.addEventListener('pointerdown', this._pauseFollow, { passive: true });
            this.contentElement?.addEventListener('focusin', this._pauseFollow);
            // Going up with a wheel or a trackpad is reading: the thread stops following at the first step.
            this.contentElement?.addEventListener('wheel', event => { if (event.deltaY < 0) this._followBottom = false; }, { passive: true });
            // A composer hosted on another page (Veille) has no thread there: the page is not
            // a conversation to keep at its bottom, it opened at its foot and could not be scrolled (01/10).
            if (this.contentElement && typeof MutationObserver === 'function' && !this.handoff) {
                let queued = false;
                this._followObserver = new MutationObserver(() => {
                    // The home page is no thread: its placeholder typing kept it at its foot on a phone (23/11).
                    if (queued || !this._followBottom || !this.conversation) return;
                    queued = true;
                    requestAnimationFrame(() => {
                        queued = false;
                        const el = this.contentElement;
                        if (el && this._followBottom && el.scrollHeight > el.clientHeight) el.scrollTop = el.scrollHeight;
                    });
                });
                this._followObserver.observe(this.contentElement, { childList: true, subtree: true, characterData: true });
            }
            // What stands under the thread grows (the process card opens its gestures): who reads at the bottom
            // stays there, or the last card's buttons went under it (essai 17/12).
            if (this.$refs.dock && typeof ResizeObserver === 'function') {
                this._dockObserver = new ResizeObserver(() => {
                    const el = this.contentElement;
                    if (el && this._followBottom && this.conversation && el.scrollHeight > el.clientHeight) el.scrollTop = el.scrollHeight;
                });
                this._dockObserver.observe(this.$refs.dock);
            }
            this.measurePinnedBarOffset();
            this._onPinnedBarResize = () => this.measurePinnedBarOffset();
            window.addEventListener('resize', this._onPinnedBarResize, { passive: true });
            // Un automatisme écrit dans la conversation sans que la page le sache.
            this._automationTimer = setInterval(() => this.refreshFromAutomation(), 60000);
            this._onVisible = () => { if (!document.hidden) this.refreshFromAutomation(); };
            document.addEventListener('visibilitychange', this._onVisible);

            // The workspace notice above the conversation only appears once its
            // capability answers, well after this runs. Measured then, the
            // actions would keep the height they saw at load and slide under it.
            if (this.contentElement && typeof MutationObserver === 'function') {
                this._pinnedBarObserver = new MutationObserver(
                    () => this.measurePinnedBarOffset()
                );
                this._pinnedBarObserver.observe(this.contentElement, { childList: true });
            }
            // V5's opening order (`?model`, recommendation, last used, the
            // assistant's, the default); a catalogue without that default
            // still opens on something the plan grants.
            if (!this.applyModel(this.findModel())) {
                this.applyModel(this.firstGrantedAdapter()?.model.key);
            }

            // The editor follows the side chat's model for its own actions.
            if (this.embedded) {
                const announce = adapter => adapter && window.dispatchEvent(new CustomEvent('avatawork:embedded-chat-model-selected', {
                    detail: { model: adapter.model.key, adapter },
                }));
                this.$watch('adapter', announce);
                announce(this.adapter);
            }
            if (!this.embedded && !this.brainstorm) {
                this._onAgentThread = event => this.followAgentThread(event.detail || {});
                window.addEventListener('agent-thread-refreshed', this._onAgentThread);
                this._onProcessThreadSync = () => this.refreshProcessThread();
                window.addEventListener('process-run-updated', this._onProcessThreadSync);
                window.addEventListener('process-thread-sync', this._onProcessThreadSync);
                // Back to this page: the browser shows it as it was left.
                window.addEventListener('avatawork:bfcache-restored', this._onProcessThreadSync);
                this._onTaskChangedSync = event => {
                    if (event?.detail?.task?.metadata?.process_run) {
                        setTimeout(() => this.refreshProcessThread(), 180);
                    }
                };
                window.addEventListener('task-changed', this._onTaskChangedSync);
                // Changer de conversation change ce que le panneau montre.
                this.$watch('conversation?.id', () => { if (this.panelOpen()) this.loadPanel(this.panelTab); });
                // The head bar's "…" menu and other right panes (task, details, canvas) change #sidebar state.
                window.addEventListener('sidebar-change', () => {
                    this.sidebarVersion += 1;
                    if (this.panelOpen()) this.loadPanel(this.panelTab);
                });
            }
            this.fetchWorkspaceKnowledgeCapability();
            if (!this.embedded && !this.brainstorm) { this.loadAgents(); }
            // Un Agent lancé depuis la carte d'une réponse : son suivi se rattache à ce message.
            this._onAgentCallBound = event => {
                const message = (this.conversation?.messages || []).find(entry => entry.id === event.detail?.messageId);
                if (message && message.agent?.mission_id !== event.detail.missionId) {
                    message.agent = { state: 'running', mission_id: event.detail.missionId, embedded: true };
                }
            };
            window.addEventListener('agent-call-bound', this._onAgentCallBound);
            // Optional chaining: a workspace with no model at all has no adapter.
            this.$watch('adapter?.model?.key', () => this.fetchWorkspaceKnowledgeCapability());
            // La file part d'elle-même quand l'Agent et le chat ont fini.
            this.$watch(() => [this.agentWorking, this.agentMissionUnsettled, this.hasActiveGeneration, this.queuePaused, this.queue.length].join(), () => this.flushQueue());
            this.$watch(() => JSON.stringify(this.queue), () => this.saveQueue());
            this.$watch(() => this.hasActiveGeneration, busy => {
                if (busy) return;
                this.followCreatedProject();
                this.catchUpProcessThread();
            });
            // While an Agent works, the next message waits for it by default (as in Atoms).
            // As with Claude (essai 15/12): while an Agent works, what one types goes to it, not after it.
            this.$watch(() => this.agentListens, listens => { this.composerRoute = listens ? 'agent' : 'chat'; });
            this.$watch(() => this.ownWorkHere?.missionId, () => this.passModeOn());
            this.$watch('conversation?.id', (id, was) => {
                this.restoreQueue(was);
                // The first message of a new conversation is sent: its draft is not the next new conversation's.
                try { if (!this.prompt) sessionStorage.removeItem('chat-draft:new'); } catch { /* private mode */ }
                this.restoreDraft();
            });
            if (!this.embedded && !this.handoff) {
                this.restoreDraft();
                // What is in the composer now, not the value this call was queued with: a sentence set and sent
                // within one tick (a process launched from the home page, essai 18/12) was kept after its send,
                // then read back into the composer.
                this.$watch('prompt', () => this.keepDraft(this.prompt));
            }
            if (!this.embedded) {
                const microsoftReturnUrl = new URL(window.location.href);
                const notice = microsoftConnectionReturnNotice(microsoftReturnUrl);
                if (notice) {
                    toast[notice.type](notice.message);
                    microsoftReturnUrl.searchParams.delete('microsoft');
                    microsoftReturnUrl.searchParams.delete('reason');
                    window.history.replaceState({}, '', microsoftReturnUrl.pathname + microsoftReturnUrl.search + microsoftReturnUrl.hash);
                }
            }

            // Read before select(), which rewrites the URL and clears the query.
            const pageParams = new URLSearchParams(window.location.search);
            // ?artifact=<id>: a row in the Artifacts library reopens a document
            // where it was written.
            const artifactId = this.embedded || this.brainstorm ? null : pageParams.get('artifact');
            // ?generate: the preset wizard created the conversation and its
            // first turn server-side and leaves the reply for this page.
            const autostart = !this.embedded && !this.brainstorm && pageParams.has('generate');
            if (!this.embedded && !this.brainstorm && !conversation) {
                this.askedAgentId = pageParams.get('agent');
                this.resumeAgent();
            }

            if (conversation) {
                this.select(conversation);
                if (isInFlight(conversation.state) && conversation.messages_loaded !== false) this.followServerRun(conversation.id);
                setTimeout(() => this.scrollToBottom(), 500);
                // Opened with Back, the page and the conversation in it may be the browser's kept copy.
                if (!this.embedded && !this.brainstorm && globalThis.performance?.getEntriesByType?.('navigation')?.[0]?.type === 'back_forward') {
                    this.refreshProcessThread();
                }

                if (autostart) {
                    const seed = this.getLastMessage();

                    if (seed && seed.role === 'user') {
                        this.$nextTick(() => this.generateFrom(seed.id));
                    }
                }
            }

            // « Change it in the Chat » (lot 5, 16/11): the Processes page hands over the process to change,
            // quoted with its id; the person says the change, the chat writes the sheet again.
            if (!this.embedded && !this.brainstorm && !conversation) {
                let edit = null;
                try {
                    edit = JSON.parse(sessionStorage.getItem('avatawork:process-edit') || 'null');
                    sessionStorage.removeItem('avatawork:process-edit');
                } catch (_) { edit = null; }
                if (edit?.id && edit?.text) {
                    this.quote = `${__('Process to change: “:name”', { ':name': edit.name || '' })} (process_id: ${edit.id})

${edit.text}`;
                }
            }

            // « Launch » of the Processes page (29/12): launched as from the Chat's own list.
            if (!this.embedded && !this.brainstorm && !conversation) {
                const launch = takeProcessLaunch();
                if (launch) this.$nextTick(() => this.launchProcessInChat(launch));
            }

            if (artifactId) {
                this.openCanvas({ id: artifactId });

                const artifactUrl = new URL(window.location.href);
                artifactUrl.searchParams.delete('artifact');
                window.history.replaceState({}, '', artifactUrl);
            }

            this.$watch('workFolderQuery', () => this.fetchWorkFolders(true));

            if (!this.embedded && !this.brainstorm && !this.handoffPrefix && !Alpine.store('privateMode')?.active) {
                this.loadLaunchableProcesses();
            }

            if (!this.embedded && !this.brainstorm) {
                this.$nextTick(() => this.maybeAutoOpenTasksPane());
                this.$watch(() => this.bottomWorkflowParts.length, (count, prev) => {
                    if (count > 0 && !prev) {
                        this.maybeAutoOpenTasksPane(true);
                    }
                });
            }

            if (this.embedded) {
                this._onEditorAskChat = event => this.receiveEditorPrompt(event.detail || {});
                window.addEventListener('editor-ask-chat', this._onEditorAskChat);
            }

            // The floating panel owns the shell, not the thread, so it hands
            // the selected passage over by event rather than reaching into this
            // component's scope.
            if (this.brainstorm) {
                this._onBrainstormSeed = event => this.receiveBrainstormSeed(event.detail || {});
                window.addEventListener('brainstorm-seed', this._onBrainstormSeed);
            } else {
                // The other side of the same exchange: a full-page chat that
                // hosts the panel receives the answer the user chose to keep.
                this._onBrainstormApply = event => this.receiveBrainstormResult(event.detail || {});
                window.addEventListener('brainstorm-apply', this._onBrainstormApply);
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
            // A hosted composer pins its own context; the Chat page reads it
            // from the URL.
            let workFolderId = this.workFolderId || url.searchParams.get('work_folder_id');

            if (workFolderId) {
                this.workFolderId = workFolderId;
                this.resolveWorkFolderSelection(workFolderId);
                // Opened from « Créer » with « Avec le style du projet ».
                this.loadProjectStyle(workFolderId, url.searchParams.get('project_style') === '1');
            }
            this.$watch('selectedWorkFolderId', (id) => this.loadProjectStyle(id));

            if (query) {
                this.prompt = query;
                this.submit();

                return;
            }

            // A message composed on another page: restore it whole — prompt,
            // attachments, model and reasoning — then send it from here.
            const ticket = url.searchParams.get('handoff');

            if (ticket) {
                takeHandoff(ticket).then(payload => this.resumeHandoff(payload));
            }

            // Ancien lien de préparation de mission : la demande revient dans
            // le composeur, elle n'est pas envoyée sans relecture.
            const preparation = url.searchParams.get('preparation_id');

            if (preparation) {
                api.get('/missions/preparations/' + encodeURIComponent(preparation))
                    .then(({ data }) => {
                        this.prompt = data.prompt || this.prompt;
                        toast.success(__('Your request is ready. Choose an assistant and send it.'));
                    })
                    .catch(() => toast.error(__('This draft has expired. Please write your request again.')));
            }
        },

        /** The Microsoft link, bringing the reader back to this conversation afterwards. */
        knowledgeLinkHref() {
            const href = this.workspaceKnowledge.actionUrl;
            if (!href) return null;
            return /^\/app\/chat\/[0-9a-f-]{36}$/.test(window.location.pathname)
                ? `${href}?return=${encodeURIComponent(window.location.pathname)}`
                : href;
        },

        async fetchWorkspaceKnowledgeCapability() {
            const endpoint = options.workspaceKnowledgeEndpoint;
            if (this.workspaceKnowledgeDestroyed || !this.workspaceKnowledge.enabled || !endpoint) return;
            clearTimeout(this.workspaceKnowledgeTimer);
            this.workspaceKnowledgeController?.abort();
            const controller = new AbortController();
            this.workspaceKnowledgeController = controller;
            const timeout = setTimeout(() => controller.abort(), 15000);

            try {
                const url = new URL(endpoint, window.location.origin);
                url.searchParams.set('model', this.adapter?.model?.key || '');
                const response = await fetch(url.toString(), { headers: { Accept: 'application/json' }, cache:'no-store', signal:controller.signal });
                if (!response.ok) throw new Error('unavailable');
                const capability = await response.json();
                if (this.workspaceKnowledgeDestroyed || this.workspaceKnowledgeController !== controller) return;
                if (capability?.reason === 'PERSONAL_WORKSPACE_KNOWLEDGE_NOT_AVAILABLE') {
                    this.workspaceKnowledge.enabled = false;
                    this.workspaceKnowledge.label = '';
                    this.workspaceKnowledge.action = null;
                    this.workspaceKnowledge.actionLabel = '';
                    this.workspaceKnowledge.actionHint = '';
                    return;
                }
                const status = capability?.status;
                this.workspaceKnowledge.status = ['disabled', 'action_required', 'preparing', 'ready', 'unavailable', 'forbidden'].includes(status)
                    ? status
                    : 'unavailable';
                const presentation = workspaceKnowledgePresentation(capability);
                this.workspaceKnowledge.action = presentation.personalAction?.key || capability?.action || null;
                this.workspaceKnowledge.actionLabel = presentation.personalAction?.label || '';
                this.workspaceKnowledge.actionHint = presentation.personalActionHint || presentation.actionHint;
                this.workspaceKnowledge.details = presentation;
                this.workspaceKnowledge.label = presentation.chatLabel;
            } catch (_) {
                if (this.workspaceKnowledgeDestroyed || this.workspaceKnowledgeController !== controller) return;
                this.workspaceKnowledge.status = 'unavailable';
                this.workspaceKnowledge.action = null;
                this.workspaceKnowledge.actionLabel = '';
                this.workspaceKnowledge.actionHint = '';
                this.workspaceKnowledge.details = workspaceKnowledgePresentation({status:'unavailable'});
                this.workspaceKnowledge.label = this.workspaceKnowledge.details.chatLabel;
            } finally {
                clearTimeout(timeout);
                // Each check costs the server about a second: every 30 s in every open tab, even ready
                // and hidden, it was the most frequent heavy call (27/09). Ready: every 5 min; hidden: skipped.
                if (!this.workspaceKnowledgeDestroyed && this.workspaceKnowledgeController === controller && this.workspaceKnowledge.enabled) {
                    const next = () => (document.hidden
                        ? (this.workspaceKnowledgeTimer = setTimeout(next, 30000))
                        : this.fetchWorkspaceKnowledgeCapability());
                    this.workspaceKnowledgeTimer = setTimeout(next, this.workspaceKnowledge.status === 'ready' ? 300000 : 30000);
                }
            }
        },

        async resumeHandoff(payload) {
            if (!payload) {
                return;
            }

            // The approval mode only leaves with the message once the Agents are known.
            if (payload.choices?.selectedAgentId && !this.agents.length) {
                await this.loadAgents();
            }
            Object.assign(this, payload.choices || {});

            if (payload.workFolderId) {
                this.workFolderId = payload.workFolderId;
                this.resolveWorkFolderSelection(payload.workFolderId);
            }

            if (payload.model) {
                this.applyModel(payload.model);
            }

            if (payload.reasoning) {
                this.reasoning = payload.reasoning;
            }

            this.files = payload.files || [];
            this.prompt = payload.prompt || '';
            this.submit();
        },

        destroy() {
            window.removeEventListener('agent-thread-refreshed', this._onAgentThread);
            if (this._onProcessThreadSync) {
                window.removeEventListener('process-run-updated', this._onProcessThreadSync);
                window.removeEventListener('process-thread-sync', this._onProcessThreadSync);
                window.removeEventListener('avatawork:bfcache-restored', this._onProcessThreadSync);
            }
            if (this._onTaskChangedSync) {
                window.removeEventListener('task-changed', this._onTaskChangedSync);
            }
            window.removeEventListener('agent-call-bound', this._onAgentCallBound);
            this.workspaceKnowledgeDestroyed = true;
            clearTimeout(this.workspaceKnowledgeTimer);
            this.workspaceKnowledgeController?.abort();
            this.generationControllers.forEach(controller => controller.abort());
            this.generationControllers = [];
            this.contentElement?.removeEventListener('scroll', this._onContentScroll);
            this.contentElement?.removeEventListener('pointerdown', this._pauseFollow);
            this.contentElement?.removeEventListener('focusin', this._pauseFollow);
            this._followObserver?.disconnect();
            this._dockObserver?.disconnect();
            if (this._onPinnedBarResize) {
                window.removeEventListener('resize', this._onPinnedBarResize);
            }
            this._pinnedBarObserver?.disconnect();
            clearInterval(this._automationTimer);
            if (this._onVisible) {
                document.removeEventListener('visibilitychange', this._onVisible);
            }
            if (this._onEditorAskChat) {
                window.removeEventListener('editor-ask-chat', this._onEditorAskChat);
            }
            if (this._onBrainstormSeed) {
                window.removeEventListener('brainstorm-seed', this._onBrainstormSeed);
            }
            if (this._onBrainstormApply) {
                window.removeEventListener('brainstorm-apply', this._onBrainstormApply);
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

            // The page's media for an Agent (e24), in the page's order, as if picked from the Library.
            if (Array.isArray(detail.library)) {
                this.libraryAttachments = detail.library.slice(0, Math.max(0, this.maxFiles - this.files.length));
            }

            // An action of the page (e14) goes at once, as if sent.
            if (detail.send && !this.isProcessing) {
                this.$nextTick(() => this.submit());
                return;
            }

            this.$nextTick(() => {
                this.$refs.prompt?.focus?.();
            });
        },

        /**
         * Seeds the side discussion with the passage the user selected.
         *
         * It lands in the quote strip rather than in the prompt: the passage is
         * what the discussion is *about*, and the question is still the user's
         * to write.
         */
        /**
         * Brings an answer from the side discussion back into this composer.
         *
         * Appended rather than replacing: the user may already be mid-sentence,
         * and silently wiping what they typed would be worse than a stray
         * newline.
         */
        receiveBrainstormResult(detail = {}) {
            if (detail.target !== 'chat-prompt') {
                return;
            }

            const content = String(detail.content || '').trim();

            if (!content) {
                return;
            }

            const current = String(this.prompt || '').trim();
            this.prompt = current ? `${current}\n\n${content}` : content;

            this.$nextTick(() => {
                this.$refs.prompt?.focus?.();
            });
        },

        receiveBrainstormSeed(detail = {}) {
            const quote = String(detail.quote || '').trim();
            const ask = String(detail.ask || '').trim();
            const attach = Array.isArray(detail.attach) ? detail.attach : [];

            if (!quote && !ask && attach.length === 0) {
                return;
            }

            if (quote) {
                this.quote = quote;
            }

            // An opening request is a draft, never an order: it fills the
            // composer for the user to read, change and send. What they had
            // already started typing wins over it.
            if (ask && !String(this.prompt || '').trim()) {
                this.prompt = ask;
            }

            if (attach.length) {
                this.attachRemoteMedia(attach);
            }

            this.$nextTick(() => {
                this.$refs.prompt?.focus?.();
            });
        },

        /**
         * Attaches media the opener named by URL — a generated image the user
         * wants described, for instance.
         *
         * The message API takes uploaded files, so each one is read back into a
         * File here. A read that fails says so rather than leaving a silently
         * empty composer.
         */
        /**
         * The caller names the file from the item's title and guesses its
         * extension, so a JPEG or a WebP left the page called ".png". The
         * server compares the extension with what the bytes actually are and
         * refused the whole message. The type read from the downloaded blob
         * decides here, and the title only supplies the readable part.
         */
        remoteMediaName(item, blob) {
            const extensions = {
                'image/jpeg': 'jpg',
                'image/png': 'png',
                'image/webp': 'webp',
            };
            const extension = extensions[String(blob?.type || '').toLowerCase()] || 'png';
            const base = String(item?.name || 'image')
                .replace(/\.(png|jpe?g|webp)$/i, '')
                .trim() || 'image';

            return `${base}.${extension}`;
        },

        async attachRemoteMedia(items = []) {
            const files = [];

            for (const item of items.slice(0, this.maxFiles)) {
                try {
                    const response = await fetch(item.url, { credentials: 'omit' });
                    if (!response.ok) {
                        throw new Error(String(response.status));
                    }

                    const blob = await response.blob();
                    files.push(new File([blob], this.remoteMediaName(item, blob), {
                        type: blob.type || 'image/png',
                    }));
                } catch {
                    // Counted below: one message for the whole batch.
                }
            }

            const before = this.files.length;

            if (files.length) {
                await this.addFiles(files);
            }

            // addFiles() drops without a word what the model cannot read, so
            // what landed is counted rather than what was fetched: an image the
            // assistant will never see has to be said, not assumed.
            if (this.files.length - before < items.length) {
                toast.show(
                    __('This image couldn’t be attached to the conversation.'),
                    'ti ti-alert-square-rounded'
                );
            }
        },

        // « Style du projet » (lot 8 of « Projets »): the chosen project's style, off until turned on.
        projectStyle: null,
        withProjectStyle: false,
        projectStyleFor: null,
        // A host whose page was made with the style (the Editor) starts the chip on.
        projectStyleOn: options.projectStyleOn || null,

        loadProjectStyle(id, turnOn = false) {
            if (id === this.projectStyleFor) return;
            this.projectStyleFor = id;
            this.projectStyle = null;
            this.withProjectStyle = false;
            if (!id) return;
            readProjectStyle(id).then((style) => {
                if (this.projectStyleFor !== id) return;
                this.projectStyle = style;
                this.withProjectStyle = Boolean(style) && (turnOn || Boolean(this.projectStyleOn?.()));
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
                ? __('Add to task document')
                : __('Insert below');
        },

        assistantReplaceLabel() {
            return this.hasTaskDocumentContext()
                ? __('Replace in task document')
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
                return __('Loading folder...');
            }

            if (this.selectedWorkFolderId) {
                return __('Selected folder');
            }

            return __('No folder');
        },

        fetchWorkFolders(force = false) {
            if (!force && (this.workFoldersLoading || (this.workFoldersLoaded && !this.workFolderQuery))) {
                return;
            }

            this.workFoldersLoading = true;
            const ask = ++this.workFoldersAsk;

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
                    if (ask !== this.workFoldersAsk) {
                        return;
                    }
                    const rawFolders = response.data.data || [];
                    const folderRank = (folder) => {
                        if (!folder) return 4;
                        if (folder.type === 'team') return 3;
                        if (!folder.nested || folder.parent?.type === 'team') return 0;
                        return Number(folder.depth || 1) <= 1 ? 1 : 2;
                    };
                    this.workFolders = [...rawFolders].sort((a, b) => folderRank(a) - folderRank(b));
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
                    if (ask === this.workFoldersAsk) {
                        this.workFoldersLoading = false;
                    }
                });
        },

        openWorkFolderPicker(opts = {}) {
            if (!opts || !opts.keepPending) {
                this.pendingProcessLaunch = null;
            }
            this.workFolderTab = 'projects';
            // Launching a process for someone new (essai 16/12): naming its project comes first, an existing one second.
            this.workFolderCreateOpen = Boolean(this.pendingProcessLaunch);
            this.workFolderCreateName = '';
            this.workFolderCreateError = '';
            this.fetchWorkFolders();
            window.modal.open(this.modalName('work-folder-context'));
            // After the modal's own focus on the search field.
            if (this.workFolderCreateOpen) {
                setTimeout(() => document.querySelector('[data-testid="work-folder-quick-create-form"] input')?.focus(), 200);
            }
        },

        workFolderCategory(folder) {
            if (!folder) return 'subfolders';
            if (folder.type === 'team') return 'teams';
            if (!folder.nested || folder.parent?.type === 'team') return 'projects';
            return 'subfolders';
        },

        workFolderCountByTab(tab) {
            return this.workFolders.filter((folder) => this.workFolderCategory(folder) === tab).length;
        },

        filteredWorkFolders() {
            // A process starts in a project, never in another one's numbered folder or a team.
            if (this.pendingProcessLaunch) {
                return this.workFolders.filter((folder) => this.workFolderCategory(folder) === 'projects');
            }
            if (this.workFolderQuery && this.workFolderQuery.trim() !== '') {
                return this.workFolders;
            }
            return this.workFolders.filter((folder) => this.workFolderCategory(folder) === this.workFolderTab);
        },

        toggleWorkFolderQuickCreate() {
            this.workFolderCreateOpen = !this.workFolderCreateOpen;
            this.workFolderCreateError = '';
            if (this.workFolderCreateOpen) {
                if (!this.workFolderCreateName && this.workFolderQuery.trim()) {
                    this.workFolderCreateName = this.workFolderQuery.trim();
                }
                this.$nextTick(() => this.$refs.workFolderQuickCreateInput?.focus());
            }
        },

        async createAndChooseWorkFolder() {
            const name = (this.workFolderCreateName || '').trim();
            if (!name || this.workFolderCreating) return;
            this.workFolderCreating = true;
            this.workFolderCreateError = '';
            try {
                const response = await api.post('/work-folders', {
                    type: 'project',
                    name,
                    summary: '',
                    parent_id: '',
                }, { errorHandler: false });
                const created = response.data;
                if (created && created.id) {
                    this.workFolderCreateName = '';
                    this.workFolderCreateOpen = false;
                    this.workFolders = [created, ...this.workFolders.filter((f) => f.id !== created.id)];
                    window.dispatchEvent(new CustomEvent('work-folders-changed'));
                    await this.chooseWorkFolder(created);
                }
            } catch (error) {
                this.workFolderCreateError = error?.response?.data?.message || __('Unable to create this project.');
            } finally {
                this.workFolderCreating = false;
            }
        },

        /** A conversation already under way is moved into the folder first: the server refuses to change it silently (14/11). */
        async chooseWorkFolder(folder) {
            if (await this.settleFolderMove(folder)) this.applyWorkFolder(folder);
        },

        /**
         * Whether this conversation may go on in `folder` now. The server alone knows the folder it is in (the bar's
         * chip may be remembered from before), so it is asked: already there → yes; nobody's access changes → moved
         * at once; otherwise the dialog asks, and `sendAfter` sends the waiting message once it is moved.
         */
        async settleFolderMove(folder, sendAfter = false) {
            const conversation = this.conversation;
            const underWay = conversation && !String(conversation.id || '').startsWith('tmp-') && (conversation.messages || []).length > 0;
            const key = underWay ? `${conversation.id}:${folder.id}` : null;
            if (!underWay || this.folderSettled === key) return true;
            this.folderMove = { folder, preview: null, error: '', processing: false, sendAfter };
            try {
                const preview = (await api.post(`/access/library_item/${conversation.id}/move-preview`, { folder_id: folder.id }, { errorHandler: false })).data;
                // By id: what Alpine hands back is never the plain object put in, and the message stayed unsent (essai 17/12).
                if (this.folderMove?.folder?.id !== folder.id) return false;
                if (preview.from_folder_id === preview.to_folder_id) {
                    this.folderMove = null;
                    this.folderSettled = key;
                    return true;
                }
                this.folderMove.preview = preview;
                if (!preview.requires_confirmation) {
                    return await this.confirmConversationMove(false);
                }
                window.modal.open(this.modalName('conversation-move'));
            } catch (error) {
                this.folderMove = null;
                toast.error(__('This conversation can’t be put in this folder.'));
            }
            return false;
        },

        conversationMoveSummary() {
            return accessSummary(this.folderMove?.preview);
        },

        /** Moves the conversation as previewed; from the dialog (`fromDialog`) it also sends the message that waited. */
        async confirmConversationMove(fromDialog = true) {
            const move = this.folderMove;
            if (!move?.preview || move.processing || !this.conversation) return false;
            move.processing = true;
            try {
                await api.post(`/access/library_item/${this.conversation.id}/move`, { folder_id: move.folder.id, fingerprint: move.preview.fingerprint }, { errorHandler: false });
                this.folderSettled = `${this.conversation.id}:${move.folder.id}`;
                this.folderMove = null;
                if (move.folder.name) toast.success(__('The conversation is now in « :name ».').replace(':name', move.folder.name));
                if (fromDialog) {
                    this.applyWorkFolder(move.folder);
                    if (move.sendAfter) await this.submit();
                }
                return true;
            } catch (error) {
                move.processing = false;
                move.error = __('Access changed in the meantime, or the move was refused. Try again.');
                window.modal.open(this.modalName('conversation-move'));
                return false;
            }
        },

        cancelConversationMove() {
            this.folderMove = null;
            window.modal.close();
        },

        applyWorkFolder(folder) {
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

            const pending = this.pendingProcessLaunch;
            if (pending) {
                this.pendingProcessLaunch = null;
                this.$nextTick(() => this.launchProcessInChat(pending));
            }
        },

        clearWorkFolder() {
            this.pendingProcessLaunch = null;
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
                return __('Folder');
            }

            if (this.isPersonalFolder(folder)) return __('Only you');
            return folder.type_label || __('Project folder');
        },

        isPersonalFolder(folder) {
            return Boolean(folder) && !folder.nested && personalNames().includes(folder.name);
        },

        workFolderContextDescription(folder = null) {
            if (!folder) {
                return '';
            }

            const path = (folder.ancestors || []).map((ancestor) => ancestor.name).join(' / ');
            if (path || folder.parent?.name) {
                return path || folder.parent.name;
            }

            return folder.summary || '';
        },

        openMemorySaveModal(message) {
            const folderId = this.selectedWorkFolderId;
            const body = this.messagePlainText(message).trim();

            if (!folderId) {
                toast.error(__('Select a work folder first.'));
                this.openWorkFolderPicker();
                return;
            }

            if (!body) {
                toast.error(__('No AI output to save.'));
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

            window.modal.open(this.modalName('save-memory-output'));
        },

        memorySaveModalTitle() {
            return __('Keep for the project');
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
                follow_up: __('Client follow-up'),
                meeting_brief: __('Meeting note'),
                relationship_summary: __('Relationship summary'),
                action_plan: __('Action plan'),
            }[action] || __('AI output');
        },

        memorySaveTypeLabel(type) {
            return {
                follow_up: __('Follow-up'),
                meeting_brief: __('Meeting note'),
                relationship_summary: __('Relationship summary'),
                action_plan: __('Action plan'),
                research: __('Research'),
                knowledge: __('Folder knowledge'),
            }[type] || __('Folder knowledge');
        },

        saveMemoryOutput() {
            if (!this.memorySaveDraft || this.memorySaveDraft.isSaving) {
                return;
            }

            const folderId = this.selectedWorkFolderId;
            const title = String(this.memorySaveDraft.title || '').trim();
            const body = String(this.memorySaveDraft.body || '').trim();

            if (!folderId) {
                toast.error(__('Select a work folder first.'));
                return;
            }

            if (!title || !body) {
                toast.error(__('Title and content are required.'));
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

                    toast.success(__('Kept for the project: the AI will read it before each creation.'));
                    window.modal.close();
                })
                .finally(() => {
                    if (this.memorySaveDraft) {
                        this.memorySaveDraft.isSaving = false;
                    }
                });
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
                    toast.show(__('The model used for this message is no longer available. Avatawork is using the selected model.'));
                }

                return this.adapter.model.key;
            }

            const grantedAdapter = this.firstGrantedAdapter();
            if (grantedAdapter) {
                this.applyModel(grantedAdapter.model.key);

                if (notifyFallback && preferred) {
                    toast.show(__('The model used for this message is no longer available. Avatawork is using the selected model.'));
                }

                return grantedAdapter.model.key;
            }

            this.error(__('No chat models are available on your plan.'));
            return null;
        },

        buildAdapter(service, model) {
            let adapter = { ...service };
            adapter.model = model;
            delete adapter.models;

            let t = [];
            if (model.modalities?.input?.includes('image')) {
                t.push(...IMAGE_TYPES);
            }

            if (model.capabilities?.function_calling) {
                t.push(...types);

                // Recordings for the transcription tool, on the same condition:
                // the tool that reads them is what makes them worth attaching.
                t.push(...(options.mediaTypes || []));
            }

            adapter.file_types = t;
            adapter.pinned = pins.isPinned(model.key, 'model');
            return adapter;
        },

        formatEffortLabel(value) {
            if (value === false) return options.effortLabel?.none || 'Off';
            if (value === true) return options.effortLabel?.on || 'On';

            return options.effortLabel?.[value] || value;
        },

        /**
         * The model menu, as Claude's: four models, the default and the chosen one
         * always among them (then pinned, then the registry's order), the rest
         * under « More models ».
         */
        featuredAdapters() {
            const granted = this.adapters.filter(a => a.model.granted);
            const kept = [granted.find(a => a.model.key === model), this.adapter]
                .filter((a, i, all) => a?.model.granted && all.indexOf(a) === i);
            const top = [...kept, ...granted.filter(a => !kept.includes(a))].slice(0, 4);

            return granted.filter(a => top.includes(a));
        },

        moreAdapters() {
            const top = this.featuredAdapters();

            return this.adapters.filter(a => a.model.granted && !top.includes(a));
        },

        /** Keys 1 to 4 pick a featured model while the menu is open. */
        pickFeatured(event) {
            const adapter = this.featuredAdapters()[Number(event.key) - 1];

            if (this.panel !== 'model' || !adapter || event.target.closest('input, textarea, [contenteditable]')) {
                return;
            }

            event.preventDefault();
            this.panel = null;
            this.chooseAdapter(adapter);
        },

        effortIndex() {
            return Math.max(0, this.effortStops(this.adapter?.model).indexOf(this.reasoning));
        },

        setEffortIndex(index) {
            const stops = this.effortStops(this.adapter?.model);

            this.reasoning = stops[Math.min(stops.length - 1, Math.max(0, Number(index)))] ?? false;
        },

        /** Where the ball stands on the track, 0 to 1. */
        effortRatio() {
            const count = this.effortStops(this.adapter?.model).length;

            return count > 1 ? this.effortIndex() / (count - 1) : 0;
        },

        /**
         * The stop under the pointer, snapped as Claude's slider does. The ball
         * is 24 px wide inside a 4 px inset: its centre runs from 16 px to the
         * width less 16 px.
         */
        effortFromPointer(event, track) {
            const rect = track.getBoundingClientRect();
            const count = this.effortStops(this.adapter?.model).length;
            let ratio = Math.min(1, Math.max(0, (event.clientX - rect.left - 16) / Math.max(1, rect.width - 32)));

            if (getComputedStyle(track).direction === 'rtl') {
                ratio = 1 - ratio;
            }

            this.setEffortIndex(Math.round(ratio * (count - 1)));
        },

        /** A short rise-in each time the effort's name changes; none when motion is reduced. */
        riseIn(el) {
            if (window.matchMedia?.('(prefers-reduced-motion: reduce)').matches) {
                return;
            }

            el.animate?.(
                [{ opacity: 0, transform: 'translateY(6px)' }, { opacity: 1, transform: 'none' }],
                { duration: 240, easing: 'cubic-bezier(.2, .8, .2, 1)' },
            );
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
            // A Recents row is a list entry without its messages: load it
            // first, openConversation() comes back here with the full thread.
            if (
                conversation?.id
                && !this.hasActiveGeneration
                && (!Array.isArray(conversation.messages) || conversation.messages_loaded === false)
                && !String(conversation.id).startsWith('tmp-')
            ) {
                return this.openConversation(conversation);
            }

            const previousConversationId = this.conversation?.id || null;
            conversation = this.normalizeConversation(conversation);
            this.conversation = conversation;
            if (previousConversationId && previousConversationId !== conversation?.id) {
                this.focusedProcess = null;
                this.processBehind = null;
            }
            if (previousConversationId !== conversation?.id) {
                // Another conversation opens on its last message, whatever stopped the one before from following.
                this._followBottom = true;
                // And with its own Agent, not the one chosen in the one before; just created, it keeps it.
                if (!String(previousConversationId || '').startsWith('tmp-')) this.selectedAgentId = null;
            }

            this.map = new Map();
            this.conversation.messages.forEach(message => {
                this.map.set(message.id, message);
            });

            let msgId = conversation.meta?.last_message_id || null;
            this.generateTree(msgId);

            if (!this.preserveCurrentUrl) {
                let url = new URL(window.location.href);
                url.pathname = conversationPath(conversation);
                url.search = '';

                if (conversation.is_temporary) {
                    window.history.replaceState({}, '', url);
                } else {
                    window.history.pushState({}, '', url);
                }
            }

            // Find the last message in the last tree node
            let lastMessage = this.getLastMessage();
            if (lastMessage) {
                // Set the assistant for the conversation based on the last message
                this.selectAssistant(lastMessage.assistant);
                this.applyModel(lastMessage.model);
            }

            this.resumeAgent();

            this.resolveWorkFolderSelection(
                conversation.is_temporary
                    ? null
                    : (conversation.meta?.work_folder_id || this.workFolderId || null)
            );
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
                let message = (conversation.messages || []).find(m => m.id === id);

                if (message) {
                    return message;
                }
            }

            return null;
        },

        /**
         * Nothing for the reader to see: no text, and no part that renders on
         * its own (tool, source, image, error…). A blank text part does not
         * count, the streamer creates one before the first delta arrives.
         */
        isMessageEmpty(message) {
            if (!message) {
                return true;
            }

            // Durable output can arrive after the chat request has finished.
            // Its headless adapter hydrates the native parts asynchronously.
            if (message.agent) {
                return false;
            }

            if (String(message.content || '').trim() !== '') {
                return false;
            }

            return !(message.parts || []).some(part => part
                && (part.type !== 'text'
                    || String(part.text ?? part.content ?? '').trim() !== ''));
        },

        reconcileActiveRunMessage(conversation, msg) {
            const run = this.activeRun;
            if (!run || msg.temporary) {
                return { message: msg, replaced: false };
            }

            // A message we already hold is an update, not this run's turn:
            // answering a questions card re-sends the message that asked.
            if (this.map?.has(msg.id)) {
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

            // Agent processing state is projected from the durable execution,
            // independently of the short request that acknowledges the turn.
            if (
                merged.role === 'assistant'
                && !merged.agent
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
                // Put after lines a process wrote meanwhile: shown where it was typed, and those lines read right after.
                if (merged.parent_id && this.map && !this.map.has(merged.parent_id)) {
                    merged.parent_id = temp.parent_id;
                    this._processThreadStale = true;
                }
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

            // A Recents row carries no thread of its own.
            conversation.messages = conversation.messages || [];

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

        isMessageVisible(messageId) {
            return this.tree.some(node => {
                // Check if the message at current node's index matches the messageId
                return node.children[node.index]?.id === messageId;
            });
        },

        // Reactive tick bumped on sidebar-change so the Work button's aria-expanded always reflects #sidebar state.
        sidebarVersion: 0,

        // One pane of the shared right panel (beside V5's Details and Canvas);
        // its tabs are this component's own state.
        panelOpen() {
            void this.sidebarVersion;
            return Boolean(document.documentElement.dataset.sidebar)
                && document.getElementById('sidebar')?.dataset.key === 'work';
        },

        /** Reactive check for any open right pane (Tasks, Canvas, Details, Task). */
        anyPanelOpen() {
            void this.sidebarVersion;
            return Boolean(document.documentElement.dataset.sidebar);
        },

        /** Reactive check for whether the wide Split Pane Canvas is open. */
        canvasOpen() {
            void this.sidebarVersion;
            return Boolean(document.documentElement.dataset.sidebar)
                && document.getElementById('sidebar')?.dataset.key === 'canvas';
        },

        /**
         * Duet Tasks drawer: open by default on large desktop (>= 1280px) when showing the
         * home briefing, an active process, or items awaiting the user, unless closed manually.
         */
        maybeAutoOpenTasksPane(forceProcess = false) {
            if (this.embedded || this.brainstorm || typeof window === 'undefined') return;
            if (window.innerWidth < 1280 || !window.sidebar?.hasPane?.('work') || window.sidebar.isOpen?.()) return;
            try {
                if (sessionStorage.getItem('duet-tasks-pane-closed') === '1') return;
            } catch { /* private mode */ }
            const hasWaiting = (Alpine.store('waiting')?.agents?.length || 0) > 0;
            const shouldOpen = forceProcess || !this.conversation || this.bottomWorkflowParts.length > 0 || hasWaiting;
            if (!shouldOpen) return;
            this.panelTab = 'work';
            window.sidebar.open('work');
            this.sidebarVersion += 1;
            this.loadPanel('work');
        },

        /**
         * Duet Tasks drawer tabs: `work` (All), `deliverables`, `routines`, and `sources`.
         */
        openPanel(tab = 'work') {
            const key = { agents: 'work', follow: 'work', tasks: 'work', automations: 'routines' }[tab] || tab;
            this.panelTab = key;
            try { sessionStorage.removeItem('duet-tasks-pane-closed'); } catch { /* private mode */ }
            window.sidebar?.open('work');
            this.sidebarVersion += 1;
            this.loadPanel(key);
        },

        closePanel() {
            if (this.panelOpen()) {
                try { sessionStorage.setItem('duet-tasks-pane-closed', '1'); } catch { /* private mode */ }
                window.sidebar?.close();
                this.sidebarVersion += 1;
            }
        },

        /**
         * Le suivi des Agents (25/09, comme l'espace de travail d'Atoms). Allumé par
         * défaut et retenu dans ce navigateur ; un clic ailleurs dans le panneau
         * le suspend jusqu'à « Suivre les agents ».
         */
        // Chat V2 (23/11): following is the default, no longer a switch (the panel opens by itself on a wide screen only).
        following: true,
        focusedStep: null,
        /** Une version ouverte depuis sa carte : le Suivi montre ce travail-là. */
        focusedThread: null,
        /** Fallback identity/brief when clicking an @AgentName mention in the Chat. */
        focusedAgentMeta: null,
        /** A process run opened from @Nom du processus or its progress summary bar. */
        focusedProcess: null,
        /** The process whose phases were open before an Agent's sheet: « Back » returns to them. */
        processBehind: null,

        rememberProcess() {
            this.processBehind = this.focusedProcess || (this.isAgentFocused ? this.processBehind : null);
        },

        /** Whether the right Travail pane is showing a dedicated Agent detail view. */
        get isAgentFocused() {
            return Boolean(this.focusedStep || this.focusedThread || this.focusedAgentMeta);
        },

        clearAgentFocus() {
            const behind = this.isAgentFocused ? this.processBehind : null;
            this.focusedStep = null;
            this.focusedThread = null;
            this.focusedAgentMeta = null;
            this.focusedProcess = behind;
            this.processBehind = null;
            this.following = false;
        },

        setFollowing(on) {
            this.following = on;
            this.focusedStep = null;
            this.focusedThread = null;
            this.focusedAgentMeta = null;
            this.focusedProcess = null;
            if (on) this.openPanel('work');
        },

        /** Clicking @AgentName or its live line opens that Agent in the existing right pane. */
        focusAgentThread(thread, meta = null) {
            if (this.embedded || !window.sidebar) return false;
            this.rememberProcess();
            this.focusedThread = thread || null;
            this.focusedAgentMeta = meta || null;
            this.focusedStep = null;
            this.focusedProcess = null;
            this.following = false;
            this.openPanel('work');
            return true;
        },

        /** Clicking @ProcessName or its progress summary opens that Process in the existing right pane. */
        focusProcessRun(detail) {
            if (this.embedded || !window.sidebar || !detail?.runId || !detail?.folderId) return false;
            this.focusedStep = null;
            this.focusedThread = null;
            this.focusedAgentMeta = null;
            this.following = false;
            this.focusedProcess = {
                runId: detail.runId,
                folderId: detail.folderId,
                name: detail.name || '',
            };
            this.openPanel('work');
            return true;
        },

        /** Extracts `{ id, name, folder_id }` from a launched workflow tool part. */
        workflowLaunchMeta(part) {
            if (!part?.result) return null;
            try {
                return JSON.parse(String(part.result))?.run || null;
            } catch {
                return null;
            }
        },

        /**
         * The workflows launched in the active branch, docked fixed right above the
         * composer bar (completely outside the scrollable conversation feed) so progress
         * is always visible while 100% of messages, validations, and deliverables stay
         * in the chronological WhatsApp thread.
         */
        get bottomWorkflowParts() {
            if (this.embedded || this.brainstorm || !Array.isArray(this.tree) || this.tree.length === 0) {
                return [];
            }
            const docked = [];
            const seenRunIds = new Set();

            for (let i = 0; i < this.tree.length; i++) {
                const msg = this.tree[i]?.children?.[this.tree[i].index];
                if (!msg || msg.role !== 'assistant' || !Array.isArray(msg.parts)) {
                    continue;
                }
                for (const rawPart of msg.parts) {
                    if (
                        (rawPart.type === 'tool' || rawPart.type === 'tool_call')
                        && rawPart.name === 'workflow'
                        && /^\{.status.:.launched/.test(String(rawPart.result || ''))
                    ) {
                        const run = this.workflowLaunchMeta(rawPart);
                        const runId = run?.id || '';
                        if (runId && seenRunIds.has(runId)) continue;
                        if (runId) seenRunIds.add(runId);
                        docked.push({ key: runId || rawPart.id || `wf-${i}`, part: rawPart, messageId: msg.id });
                    }
                }
            }

            // Every launched run keeps its card (21/12): with only the latest docked, an earlier run still
            // under way had no card to show its progress, nudge it on after an Agent or bring its relay in.
            // The dock itself hides the finished ones (chat.twig).
            return docked;
        },

        isWorkflowDockedToBottom(message) {
            if (this.embedded || this.brainstorm || !message?.id) return false;
            return Array.isArray(message.parts) && message.parts.some(
                rawPart => (rawPart.type === 'tool' || rawPart.type === 'tool_call')
                    && rawPart.name === 'workflow'
                    && /^\{.status.:.launched/.test(String(rawPart.result || '')),
            );
        },

        /** Plain-language progress lines for the right side pane (no raw shell dump or 20-line prose walls). */
        agentStepsOf(thread) {
            if (!thread) return [];
            const parts = (thread.boundMessage?.parts || []).filter(part => part.step && part.type !== 'thinking');
            return parts.map(part => {
                const rawText = part.type === 'tool' ? (part.label || __('Working')) : String(part.text || '').replace(/\*\*|`/g, '').trim();
                const isLongNote = part.type !== 'tool' && part.type !== 'instruction' && rawText.length > 160;
                const text = isLongNote ? `${rawText.slice(0, 140).replace(/\s+\S*$/, '')}…` : rawText;
                const rawDetail = part.type === 'tool'
                    ? [part.command, typeof part.output === 'string' ? part.output : ''].filter(Boolean).join('\n\n').trim()
                    : (isLongNote ? rawText : '');
                // Skip redundant "Détails" fold when the detail merely repeats the step label.
                const detail = rawDetail && rawDetail !== text ? rawDetail : '';
                return {
                    id: part.id,
                    kind: part.type === 'tool' ? 'action' : part.type === 'instruction' ? 'you' : 'note',
                    text,
                    running: part.type === 'tool' && part.result === null,
                    detail,
                };
            }).filter(row => row.text).reduce((rows, row) => {
                // The same action done again in a row is one line with its count, not eight.
                const last = rows.at(-1);
                if (last && row.kind === 'action' && last.kind === 'action' && last.label === row.text) {
                    last.times += 1;
                    last.text = `${last.label} × ${last.times}`;
                    last.running = last.running || row.running;
                    last.detail = [last.detail, row.detail].filter(Boolean).join('\n\n');
                    return rows;
                }
                return [...rows, { ...row, label: row.text, times: 1 }];
            }, []);
        },

        /** « 4 min · 77 credits »: what a finished work took. */
        agentTotalsOf(thread) {
            return thread?.mission && !thread.isRunning() ? missionTotals(thread.mission) : '';
        },

        /** The documents a work left, beside the files its sheet already shows. */
        agentDocumentsOf(thread) {
            const message = thread?.boundMessage;
            const seen = new Set((message?.files || []).filter(file => file.agent).map(file => file.documentId));
            return [
                ...(message?.deliverables || []).map(doc => ({ id: doc.id, title: doc.title })),
                ...(thread?.mission?.artifacts || []).map(artifact => ({ id: artifact.document_id, title: deliverableTitle(artifact.path) })),
            ].filter(doc => doc.id && !seen.has(doc.id) && seen.add(doc.id)).map(doc => ({ ...doc, title: doc.title || __('Report') }));
        },

        /** Everything this conversation created (Details), and what the « Deliverables » tab adds to the Agents' files. */
        get createdHere() {
            return createdIn(this.conversation?.messages);
        },

        get createdBeside() {
            return createdBeside(this.conversation?.messages, this.panelDeliverables);
        },

        /** The processes followed in this conversation. */
        runIds() {
            return this.bottomWorkflowParts.map(part => part.key);
        },

        /** An Agent's row of this very conversation opens its sheet here, without reloading the page. */
        focusRow(row) {
            const thread = row.conversation_id && row.conversation_id === this.conversation?.id
                && this.conversationAgentThreads.find(one => one.missionId === row.id);
            return thread ? this.focusAgentThread(thread) : false;
        },

        openCreated(entry) {
            const canvas = this.$store?.canvas?.isAvailable;
            if (entry.kind === 'canvas') return this.openCanvas(entry.raw);
            if (entry.kind === 'document' && canvas) return this.$store.canvas.openDocument(entry.id, entry.title);
            if (canvas && ['image', 'video'].includes(entry.media)) {
                return this.openAgentMedia({ kind: entry.media, url: entry.href, name: entry.title });
            }
            if (entry.href) window.open(entry.href, entry.kind === 'document' ? '_self' : '_blank');
        },

        /** Signed budget cap bar, kept in the right side pane instead of crowding the Chat feed. */
        agentBudgetOf(thread) {
            const mission = thread?.mission;
            if (!mission || mission.auto_budget !== false || !Number(mission.credit_cap)) return null;
            const cap = Number(mission.credit_cap);
            const spent = Math.max(0, Number(mission.committed_credits || 0));
            return {
                text: __(':spent credits of :cap').replace(':spent', Math.ceil(spent).toLocaleString()).replace(':cap', Math.ceil(cap).toLocaleString()),
                percent: Math.min(100, Math.round((spent / cap) * 100)),
            };
        },

        /** Les travaux d'Agent de la conversation, le plus récent d'abord. */
        get conversationAgentThreads() {
            return (this.conversation?.messages || []).map(message => this.messageController(message)).filter(Boolean).reverse();
        },

        get followedThread() {
            return this.activeAgentThreads.at(-1) || this.conversationAgentThreads[0] || null;
        },

        /** L'Agent d'un travail, tel que le catalogue du chat le connaît (nom, visage, rôle). */
        agentOf(thread) {
            const call = [...(thread?.baseParts || []), ...(thread?.boundMessage?.parts || [])].find(part => part.name === 'call_agent');
            const id = call?.params?.agent_id || thread?.mission?.agent_id;
            return this.agents.find(agent => agent.id === id) || null;
        },

        /** La pile des Agents de la conversation : chacun une fois, celui qui travaille marqué. */
        get agentStack() {
            const stack = new Map();
            for (const thread of this.conversationAgentThreads) {
                const agent = this.agentOf(thread);
                if (!agent) continue;
                const entry = stack.get(agent.id) || { ...agent, working: false };
                entry.working ||= thread.isRunning();
                stack.set(agent.id, entry);
            }
            return [...stack.values()];
        },

        /** Ce que montre l'onglet Suivi : l'étape choisie, sinon la vue claire de l'Agent suivi. */
        followView() {
            const thread = this.focusedThread || this.followedThread;
            if (this.focusedStep) return { thread, step: this.focusedStep, meta: this.focusedAgentMeta };
            if (!thread && !this.focusedAgentMeta) return null;
            return { thread, step: null, meta: this.focusedAgentMeta };
        },

        normalizeMessageGroups(groups, isProcessing) {
            return normalizeMessageGroups(groups, isProcessing);
        },

        linkAgentMentions(text, message) {
            return linkProcessMentions(linkAgentMentions(text, message), message);
        },

        deliverableTitle,

        deliverableType,

        /**
         * The first opening of an Agent's deliverable, for the "deliverables opened"
         * measure; once per page, and never in the way of the opening itself.
         */
        markOpened(file) {
            const missionId = file?.missionId || file?.mission_id;
            if (!missionId || !file.id || (this._opened ||= new Set()).has(file.id)) return;
            this._opened.add(file.id);
            api.post(`/missions/${missionId}/artifacts/${file.id}/opened`, {},
                { headers: { 'Idempotency-Key': 'opened:' + file.id }, errorHandler: false }).catch(() => {});
        },

        /** A deliverable opens where it can be read: the chat's Canvas for a text or a media, else its file. */
        openDeliverable(file) {
            this.markOpened(file);
            const canvas = this.$store?.canvas?.isAvailable;
            const text = ['md', 'txt'].includes(String(file?.extension || '').toLowerCase());
            if (canvas && text && (file.missionId || file.canvasArtifactId)) return this.openAgentCanvas(file);
            if (canvas && (file.kind === 'image' || file.media === 'video')) {
                return this.openAgentMedia({ ...file, kind: file.media === 'video' ? 'video' : 'image' });
            }
            // A Word, an Excel, a PDF: its page, with what it says and its versions (25/12).
            if (canvas && file.documentId) return this.$store.canvas.openDocument(file.documentId, file.name);
            window.open(file.url, '_blank', 'noopener');
        },

        /**
         * The deliverables and the work folder an answer names become links the
         * answer's markdown renders as reference tags (input.css); a name the
         * model wrapped in ** or ` is taken whole.
         */
        linkDeliverables(text, message) {
            const files = (message?.files || []).filter(file => file.name && file.id);
            const hrefs = new Map(files.flatMap(file => [file.fileName, file.name].filter(Boolean).map(name => [name, '#open:' + file.id])));
            // A title can be an ordinary word: it is a link where the sentence sets it apart, « … », **…** or `…`.
            const titles = new Set(files.filter(file => file.fileName && file.fileName !== file.name).map(file => file.name));
            if (this.workFolder?.name && this.workFolder?.href) hrefs.set(this.workFolder.name, '#open:folder');
            if (!hrefs.size) return String(text || '');
            // One pass, longest name first: a link just written is never matched again.
            const names = [...hrefs.keys()].sort((a, b) => b.length - a.length)
                .map(name => name.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'));
            return String(text || '').replace(new RegExp('(\\*\\*|`)?(' + names.join('|') + ')\\1', 'g'),
                (match, wrap, name, at, whole) => {
                    const apart = wrap || (/[«“"]\s?$/.test(whole.slice(0, at)) && /^\s?[»”"]/.test(whole.slice(at + match.length)));
                    return titles.has(name) && !apart ? match : `[${deliverableTitle(name)}](${hrefs.get(name)})`;
                });
        },

        openMention(event, message) {
            const link = event.target.closest?.('a[href^="#open:"]');
            if (!link) {
                // A document named in a sentence opens beside the thread, as its card does; Ctrl still opens a tab.
                const doc = event.target.closest?.('a[href*="/app/editor/"]');
                const id = doc?.getAttribute('href').match(/\/app\/editor\/([0-9a-f-]{36})(?:[?#].*)?$/i)?.[1];
                if (!id || event.ctrlKey || event.metaKey || event.shiftKey || !this.$store?.canvas?.isAvailable) return;
                event.preventDefault();
                this.$store.canvas.openDocument(id, doc.textContent.trim());
                return;
            }
            event.preventDefault();
            const target = link.getAttribute('href').slice('#open:'.length);
            if (target === 'agent') {
                const thread = this.messageController(message);
                const call = (message?.parts || []).find(part => part.name === 'call_agent' && part.result);
                let parsed = null;
                try { parsed = call?.result ? JSON.parse(call.result) : null; } catch { parsed = null; }
                const profile = (this.agents || []).find(agent => agent.id === call?.params?.agent_id) || this.agentOf(thread);
                this.focusAgentThread(thread, {
                    name: parsed?.agent || profile?.name || __('Agent'),
                    avatar: profile?.avatar || null,
                });
                return;
            }
            if (target === 'process') {
                const run = launchedWorkflowRun(message);
                if (run?.id && run?.folder_id) {
                    this.focusProcessRun({
                        runId: run.id,
                        folderId: run.folder_id,
                        name: run.name || '',
                    });
                }
                return;
            }
            if (target === 'folder') { if (this.workFolder?.href) window.location.href = this.workFolder.href; return; }
            const file = (message?.files || []).find(row => String(row.id) === target);
            if (file) this.openDeliverable(file);
        },

        /** Sharing a deliverable is confirmed in a V5 modal, after its review (was a block under the message). */
        sharing: null,

        confirmShare(thread, artifact) {
            if (!thread || !artifact) return;
            artifact.reviewAccepted = false;
            this.sharing = { thread, artifact };
            window.modal.open(this.modalName('agent-share'));
        },

        async shareConfirmed() {
            const { thread, artifact } = this.sharing || {};
            if (!thread || !artifact?.reviewAccepted) return;
            await thread.shareArtifact(artifact);
            window.modal.close();
            this.sharing = null;
        },

        /** The one notice the composer's strip carries, most urgent first; the Agent's route shares its line.
         *  Workspace knowledge status lives calmly inside the `+` menu (like Claude's connectors) instead of
         *  cluttering the empty Chat landing with a permanent warning strip. */
        composerNotice() {
            if (this.conversation && !this.canContinueConversation) return 'readonly';
            if (this.resumingMessageId) return 'resume';
            if (typeof this.budgetBlocked !== 'undefined' && this.budgetBlocked && !this.queue.length) return 'budget';
            return null;
        },

        /** Un Agent de la conversation bloqué par son budget ou les crédits : le bandeau du composeur le dit. */
        get budgetBlocked() {
            const thread = this.conversationAgentThreads.find(row => row.exhausted() && row.canSteer());
            return thread && !this.budgetBannerDismissed[thread.missionId] ? thread : null;
        },
        budgetBannerDismissed: {},

        /** Un outil cliqué dans le fil s'ouvre ici ; rend faux quand il n'y a pas de panneau. */
        focusAgentStep(step) {
            if (this.embedded || !window.sidebar) return false;
            this.rememberProcess();
            this.focusedStep = step;
            this.focusedThread = null;
            this.focusedAgentMeta = null;
            this.focusedProcess = null;
            this.following = false;
            this.openPanel('work');
            return true;
        },

        loadPanel(tab) {
            if (tab === 'deliverables') {
                return this.fetchDeliverables();
            }
            if (tab === 'work' || tab === 'routines') {
                return this.fetchAutomations();
            }
            return Promise.resolve();
        },

        /** Les documents produits par l'assistant dans cette conversation. */
        async fetchDeliverables(force = false) {
            const id = this.conversation?.id;
            if (!id) {
                this.panelDeliverables = [];
                this.panelMissions = [];
                this.panelDeliverablesFor = null;
                return;
            }
            if (!force && this.panelDeliverablesFor === id) {
                return;
            }
            try {
                const missions = (await api.get('/missions', { conversation: id })).data.data || [];
                if (this.conversation?.id !== id) {
                    return;
                }
                this.panelMissions = missions;
                this.panelDeliverables = missions.flatMap(mission => (mission.artifacts || []).filter(artifact => artifact.path).map(artifact => ({ ...artifact, prompt: mission.prompt, mission_id: mission.id })));
                this.panelDeliverablesFor = id;
            } catch {
                // Le panneau reste vide ; le fil, lui, garde ses livrables.
            }
        },

        automationCheck: null,

        /**
         * Ajoute au fil ce qu'un automatisme y a écrit depuis l'ouverture de la page.
         *
         * 22/09 (recette) : le résultat n'apparaissait qu'au rechargement. Seuls les
         * nouveaux messages sont ajoutés : le modèle, l'assistant et le brouillon restent.
         */
        async refreshFromAutomation() {
            const id = this.conversation?.id;
            if (!id || String(id).startsWith('tmp-') || this.conversation.is_temporary
                || this.hasActiveGeneration || globalThis.document?.hidden) {
                return;
            }
            try {
                // La liste des automatismes est relue au plus toutes les 5 minutes.
                if (this.automationCheck?.id !== id || Date.now() - this.automationCheck.at > 300000) {
                    const triggers = (await api.get('/missions/triggers', {}, { errorHandler: false })).data.data || [];
                    const isAwaited = triggers.some(trigger =>
                        trigger.payload?.mission?.conversation_id === id && trigger.status === 'active');
                    // A reminder planned here says its line here too.
                    const reminders = isAwaited ? []
                        : (await api.get('/missions/reminders', {}, { errorHandler: false })).data.data || [];
                    this.automationCheck = { id, at: Date.now(), active: isAwaited
                        || reminders.some(row => row.conversation_id === id && row.status === 'pending') };
                }
                if (!this.automationCheck.active) {
                    return;
                }
                const loaded = (await api.get(`/library/conversations/${id}`, {}, { errorHandler: false, cache: 'no-store' })).data;
                if (this.conversation?.id !== id || this.hasActiveGeneration || !Array.isArray(loaded?.messages)) {
                    return;
                }
                const fresh = loaded.messages.filter(message => !this.map.has(message.id));
                if (!fresh.length) {
                    return;
                }
                const atEnd = this.readsAtEnd;
                fresh.forEach(message => { this.conversation.messages.push(message); this.map.set(message.id, message); });
                this.conversation.meta = loaded.meta ?? this.conversation.meta;
                this.generateTree(loaded.meta?.last_message_id || null);
                if (atEnd) this.$nextTick(() => this.scrollToBottom());
            } catch {
                // La prochaine vérification réessaiera.
            }
        },

        /**
         * Appends newly posted WhatsApp-style process handoff messages (e.g. an Agent finished
         * its analysis or a human chose an option) live without touching the draft or model.
         */
        async refreshProcessThread() {
            const id = this.conversation?.id;
            if (!id || String(id).startsWith('tmp-') || this.conversation.is_temporary) {
                return;
            }
            // Asked while the chat writes: read once it is done. Dropped, an Agent's card and its question stayed
            // unseen, and the person's next message hung off an older one, hiding them for good (essai 17/12).
            if (this.hasActiveGeneration || this._refreshingProcessThread) {
                this._processThreadStale = true;
                return;
            }
            this._processThreadStale = false;
            let read;
            this._refreshingProcessThread = new Promise(resolve => { read = resolve; });
            try {
                const loaded = (await api.get(`/library/conversations/${id}`, {}, { errorHandler: false, cache: 'no-store' })).data;
                if (this.conversation?.id !== id || this.hasActiveGeneration || !Array.isArray(loaded?.messages)) {
                    return;
                }
                const fresh = loaded.messages.filter(message => !this.map.has(message.id));
                if (!fresh.length) {
                    return;
                }
                // The server may have put a sent message after lines this page had not read yet.
                loaded.messages.forEach(message => { const held = this.map.get(message.id); if (held) held.parent_id = message.parent_id; });
                const atEnd = this.readsAtEnd;
                fresh.forEach(message => { this.conversation.messages.push(message); this.map.set(message.id, message); });
                this.conversation.meta = loaded.meta ?? this.conversation.meta;
                this.generateTree(loaded.meta?.last_message_id || null);
                // The process went on: the next message is for the chat again, not for the Agent of an earlier step.
                if (this.selectedAgentId && !this.prompt?.trim() && fresh.some(message => message.process_handoff && !calledAgent(message))) this.selectedAgentId = null;
                if (atEnd) this.$nextTick(() => this.scrollToBottom());
            } catch {
                // Next run event or poll will retry quietly.
            } finally {
                this._refreshingProcessThread = null;
                read();
                this.catchUpProcessThread();
            }
        },

        /** The chat created the project, or found it, and put this conversation in it: the bar shows it too (essai 17/12). */
        followCreatedProject() {
            const part = (this.getLastMessage()?.parts || []).findLast(p => p.type === 'tool' && p.name === 'project_files' && p.result);
            if (!part) return;
            let answer = null;
            try { answer = JSON.parse(part.result); } catch { return; }
            if (!answer?.conversation_in_project || !answer.project?.id || this.workFolder?.id === answer.project.id) return;
            this.workFolder = { ...answer.project, href: `/app/work-folders/${answer.project.id}` };
            this.workFolderId = answer.project.id;
            if (this.conversation) this.conversation.meta = { ...(this.conversation.meta || {}), work_folder_id: answer.project.id };
        },

        /** The process moved while the chat wrote or the thread was being read: read now. */
        catchUpProcessThread() {
            if (this._processThreadStale && !this.hasActiveGeneration) this.refreshProcessThread();
        },

        async fetchAutomations(force = false) {
            if (!force && this.panelAutomationsLoaded) {
                return;
            }
            try {
                // Ceux de cette conversation : c'est là qu'ils ont été demandés et qu'ils rendent leurs résultats.
                this.panelAutomations = ((await api.get('/missions/triggers')).data.data || [])
                    .filter(trigger => trigger.payload?.mission?.conversation_id === this.conversation?.id);
                this.panelAutomationsLoaded = true;
            } catch {
                // Rien à lister : le panneau le dit.
            }
        },

        async automationAction(trigger, action) {
            if (!globalThis.crypto?.randomUUID) {
                return;
            }
            this.panelBusy = true;
            try {
                await api.post('/missions/triggers/' + trigger.id + '/' + action, {}, { headers: { 'Idempotency-Key': crypto.randomUUID() } });
                await this.fetchAutomations(true);
            } catch (error) {
                toast.error(error?.response?.data?.message || __('This action couldn’t be applied.'));
            } finally {
                this.panelBusy = false;
            }
        },

        automationLabel(status) {
            return {
                active: __('Active'),
                paused: __('Paused'),
                blocked: __('Blocked'),
                catchup_pending: __('To resume'),
                disabled: __('Paused'),
            }[status] || status;
        },

        /**
         * Refresh files silently. Only an explicit user gesture opens a pane;
         * generation stays in the conversation throughout the turn.
         */
        followAgentThread({ conversationId, missionId, running, status, artifacts, chargedCredits }) {
            if (!missionId || conversationId !== this.conversation?.id) {
                return;
            }
            const seen = this.agentThreadSeen[missionId] ||= { artifacts: null, running: false, status: null, conversationId };
            // Never force-open the right panel when an Agent starts: it opens strictly on user click.
            if (status && seen.status !== status && ['failed', 'waiting_user', 'waiting_approval', 'waiting_budget', 'paused'].includes(status) && this.readsAtEnd) {
                this.$nextTick(() => this.scrollToBottom?.());
            }
            if (chargedCredits != null && seen.chargedCredits !== chargedCredits) {
                seen.chargedCredits = chargedCredits;
                this.refreshAgentConversationCost(conversationId);
            }
            if (seen.artifacts === null && artifacts > 0 || seen.artifacts !== null && artifacts > seen.artifacts) {
                this.fetchDeliverables(true);
            } else if (seen.running && !running) {
                this.fetchDeliverables(true);
            }
            // It may have handed a part to another Agent, whose card is further down (real trial of 25/12).
            if (seen.running && !running) this.refreshProcessThread();
            seen.artifacts = artifacts;
            seen.running = running;
            seen.status = status || seen.status;
        },

        async refreshAgentConversationCost(conversationId) {
            try {
                const response = await api.get(`/library/conversations/${conversationId}`, {}, { errorHandler: false, cache: 'no-store' });
                if (this.conversation?.id === conversationId && response.data?.id === conversationId) {
                    this.conversation.cost = response.data.cost;
                }
            } catch (_) { /* The durable value is retried on the next refresh. */
                for (const seen of Object.values(this.agentThreadSeen)) delete seen.chargedCredits;
            }
        },

        /**
         * The Recents store pages the list (and the sidebar renders it); this
         * only asks it for the next page. Hosts without the store have no list.
         */
        fetchHistory() {
            if (!this.recentsStore) {
                return Promise.resolve(this.history);
            }

            // Not re-sorted here: the store pages from its last row's id.
            return this.recentsStore.fetch().then(() => this.history);
        },

        getAssistants(cursor = null) {
            if (!cursor && this.assistantsRequest) {
                return this.assistantsRequest;
            }
            if (!cursor && assistantSessionCache
                && Date.now() - assistantSessionCache.savedAt < CHAT_SESSION_CACHE_TTL
            ) {
                this.assistants = assistantSessionCache.data.map((item) => ({ ...item }));
                this.assistantsCursor = assistantSessionCache.cursor;
                this.sortAssistants();
                return Promise.resolve(this.assistants);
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

            const request = api.get('/assistants', params)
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
                        assistantSessionCache = {
                            cursor: this.assistantsCursor,
                            data: this.assistants.map((item) => ({ ...item })),
                            savedAt: Date.now(),
                        };
                        let lastMessage = this.getLastMessage();
                        if (lastMessage) {
                            this.selectAssistant(lastMessage.assistant);
                            this.applyModel(lastMessage.model);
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
                    toast.error(__('Couldn’t load assistants.'));
                })
                .finally(() => {
                    if (!cursor) {
                        this.assistantsRequest = null;
                    }
                });

            if (!cursor) {
                this.assistantsRequest = request;
            }
            return request;
        },

        openAssistantList() {
            this.getAssistants();
            window.modal.open(this.modalName('assistant-list-modal'));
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

        markProcessingMessagesStopped(includeAgents = false) {
            const stopMessage = (message) => {
                if (!message?.isProcessing || (message.agent && !includeAgents)) {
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

        async stopAllGenerations(includeAgents = false) {
            if (this.isStoppingGeneration) {
                return;
            }

            this.isStoppingGeneration = true;

            const threads = includeAgents ? this.ownAgentThreads : [];
            try {
                await Promise.all(threads.map(thread => thread.stop()));
            } catch {
                this.isStoppingGeneration = false;
                return;
            }
            if (threads.some(thread => thread.error)) {
                this.isStoppingGeneration = false;
                return;
            }

            // Leaving the page no longer stops an answer (25/12): the stop is said, then the stream is let go.
            if (this.hasActiveGeneration && this.conversation?.id) {
                api.post(`/ai/conversations/${this.conversation.id}/stop`, {}, { errorHandler: false }).catch(() => {});
            }

            for (const controller of this.generationControllers) {
                controller.abort();
            }

            this.generationControllers = [];
            this.stopProcessing();
            this.stopActiveRun();
            clearTimeout(this._serverRunTimer);
            this.answeringOnServer = null;
            this.markProcessingMessagesStopped(includeAgents);
            this.markAnswering(false);
            const last = this.getLastMessage();
            if (last?.role === 'assistant' && !last.agent) last.stopped = true;
            toast.success(__('Generation stopped.'));
            this.isStoppingGeneration = false;
        },

        async submit() {
            if (!this.canContinueConversation) {
                return;
            }
            if (this.launchingProcess && this.prompt !== this.launchingProcess.prompt) {
                this.launchingProcess = null;
            }

            // A precision or a queued message goes to the Agent, not to the chat:
            // it must not wait for the chat to finish its handoff sentence, or it
            // is silently dropped (recette 26/09). Only a chat turn waits.
            const toAgent = !this.resumingMessageId && this.composerRoute !== 'chat' && this.agentWorking;
            if (this.hasActiveGeneration && !toAgent) {
                this.queueAfterAnswer();
                return;
            }

            if (this.resumingMessageId) {
                const message = (this.conversation?.messages || []).find(row => row.id === this.resumingMessageId);
                const thread = this.messageController(message);
                if (!thread?.canSteer() || thread.busy || (thread.revoked() && !thread.confirmResume) || !this.prompt?.trim()) return;
                if (this.files.length || this.recording) {
                    this.error(__('To attach new documents, start a new request.'));
                    return;
                }
                thread.resumePrompt = this.prompt;
                await thread.resume();
                if (!thread.error) {
                    this.prompt = '';
                    this.resumingMessageId = null;
                }
                return;
            }

            if (this.agentWorking && this.composerRoute !== 'chat') {
                await this.tellAgent();
                return;
            }

            // The folder on the bar may not be the conversation's yet (a chip remembered from before): moved first, or asked.
            const folderId = this.selectedWorkFolderId;
            if (folderId && !this.handoff && !(await this.settleFolderMove(this.workFolder?.id === folderId ? this.workFolder : { id: folderId, name: '' }, true))) {
                return;
            }

            if (!this.agentWorking && this.composerRoute !== 'chat') this.composerRoute = 'chat';
            this.planDeclined = false;

            if (
                !this.handoff
                && this.prompt?.trim() === '/compact'
                && this.files.length === 0
                && !this.recording
                && (this.libraryAttachments?.length || 0) === 0
            ) {
                if (!this.canCompactConversation) {
                    toast.show(__('This conversation is already compact enough.'));
                    this.prompt = '';
                    return;
                }
                this.prompt = '';
                await this.compactConversation();
                return;
            }

            const runnableModel = this.resolveRunnableModel(this.adapter?.model?.key);
            if (!runnableModel) {
                return;
            }

            if (!this.adapter?.model?.granted) {
                this.error(__('No chat models are available on your plan.'));
                return;
            }

            // Hand-off mode: this composer is hosted outside the Chat, where no
            // answer could be read. Nothing is generated here — the message
            // travels to the Chat, which sends it and streams the reply.
            if (this.handoff) {
                await this.handOff(runnableModel);

                return;
            }

            if (!this.canSend || this._syncingBeforeSend) {
                return;
            }

            // A process writes in the conversation on its own: this message follows what it last said, seen or not.
            if (this.bottomWorkflowParts.length || this.queuedChatItemId) {
                this._syncingBeforeSend = true;
                try {
                    // Already being read: that reading may be older than the last line.
                    await this._refreshingProcessThread;
                    await this.refreshProcessThread();
                } finally {
                    this._syncingBeforeSend = false;
                }
                if (!this.canSend) return;
            }

            const promptText = this.prompt || '';
            // A host page hands the panel what it shows now (the process being drawn, 12/11): asked
            // at each send, since the person may have changed it by hand since the last answer.
            if (this.brainstorm && !this.quote) {
                const asked = { quote: '' };
                window.dispatchEvent(new CustomEvent('brainstorm-context', { detail: asked }));
                this.quote = String(asked.quote || '').trim() || null;
            }
            const quote = this.quote;
            // Comments staged in the Canvas panel ride on this message rather
            // than each firing one of their own.
            const comments = this.$store?.canvas?.toPayload?.() || [];
            const selectedWorkFolderId = this.selectedWorkFolderId;
            // Scoped to this instance's own thread, never the document: the
            // Chat page and the floating side panel each render `.message`
            // elements, and a document-wide lookup handed one conversation's
            // last message to the other as parent_id — a guaranteed 404.
            const parentId = this.lastPersistedMessageId();

            this.isProcessing = true;
            this.startActiveRun({
                prompt: promptText,
                parentId,
                quote,
                addUser: Boolean(promptText || this.recording || this.files.length || comments.length),
                files: [...this.files],
                libraryAttachments: [...this.libraryAttachments],
                recording: this.recording,
                queuedItemId: this.queuedChatItemId,
                idempotencyKey: this.queue.find(item => item.id === this.queuedChatItemId)?.chatKey,
            });
            this.prompt = '';
            this.quote = null;

            if (!this.conversation || String(this.conversation.id || '').startsWith('tmp-')) {
                try {
                    await this.createConversation();
                } catch (error) {
                    this.stopProcessing();
                    this.stopActiveRun({ failed: true });
                    return;
                }
            }

            let data = new FormData();
            if (promptText) {
                data.append('content', promptText);
            }
            data.append('model', runnableModel);
            this.rememberModel();

            if (comments.length) {
                data.append('comments', JSON.stringify(comments));
            }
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
                if (this.withProjectStyle && this.projectStyle) data.append('project_style', '1');
            }

            // The very process pressed: two may bear the same name.
            if (this.launchingProcess?.id) {
                data.append('process_id', this.launchingProcess.id);
            }

            // Only what the person sees there: an Agent the chat picks by itself goes by its own mode.
            if (this.showsAgentChip()) {
                data.append('authorization_mode', this.agentModeId());
            }

            // The Agent chosen stays for the next messages: one talks to it as to anyone (14/11 in a project: « mail
            // parti » left for the chat; 23/12 everywhere). Its chip's cross hands back to the chat.
            if (this.selectedAgentId) {
                data.append('agent_id', this.selectedAgentId);
            }

            if (parentId) {
                data.append('parent_id', parentId);
            }

            for (const file of this.files) {
                data.append('files[]', file);
            }

            for (const item of this.libraryAttachments) {
                data.append('library_item_ids[]', item.id);
            }

            const brief = this.handedStudio || this.studioBrief();
            this.handedStudio = null;
            if (brief) {
                data.append('studio', JSON.stringify(brief));
            }

            await this.ask(data);
        },

        /** What is said to an Agent at work: the passage answered, the notes left on a document, then the message. */
        agentWords() {
            const quoted = text => String(text || '').trim().split('\n').map(line => '> ' + line).join('\n');
            return [
                this.quote ? quoted(this.quote) : '',
                ...(this.$store?.canvas?.toPayload?.() || []).map(note => `${note.artifact_title || ''}\n${quoted(note.text)}\n\n${note.comment || ''}`.trim()),
                this.prompt?.trim() || '',
            ].filter(Boolean).join('\n\n');
        },

        /** The files joined while an Agent works, filed as documents it opens. */
        async uploadForAgent(files) {
            const sources = [];
            for (const file of files.map(file => Alpine.raw(file))) {
                if (!uploadKeys.has(file)) uploadKeys.set(file, crypto.randomUUID());
                const body = new FormData();
                body.append('file', file);
                const { data } = await api.post('/missions/uploads', body, {
                    headers: { 'Idempotency-Key': uploadKeys.get(file) }, errorHandler: false,
                });
                sources.push({ type: 'library_item', id: data.id });
            }
            return sources;
        },

        /** Typed while an Agent works: for it now, in place of what it is doing, or kept until it is done. */
        async tellAgent() {
            const joined = [...this.files, ...(this.libraryAttachments || [])];
            if ((!this.canSend && !joined.length) || this.sendingAgentMessage) return;
            if (this.composerRoute === 'queue') {
                if (joined.length || this.recording) {
                    toast.error(__('Only text can wait for the end of the work. Send the attachments now, or remove them.'));
                } else if (this.prompt?.trim()) {
                    this.queue.push({ id: crypto.randomUUID(), text: this.prompt.trim() });
                    this.prompt = '';
                }
                return;
            }
            if (this.recording) {
                toast.error(__('An Agent reads text and documents. Send the recording to the chat, or remove it.'));
                return;
            }
            const thread = this.listeningThread;
            if (!thread) return;
            const typed = this.prompt || '';
            const words = this.agentWords();
            const interrupt = this.composerRoute === 'interrupt';
            let sent = false;
            let over = false;
            this.sendingAgentMessage = true;
            try {
                const sources = [
                    ...(this.libraryAttachments || []).map(item => ({ type: 'library_item', id: item.id })),
                    ...await this.uploadForAgent([...this.files]),
                ];
                const item = { id: crypto.randomUUID(), text: words || __('Here are documents to add to this work.'), source: 'composer',
                    agentMissionId: thread.missionId, commandKey: crypto.randomUUID(),
                    ...(sources.length ? { sources, documents: joined.map(one => one.name || one.title).filter(Boolean) } : {}),
                    ...(interrupt ? { interrupt } : {}) };
                this.queue.push(item);
                this.saveQueue();
                this.prompt = '';
                sent = await this.sendQueuedNow(item) !== false;
                over = !sent && !this.queue.some(row => row.id === item.id);
            } catch (error) {
                toast.error(friendlyError(error));
            } finally {
                this.sendingAgentMessage = false;
                if (sent) {
                    this.clearAttached();
                    this.showWork(thread);
                }
            }
            if (!over) return;
            // The Agent ended first: what was typed, with what was joined to it, asks for its next work.
            this.prompt = typed;
            if (this.canSend) await this.submit();
            else toast.show(__('The Agent has finished. Your message is kept: send it to the chat.'));
        },

        /** What was just said is read in the Agent's message: the thread goes there, wherever it is. */
        showWork(thread) {
            const id = thread.boundMessage?.id;
            if (!id || id === (this.conversation?.messages || []).at(-1)?.id) this.scrollToBottom?.();
            else this.scrollToMessage?.(id);
        },

        /** What went with a message to an Agent leaves the composer, and only then. */
        clearAttached() {
            this.files.forEach(file => this.revokePreview(file));
            this.files = [];
            this.attachmentsExpanded = false;
            this.libraryAttachments = [];
            this.quote = null;
            this.clearComments();
            if (this.composerRoute === 'interrupt') this.composerRoute = 'agent';
        },

        async handOff(model) {
            if (!this.prompt && !this.files.length && !this.libraryAttachments.length) {
                return;
            }
            const prompt = [this.handoffPrefix, this.prompt || ''].filter(Boolean).join(' ');

            this.isProcessing = true;

            const workFolderId = this.selectedWorkFolderId || null;
            const ticket = await storeHandoff({
                prompt,
                model,
                reasoning: JSON.parse(JSON.stringify(this.reasoning ?? false)),
                workFolderId,
                files: this.files.map(file => Alpine.raw(file)),
                // Every other choice of this composer: the Agent picked on a project's page was dropped here, and the
                // chat answered in its place (22/12). Plain copies: the browser refuses to store Alpine's proxies.
                choices: JSON.parse(JSON.stringify({
                    selectedAgentId: this.selectedAgentId,
                    agentMode: this.agentMode,
                    agentPlanning: this.agentPlanning,
                    assistant: this.assistant,
                    libraryAttachments: this.libraryAttachments,
                    handedStudio: this.studioBrief(),
                })),
            });

            const target = new URL('/app/chat', window.location.origin);

            if (ticket) {
                target.searchParams.set('handoff', ticket);
            } else {
                // No storage available: the prompt still travels, its
                // attachments cannot.
                target.searchParams.set('q', prompt);

                if (workFolderId) {
                    target.searchParams.set('work_folder_id', workFolderId);
                }
            }

            window.location.href = target.toString();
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

            // Captured up front: the user can open another conversation while
            // this one streams. The server ends at UNREAD, or AWAITING_INPUT
            // when the turn parks on a card; Recents has to agree.
            const streamedConversation = this.conversation;
            let failed = false;
            let parked = false;
            this.setConversationState(streamedConversation, ItemState.PROCESSING);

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
                this.libraryAttachments = [];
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
                            // Re-read by id: after a refresh `msg` is a detached
                            // copy. `msg` is the last message touched, which may
                            // be the user's; only the answer is « interrupted ».
                            const pending = this.findMessage(
                                (msg?.role === 'assistant' ? msg : this.activeRunAssistantMessage())?.id
                            );
                            if (pending) {
                                pending.isProcessing = false;
                                pending.call = null;
                                pending.generation_incomplete = true;
                                pending.status_label = reconciled
                                    ? null
                                    : __('Response interrupted. You can try again.');
                            }
                            const failureMessage = this.activeRun?.streamError
                                || __('The connection was lost before the response was confirmed.');
                            failed = true;
                            this.stopActiveRun({ failed: true });
                            toast.error(failureMessage);
                            break;
                        }

                        if (terminal.status === 'completed' && terminal.persisted) {
                            // The server says the answer is written. If none of
                            // it reached this message — no deltas applied, or
                            // the message never resolved — the reader would be
                            // left with a blank bubble in front of an answer
                            // that exists. Fetch the stored copy instead.
                            const answer = msg?.role === 'assistant'
                                ? msg
                                : this.activeRunAssistantMessage();
                            if (!answer || this.isMessageEmpty(answer)) {
                                await this.refreshConversationAfterStreamError();
                                this.stopActiveRun();
                                break;
                            }

                            if (msg) {
                                msg.call = null;
                                msg.isProcessing = false;
                                msg.status_label = null;
                                parked = (answer.parts || []).some(
                                    p => isToolPart(p) && isInteractiveTool(p.name) && !p.result
                                );
                                if (this.isMessageVisible(msg.id)) {
                                    this.generateTree(msg.id);
                                }
                            }
                            this.stopActiveRun();
                        } else {
                            const failureMessage = (terminal.message && __(terminal.message))
                                || this.activeRun?.streamError
                                || __('The response couldn’t be generated.');
                            await this.refreshConversationAfterStreamError();
                            failed = terminal.status === 'failed';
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

                    // A tool call has begun but its arguments are still
                    // streaming. For Canvas that gap is the whole document
                    // being written, so the row and its card appear now.
                    if (value.event === 'tool-start') {
                        const chunk = JSON.parse(value.data);
                        msg = this.findMessage(chunk.attributes.message_id);

                        if (msg) {
                            msg.call = { id: chunk.id, name: chunk.name, params: {} };
                            this.ensureToolPart(msg, msg.call, null);
                            this.setActiveRunPhase('tool', this.getToolLabel({ ...msg.call, result: null }, true));

                            if (this.isMessageVisible(msg.id)) {
                                this.generateTree(msg.id);
                            }
                        }

                        await this.$nextTick();
                        continue;
                    }

                    // Part of the arguments has parsed while the rest is still
                    // being written: lets a Canvas placeholder take the shape
                    // the document will land in. tool-call overwrites this.
                    if (value.event === 'tool-args') {
                        const chunk = JSON.parse(value.data);
                        msg = this.findMessage(chunk.attributes.message_id);

                        if (msg) {
                            if (msg.call && msg.call.name === chunk.name) {
                                msg.call = { ...msg.call, params: { ...(msg.call.params || {}), ...(chunk.params || {}) } };
                            }

                            const started = (msg.parts || []).find(p => isToolPart(p) && p.id === chunk.id);
                            const part = this.ensureToolPart(msg, {
                                id: chunk.id,
                                name: chunk.name,
                                params: { ...(started?.params || {}), ...(chunk.params || {}) },
                            }, null);

                            // Nothing further will be read out of this call
                            // before it completes.
                            if (part && chunk.final === true) {
                                part.argsSettled = true;
                            }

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
                                const existing = parts.find(p => isToolPart(p) && String(p.id || '') === String(id));
                                upsertToolPart(parts, {
                                    id,
                                    name,
                                    params: chunk.params || chunk.data?.params || existing?.params || {},
                                    result,
                                });
                            }

                            // The editor next to this chat brings the text it
                            // shows to what the assistant wrote.
                            if (name === 'editor_document_edit') {
                                try {
                                    window.dispatchEvent(new CustomEvent('editor-document-agent-edit', {
                                        detail: JSON.parse(result),
                                    }));
                                } catch (e) {
                                    // A refused edit reports itself in the activity row.
                                }
                            }

                            if (name === 'canvas_create' || name === 'canvas_update') {
                                try {
                                    const written = JSON.parse(result);

                                    // A document whose kind puts it in the
                                    // thread is already on screen under the
                                    // reply; only a long-form one opens the panel.
                                    if (!written.kind || written.kind === 'document') {
                                        this.openCanvas(written);
                                    }
                                } catch (e) {
                                    // A failed write reports its error through
                                    // the activity row.
                                    this.$store?.canvas?.close();
                                }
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
                        // Only an assistant message is still being written: a
                        // user message with no text (voice note, files only)
                        // marked as processing locked the composer for good.
                        // A message we already hold is an update, not a new
                        // turn: resuming a questions card re-sends the message
                        // that asked, and it would otherwise shimmer forever.
                        const held = this.map?.get(msg.id);
                        if (!msg.content && msg.role === 'assistant' && (!held || held.isProcessing)) {
                            msg.isProcessing = true;
                        }

                        this.addMessage(msg);

                        if (msg.role === 'user') {
                            // The staged Canvas comments now live on this message.
                            this.clearComments();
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
                            payload = { message: __('The response couldn’t be generated.') };
                        }
                        // The server writes failure texts in English.
                        if (typeof payload.message === 'string' && payload.message) {
                            payload.message = __(payload.message);
                        }
                        if (this.activeRun) {
                            this.activeRun.streamError = payload.message
                                || __('The response couldn’t be generated.');
                        }
                        const target = msg || this.activeRunAssistantMessage();
                        if (target) {
                            target.parts = target.parts || [];
                            const part = {
                                type: 'error',
                                code: payload.code || 'generation_failed',
                                message: payload.message || __('The response couldn’t be generated.'),
                                retryable: payload.retryable === true,
                                // Identifies the failed run in the server logs.
                                // `correlation_id` is what the stream layer
                                // sends when the failure never reached a run.
                                reference: payload.reference || payload.correlation_id || null,
                            };
                            target.parts.push(part);
                            // Kept on the run: a successful refresh replaces
                            // every message with its server copy, which does
                            // not carry the error part.
                            if (this.activeRun) {
                                this.activeRun.streamErrorPart = { messageId: target.id, part };
                            }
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

                failed = true;
                this.stopActiveRun({ failed: true });
                await this.refreshConversationAfterStreamError();
                this.error(error);
            } finally {
                this.setConversationState(
                    streamedConversation,
                    failed
                        ? ItemState.FAILED
                        : (parked ? ItemState.AWAITING_INPUT : ItemState.UNREAD)
                );
                this.isProcessing = false;
                if (reader) {
                    try {
                        reader.releaseLock();
                    } catch {
                        // Stream may already have released its lock.
                    }
                }
                this.generationControllers = this.generationControllers.filter(item => item !== controller);
                // The balance and the session-limit banner read the workspace
                // store; a generation just charged it.
                state.refreshWorkspace();
            }
        },

        updateScrollButton() {
            if (!this.contentElement) return;

            const { scrollHeight, scrollTop, clientHeight } = this.contentElement;
            const scrollable = scrollHeight - clientHeight > 220;
            const atBottom = scrollHeight - scrollTop - clientHeight < this.scrollThreshold;
            this.showScrollButton = scrollable && !atBottom && !!this.conversation && this.tree.length > 0;
        },

        measurePinnedBarOffset() {
            const content = this.contentElement;

            if (!content) {
                this.pinnedBarOffset = 0;
                return;
            }

            let offset = 0;
            for (const child of content.children) {
                if (child.hasAttribute('data-chat-pinned-actions')) {
                    continue;
                }

                if (getComputedStyle(child).position !== 'sticky') {
                    continue;
                }

                offset += child.getBoundingClientRect().height;
            }

            this.pinnedBarOffset = Math.round(offset);
        },

        getScrollOffset() {
            return 16;
        },

        followAfterScroll() {
            const el = this.contentElement;
            if (!el) return;
            // Back at the bottom resumes following, far from it stops it; in between
            // a pause stays a pause, or each small wheel step was pulled back down.
            const gap = el.scrollHeight - el.scrollTop - el.clientHeight;
            // A tall card added while the thread still glides leaves a gap nobody made: only a move over
            // an unchanged thread is the reader's (recette 22/12: an approval card kept its buttons hidden).
            const grew = el.scrollHeight !== this._followedHeight;
            this._followedHeight = el.scrollHeight;
            if (gap < 8) this._followBottom = true;
            else if (gap >= 120 && !grew) this._followBottom = false;
        },

        scrollToMessage(messageId, behavior = 'smooth') {
            if (!this.contentElement) return;

            this.$nextTick(() => {
                // Scoped like lastPersistedMessageId(): with two chat instances
                // on one page, a document-wide match could scroll this one to a
                // message that belongs to the other.
                const scope = this.$refs.messages || this.contentElement;
                const el = scope.querySelector(`.message[data-id="${messageId}"]`);

                if (!el) return;

                const offset = this.getScrollOffset();
                const elTop = el.getBoundingClientRect().top;
                const containerTop = this.contentElement.getBoundingClientRect().top;
                const scrollTop = this.contentElement.scrollTop + (elTop - containerTop) - offset;

                this.contentElement.scrollTo({ top: scrollTop, behavior });
                setTimeout(() => this.updateScrollButton(), behavior === 'smooth' ? 300 : 0);
            });
        },

        /** Reading at the end of the thread: what arrives by itself may be shown. Higher up, nobody is moved. */
        get readsAtEnd() {
            const el = this.contentElement;
            return !el || this._followBottom || el.scrollHeight - el.scrollTop - el.clientHeight < 300;
        },

        laterSheet(part) {
            return laterSheet(this.conversation?.messages, part);
        },

        scrollToBottom() {
            const target = this.$refs.messages || this.contentElement;

            if (!target) return;
            this._followBottom = true;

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
                return __('An unexpected error occurred.');
            }

            if (typeof error === 'string') {
                return error;
            }

            // Un code technique (« mission_resource_not_found ») n'est pas un
            // message : le travail d'Agent a ses propres phrases.
            const code = error?.response?.data?.code ?? error?.response?.data?.message;
            if (typeof code === 'string' && /^[a-z][a-z0-9_:]*$/.test(code)) {
                return friendlyError({ code });
            }

            if (typeof error?.response?.data?.message === 'string') {
                return error.response.data.message;
            }

            if (typeof error?.data?.message === 'string') {
                return error.data.message;
            }

            // fetch() rejects with a TypeError when the network drops: its
            // text (« Failed to fetch ») is the browser's, not ours.
            if (error instanceof TypeError) {
                return __('Can’t reach the server. Check your connection and try again.');
            }

            // A non-JSON failure (proxy page, 413, 5xx) only has a statusText.
            if (error?.response) {
                return __('The server couldn’t process the request. Try again in a moment.');
            }

            if (typeof error?.message === 'string' && error.message.trim() !== '') {
                return error.message;
            }

            return __('An unexpected error occurred.');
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
            // Only this run's bubbles travel: a temporary message left over
            // from an earlier failed send would otherwise be shown twice.
            const pendingRunIds = this.activeRunMessageIds();
            const pendingRunMessages = (this.conversation?.messages || [])
                .filter(message => pendingRunIds.includes(message.id));
            // Private mode rides on the request header: the server makes the
            // conversation temporary.
            let resp = await api.post(this.conversationEndpoint || '/ai/conversations', {});
            // Named before the first message, so the server keeps this title instead of guessing one.
            const launchTitle = this.launchTitle;
            this.launchTitle = null;
            if (launchTitle && resp.data?.id) {
                await api.post(`/library/conversations/${resp.data.id}`, { title: launchTitle.substring(0, 255) }, { errorHandler: false })
                    .then(() => { resp.data.title = launchTitle.substring(0, 255); })
                    .catch(() => {});
            }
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
                this.applyModel(pendingModel);
                if (this.adapter?.model?.key === pendingModel) {
                    this.reasoning = pendingReasoning;
                }
            }
            if (this.activeRun) {
                this.activeRun.conversationId = conversation.id;
            }

            if (pendingWorkFolder) {
                this.applyWorkFolder(pendingWorkFolder);
            }
        },


        async refreshConversationAfterStreamError() {
            const streamError = this.activeRun?.streamErrorPart || null;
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

                // The server copy has no error part: put it back on the
                // message it was reported for, so the failure stays visible.
                const failed = streamError ? this.findMessage(streamError.messageId) : null;
                if (failed) {
                    failed.parts = failed.parts || [];
                    if (!failed.parts.some(part => part.type === 'error')) {
                        failed.parts.push(streamError.part);
                    }
                    failed.isProcessing = false;
                }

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
                        toast.error(__('Couldn’t save the conversation context.'));
                    }
                });
        },

        /** Sent while Portia still answers: kept, and sent by itself once it is done (audit 22/12: Enter did nothing). */
        queueAfterAnswer() {
            if (this.resumingMessageId || this.queueDispatching || !this.prompt?.trim()) return;
            // Attachments do not queue, and the queue waits for a working Agent: what is meant for the chat now stays here.
            if (this.agentWorking || this.files.length || this.recording || this.libraryAttachments?.length || this.$store?.canvas?.comments?.length) {
                toast.show(__('Portia is finishing its answer: send again in a moment.'));
                return;
            }
            this.queue.push({ id: crypto.randomUUID(), text: this.prompt.trim() });
            this.queuePaused = false;
            this.prompt = '';
        },

        enter(e) {
            // Enter confirms a candidate in an IME (Japanese, Chinese, Korean…);
            // it is not a send. 229 is what older engines report instead.
            if (e.isComposing || e.keyCode === 229) {
                return;
            }

            if (e.key === 'Enter' && !e.shiftKey && this.canSend) {
                e.preventDefault();
                this.submit();
            }
        },

        async paste(e) {
            if (this.fileTypes.length === 0) {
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
            // Every drop is told once: a file that silently vanished from the
            // composer looked like an attached one to the person sending.
            for (const f of fileList) {
                if (this.files.length + this.libraryAttachments.length >= this.maxFiles) {
                    toast.error(__('You can attach up to :count files.').replace(':count', this.maxFiles));
                    break;
                }

                let file = f;

                if (needsImageNormalization(file)) {
                    try {
                        file = await normalizeImageFile(file);
                    } catch {
                        toast.error(__('Couldn’t read the image :name.').replace(':name', f.name));
                        continue;
                    }
                }

                if (!isFileTypeAllowed(file, this.fileTypes)) {
                    toast.error(__('Unsupported file type: :name').replace(':name', file.name));
                    continue;
                }

                if (file.size > CHAT_MAX_FILE_BYTES) {
                    toast.error(__(':name exceeds the 25 MB size limit.').replace(':name', file.name));
                    continue;
                }

                const total = this.files.reduce((sum, existing) => sum + (existing.size || 0), 0);
                if (total + file.size > CHAT_MAX_TOTAL_BYTES) {
                    toast.error(__('Attachments can’t exceed 50 MB in total.'));
                    break;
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

        /** What Portia wrote itself, without the answer of an Agent it called, which has its own bubble and toolbar. */
        ownText(message) {
            return (message?.parts || [])
                .filter(part => part.type === 'text' && !part.agent && !part.step)
                .map(part => part.text ?? part.content ?? '')
                .join('');
        },

        copy(message) {
            const content = this.ownText(message).trim() ? this.ownText(message) : this.messagePlainText(message);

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
            // Rendered text, not the DOM's: stringifying the range would drag
            // in hidden nodes and the citation chips.
            let text = selectionText(range);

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

            // The mouseup listener is on `document`, so both chat instances on
            // a page see every selection. Without this the page's instance
            // claimed text selected inside the floating panel and would have
            // branched a side discussion from the wrong conversation.
            let ownScope = this.$refs.messages || this.contentElement;
            if (ownScope && !ownScope.contains(messageEl)) return;

            // V5: the button sits over the start of the selection, placed in
            // its parent's coordinates so it scrolls with the thread.
            let startNode = range.startContainer;
            let startOffset = range.startOffset;

            let rect;
            if (startNode.nodeType === Node.TEXT_NODE) {
                let tempRange = document.createRange();
                tempRange.setStart(startNode, startOffset);
                tempRange.setEnd(startNode, Math.min(startOffset + 1, startNode.length));
                rect = tempRange.getBoundingClientRect();
            } else if (startNode.nodeType === Node.ELEMENT_NODE) {
                rect = startNode.getBoundingClientRect();
            }

            if (!rect) return;

            let container = this.$refs.quote.parentElement;
            let containerRect = container.getBoundingClientRect();

            this.$refs.quote.style.top = (rect.top - containerRect.top + container.scrollTop) + 'px';
            this.$refs.quote.style.left = (rect.left - containerRect.left + container.scrollLeft) + 'px';

            this.$refs.quote.classList.add('flex');
            this.$refs.quote.classList.remove('hidden');

            this.$refs.quote.dataset.value = text;
        },

        /**
         * Opens the floating panel on a side discussion about the selected
         * passage, without disturbing the conversation it came from.
         */
        startSideDiscussion() {
            const seed = String(this.$refs.quote?.dataset.value || '').trim();

            this.hideQuoteBar();
            window.getSelection()?.removeAllRanges?.();

            if (!seed || !this.conversation?.id) {
                return;
            }

            window.dispatchEvent(new CustomEvent('brainstorm-open', {
                detail: {
                    seed,
                    context: this.conversation.id,
                    // Without a target the panel's « use this » button has
                    // nowhere to write, so it silently did nothing.
                    target: 'chat-prompt',
                    label: __('Side conversation'),
                },
            }));
        },

        hideQuoteBar() {
            if (!this.$refs.quote) {
                return;
            }

            this.$refs.quote.dataset.value = null;
            this.$refs.quote.classList.add('hidden');
            this.$refs.quote.classList.remove('flex');
        },

        selectQuote() {
            this.quote = this.$refs.quote.dataset.value;
            this.$refs.quote.dataset.value = null;

            this.$refs.quote.classList.add('hidden');
            this.$refs.quote.classList.remove('flex');

            // Clear selection
            window.getSelection().removeAllRanges();
        },

        replyToMessage(message) {
            const raw = quoteText(this.ownText(message)) || quoteText(this.messagePlainText(message));
            if (!raw) {
                return;
            }
            this.quote = raw.length > 220 ? `${raw.slice(0, 217)}…` : raw;
            this.$nextTick(() => {
                this.$refs.prompt?.focus();
            });
        },

        formatMessageTime(message) {
            const raw = message?.created_at;
            if (!raw) {
                return '';
            }
            const date = typeof raw === 'number'
                ? new Date(raw < 1e12 ? raw * 1000 : raw)
                : new Date(raw);
            if (Number.isNaN(date.getTime())) {
                return '';
            }
            return date.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
        },

        regenerate(message, model = null, assistant = null) {
            if (this.hasActiveGeneration) {
                return;
            }

            if (message.agent) {
                this.prepareMessageResume(message);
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

            // Retrying a failed bubble the server never stored: drop it, or
            // the retry would sit beside it as a « 1/2 » branch.
            if (message.temporary) {
                this.conversation.messages = this.conversation.messages.filter(item => item.id !== message.id);
                this.map?.delete(message.id);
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
            // The server keeps generating (and billing) a stream whose client
            // merely went away; abort it before the conversation disappears.
            if (this.hasActiveGeneration || this.activeAgentThreads.length) {
                this.stopAllGenerations(true);
            }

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
                this.applyModel(this.assistant.model);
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

                case 'transcription':
                    return 'transcriber';

                // The Writer form is gone; documents open in the Editor.
                case 'document':
                    return 'editor';

                default:
                    return 'library';
            }
        },

        chooseAdapter(adapter) {
            if (this.options) {
                this.options.adapter = adapter;

                if (this.assistants?.length > 0) {
                    window.modal.open(this.modalName('chat-options'));
                } else {
                    this.applyOptions();
                }
            } else {
                this.applyModel(adapter.model.key)
                window.modal.close();
            }
        },

        chooseAssistant(asssitant) {
            if (this.options) {
                this.options.assistant = asssitant;
                this.options.model = asssitant?.model || this.options.model;
                window.modal.open(this.modalName('chat-options'));
            } else {
                this.selectAssistant(asssitant)
                window.modal.close();
            }
        },

        /**
         * Namespaces a modal name to this chat instance.
         *
         * Templates call it too, so the same name resolves identically whether
         * it is opened from JS or from an inline handler.
         */
        modalName(name) {
            return this.modalPrefix + name;
        },

        /**
         * Id of the last message actually saved in *this* conversation, used as
         * the parent of the next one.
         *
         * Walks this instance's own thread, so the Chat page and the floating
         * side panel never hand each other a parent. Optimistic messages carry
         * a temporary id the server never saw: they are skipped up the chain
         * rather than returning nothing, which would open a second root.
         */
        lastPersistedMessageId() {
            let message = this.getLastMessage();

            while (message && String(message.id).startsWith('tmp-')) {
                message = message.parent_id ? this.map?.get(message.parent_id) : null;
            }

            return message?.id || null;
        },

        showOptions(message) {
            if (message) {
                let adapter = this.findAdapter(message.model) || this.adapter;

                this.options = {
                    assistant: message.assistant,
                    message: message,
                    adapter: adapter,
                };


                window.modal.open(this.modalName('chat-options'));
                return;
            } else {
                this.options = null;
                this.openAssistantList();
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
                return __('Microphone recording requires a secure context. Use HTTPS, or localhost for local development.');
            }

            if (!navigator.mediaDevices?.getUserMedia || !window.MediaRecorder) {
                return __('Audio recording isn’t supported in this browser.');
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
                this.error(__('Audio recording isn’t supported in this browser.'));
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
                            this.error(__('An unexpected error occurred. Please try again later.'));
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
                    this.error(__('Couldn’t access the microphone. Check your browser permissions.'));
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

    }));
}
