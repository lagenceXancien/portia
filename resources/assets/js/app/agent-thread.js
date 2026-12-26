import Alpine from 'alpinejs';
import api from './agent-api.js';
import { statusLabel, friendlyError } from './missions.js';
import { operationFields, plainAction, editableFields, editsFrom, nextTranche } from './agent-operations.js';
import { oneAtATime } from '../base/one-at-a-time.js';
import { __, p__ } from '../base/translate';
import { unbreak } from '../base/helpers';
import { agentModeLabel } from './agent-modes.js';
import { agentMessageParts, agentMessageFiles, agentArtifactLinks, agentStepSegments, inReadingOrder } from './agent-message.js';

/** What a finished work took: its duration, then its cost. */
export function missionTotals(mission) {
  const spent = mission.charged_credits ?? mission.observed_credits;
  const seconds = mission.finished_at ? mission.finished_at - mission.created_at : null;
  const duration = seconds > 0 ? (seconds < 60 ? __(':count s').replace(':count', seconds) : __(':count min').replace(':count', Math.round(seconds / 60))) : '';
  return [duration, spent != null && spent > 0 ? __(':count credits').replace(':count', Math.ceil(spent).toLocaleString()) : ''].filter(Boolean).join(' · ');
}

/** The engine says no: a 4xx, or the work's setup changed while it started. Waiting alone changes nothing. */
const refused = error => error === 'provider_resource_configuration_changed'
  || (typeof error === 'string' && /^(agents|anthropic)_http_(400|401|403|404|413|422)$/.test(error));

/**
 * A check that the engine refused for good (A.1.5), and that nobody tries any more. The server ends such a work
 * itself at the third refusal in a row: until then it is at work, and « Resume » would start it twice (23/12).
 */
export function refusedForGood({ status, error, repeated_error: streak } = {}) {
  return status === 'reconciliation' && refused(error) && !(Date.now() / 1000 - streak?.last_at < 120);
}

/** Its service missed more than one call in a row: the work goes on by itself when it answers again. */
export function serviceAway({ repeated_error: streak } = {}) {
  return streak?.count > 1 && !refused(streak.code);
}

/** It does nothing more until a person acts: an answer, an approval, credits, or « Resume » after a pause. */
export const WAITING = ['waiting_user', 'waiting_approval', 'waiting_budget', 'paused'];
const LIVE = ['queued', 'running', ...WAITING];

/**
 * Headless execution adapter for one native chat message.
 *
 * Nothing is executed here: the mission runs on the server, and this adapter only
 * reads its state, so closing the browser or reloading the page changes
 * nothing. It reuses the mission endpoints the supervision screens use — same
 * history cursor, same live events, same approvals and same billing commands.
 */
export function agentThread() {
  Alpine.data('agentThread', () => ({
    conversationId: null,
    messageId: null,
    boundMessage: null,
    embedded: false,
    baseParts: [],
    baseFiles: [],
    state: null,
    missionId: null,
    runningBefore: null,
    documents: [],
    unavailable: null,

    mission: null,
    history: [],
    saying: [],
    historyBefore: null,
    liveParts: {},
    liveText: '',
    liveDetail: '',
    detailsOpen: false,

    busy: false,
    /** Stop already clicked; stays true until the mission stops or cancel fails. */
    stopRequested: false,
    /** Pause already clicked, until the server says it. */
    pauseRequested: false,
    /** La consigne d'une reprise : la même, ou une autre. */
    resumePrompt: null,
    /** Le montant qu'on ajoute à un budget signé et atteint. */
    extraBudget: null,
    error: '',
    errorCode: '',
    notice: '',
    /** Le travail n'existe plus (effacé) : ce n'est ni une panne ni un accès perdu. */
    gone: false,
    pendingKeys: {},
    lastReceiptCheck: 0,
    confirmResume: false,

    timer: null,
    clock: null,
    clockOffset: 0,
    elapsed: 0,
    stream: null,
    streamCursor: 0,
    disposed: false,

    /**
     * Quitter la page doit rendre la connexion de suivi au serveur : elle est
     * volontairement longue, et la garder ouverte après un départ occupe une
     * connexion pour rien. `destroy()` ne suffit pas, il ne se déclenche qu'au
     * retrait de l'élément.
     */
    init() {
      this._release = () => {
        clearInterval(this.clock);
        clearTimeout(this.timer);
        this.stream?.close();
        this.stream = null;
      };
      window.addEventListener('pagehide', this._release);
    },

    /** Re-runs whenever the message changes state, including after a reload. */
    attach(message, conversationId) {
      const agent = message?.agent;

      if (!agent) {
        return;
      }

      this.conversationId = conversationId || this.conversationId;
      const changed = this.boundMessage !== message;
      // Mobilisé par le chat, l'Agent travaille sous sa réponse : on garde
      // celle-ci telle quelle et on ajoute le travail à la suite.
      this.embedded = agent.embedded === true;
      if (changed && this.embedded) {
        this.baseParts = [...(message.parts || [])].filter(part => !part?.agent);
        this.baseFiles = [...(message.files || [])].filter(file => !file?.agent);
      }
      this.boundMessage = message;
      this.messageId = message.id;
      this.state = agent.state;
      this.runningBefore = agent.running_before || null;
      this.documents = Array.isArray(agent.documents) ? agent.documents : [];
      this.unavailable = agent.message || null;

      const store = Alpine.store('agentThreads');
      if (store) {
        store.threads ||= {};
        store.threads[this.messageId] = this;
      }

      if (agent.state === 'continued' || agent.state === 'unavailable') {
        return;
      }

      if (changed && agent.mission_id === this.missionId) {
        queueMicrotask(() => this.projectMessage());
      }

      if (agent.mission_id && agent.mission_id !== this.missionId) {
        this.missionId = agent.mission_id;
        this.pendingKeys = this.readPendingKeys();
        this.mission = null;
        this.history = [];
        this.historyBefore = null;
        if (!this.embedded && !message.content && !message.parts?.length) {
          message.isProcessing = true;
          message.status_label = __('Loading response…');
        }
        this.refresh();
      }
    },

    /** Refresh the native message and notify the conversation's file index. */
    publish() {
      this.projectMessage();
      window.dispatchEvent(new CustomEvent('agent-thread-refreshed', {
        detail: {
          conversationId: this.conversationId,
          missionId: this.missionId,
          running: this.isRunning(),
          status: this.executionStatus(),
          artifacts: (this.mission?.artifacts || []).length,
          chargedCredits: this.mission?.charged_credits,
        },
      }));
    },

    destroy() {
      this.disposed = true;
      clearInterval(this.clock);
      clearTimeout(this.timer);
      this.stream?.close();
      window.removeEventListener('pagehide', this._release);
      const store = Alpine.store('agentThreads');
      if (store?.threads?.[this.messageId] === this) delete store.threads[this.messageId];
    },

    /** What the person has just written reads in the thread at once, on its way; null when it got there, or did not. */
    say(item) {
      if (item && this.pendingApprovals().length) this.declined();
      this.saying = item ? [{ id: 'saying-' + item.id, role: 'instruction', from_person: true, unread: true,
        text: item.text, documents: item.documents }] : [];
      this.projectMessage();
    },

    /** Headless transport: the chat owns all visible rendering. */
    projectMessage() {
      if (!this.boundMessage || this.disposed) return;
      const parts = agentMessageParts([...this.history, ...this.saying], this.liveText, this.liveDetail, this.mission?.subagents);
      for (const part of parts) {
        // Ce que l'Agent dit, et non le chat : le fil le range sous sa ligne de parole.
        part.agent = true;
        if (part.type === 'text') part.text = agentArtifactLinks(part.text, this.mission?.artifacts);
      }
      if (this.embedded) {
        // La réponse du chat reste la sienne ; le composeur reste libre pendant
        // que l'Agent travaille : sa progression se lit dans sa carte.
        this.boundMessage.parts = [...this.baseParts, ...parts];
        this.boundMessage.files = [...this.baseFiles, ...agentMessageFiles(this.mission?.artifacts)];
        return;
      }
      this.boundMessage.parts = parts;
      this.boundMessage.content = parts.filter(part => part.type === 'text').map(part => part.text).join('\n\n');
      this.boundMessage.files = agentMessageFiles(this.mission?.artifacts);
      // Saved answer text is already rendered above; it is not an extra deliverable.
      this.boundMessage.items = [];
      this.boundMessage.isProcessing = this.isRunning();
      this.boundMessage.status_label = this.error || this.stoppedReason() || (this.isRunning() ? this.summary() : '');
    },

    label(status) {
      return statusLabel(status);
    },

    /** What the Agent goes by now: its owner may change it while it works. */
    modeLabel() {
      return agentModeLabel(this.mission?.authorization_mode);
    },

    /**
     * Un plan rendu, et rien d'écrit. La suite est une nouvelle demande :
     * relancer celle-ci la ferait repartir en mode plan.
     */
    planReady() {
      return this.mission?.authorization_mode === 'plan'
        && ['succeeded', 'failed', 'cancelled'].includes(this.executionStatus());
    },

    executePlan() {
      this.$dispatch('agent-plan-accepted', { prompt: this.mission?.prompt || '' });
    },

    executionStatus() {
      return this.mission?.execution_status || this.mission?.status || null;
    },

    /**
     * Une vérification qui ne mène plus nulle part (A.1.5, 22/11) : le fournisseur a refusé et
     * le serveur a gardé une erreur. Ce n'est plus « Portia vérifie », c'est une fin, à reprendre.
     */
    stalled() {
      return refusedForGood(this.mission || {});
    },

    isRunning() {
      // Pas encore démarrée et en vérification : le serveur retente seul (22/09, la
      // session OpenAI s'est créée 10 s après). Le suivi continue au lieu d'afficher « Reprendre ».
      // execution_status vaut alors « reconciliation » (repli sur le statut côté serveur).
      if (this.stalled()) return false;
      return LIVE.includes(this.executionStatus())
        || (this.mission?.status === 'reconciliation' && [undefined, null, 'reconciliation'].includes(this.mission?.execution_status));
    },

    isStopping() {
      return Boolean(this.isRunning() && (this.stopRequested || this.mission?.cancel_requested === true));
    },

    /** Nothing moves until a person acts. */
    isWaiting() { return WAITING.includes(this.executionStatus()); },

    /** Held by the person, and not stopped yet: the Agent ends the action it has under way. */
    isPausing() {
      return Boolean(this.isRunning() && !this.isWaiting() && (this.pauseRequested || this.mission?.pausing === true));
    },

    isAway() { return Boolean(this.isRunning() && serviceAway(this.mission)); },

    /** Only while it works: one that waits for the person is already still, and spends nothing. */
    canPause() {
      return Boolean(this.mission?.can_pause && this.canAnswer() && this.isRunning() && !this.isStopping() && !this.isWaiting());
    },

    activityStage() {
      if (!this.mission) return 'loading';
      if (this.stalled()) return 'ended';
      if (this.mission.status === 'reconciliation' && !this.mission.provider_session_ready) return 'verifying';
      if (this.mission.session_creation_started && !this.mission.provider_session_ready) {
        return this.mission.provider_connection_uncertain ? 'verifying' : 'connecting';
      }
      if (this.executionStatus() === 'queued') return 'queued';
      if (this.executionStatus() !== 'running') return this.executionStatus();
      if (!this.mission.provider_session_ready) return 'preparing';
      return (this.mission.items || []).length > 0
        || this.history.some(entry => ['assistant', 'commentary', 'action'].includes(entry.role) && entry.text)
        || this.liveText || this.liveDetail ? 'working' : 'starting';
    },

    /** What the person sees as one line above the details, said with the Agent's name. */
    summary(name = __('The Agent')) {
      if (this.state === 'continued') {
        return __('Clarification sent');
      }

      if (this.state === 'unavailable') {
        return this.unavailable || __('Agent mode unavailable');
      }

      if (this.revoked()) {
        return this.erased() ? __('Work deleted') : __('Access to confirm');
      }

      if (!this.mission) {
        return __('Loading tracking…');
      }

      if (this.isStopping()) {
        return __('Stopping…');
      }

      if (this.isPausing()) {
        return __('Pausing…');
      }

      if (this.mission.status === 'reconciliation'
        && this.mission.error === 'session_creation_requires_reconciliation') {
        return friendlyError({ code: this.mission.error });
      }

      const stage = this.activityStage();
      const said = text => text.replace(':name', name);
      if (this.isAway()) return __('Its service isn’t responding: it goes on by itself');
      if (stage === 'queued') return said(__(':name is waiting for its turn'));
      if (stage === 'connecting') return said(__(':name is connecting to its provider…'));
      if (stage === 'verifying') return said(__(':name is checking that it started…'));
      if (stage === 'preparing') return said(__(':name is preparing its workspace…'));
      if (stage === 'starting') return said(__(':name is thinking…'));
      if (stage === 'working') {
        const action = this.currentAction();
        if (action) return action;
        const helpers = this.helpersAtWork();
        if (helpers) return helpers;
        const last = [...this.history].reverse().find(entry =>
          ['assistant', 'commentary', 'action'].includes(entry.role) && Number(entry.created_at) > 0);
        const age = last ? Math.max(0, Math.floor(this.elapsed + Number(this.mission.created_at || 0) - Number(last.created_at))) : 0;
        const duration = age >= 60
          ? __(':count min').replace(':count', Math.floor(age / 60))
          : __(':count s').replace(':count', age);
        return age >= 20
          ? said(__(':name is still working · last activity :duration ago')).replace(':duration', duration)
          : said(__(':name is working…'));
      }

      // Pendant le travail, dire ce qui se passe maintenant vaut mieux que
      // répéter « en cours ».
      return this.label(this.executionStatus());
    },

    /**
     * Le déroulé du travail, dans l'ordre.
     *
     * Une session renvoie bien plus que des réponses : les commandes lancées,
     * les recherches, les appels d'outils. Tout était enregistré et rien
     * n'était montré, si bien qu'entre l'envoi et le résultat il n'y avait
     * rien à regarder.
     */
    timeline() {
      return this.entries().filter(entry => !entry.subagent_id);
    },

    /** Ce qu'un assistant délégué a fait, à ouvrir séparément. */
    subagentEntries(subagent) {
      return this.entries().filter(entry => entry.subagent_id === subagent.id);
    },

    entries() {
      return this.history.filter(entry => ['assistant', 'commentary', 'action', 'reasoning'].includes(entry.role)
        && (entry.text || entry.detail));
    },

    /** Its helpers at work, said while the Agent itself only waits for them (real trial of 25/12). */
    helpersAtWork() {
      const count = (this.mission?.subagents || []).filter(helper => helper.status === 'running').length;
      if (!count) return null;
      return count > 1 ? __(':count helpers are working').replace(':count', count) : __('A helper is working');
    },

    /** Ce que l'agent est en train de faire, pour la ligne d'état. */
    currentAction() {
      const action = [...this.history].reverse().find(entry => entry.role === 'action' && !entry.subagent_id);
      if (!action || ['done', 'failed', 'rejected'].includes(action.status) || action.id === this.refusedAction) return null;
      if (['ask_user', 'ask_questions'].includes(action.tool?.name) && this.pendingQuestions().length === 0) return null;
      // La même phrase que dans le déroulé, pas « Claude · web_search » (recette 26/09).
      return (action.tool && (plainAction(action.tool.name, action.tool.arguments || {}) || action.tool.label)) || action.text;
    },

    actionIcon(entry) {
      return {
        command_execution: 'ti-terminal-2',
        web_search_call: 'ti-world-search',
        mcp_call: 'ti-plug-connected',
      }[entry.type] || 'ti-tool';
    },

    actionLabel(entry) {
      return entry.type === 'web_search_call' ? __('Web search: :query').replace(':query', entry.text) : entry.text;
    },

    /**
     * Ce qu'il reste de fenêtre de contexte, en pourcentage.
     *
     * Null tant que la capacité publiée ne déclare pas sa fenêtre : on ne
     * devine pas la taille d'un modèle.
     */
    contextLeft() {
      const left = this.mission?.context_left;
      return typeof left === 'number' ? left : null;
    },

    /**
     * Ce qu'il reste des crédits de l'espace, en pourcentage, et seulement
     * quand la réserve baisse.
     *
     * Prévenir avant le mur, sans jamais afficher un montant : personne ici ne
     * sait ce que vaut un crédit, et un pourcentage se lit sans le savoir.
     */
    creditsLeft() {
      const left = Alpine.store('workspace')?.credit_left_percent;
      return typeof left === 'number' && left <= 20 ? left : null;
    },

    /** Depuis combien de temps l'agent travaille, en minutes et secondes (ou heures/minutes au-delà d'une heure). */
    elapsedLabel() {
      const total = Math.max(0, Math.floor(this.elapsed));
      if (total >= 3600) {
        const hours = Math.floor(total / 3600);
        const mins = Math.floor((total % 3600) / 60);
        return mins > 0 ? `${hours} h ${String(mins).padStart(2, '0')} min` : `${hours} h`;
      }
      return String(Math.floor(total / 60)).padStart(2, '0') + ':' + String(total % 60).padStart(2, '0');
    },

    tick() {
      const started = Number(this.mission?.attempt_started_at || this.mission?.created_at || 0);
      const waited = Math.max(0, Number(this.mission?.waited_seconds || 0));
      const now = Math.floor(Date.now() / 1000) - (Number(this.clockOffset) || 0);
      this.elapsed = started ? Math.max(0, now - started - waited) : 0;

      if (!this.isRunning() || this.isStopping() || WAITING.includes(this.executionStatus())) {
        clearInterval(this.clock);
        this.clock = null;
        return;
      }

      this.clock ||= setInterval(() => this.tick(), 1000);
    },

    /**
     * Ce lecteur peut-il agir sur ce travail, ou seulement le suivre ?
     *
     * Le serveur réserve l'arrêt, la reprise, le plafond, les autorisations et
     * le partage au propriétaire. Tant que le suivi ne l'a pas dit, on ne
     * suppose rien : un bouton qu'on ne peut pas utiliser vaut moins que pas
     * de bouton du tout.
     */
    canSteer() {
      return this.mission?.can_steer === true;
    },

    /** Its questions and approvals: its owner, or (A.1.4, 22/11) anyone who may edit its project. */
    canAnswer() {
      return this.mission?.can_answer === true || this.canSteer();
    },

    /**
     * Le travail s'est arrêté parce qu'un accès a changé.
     *
     * Le serveur sait repartir sur le contexte restant ; encore faut-il que le
     * fil le dise, sans quoi la personne ne voit que des commandes qui échouent.
     */
    revoked() {
      return this.mission?.context_revoked === true;
    },

    /** Une mission effacée pour confidentialité ne se reprend pas. */
    erased() {
      const status = this.mission?.cleanup_status;

      return status !== undefined && status !== null && status !== 'retained';
    },

    /** Pourquoi une demande s'est arrêtée, quand le serveur le dit. */
    stoppedReason() {
      if (!this.isRunning() && this.mission?.budget_ended) {
        // Le livrable est là : l'arrêt est venu après, il ne l'annule pas (24/09).
        return (this.mission.artifacts || []).some((artifact) => artifact.path)
          ? __('Deliverable saved, then stopped at the routine’s cap. If this keeps happening, raise its budget in Routines, Behavior tab.')
          : __('Stopped at the routine’s cap. Raise its budget in Routines, Behavior tab.');
      }
      return !this.isRunning() && this.executionStatus() !== 'succeeded' && this.mission?.error && !this.revoked()
        ? friendlyError({ code: this.mission.error })
        : null;
    },

    revokedReason() {
      return this.mission?.error
        ? friendlyError({ code: this.mission.error })
        : __('An access this work needs has changed.');
    },

    /** Whether message-work-actions has anything to render (avoids phantom flex gaps in the thread). */
    hasVisibleActions({ suppressStoppedReason = false, shareInMenu = false, budgetHere = false, hasContent = false } = {}) {
      if (this.error || this.notice || this.state === 'continued' || this.state === 'unavailable') return true;
      if (!suppressStoppedReason && this.stoppedReason() && hasContent) return true;
      if (this.revoked() || this.erased() || this.mission?.stream_gap || this.planReady()) return true;
      if (this.exhausted() && (!suppressStoppedReason || (budgetHere && this.raisable()))) return true;
      if (this.historyBefore || (this.mission?.routine_id && !this.isRunning())) return true;
      if (this.resumable() && this.executionStatus() !== 'succeeded' && !this.planReady()) return true;
      return (this.mission?.artifacts || []).some(item => item.path && (item.review_required || (!shareInMenu && item.share_fingerprint && this.canSteer())));
    },

    /** Le solde de l'espace est épuisé : la demande attend des crédits, rien d'autre. */
    exhausted() {
      return this.executionStatus() === 'waiting_budget';
    },

    /** Why its budget holds it, and how much is missing: too small to begin is not « all used » (audit 22/12). */
    budgetSentence(name) {
      if (this.outOfCredits()) return __('Your workspace is out of credits: :name is paused.').replace(':name', name);
      const count = value => Math.ceil(Number(value) || 0).toLocaleString();
      const spent = Number(this.mission?.committed_credits) || 0;
      const said = spent > 0
        ? __(':name has reached its budget: :spent of :cap credits used.').replace(':spent', count(spent)).replace(':cap', count(this.mission?.credit_cap))
        : __(':name can’t start: its budget is too small.');
      const missing = this.signedBudget() && this.mission?.budget_missing;
      return said.replace(':name', name) + (missing ? ' ' + __('Add at least :count credits.').replace(':count', count(missing)) : '');
    },

    /** The documents it wrote in Portia itself (a note in the project), from its own changes. */
    writtenDocuments() {
      const found = new Map();
      for (const operation of this.mission?.operations || []) {
        if (operation.status !== 'done' || !['write_in_portia', 'write_with_approval_in_portia'].includes(operation.name)) continue;
        try {
          const output = JSON.parse(operation.result?.output || 'null');
          const made = typeof output?.answer === 'string' ? JSON.parse(output.answer) : output?.answer;
          const doc = made?.data || made;
          if (!output?.ok || !doc?.id) continue;
          if (doc.object === 'document') found.set(doc.id, { id: doc.id, title: doc.title || __('Document') });
          // A project's note has no page of its own: its card unfolds it where it is.
          if (doc.object === 'work_folder_item' && doc.type === 'note') found.set(doc.id, { id: doc.id, title: doc.title || __('Note'), body: doc.body || '' });
        } catch { /* An answer cut short names no document. */ }
      }
      return [...found.values()];
    },

    /** The Routines it proposed: the same card as the Chat's, nothing runs before « Turn on » (lot 6). */
    proposedRoutines() {
      return (this.mission?.operations || [])
        .filter((operation) => operation.name === 'propose_routine' && operation.status === 'done')
        .map((operation) => ({ id: operation.id, params: operation.arguments || {}, result: operation.result?.output }));
    },

    /** Un budget signé ne grandit qu'avec l'accord de la personne, montant à l'appui. */
    signedBudget() {
      return this.mission?.auto_budget === false;
    },

    /** The person may add to the budget they set, and the workspace has the credits for it. */
    raisable() {
      return this.exhausted() && this.signedBudget() && !this.outOfCredits() && this.canSteer();
    },

    async extendBudget() {
      const amount = Number(this.extraBudget);
      if (!Number.isFinite(amount) || amount <= 0) return;
      if (await this.command('budget', { additional_credits: amount, accept_credit_cap: true })) {
        this.extraBudget = null;
      }
    },

    /** What lets it go on for a while: proposed for a signed budget, granted by « Continue » otherwise. */
    nextTranche() {
      return nextTranche(this.mission);
    },

    /**
     * Une tranche de plus pour un travail sans plafond signé. « Continuer » relançait la consigne :
     * une nouvelle tentative, sans mémoire, qui refaisait le film depuis le début (30/09).
     */
    async continueBudget() {
      return this.command('budget', { additional_credits: this.nextTranche(), accept_credit_cap: true });
    },

    /** The workspace can't pay for more: the server says so, it alone knows what other works already hold. */
    outOfCredits() {
      return this.exhausted() && Boolean(this.mission?.out_of_credits);
    },

    resumable() {
      if (this.mission?.resume_blocked_reason || ['session_creation_requires_reconciliation', 'usage_pending', 'attempt_cost_reconciliation_required'].includes(this.mission?.error)) return false;
      if (!this.mission || this.isRunning() || this.erased()) {
        return false;
      }

      // Une exécution de routine : la suivante arrive seule, ou « Lancer maintenant » dans Routines.
      if (this.mission.routine_id || this.mission.process_step || !this.canSteer()) {
        return false;
      }

      return this.revoked()
        || ['succeeded', 'failed', 'cancelled', 'reconciliation'].includes(this.executionStatus());
    },

    /**
     * Le nom de l'assistant délégué qui a produit cette réponse.
     *
     * Le suivi porte déjà l'identifiant du sous-agent sur chaque réponse ; sans
     * le rendre, toutes se ressemblaient et leur contribution ne se lisait que
     * dans le repli technique.
     */
    subagentName(entry) {
      if (!entry?.subagent_id) {
        return null;
      }

      const subagent = (this.mission?.subagents || [])
        .find(candidate => candidate.id === entry.subagent_id);

      return subagent?.name || __('Delegated assistant');
    },

    pendingApprovals() {
      // Dans l'ordre où l'Agent les a demandées : « Plan 4 » s'affichait au-dessus de « Plan 1 » (26/09).
      return (this.mission?.operations || []).filter(o => o.status === 'waiting_approval')
        .sort((a, b) => String(a.id).localeCompare(String(b.id)));
    },

    /**
     * Les questions de l'assistant. Ce n'est pas une autorisation : il ne
     * demande pas s'il a le droit, il demande laquelle on veut.
     */
    pendingQuestions() {
      return (this.mission?.operations || []).filter(o => o.status === 'waiting_answer');
    },

    /** Les réponses proposées, bornées et rendues en texte brut. */
    questionOptions(operation) {
      return (operation.arguments?.options || [])
        .filter(option => typeof option === 'string' && option.trim())
        .slice(0, 6)
        .map((option, index) => ({ id: `${operation.id}-${index}`, value: option.slice(0, 80) }));
    },

    questionText(operation) {
      return unbreak(String(operation.arguments?.question || '').slice(0, 300));
    },

    acceptsSeveral(operation) {
      return operation.arguments?.multiple === true;
    },

    /**
     * Every question of one call: the first, then its more_questions (26/09),
     * each keyed "<operation>" or "<operation>#<n>" for the card.
     */
    askedIn(operation) {
      const asked = [operation.arguments || {}, ...(operation.arguments?.more_questions || [])];
      return asked.map((question, index) => {
        const shaped = { id: operation.id, arguments: question };
        return { key: index === 0 ? operation.id : `${operation.id}#${index}`, question: this.questionText(shaped),
          options: this.questionOptions(shaped).map(option => option.value), multiple: this.acceptsSeveral(shaped) };
      });
    },

    /** Les cases cochées d'une question à choix multiple, par opération. */
    picked: {},

    toggleAnswer(operation, value) {
      const current = this.picked[operation.id] || [];
      this.picked[operation.id] = current.includes(value)
        ? current.filter(entry => entry !== value)
        : [...current, value];
    },

    isPicked(operation, value) {
      return (this.picked[operation.id] || []).includes(value);
    },

    async answer(operation, values, text = '', more = []) {
      const selected = values ?? (this.picked[operation.id] || []);

      if (!selected.length && !text.trim()) {
        return;
      }

      if (await this.command(`operations/${operation.id}/answer`, {
        fingerprint: operation.fingerprint,
        selected,
        text: text.trim(),
        ...(more.length ? { more } : {}),
      })) {
        delete this.picked[operation.id];
      }
    },

    /** Le nom métier de l'action, celui de la version que la mission exécute. */
    operationName(operation) {
      return (operation.native_provider && plainAction(operation.name, operation.arguments || {}))
        // The Agent's own sentence first; never the action's technical name (11/12: « Outlook · OUTLOOK_CREATE_DRAFT »).
        || unbreak(operation.context?.what || '') || (operation.label || '').replace(/ · [A-Z0-9_]+$/, '') || (operation.name || '').replaceAll('_', ' ');
    },

    /** Le code d'un outil natif se replie : la phrase suffit pour décider, le détail reste à portée. */
    operationTechnical(operation) {
      return Boolean(operation.native_provider && plainAction(operation.name, operation.arguments || {}));
    },

    operationFields(operation) {
      return operationFields(operation);
    },

    /** Modifier puis accepter (27/09) : les champs qu'on peut changer, sur ce qu'Avatawork exécute lui-même. */
    editableFields(operation) {
      return operation?.native_provider ? [] : editableFields(operation?.raw_arguments || {});
    },

    editsFrom(fields) { return editsFrom(fields); },

    /** Le coût de la version modifiée, avant de l'autoriser. */
    async estimateEdits(operation, edits) {
      try {
        const result = await api.post('/missions/' + this.missionId + '/operations/' + operation.id + '/estimate', { arguments: edits },
          { headers: { 'Idempotency-Key': crypto.randomUUID() }, errorHandler: false });
        return result.data?.estimated_credits ?? null;
      } catch { return null; }
    },


    /** La consigne de correction jointe à un refus, par opération. */
    refusals: {},

    /** Les actions pour lesquelles on ne veut plus être interrompu ici. */
    blanket: {},

    /** L'action que la personne vient de refuser, en attendant que le serveur le dise. */
    refusedAction: null,

    async decide(operation, approve, edits = null) {
      const reason = approve ? '' : (this.refusals[operation.id] || '');
      const always = approve && this.blanket[operation.id] === true;

      if (await this.command(`operations/${operation.id}/decision`, {
        fingerprint: operation.fingerprint,
        approve,
        reason,
        always,
        ...(approve && edits ? { arguments: edits } : {}),
      })) {
        delete this.refusals[operation.id];
        delete this.blanket[operation.id];
        if (!approve) this.declined();
        this.notice = approve
          ? (always ? __('Action allowed. You won’t be asked again for this request.') : __('Action allowed.'))
          : __('Action declined.');
      }
    },

    /** Refusée, elle n'est plus « en cours » : la ligne en direct la montrait jusqu'au prochain relevé (27/09). */
    declined() {
      this.refusedAction = [...this.history].reverse().find(entry => entry.role === 'action' && !entry.subagent_id)?.id ?? null;
    },

    /** Held, not ended: it stops, spends nothing more, and any gesture toward it sets it going again. */
    async pause() {
      if (!this.canPause() || this.isPausing()) {
        return;
      }
      this.pauseRequested = true;
      await this.command('pause', {});
      this.pauseRequested = false;
    },

    async stop() {
      if (this.isStopping()) {
        return;
      }
      // Its pill says « Stopping… » until it is over.
      this.stopRequested = true;
      if (!await this.command('cancel', {})) {
        this.stopRequested = false;
      }
    },

    /**
     * Repart sur la même demande et les mêmes documents. Après une révocation
     * d'accès, la personne confirme d'abord le contexte qui lui reste.
     */
    /**
     * Ce que la personne ajoute à la reprise. La demande, elle, ne se renvoie plus : le serveur dit à
     * l'Agent de reprendre là où il en était, dans la même session quand elle existe encore (t25).
     */
    resumeInstruction() {
      return this.resumePrompt || '';
    },

    async resume() {
      // Held by the person, not ended: it goes on where it was, there is nothing to confirm.
      if (this.executionStatus() === 'paused' || this.isPausing()) {
        await this.command('resume', {});
        return;
      }

      if (this.revoked() && !this.confirmResume) {
        return;
      }

      const prompt = (this.mission?.prompt || '').trim();
      const remark = this.resumeInstruction().trim();

      // Une précision ouverte puis laissée vide ne relance rien.
      if (!prompt || (this.resumePrompt !== null && !remark)) {
        return;
      }

      if (await this.command('resume', {
        confirm_context: true,
        prompt,
        ...(remark ? { remark } : {}),
        sources: this.mission?.sources || [],
        connections: this.mission?.connections || {},
      })) {
        this.confirmResume = false;
        this.resumePrompt = null;
        this.stopRequested = false;
        this.notice = __('Resume prepared.');
      }
    },

    async shareArtifact(artifact) {
      if (!artifact.reviewAccepted) {
        return;
      }

      if (await this.command(`artifacts/${artifact.id}/share`, {
        approved: true,
        fingerprint: artifact.share_fingerprint,
        visibility: 'workspace',
      })) {
        this.notice = __('Deliverable shared with your workspace.');
      }
    },

    refresh: oneAtATime(function () { return this.look(); }),

    async look() {
      if (this.disposed || !this.missionId) {
        return;
      }

      clearTimeout(this.timer);
      const id = this.missionId;

      // The history does not wait for the snapshot: after a reload, the steps
      // come back in one round trip instead of two (recette 26/09).
      const history = this.loadHistory();

      try {
        const snapshot = (await api.get('/missions/' + id)).data;

        if (this.missionId !== id) {
          return;
        }

        // « Action autorisée. » restait affiché sous « a atteint son budget » : une notice
        // dit ce qui vient de se passer, elle s'efface quand le travail change d'état (26/09).
        // Just given, it is news too: the Tasks pane showed it only at its first change (23/12).
        if (this.mission ? this.mission.status !== snapshot.status : snapshot.server_now - snapshot.created_at < 30) {
          this.notice = '';
          // The counts and lists elsewhere on the page follow (20/12): the sidebar's « My tasks » and the
          // Work pane kept « waits for your approval » after the answer, until the page was reloaded.
          window.dispatchEvent(new CustomEvent('task-changed', { detail: { mission: id } }));
        }
        // Un suivi raté une fois (réseau, session) n'est pas un travail raté : « La demande n'a pas
        // abouti » restait sous un travail qui tournait très bien (recette 27/09).
        if (this.refreshFailed) { this.error = ''; this.refreshFailed = false; }
        this.refreshFailures = 0;
        if (Number(snapshot?.server_now) > 0) {
          this.clockOffset = Math.floor(Date.now() / 1000) - Number(snapshot.server_now);
        }
        this.mission = snapshot;
        // The stop asked for is over with the run it stopped: resumed, it said « Stopping… » for 40 seconds (audit 22/12).
        if (!this.isRunning()) this.stopRequested = false;
        this.tick();
        await history;
        if (Object.keys(this.pendingKeys).length && Date.now() - this.lastReceiptCheck > 15000) {
          this.lastReceiptCheck = Date.now();
          await this.reconcilePendingGestures();
        }
        this.publish();

        if (this.isRunning()) {
          this.follow(id);
        } else {
          this.stream?.close();
          this.stream = null;
          this.liveText = '';
          this.liveDetail = '';
          this.projectMessage();
        }
      } catch (e) {
        if ([401, 403, 404].includes(e?.response?.status || e?.status)) {
          const gone = (e?.response?.status || e?.status) === 404;
          this.stream?.close();
          this.stream = null;
          this.mission = null;
          this.history = [];
          this.liveParts = {};
          this.liveText = '';
          this.liveDetail = '';
          this.gone = gone;
          // Effacé n'est pas interdit : on le dit sans alarme, les livrables déjà
          // déposés restant dans la Bibliothèque.
          this.error = gone ? '' : __('You no longer have access to this work.');
          this.notice = gone ? __('This work was deleted. Deliverables it already saved stay in the Library.') : '';
          this.projectMessage();
          return;
        }

        // One missed poll (network, a deploy) is not a failed request (essai 15/12): the red line waits for three in a row.
        this.refreshFailures = (this.refreshFailures || 0) + 1;
        if (this.refreshFailures >= 3) this.error = friendlyError(e);
        this.refreshFailed = true;
      } finally {
        if (!this.disposed && (this.isRunning() || Date.now() < (this.watchUntil || 0))) {
          this.timer = setTimeout(() => this.refresh(), this.isRunning() ? 5000 : 2000);
        }
      }
    },

    async loadHistory(older = false) {
      const id = this.missionId;

      if (!id) {
        return;
      }

      try {
        const query = older && this.historyBefore
          ? '?before=' + encodeURIComponent(this.historyBefore)
          : '';
        const response = (await api.get('/missions/' + id + '/history' + query)).data;

        if (this.missionId !== id) {
          return;
        }

        const entries = new Map(this.history.map(entry => [entry.id, entry]));

        if (response.cursor_reset) {
          entries.clear();
          this.notice = __('History was refreshed after archiving.');
        }

        for (const entry of response.data || []) {
          entries.set(entry.id, entry);
        }

        const firstLoad = this.history.length === 0;
        this.history = inReadingOrder([...entries.values()]
          .sort((a, b) => a.created_at - b.created_at || a.id.localeCompare(b.id)));
        this.reconcileLiveParts();

        if (older || firstLoad) {
          this.historyBefore = response.next_cursor || null;
        }
      } catch {
        // Polling stays authoritative; a missing page is not a failure to show.
      }
    },

    /** Same bounded server stream the supervision screen follows. */
    async follow(id) {
      if (this.stream || typeof AbortController === 'undefined') {
        return;
      }

      const controller = new AbortController();
      this.stream = { close: () => controller.abort() };
      this.streamCursor = 0;
      this.liveParts = {};

      try {
        while (!controller.signal.aborted && !this.disposed) {
          const response = await api.get('/missions/' + id + '/events', { after: String(this.streamCursor) }, {
            signal: controller.signal,
            headers: { Accept: 'text/event-stream' },
            errorHandler: false,
          });

          if (!response.body || !response.headers.get('Content-Type')?.includes('text/event-stream')) {
            return;
          }

          const reader = response.body.getReader();
          const decoder = new TextDecoder();
          let buffer = '';

          try {
            while (!controller.signal.aborted) {
              const { done, value } = await reader.read();

              if (done || controller.signal.aborted) {
                break;
              }

              buffer += decoder.decode(value, { stream: true });

              if (buffer.length > 2097152) {
                throw new Error('stream_frame_too_large');
              }

              let match;
              while ((match = /\r?\n\r?\n/.exec(buffer))) {
                const frame = buffer.slice(0, match.index);
                buffer = buffer.slice(match.index + match[0].length);
                const lines = frame.split(/\r?\n/);
                const sequence = Number(lines.find(l => l.startsWith('id:'))?.slice(3));
                const json = lines.filter(l => l.startsWith('data:')).map(l => l.slice(5).trimStart()).join('\n');

                if (!json || !Number.isSafeInteger(sequence) || sequence <= this.streamCursor) {
                  continue;
                }

                const data = JSON.parse(json);
                this.streamCursor = sequence;

                if (data.type === 'mission.live') {
                  this.acceptLivePart(data.payload);
                } else {
                  // Something happened: it shows now, not at the next five-second look.
                  this.sooner ??= setTimeout(() => { this.sooner = null; this.refresh(); }, 500);
                }
              }
            }
          } finally {
            await reader.cancel();
          }

          await new Promise(resolve => setTimeout(resolve, 1000));
        }
      } catch {
        // The five-second poll keeps the panel truthful without the stream.
      } finally {
        this.stream = null;
      }
    },

    acceptLivePart(part) {
      if (!part?.item_id || part.subagent_id || typeof part.delta !== 'string') {
        return;
      }

      // Une réponse qui s'écrit et une commande qui tourne ne se lisent pas au
      // même endroit : le fournisseur les distingue par le nom de l'événement.
      const answer = String(part.type || '').includes('output_text.delta');
      const key = [part.turn_id, part.item_id, part.output_index || 0, part.content_index || 0].join(':');
      this.liveParts[key] = {
        itemId: part.item_id,
        answer,
        text: ((this.liveParts[key]?.text || '') + part.delta).slice(-30000),
      };

      while (Object.keys(this.liveParts).length > 32) {
        delete this.liveParts[Object.keys(this.liveParts)[0]];
      }

      this.reconcileLiveParts();
    },

    /** Reconcile on polling too: the last delta can precede the saved item. */
    reconcileLiveParts() {
      // The history may arrive before the work's own list: either one says the words are kept (25/12: said twice).
      const saved = new Set([
        ...(this.mission?.items || []).map(row => row.item?.id),
        ...this.history.map(entry => entry.item_id),
      ]);
      const live = Object.values(this.liveParts).filter(row => !saved.has(row.itemId));
      this.liveText = live.filter(row => row.answer).map(row => row.text).join('\n').slice(-30000);
      // Le travail en cours n'a pas d'historique à garder : seules les
      // dernières lignes servent, comme une console qu'on regarde tourner.
      this.liveDetail = live.filter(row => !row.answer).map(row => row.text).join('\n').slice(-2000);
      this.projectMessage();
    },

    async command(path, body, options = {}) {
      if (!this.missionId) {
        return null;
      }

      const result = await this.post('/missions/' + this.missionId + '/' + path, body, options);

      if (result) {
        // Le serveur traite la commande juste après : un travail en pause n'était plus suivi,
        // et « a atteint son budget » restait affiché après l'ajout (recette 26/09).
        this.watchUntil = Date.now() + 60000;
        await this.refresh();
      }

      return result;
    },

    /**
     * Une clé par geste, pas par contenu.
     *
     * Deux gestes volontaires identiques — augmenter deux fois le plafond du
     * même montant — doivent compter deux fois. Un clic répété parce que le
     * réseau n'a pas répondu ne doit compter qu'une fois. La clé est donc
     * tirée au clic et conservée tant que ce geste n'a pas reçu de réponse.
     */
    async gestureSlot(path, body) {
      const input = path + ' ' + JSON.stringify(body);
      const slot = globalThis.crypto?.subtle
        ? 'sha256:' + [...new Uint8Array(await crypto.subtle.digest('SHA-256', new TextEncoder().encode(input)))]
          .map(byte => byte.toString(16).padStart(2, '0')).join('')
        : input;

      if (!this.pendingKeys[slot]) {
        this.pendingKeys[slot] = crypto.randomUUID();
        this.savePendingKeys();
      }

      return slot;
    },

    readPendingKeys() {
      try {
        const saved = JSON.parse(globalThis.sessionStorage?.getItem('agent-gestures:' + this.missionId) || '{}');
        return Object.fromEntries(Object.entries(saved).filter(([slot, key]) =>
          slot.startsWith('sha256:') && /^[0-9a-f-]{36}$/i.test(key)).slice(0, 20));
      } catch { return {}; }
    },

    savePendingKeys() {
      try {
        const storage = globalThis.sessionStorage;
        if (!storage || !this.missionId) return;
        const saved = Object.fromEntries(Object.entries(this.pendingKeys).filter(([slot]) => slot.startsWith('sha256:')).slice(-20));
        if (Object.keys(saved).length) storage.setItem('agent-gestures:' + this.missionId, JSON.stringify(saved));
        else storage.removeItem('agent-gestures:' + this.missionId);
      } catch { /* The key still survives in this page when storage is disabled. */ }
    },

    async reconcilePendingGestures() {
      const id = this.missionId;
      if (!id) return;
      for (const [slot, key] of Object.entries(this.pendingKeys)) {
        try {
          const receipt = (await api.get('/missions/' + id + '/commands', { key }, { errorHandler: false })).data;
          if (this.missionId !== id) return;
          if (receipt?.found) {
            delete this.pendingKeys[slot];
            this.savePendingKeys();
          }
        } catch { /* Preserve the key for the next refresh or retry. */ }
      }
    },

    async post(path, body = {}, options = {}) {
      this.busy = true;
      this.error = '';
      this.errorCode = '';
      this.notice = '';

      let slot = null;

      try {
        if (!globalThis.crypto?.randomUUID) {
          this.error = __('Open Avatawork over a secure connection to start this request.');
          return null;
        }

        slot = await this.gestureSlot(path, body);
        if (options.idempotencyKey) {
          this.pendingKeys[slot] = options.idempotencyKey;
          this.savePendingKeys();
        }

        const data = (await api.post(path, body, {
          headers: { 'Idempotency-Key': this.pendingKeys[slot] },
        })).data;

        delete this.pendingKeys[slot];
        this.savePendingKeys();

        return data;
      } catch (e) {
        // A lost HTTP reply is ambiguous. Ask the durable mission ledger
        // before telling the person that the gesture failed or retrying it.
        if (!e?.response && slot !== null && this.missionId && path.startsWith('/missions/' + this.missionId + '/')) {
          try {
            const receipt = (await api.get('/missions/' + this.missionId + '/commands',
              { key: this.pendingKeys[slot] }, { errorHandler: false })).data;
            if (receipt?.found) {
              delete this.pendingKeys[slot];
              this.savePendingKeys();
              this.notice = __('The Agent received your request; tracking updated.');
              return receipt;
            }
          } catch { /* The same key remains available for an intentional retry. */ }
        }
        // Le serveur a répondu : on sait ce qui s'est passé, ce geste est clos.
        // Sans réponse, la demande a pu atteindre le serveur malgré tout, donc
        // le nouvel essai doit repartir sur la même clé.
        if (slot !== null && e?.response) {
          delete this.pendingKeys[slot];
          this.savePendingKeys();
        }

        this.error = friendlyError(e);
        this.errorCode = e?.response?.data?.code || '';
        return null;
      } finally {
        this.busy = false;
      }
    },
  }));

  /**
   * La carte d'un appel à l'Agent, dans la réponse du chat qui l'a décidé.
   *
   * « Demander mon accord » : elle présente le travail proposé et attend
   * Lancer ou Annuler. Une fois lancé, elle rattache le suivi au message et
   * montre où en est l'Agent ; le travail lui-même s'affiche à la suite.
   */
  Alpine.data('agentCall', (part, message, conversationId) => ({
    part, message, conversationId,
    result: null,
    missionId: null,
    pending: false,
    expired: false,
    loadFailed: false,
    dismissed: false,
    busy: false,
    /** Stop already clicked; stays true until the mission stops or cancel fails. */
    stopRequested: false,
    /** The request went to a work already under way: that one's card shows it, not this one. */
    elsewhere: false,
    error: '',
    launchKey: null,
    /** Le plafond que la personne signe en lançant, et ce que son espace peut engager. */
    budget: null,
    available: null,
    /** Le montant se règle à la demande : par défaut, l'estimation affichée. */
    editBudget: false,
    /** Son visage et son rôle, lus dans le catalogue que le chat a déjà chargé (posé par le gabarit). */
    profile: () => null,

    init() {
      try { this.result = JSON.parse(part.result || 'null'); } catch { this.result = null; }
      this.resolve();
      // Le chat remplace le message par sa version enregistrée à la fin de la
      // réponse, sans le suivi : tant que la carte vit, elle le fait reposer.
      this.watchdog = setInterval(() => {
        const thread = this.thread();
        if (this.missionId && (!thread || thread.disposed)) { this.bind(this.missionId); }
      }, 2000);
    },

    destroy() { clearInterval(this.watchdog); },

    get task() { return String(part.params?.task || ''); },
    get agentName() { return this.result?.agent || __('Agent'); },
    storageKey() { return 'agent-call-dismissed:' + (this.result?.preparation_id || ''); },

    async resolve() {
      const result = this.result;
      if (!result) return;
      if (result.status === 'started' && result.mission_id) { this.bind(result.mission_id); return; }
      if (['passed_on', 'already_at_work'].includes(result.status)) { this.elsewhere = true; return; }
      if (result.status !== 'awaiting_confirmation' || !result.preparation_id) return;
      try { if (localStorage.getItem(this.storageKey())) { this.dismissed = true; return; } } catch { /* préférence locale seulement */ }
      try {
        const proposal = (await api.get('/missions/preparations/' + result.preparation_id)).data;
        if (proposal.mission_id) { this.bind(proposal.mission_id); return; }
        if (proposal.status === 'cancelled') { this.dismissed = true; return; }
        this.budget = proposal.credit_cap;
        this.available = proposal.available_credits;
        this.pending = true;
      } catch (error) {
        // No answer from the server (network down): not an expiry, it can be tried again.
        if (!error?.response) { this.loadFailed = true; return; }
        // Une proposition expire au bout d'une heure : le travail lancé la
        // garde en mémoire, on le retrouve dans ceux de la conversation.
        try {
          const missions = (await api.get('/missions', { conversation: this.conversationId })).data.data || [];
          const launched = missions.find(mission => mission.preparation_id === result.preparation_id);
          if (launched) { this.bind(launched.id); return; }
        } catch { /* la carte dit simplement que la proposition a expiré */ }
        this.expired = true;
      }
    },

    bind(missionId) {
      this.pending = false;
      this.missionId = missionId;
      // La carte reçoit une copie du message : c'est le chat qui pose le suivi
      // sur le sien, celui que le fil affiche.
      window.dispatchEvent(new CustomEvent('agent-call-bound', { detail: { messageId: this.message?.id, missionId } }));
    },

    thread() {
      return Alpine.store('agentThreads')?.threads?.[this.message?.id] || null;
    },

    state() {
      if (this.missionId) {
        const thread = this.thread();
        if (thread?.gone) return __('Work deleted');
        if (!thread?.mission) return __('Loading tracking…');
        // Un état, pas la commande en cours : le détail se lit dans le fil.
        return thread.label(thread.executionStatus());
      }
      if (this.result?.status === 'unavailable') return __('Unavailable');
      if (this.dismissed) return __('Aborted');
      if (this.expired) return __('Proposal expired');
      if (this.loadFailed) return __('Couldn’t load');
      return this.pending ? __('Awaiting your approval') : '';
    },

    running() { return Boolean(this.missionId && this.thread()?.isRunning()); },

    /**
     * Le bloc de travail (25/09) : un seul endroit pour l'Agent, qui change
     * d'état au lieu d'empiler carte, étapes, demandes et notices.
     */
    phase() {
      if (this.elsewhere) return 'elsewhere';
      if (this.pending) return 'pending';
      if (this.missionId) {
        const thread = this.thread();
        if (thread?.gone) return 'gone';
        if (!thread?.mission) return 'loading';
        const status = thread.executionStatus();
        if (WAITING.includes(status)) {
          // Tout est décidé : il ne vous attend plus, il travaille, même si le serveur ne l'a pas
          // encore dit (une génération lancée affichait « attend votre autorisation » 3 min, 27/09).
          const open = status === 'waiting_user' ? thread.pendingQuestions().length
            : status === 'waiting_approval' ? thread.pendingApprovals().length : 1;
          return open > 0 ? status : 'running';
        }
        if (thread.isRunning()) return 'running';
        return ['succeeded', 'cancelled'].includes(status) ? status : 'failed';
      }
      if (this.result?.status === 'unavailable') return 'unavailable';
      if (this.dismissed) return 'dismissed';
      if (this.expired) return 'expired';
      if (this.loadFailed) return 'load_failed';
      return 'loading';
    },

    waiting() { return WAITING.includes(this.phase()); },

    /** What was said is read before what happens now, which comes last; a work done shows what it made, then answers. */
    saidFirst(parts) {
      return this.phase() !== 'succeeded' || (parts || []).some(part => ['instruction', 'asked'].includes(part.type));
    },

    /** It said something itself. */
    replied(parts) { return (parts || []).some(part => part.type !== 'instruction' && (part.text || '').trim()); },

    /** The message that carries the work this request joined, to go and see it. */
    workMessage() {
      const id = this.result?.mission_id;
      return id ? Object.entries(Alpine.store('agentThreads')?.threads || {}).find(([, thread]) => thread?.missionId === id)?.[0] : null;
    },

    /** Déplié, comme chez Atoms, jusqu'à ce que la personne le replie. */
    open: true,
    toggle() { this.open = !this.open; },

    segments(steps) { return agentStepSegments(steps, this.creations()); },

    /**
     * Ce qu'il fait maintenant, dit en bas du fil, là où l'on regarde (27/09) : une longue attente
     * sans signe de vie laissait croire à une panne. Dans l'ordre : il génère, il agit, il s'est
     * heurté à une erreur et reprend, il réfléchit, sinon depuis quand il n'a rien montré.
     */
    liveActivity() {
      const thread = this.thread();
      if (!thread) return '';
      if (thread.isStopping()) return __('Stopping…');
      if (thread.isPausing()) return __('Pausing…');
      if (thread.isAway()) return thread.summary(this.agentName);
      const stage = thread.activityStage();
      if (stage !== 'working' && !WAITING.includes(stage)) return this.activity();
      const said = text => text.replace(':name', this.agentName);
      const pending = this.creations().filter(creation => creation.status === 'pending');
      if (pending.length === 1) return said(__(':name is generating “:title”…')).replace(':title', this.creationCaption(pending[0]));
      if (pending.length > 1) return said(__(':name is generating :count creations…')).replace(':count', pending.length);
      const action = thread.currentAction();
      if (action) return action + '…';
      const last = [...(thread.history || [])].reverse().find(entry => entry.role === 'action');
      if (last?.status === 'failed') return said(__(':name hit a snag and is trying another way…'));
      if (thread.liveDetail) return said(__(':name is thinking…'));
      return thread.summary(this.agentName);
    },

    /** What it last said on the way, until its answer takes over: why it does this, or asks for that (24/12). */
    lastWords(steps, answer) {
      if (!this.running() && !this.waiting()) return '';
      const [said, answered] = [steps, answer].map(parts => (parts || []).findLast(part => part.type === 'text'));
      // Words older than what it has handed over since are no longer about what it does.
      const handed = (this.thread()?.mission?.artifacts || []).map(artifact => Number(artifact.created_at) || 0);
      return said && (said.at || 0) >= Math.max(answered?.at || 0, ...handed) ? said.text.trim() : '';
    },

    /** Ce qu'il a créé en chemin, sans ce qu'il a déjà livré (26/09). */
    creations() {
      const mission = this.thread()?.mission;
      const delivered = new Set((mission?.artifacts || []).map(artifact => artifact.library_item_id).filter(Boolean));
      return (mission?.creations || []).filter(creation => !delivered.has(creation.library_item_id));
    },

    /** Sa légende : son titre quand il est court (« Plan 1 moto »), sinon ce qu'elle est. */
    creationCaption(creation) {
      // Seul un préfixe d'un mot (la marque : « Kpakpato - ») s'efface ; « Attiéké poisson braisé - photo pub » reste entier.
      const title = String(creation.title || '').replace(/^[^\s\-–:]{1,20}\s[-–:]\s/, '').trim();
      return title && title.length <= 40 ? title : this.creationLabel(creation);
    },

    creationLabel(creation) {
      return { image: __('Image'), video: __('Video shot'), voice: __('Voice-over'), music: __('Music'), montage: __('Video edit') }[creation.type]
        || { video: __('Video shot'), audio: __('Sound') }[creation.kind] || __('Image');
    },

    /** « Travail en cours », puis « 5 étapes traitées » : une étape est une phrase de l'Agent. */
    processLabel(steps) {
      if (this.waiting()) return __('Paused');
      if (this.running()) return __('Working');
      // Arrêté avant sa première phrase, il affichait « 0 étapes traitées » au-dessus de ses actions (27/09).
      const count = steps.filter(step => !['tool', 'instruction'].includes(step.type)).length || steps.filter(step => step.type === 'tool').length;
      return (count === 1 ? __(':count step done') : __(':count steps done')).replace(':count', count);
    },

    /** The same concrete stage appears in the card and in the message status. */
    activity(steps) {
      const thread = this.thread();
      if (thread?.activityStage() === 'queued') return this.queuedLabel();
      return thread?.summary(this.agentName) || __(':name is getting ready…').replace(':name', this.agentName);
    },

    /** Qui occupe la place : un travail de la personne se nomme, celui d'un autre non. */
    queuedLabel() {
      const holder = this.thread()?.mission?.waiting_for;
      const label = !holder ? __(':name is waiting for its turn')
        : holder.mine ? __(':name is waiting for its turn, after “:job”')
        : __(':name is waiting for its turn, after another person’s work');
      return label.replace(':name', this.agentName).replace(':job', holder?.prompt || '');
    },

    /** Le fil du travail qui occupe la place, pour aller le débloquer. */
    queuedHref() {
      const holder = this.thread()?.executionStatus() === 'queued' ? this.thread()?.mission?.waiting_for : null;
      return holder?.conversation_id ? '/app/chat/' + holder.conversation_id : null;
    },

    /** L'heure de la ligne de parole : quand l'Agent a pris la main. */
    clock() {
      const started = Number(this.thread()?.mission?.created_at || 0);
      return started ? new Date(started * 1000).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }) : '';
    },

    icon() {
      return {
        pending: 'ti-player-play', loading: 'ti-sparkles', running: 'ti-sparkles',
        waiting_user: 'ti-message-question', waiting_approval: 'ti-shield-question', waiting_budget: 'ti-coins', paused: 'ti-player-pause',
        succeeded: 'ti-check', failed: 'ti-alert-circle', cancelled: 'ti-player-stop', dismissed: 'ti-player-stop',
        expired: 'ti-clock-off', load_failed: 'ti-wifi-off', unavailable: 'ti-circle-off', gone: 'ti-circle-off',
      }[this.phase()];
    },

    /** Ce qu'il fait maintenant pendant le travail ; sinon, où il en est. */
    headline() {
      const phase = this.phase();
      if (phase === 'running') return this.thread().currentAction() || this.thread().helpersAtWork() || __('is working…');
      // Arrêté par la durée maximale, pas par la personne (recette 26/09).
      if (phase === 'cancelled' && this.thread()?.mission?.error === 'mission_time_limit') return __('reached its maximum working time');
      return {
        pending: __('ready to start'), loading: __('Getting the Agent’s tracking ready…'),
        waiting_user: __('is waiting for your answers'), waiting_approval: __('needs your approval'), waiting_budget: __('has reached its budget'), paused: __('is paused'),
        succeeded: __('is done'), failed: __('did not finish'), cancelled: __('was stopped'), dismissed: __('cancelled'),
        expired: __('proposal expired'), load_failed: __('couldn’t be loaded. Check your connection.'), unavailable: __('unavailable'), gone: __('work erased'),
      }[phase];
    },

    /**
     * À droite de la ligne : l'estimation, puis ce qu'il a créé et engagé pendant qu'il travaille
     * (idée de Fal Agent, 29/09 : le coût se suit en direct), enfin ce que le travail a coûté.
     */
    meta() {
      const phase = this.phase();
      const credits = count => __(':count credits').replace(':count', Math.ceil(count).toLocaleString());
      if (phase === 'pending') return this.result?.estimated_credits ? '≈ ' + credits(this.result.estimated_credits) : '';
      const thread = this.thread();
      const mission = thread?.mission;
      if (!mission) return '';
      const made = (mission.creations || []).filter(creation => creation.status !== 'failed').length;
      const creations = made ? (made === 1 ? __(':count creation') : __(':count creations')).replace(':count', made) : '';
      if (thread.isRunning() || this.waiting()) {
        return [creations, mission.committed_credits > 0 ? credits(mission.committed_credits) : ''].filter(Boolean).join(' · ');
      }
      return [creations, missionTotals(mission)].filter(Boolean).join(' · ');
    },

    unavailableReason() {
      return this.result?.status === 'unavailable' ? friendlyError({ code: this.result.reason }) : '';
    },

    /** It could not start for want of credits: only buying some helps. */
    needsCredits() {
      return ['insufficient_credits', 'credit_cap_exceeds_balance'].includes(this.result?.reason);
    },

    modeLabel() { return agentModeLabel(this.result?.authorization_mode); },

    budgetValid() {
      const budget = Number(this.budget);
      return Number.isFinite(budget) && budget > 0 && (this.available == null || budget <= this.available);
    },

    /** Le plafond signé d'un travail lancé ; une tranche automatique n'en est pas un. */
    signedCap() {
      const mission = this.thread()?.mission;
      return mission?.auto_budget === false ? mission.credit_cap : null;
    },

    /** A.1.1 (22/11) : son plan, coché au fil de l'eau ; vide quand il n'en tient pas. */
    plan() { return this.thread()?.mission?.plan || []; },

    /** Une phrase d'état : l'étape en cours de son plan, sinon ce qu'il fait ou attend. */
    stateLine() {
      const thread = this.thread();
      if (!thread?.stalled() && !thread?.mission?.repeated_error
        && (thread?.activityStage() === 'verifying' || thread?.mission?.status === 'reconciliation')) {
        return __('Portia is checking what was done before going on. Nothing to do on your side.');
      }
      const steps = this.plan();
      const at = steps.findIndex(step => step.status === 'doing' || step.status === 'waiting');
      if (this.phase() === 'running' && at >= 0) {
        return __('Step :n of :total: :label').replace(':n', at + 1).replace(':total', steps.length).replace(':label', steps[at].label);
      }
      if (this.phase() === 'paused') {
        return thread.canAnswer() ? __('Paused. Write to it, or resume: it goes on where it was.') : '';
      }
      // A.1.4 : quand la réponse revient à quelqu'un d'autre, la carte dit qui.
      const owner = thread?.mission?.owner_name;
      if (this.waiting() && thread?.mission && !thread.canAnswer()) {
        return owner ? __('Waits for :name to answer.').replace(':name', owner) : __('Waits for the person who launched it.');
      }
      if (this.waiting() && thread?.mission && !thread.canSteer() && owner) {
        return __('Launched by :name: anyone on the project may answer.').replace(':name', owner);
      }
      // What it asks to do, said on the card (08/12, Yves) : « Voir » was the only way to know.
      const asked = this.phase() === 'waiting_approval' ? (thread?.pendingApprovals?.() || []) : [];
      const what = asked.map(operation => String(operation.context?.what || '').trim()).find(Boolean);
      if (what) {
        const line = __('Asks your approval: :what').replace(':what', what);
        return asked.length > 1 ? line + ' ' + __('(and :n more)').replace(':n', asked.length - 1) : line;
      }
      // « À vous » (maquette, 6 états) : ce qu'il attend, dit à la personne.
      return {
        waiting_approval: __('Waits for your approval to go on.'),
        waiting_user: __('Waits for your answer to go on.'),
        waiting_budget: thread?.budgetSentence?.(this.agentName),
      }[this.phase()] || '';
    },

    /**
     * Chat V2 (23/11) : la carte calme. Le détail (consigne, plan, étapes, demandes) est replié
     * derrière « Voir », sauf quand il porte une décision à prendre ici (lancer, un plan à approuver).
     */
    details: null,
    detailsOpen() {
      return this.details ?? (!this.missionId || Boolean(this.thread()?.planReady()));
    },
    toggleDetails() { this.details = !this.detailsOpen(); },

    /** Sur quoi il travaille : la première ligne de la consigne. */
    title() {
      const line = this.task.trim().split('\n')[0] || '';
      return line.length > 90 ? line.slice(0, 89) + '…' : line;
    },

    /** La ligne d'état de la carte : ce qu'il attend, ce qu'il fait, ou comment ça s'est fini. */
    cardLine() {
      const said = this.stateLine();
      if (said) return said;
      const phase = this.phase();
      if (phase === 'running') return this.liveActivity() || __('Working');
      if (phase === 'loading') return __('Loading tracking…');
      return ({ succeeded: __('Done'), cancelled: __('Stopped'), gone: __('Work deleted') }[phase]) || __('Did not finish');
    },

    /** Ce qui attend la personne qui regarde la carte : le seul citron de la carte. */
    yourTurn() {
      const thread = this.thread();
      // A pause is the person's own gesture: nothing calls them back to it.
      return this.waiting() && this.phase() !== 'paused' && Boolean(thread?.mission)
        && (this.phase() === 'waiting_budget' ? thread.canSteer() : thread.canAnswer());
    },

    /** Le geste principal, selon ce qu'il attend : accorder, répondre, des crédits, reprendre. */
    cardAction() {
      const thread = this.thread();
      if (!thread?.mission) return null;
      const phase = this.phase();
      if (phase === 'waiting_approval' && thread.canAnswer()) return 'approve';
      if (phase === 'waiting_user' && thread.canAnswer()) return 'answer';
      if (phase === 'waiting_budget' && thread.canSteer()) return 'credits';
      if (['failed', 'cancelled'].includes(phase) && thread.canSteer() && thread.resumable()) return 'resume';
      return null;
    },

    /** « 12 crédits sur 40 » pendant le travail, sur son plafond signé. */
    budgetLine() {
      const cap = Number(this.signedCap() || 0);
      if (!cap || !(this.running() || this.waiting())) return null;
      const spent = Math.max(0, Number(this.thread()?.mission?.committed_credits || 0));
      return { text: __(':spent credits of :cap').replace(':spent', Math.ceil(spent).toLocaleString()).replace(':cap', Math.ceil(cap).toLocaleString()),
        percent: Math.min(100, Math.round(spent / cap * 100)) };
    },

    async launch() {
      if (this.busy || !this.result?.preparation_id || !this.budgetValid()) return;
      this.busy = true; this.error = '';
      this.launchKey ||= crypto.randomUUID();
      try {
        const mission = (await api.post('/missions/preparations/' + this.result.preparation_id + '/launch', { accepted: true, credit_cap: Number(this.budget) },
          { headers: { 'Idempotency-Key': this.launchKey } })).data;
        this.bind(mission.id);
      } catch (e) {
        this.error = friendlyError(e);
        if (e?.response) this.launchKey = null;
      } finally { this.busy = false; }
    },

    /** Annulé sur le serveur : la carte ne se relance plus, sur aucun appareil. */
    async cancel() {
      if (this.busy || !this.result?.preparation_id) return;
      this.busy = true; this.error = '';
      try {
        const proposal = (await api.post('/missions/preparations/' + this.result.preparation_id + '/cancel', {},
          { headers: { 'Idempotency-Key': crypto.randomUUID() } })).data;
        if (proposal?.mission_id) { this.bind(proposal.mission_id); return; }
        this.pending = false;
        this.dismissed = true;
        try { localStorage.setItem(this.storageKey(), '1'); } catch { /* préférence locale seulement */ }
      } catch (e) {
        this.error = friendlyError(e);
      } finally { this.busy = false; }
    },

    stop() { this.thread()?.stop(); },
  }));

  /**
   * Un automatisme proposé par le chat. Rien ne tourne avant « Activer » :
   * c'est l'accord de la personne, pas celui du modèle.
   */
  Alpine.data('agentSchedule', (part) => ({
    result: null,
    proposal: null,
    busy: false,
    /** Stop already clicked; stays true until the mission stops or cancel fails. */
    stopRequested: false,
    error: '',
    /** Ce que chaque exécution pourra dépenser, signé en activant. */
    budget: null,

    init() {
      try { this.result = JSON.parse(part.result || 'null'); } catch { this.result = null; }
      this.load();
    },

    get task() { return String(part.params?.task || ''); },
    get agentName() { return this.proposal?.agent || this.result?.agent || __('Agent'); },

    async load() {
      if (this.result?.status !== 'awaiting_confirmation' || !this.result.schedule_id) return;
      try {
        this.proposal = (await api.get('/missions/schedules/' + this.result.schedule_id)).data;
        this.budget = this.proposal.credit_cap;
      } catch (e) { this.error = friendlyError(e); }
    },

    rhythm() {
      const p = this.proposal || this.result || {};
      const every = { hour: __('Hourly'), day: __('Every day'), weekdays: __('Weekdays'), week: __('Every week'), month: __('Every month'), quarter: __('Every quarter'), once: __('Once') }[p.every] || '';
      const first = p.first_run ? new Date(p.first_run) : null;
      const from = first && !isNaN(first) ? first.toLocaleString(undefined, { weekday: 'long', day: 'numeric', month: 'long', hour: '2-digit', minute: '2-digit' }) : '';
      const until = p.until ? new Date(p.until + 'T12:00').toLocaleDateString(undefined, { day: 'numeric', month: 'long', year: 'numeric' }) : '';
      return [every, from && __('from :date').replace(':date', from), until && __('until :date').replace(':date', until)].filter(Boolean).join(' · ');
    },

    state() {
      if (this.result?.status === 'unavailable') return __('Unavailable');
      return { active: __('To enable'), accepted: p__('routine', 'Turned on'), declined: p__('routine', 'Not turned on') }[this.proposal?.status] || '';
    },

    unavailableReason() {
      return this.result?.status === 'unavailable' ? friendlyError({ code: this.result.reason }) : '';
    },

    /** The end date and the limit nobody asked for, said as such before turning on. */
    defaultsNote() {
      const defaults = this.result?.defaults || [];
      return [
        defaults.includes('until') && this.proposal?.every !== 'once' && __('You gave no end date: the one above is Portia’s, and you can renew the Routine when it comes.'),
        defaults.includes('budget') && __('You gave no budget: this one is a safety limit, not a price. Change it as you like.'),
      ].filter(Boolean).join(' ');
    },

    budgetValid() {
      const budget = Number(this.budget);
      return Number.isFinite(budget) && budget > 0;
    },

    async decide(action) {
      if (this.busy || !this.proposal) return;
      if (action === 'accept' && !this.budgetValid()) return;
      this.busy = true; this.error = '';
      try {
        this.proposal = (await api.post('/missions/schedules/' + this.proposal.id + '/' + action,
          { timezone: Intl.DateTimeFormat().resolvedOptions().timeZone || 'UTC', ...(action === 'accept' ? { credit_cap: Number(this.budget) } : {}) },
          { headers: { 'Idempotency-Key': crypto.randomUUID() } })).data;
      } catch (e) { this.error = friendlyError(e); }
      finally { this.busy = false; }
    },
  }));
}
