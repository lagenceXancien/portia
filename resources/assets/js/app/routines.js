'use strict';

import Alpine from 'alpinejs';
import api from './api.js';
import agentApi from './agent-api.js';
import { friendlyError } from './missions.js';
import { runOutcomeClass, runOutcomeLabel } from './run-outcome.js';
import { monthDayOptions, monthlyLabel } from './monthly-label.js';
import { __, p__ } from '../base/translate';

/** The Routines page: the Agent routines (AgentWork triggers), as on Claude's Routines page. */
export function routinesView() {
  Alpine.data('routinesApp', (initialFolderId = '', initialProposalId = '') => ({
    initialFolderId,
    initialProposalId,
    // « Les vôtres » ou « Modèles », comme la page Routines de Claude.
    routinesTab: 'mine',
    agentRoutines: [],
    agentRoutinesLoading: true,
    // What Portia will remind the person of (lot 6): said, never run.
    reminders: [],
    routineBusy: false,
    routineDeleteTarget: null,
    // « Nouvelle routine » : le formulaire copié de Claude, ouvert à la place de la liste.
    routineForm: null,
    routineFormTab: 'behaviour',
    routineFormError: '',
    cameFromChat: '',
    routineAgents: null,
    // Les exécutions de la routine ouverte, chacune avec sa conversation.
    routineRuns: null,
    // Les outils Composio ouverts à l'espace, et ceux que la personne a connectés.
    routineConnectors: null,
    // Le jeton d'API d'une routine, montré une seule fois après l'enregistrement.
    routineApiToken: null,
    // Les modèles préparés par l'admin (onglet « Modèles »).
    routineTemplates: [],
    routineFolders: [],
    query: '',
    statusFilter: 'all',
    sortBy: 'recent',
    error: '',

    async init() {
      await Promise.all([this.loadAgentRoutines(), this.loadRoutineTemplates(), this.loadReminders()]);
      if (this.initialProposalId) await this.openProposal(this.initialProposalId);
      const params = new URLSearchParams(globalThis.location?.search || '');
      // A link to one Agent routine (r06): the editor's « Edit », the e-mails.
      const routine = params.get('routine_id') && this.agentRoutines.find((r) => r.id === params.get('routine_id'));
      if (routine) {
        await this.openRoutineForm(routine);
      } else if (this.initialFolderId || params.has('new')) {
        // `?new` is where « + › Routine » leads; a folder's link opens the form on that folder.
        await this.openRoutineForm();
        if (this.initialFolderId && this.routineForm) this.routineForm.folder_id = this.initialFolderId;
        this.syncUrl();
      }
      // Opened from a conversation (audit 22/12): « Cancel » goes back to it, not to the list.
      const from = globalThis.document?.referrer || '';
      this.cameFromChat = this.routineForm && from.startsWith(`${globalThis.location?.origin}/app/chat`) ? from : '';
    },

    cancelRoutineForm() {
      if (this.cameFromChat) {
        globalThis.location.assign(this.cameFromChat);
        return;
      }
      this.closeRoutineForm();
    },

    /** The links that opened the form leave the address, so a reload shows the list. */
    syncUrl() {
      if (!globalThis.location || !globalThis.history?.replaceState) return;
      const url = new URL(globalThis.location.href);
      ['new', 'folder_id', 'routine_id'].forEach((key) => url.searchParams.delete(key));
      globalThis.history.replaceState(globalThis.history.state, '', url);
    },

    /** Read by sections/empty.twig to offer « Reset filters ». */
    get isFiltered() {
      return this.statusFilter !== 'all' || this.query.trim() !== '';
    },

    resetFilters() {
      this.query = '';
      this.statusFilter = 'all';
    },

    /** « Le plus récent » keeps the server's order; « Nom » sorts by name. */
    sorted(list, name) {
      return this.sortBy === 'name' ? [...list].sort((a, b) => (name(a) || '').localeCompare(name(b) || '')) : list;
    },

    visibleTemplates() {
      const needle = this.query.trim().toLocaleLowerCase();
      return this.routineTemplates.filter((t) => !needle || [t.name, t.description].join(' ').toLocaleLowerCase().includes(needle));
    },

    /** The list's state for V5's `group/list` (initial, empty or list). */
    listState() {
      if (this.agentRoutinesLoading) return 'initial';
      return this.visibleAgentRoutines().length ? 'list' : 'empty';
    },

    async loadAgentRoutines() {
      this.agentRoutinesLoading = true;
      try {
        this.agentRoutines = (await agentApi.get('/missions/triggers')).data?.data || [];
      } catch (error) {
        this.error = friendlyError(error);
      } finally {
        this.agentRoutinesLoading = false;
      }
    },

    async loadReminders() {
      try { this.reminders = (await agentApi.get('/missions/reminders')).data?.data || []; } catch { this.reminders = []; }
    },

    reminderWhen(reminder) {
      const at = new Date(reminder.next_at * 1000).toLocaleString(document.documentElement.lang || undefined, { weekday: 'long', day: 'numeric', month: 'long', hour: '2-digit', minute: '2-digit' });
      const every = { day: __('Every day'), weekdays: __('Weekdays'), week: __('Every week'), month: __('Every month') }[reminder.repeat];
      return [at, every, reminder.agent].filter(Boolean).join(' · ');
    },

    async cancelReminder(reminder) {
      try {
        await agentApi.post(`/missions/reminders/${reminder.id}/cancel`);
        this.reminders = this.reminders.filter((row) => row.id !== reminder.id);
      } catch (error) { globalThis.toast?.error(friendlyError(error)); }
    },

    /**
     * Une routine proposée par le chat (« refais ça chaque lundi »), reprise dans
     * le formulaire : l'enregistrer vaut activation de la proposition.
     */
    async openProposal(id) {
      try {
        const proposal = (await agentApi.get('/missions/schedules/' + id)).data;
        if (proposal.status !== 'active') {
          if (proposal.status === 'accepted') globalThis.toast?.success(__('This proposal is already turned on: you will find it in the list.'));
          else globalThis.toast?.error(__('This proposal is no longer open. Create the routine here instead.'));
          return;
        }
        const first = proposal.first_run ? new Date(proposal.first_run) : null;
        await this.openRoutineForm(null, {
          name: proposal.label, task: proposal.task, agent_id: proposal.agent_id, folder_id: proposal.folder_id || '',
          schedule: {
            every: proposal.every, time: (proposal.first_run || '').slice(11, 16) || '09:00', weekday: first ? ((first.getDay() + 6) % 7) + 1 : 1,
            month_day: first && first.getDate() <= 28 ? first.getDate() : 0,
          },
        });
        this.routineForm.proposal_id = proposal.id;
        if (proposal.credit_cap) this.routineForm.credit_cap = Math.floor(proposal.credit_cap);
      } catch (error) {
        globalThis.toast?.error(friendlyError(error));
      }
    },

    async loadRoutineTemplates() {
      try { this.routineTemplates = (await agentApi.get('/missions/routine-templates')).data?.data || []; }
      catch { this.routineTemplates = []; }
    },

    /** « En semaine à 09:00 », comme les modèles de Claude. */
    templateScheduleLabel(template) {
      const s = template.schedule || {};
      if (s.every === 'month' || s.every === 'quarter') return monthlyLabel(s.every, s.month_day, s.time);
      if (s.every === 'week') {
        const day = new Date(Date.UTC(2024, 0, s.weekday || 1)).toLocaleDateString(document.documentElement.lang || undefined, { weekday: 'long', timeZone: 'UTC' });
        return __('Every :day at :time').replace(':day', day).replace(':time', s.time);
      }
      return {
        hour: __('Hourly'), day: __('Every day at :time').replace(':time', s.time), weekdays: __('Weekdays at :time').replace(':time', s.time),
        none: __('On another trigger'),
      }[s.every] || '';
    },

    /** La recherche et le filtre d'état de la page. */
    visibleAgentRoutines() {
      const needle = this.query.trim().toLocaleLowerCase();
      const states = {
        all: null, active: ['active'], paused: ['disabled'], error: ['blocked'],
        attention: ['blocked', 'catchup_pending'],
      };
      if (!Object.hasOwn(states, this.statusFilter)) return [];
      return this.agentRoutines.filter((routine) => {
        const p = routine.payload || {};
        const text = [p.label, p.mission?.prompt, p.agent].filter(Boolean).join(' ').toLocaleLowerCase();
        return (!needle || text.includes(needle))
          && (!states[this.statusFilter] || states[this.statusFilter].includes(routine.status));
      });
    },

    routineName(routine) { return routine.payload?.label || routine.payload?.mission?.prompt || __('Routine'); },

    /** « Tous les jours à 09:00 », comme les modèles de Claude, suivi des autres déclencheurs. */
    routineRhythm(routine) {
      const p = routine.payload || {};
      const extras = [...(p.events || []).map((event) => this.eventLabel(event)), p.api?.token_hash ? __('API call') : ''].filter(Boolean);
      if (p.schedule?.every === 'none') return extras.join(' · ') || __('No trigger');
      return [this.scheduleLabel(routine), ...extras].join(' · ');
    },

    scheduleLabel(routine) {
      const p = routine.payload || {};
      if (p.type === 'event') {
        return p.event_type === 'sharepoint.document_ready'
          ? __('When a SharePoint version is ready')
          : __('When a document arrives in the folder');
      }
      const next = routine.next_at && routine.next_at < 1e11 ? new Date(routine.next_at * 1000) : null;
      const time = (p.wall_time || '').slice(0, 5) || (next ? next.toLocaleTimeString(document.documentElement.lang || undefined, { hour: '2-digit', minute: '2-digit' }) : '');
      if (p.schedule?.every === 'weekdays') return __('Weekdays at :time').replace(':time', p.schedule.time);
      if (p.schedule?.every === 'month' || p.schedule?.every === 'quarter') return monthlyLabel(p.schedule.every, p.schedule.month_day, p.schedule.time);
      if (p.schedule?.every === 'once') {
        const day = new Date(p.schedule.date + 'T12:00').toLocaleDateString(document.documentElement.lang || undefined, { day: 'numeric', month: 'long' });
        return __('Once, on :date at :time').replace(':date', day).replace(':time', p.schedule.time);
      }
      if (p.interval_seconds === 3600) return __('Every hour');
      if (p.interval_seconds === 604800 && next) {
        return __('Every :day at :time').replace(':day', next.toLocaleDateString(document.documentElement.lang || undefined, { weekday: 'long' })).replace(':time', time);
      }
      if (p.interval_seconds === 86400) return __('Every day at :time').replace(':time', time);
      return __('At regular intervals');
    },

    routineStatusLabel(routine) {
      return {
        active: p__('routine', 'Active'), disabled: __('Paused'), blocked: __('Needs review'), catchup_pending: __('Resume to confirm'), completed: p__('routine', 'Completed'),
      }[routine.status] || __('Unknown status');
    },

    routineNextLabel(routine) {
      if (routine.status !== 'active') return '—';
      // Sans planification, la prochaine exécution vient d'un autre déclencheur : on le nomme.
      if (!routine.next_at || routine.next_at >= 1e11) {
        const p = routine.payload || {};
        // Each event by its own name: « A task is completed », not always « On each added document » (26/10).
        return [...(p.events || []).map((event) => this.eventLabel(event)), p.api?.token_hash ? __('On call') : ''].filter(Boolean).join(' · ') || '—';
      }
      return new Date(routine.next_at * 1000).toLocaleString(document.documentElement.lang || undefined, { weekday: 'short', day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' });
    },

    routineError(routine) {
      return routine.status === 'blocked' && routine.payload?.error ? friendlyError({ code: routine.payload.error }) : '';
    },

    routineConversation(routine) {
      const id = routine.payload?.mission?.conversation_id;
      return id ? 'app/chat/' + id : '';
    },

    async routineAction(routine, action) {
      if (this.routineBusy) return false;
      this.routineBusy = true;
      try {
        await agentApi.post('/missions/triggers/' + routine.id + '/' + action, {}, { headers: { 'Idempotency-Key': crypto.randomUUID() } });
        await this.loadAgentRoutines();
        return true;
      } catch (error) {
        globalThis.toast?.error(friendlyError(error));
        return false;
      } finally {
        this.routineBusy = false;
      }
    },

    runningRoutines() { return this.agentRoutines.filter((routine) => routine.status === 'active'); },

    /** Everything stops in one gesture (audit 22/12); each one resumes from its own menu. */
    async pauseAllRoutines() {
      if (this.routineBusy) return;
      this.routineBusy = true;
      const running = this.runningRoutines();
      const done = await Promise.allSettled(running.map((routine) => agentApi.post('/missions/triggers/' + routine.id + '/pause', {}, { headers: { 'Idempotency-Key': crypto.randomUUID() } })));
      const failed = done.find((result) => result.status === 'rejected');
      await this.loadAgentRoutines();
      this.routineBusy = false;
      if (failed) globalThis.toast?.error(friendlyError(failed.reason));
      else globalThis.toast?.success(__('All your routines are paused.'));
    },

    deleteRoutine(routine) { this.routineDeleteTarget = routine; globalThis.modal?.open('routine-delete-modal'); },

    /** Les Agents qu'une routine peut mobiliser : ceux que l'admin laisse travailler sans témoin. */
    async loadRoutineAgents() {
      if (this.routineAgents) return;
      try {
        const agents = (await agentApi.get('/missions/catalogue')).data?.agents || [];
        // Seuls les Agents que l'admin a rendus automatisables.
        this.routineAgents = agents.filter((agent) => (agent.automation ? agent.automation.enabled : (agent.modes || []).includes('bypass')));
      } catch (error) {
        this.routineAgents = [];
        this.routineFormError = friendlyError(error);
      }
    },

    /** Ouvre le formulaire, vide ou avec la routine à modifier (y compris une routine née dans le chat). */
    async openRoutineForm(routine = null, template = null) {
      // A routine from before the form (a folder event alone) can't be saved from it (r06).
      if (routine?.payload?.type === 'event') {
        globalThis.toast?.error(__('This older routine can’t be edited here. Pause or delete it, then create it again.'));
        return;
      }
      this.routineFormError = '';
      this.routineFormTab = 'connectors';
      const p = routine?.payload || {};
      const next = routine?.next_at && routine.next_at < 1e11 ? new Date(routine.next_at * 1000) : null;
      const tomorrow = new Date(Date.now() + 86400000);
      const schedule = p.schedule || (routine ? {
        every: p.interval_seconds === 604800 ? 'week' : 'day',
        time: (p.wall_time || '09:00').slice(0, 5),
        weekday: next ? ((next.getDay() + 6) % 7) + 1 : 1,
      } : { every: 'weekdays', time: '09:00' });
      this.routineFormLeaving = false;
      this.routineForm = {
        id: routine?.id || null,
        name: p.label || '',
        task: p.mission?.prompt || '',
        agent_id: p.mission?.agent_id || '',
        folder_id: (p.mission?.sources || []).find((source) => source.type === 'work_folder')?.id || '',
        every: schedule.every,
        time: schedule.time || '09:00',
        weekday: Number(schedule.weekday || 1),
        month_day: Number(schedule.month_day ?? 1),
        date: schedule.date || tomorrow.toISOString().slice(0, 10),
        credit_cap: p.mission?.credit_cap ? Math.floor(p.mission.credit_cap) : '',
        notify: p.notify !== false,
        notify_only_when: p.notify_only_when === true,
        recipients: [...(p.recipients || [])],
        muted: [...(p.muted || [])],
        events: [...(p.events || [])],
        api: Boolean(p.api?.token_hash),
        api_hint: p.api?.hint || '',
        api_regenerate: false,
        connectors: [...(p.mission?.connectors || [])],
      };
      // Un modèle remplit le formulaire ; la personne relit, ajuste et enregistre. Rempli AVANT
      // les chargements : après, il écrasait ce que la personne avait déjà tapé (24/09).
      if (template) {
        Object.assign(this.routineForm, {
          name: template.name, task: template.task, every: template.schedule?.every || 'weekdays', time: template.schedule?.time || '09:00',
          weekday: Number(template.schedule?.weekday || 1), month_day: Number(template.schedule?.month_day ?? 1), connectors: [...(template.connectors || [])], notify_only_when: template.notify_only_when === true,
          ...(template.folder_id ? { folder_id: template.folder_id } : {}),
        });
      }
      const form = this.routineForm;
      this.routineRuns = null;
      if (routine?.id) this.loadRoutineRuns(routine.id);
      await Promise.all([this.loadRoutineAgents(), this.loadRoutineConnectors(), this.loadRoutineFolders()]);
      // Le formulaire a pu être fermé ou rouvert pendant le chargement : on ne touche qu'au sien, et seulement à l'Agent.
      if (this.routineForm !== form) return;
      if (template?.agent_id && !form.agent_id && (this.routineAgents || []).some((agent) => agent.id === template.agent_id)) form.agent_id = template.agent_id;
      if (!form.agent_id && this.routineAgents?.length) form.agent_id = this.routineAgents[0].id;
      // « Chaque heure » from a template or the chat, for an Agent that doesn't allow it: every day instead (r06).
      if (form.every === 'hour' && !this.hourlyAllowed()) form.every = 'day';
    },

    async loadRoutineConnectors() {
      if (this.routineConnectors) return;
      try { this.routineConnectors = (await agentApi.get('/missions/connectors')).data?.data || []; }
      catch { this.routineConnectors = []; }
    },

    /** L'Agent choisi dans le formulaire, et ce que l'admin lui permet. */
    routineAgent() { return (this.routineAgents || []).find((agent) => agent.id === this.routineForm?.agent_id) || null; },
    hourlyAllowed() { return this.routineAgent()?.automation?.hourly === true; },
    agentMaxCredits() { return this.routineAgent()?.automation?.max_credits ?? null; },

    /** Les connecteurs que l'admin permet à l'Agent choisi, ouverts à l'espace. */
    connectorChoices() {
      const agent = (this.routineAgents || []).find((candidate) => candidate.id === this.routineForm?.agent_id);
      const allowed = agent?.connectors || [];
      return (this.routineConnectors || []).filter((connector) => allowed.includes(connector.toolkit));
    },

    /** Ceux de la routine, parmi ce que l'Agent choisi permet encore. */
    selectedConnectors() {
      return this.connectorChoices().filter((connector) => this.routineForm?.connectors.includes(connector.toolkit));
    },

    unconnectedConnectors() { return this.connectorChoices().filter((connector) => !connector.connected); },

    // The form leaves first, then its object: emptied in the same tick, Alpine
    // still ran every binding of the form once against null before x-if released them.
    routineFormLeaving: false,
    closeRoutineForm() {
      this.cameFromChat = '';
      this.routineFormLeaving = true;
      this.$nextTick(() => { if (this.routineFormLeaving) { this.routineForm = null; this.routineFormError = ''; this.routineFormLeaving = false; } });
    },

    /** « En semaine à 09:00 », comme les modèles de Claude. */
    routineFormSummary() {
      const f = this.routineForm;
      if (!f) return '';
      if (f.every === 'once') {
        const day = f.date ? new Date(f.date + 'T12:00').toLocaleDateString(document.documentElement.lang || undefined, { weekday: 'long', day: 'numeric', month: 'long' }) : '';
        return __('Once, on :date at :time').replace(':date', day).replace(':time', f.time);
      }
      if (f.every === 'none') return __('No schedule: only on another trigger');
      if (f.every === 'hour') return __('Every hour, at minute :minute').replace(':minute', (f.time || '00:00').slice(3, 5));
      if (f.every === 'weekdays') return __('Weekdays at :time').replace(':time', f.time);
      if (f.every === 'month' || f.every === 'quarter') return monthlyLabel(f.every, f.month_day, f.time);
      if (f.every === 'week') {
        const day = new Date(Date.UTC(2024, 0, f.weekday)).toLocaleDateString(document.documentElement.lang || undefined, { weekday: 'long', timeZone: 'UTC' });
        return __('Every :day at :time').replace(':day', day).replace(':time', f.time);
      }
      return __('Every day at :time').replace(':time', f.time);
    },

    monthDayOptions() {
      return monthDayOptions();
    },

    weekdayOptions() {
      // 1er janvier 2024 = lundi : le jour ISO n tombe le n janvier.
      return [1, 2, 3, 4, 5, 6, 7].map((n) => ({ value: n, label: new Date(Date.UTC(2024, 0, n)).toLocaleDateString(document.documentElement.lang || undefined, { weekday: 'long', timeZone: 'UTC' }) }));
    },

    routineFormValid() { return Boolean(this.routineForm) && !this.routineFormMissing(); },

    /** What still keeps « Créer » greyed, said next to it: the first missing field. */
    routineFormMissing() {
      const f = this.routineForm;
      if (!f) return '';
      if (!f.name.trim()) return __('Give the routine a name.');
      if (!f.agent_id) return __('Choose an Agent.');
      if (!f.task.trim()) return __('The work to redo isn’t described.');
      if ((f.every !== 'none' && !f.time) || (f.every === 'once' && !f.date)) return __('Choose a time, and for “just once” a future date.');
      if (f.every === 'none' && !f.events.length && !f.api) return __('Choose a schedule, or add another trigger.');
      return '';
    },

    /** « Ajouter un autre déclencheur », comme chez Claude. Un événement de dossier demande d'abord un dossier. */
    triggerChoices() {
      return [
        ...this.folderEvents(),
        { id: 'api', label: __('Call through the API'), icon: 'code', needsFolder: false },
      ].filter((choice) => (choice.id === 'api' ? !this.routineForm.api : !this.routineForm.events.includes(choice.id)));
    },

    /** The routine open in the form, as the list knows it: for « Lancer une fois maintenant ». */
    openRoutine() { return this.agentRoutines.find((routine) => routine.id === this.routineForm?.id) || null; },

    /** « Porter à :n crédits » saves at once: changing the field alone looked done and wasn't. */
    async raiseBudget(credits) {
      this.routineForm.credit_cap = credits;
      await this.saveRoutineForm();
    },

    /** The folder's events a routine can listen to, in its folder or one below it (trou n°12). */
    folderEvents() {
      return [
        { id: 'folder.document_added', label: __('Document added to the folder'), icon: 'file-plus', needsFolder: true,
          hint: __('In the routine’s folder or one below it. The document received is attached to the run.') },
        { id: 'sharepoint.document_ready', label: __('New SharePoint version'), icon: 'brand-windows', needsFolder: true,
          hint: __('In the routine’s folder or one below it. The document received is attached to the run.') },
        { id: 'meeting.transcribed', label: __('Meeting transcript filed'), icon: 'microphone', needsFolder: true,
          hint: __('A transcript filed in the routine’s folder or one below it. It is attached to the run.') },
        { id: 'task.completed', label: __('A task is completed'), icon: 'circle-check', needsFolder: true,
          hint: __('A task of the routine’s folder or one below it. Its document is attached to the run.') },
        { id: 'project.created', label: __('A project is created'), icon: 'folder-star', needsFolder: true,
          hint: __('A project created in the routine’s team. It is attached to the run.') },
        { id: 'folder.created', label: __('A folder is created'), icon: 'folder-plus', needsFolder: true,
          hint: __('A folder created inside the routine’s project or one below it. It is attached to the run.') },
      ];
    },

    eventChoice(id) {
      return this.folderEvents().find((choice) => choice.id === id) || { label: id, icon: 'bolt', hint: '' };
    },

    addTrigger(choice) {
      if (choice.needsFolder && !this.routineForm.folder_id) return;
      if (choice.id === 'api') this.routineForm.api = true;
      else this.routineForm.events = [...this.routineForm.events, choice.id];
    },

    removeEvent(id) { this.routineForm.events = this.routineForm.events.filter((value) => value !== id); },

    eventLabel(id) {
      return this.eventChoice(id).label;
    },

    routineApiUrl(id) { return globalThis.location?.origin + '/api/routines/' + id + '/fire'; },

    routineCurl() {
      const t = this.routineApiToken;
      if (!t) return '';
      const body = JSON.stringify({ text: __('Extra details for this run') });
      return ['curl -X POST ' + t.url, '  -H "Authorization: Bearer ' + t.token + '"', '  -H "Content-Type: application/json"', "  -d '" + body + "'"].join(' \\\n');
    },

    async copyRoutineToken() {
      try { await navigator.clipboard.writeText(this.routineApiToken.token); globalThis.toast?.success(__('Token copied.')); }
      catch { globalThis.toast?.error(__('Copy the token manually.')); }
    },

    async saveRoutineForm() {
      const f = this.routineForm;
      if (!this.routineFormValid() || this.routineBusy) return;
      this.routineBusy = true;
      this.routineFormError = '';
      try {
        const saved = (await agentApi.post(f.id ? '/missions/routines/' + f.id : '/missions/routines', {
          name: f.name.trim(), task: f.task.trim(), agent_id: f.agent_id, folder_id: f.folder_id || null,
          schedule: { every: f.every, time: f.time, weekday: f.weekday, date: f.date, month_day: f.month_day },
          credit_cap: f.credit_cap === '' || f.credit_cap === null ? null : Number(f.credit_cap),
          events: f.folder_id ? f.events : [], api: f.api, api_regenerate: f.api_regenerate, proposal_id: f.proposal_id || null,
          notify: f.notify, notify_only_when: f.notify && f.notify_only_when, recipients: f.folder_id ? f.recipients : [], connectors: this.selectedConnectors().map((connector) => connector.toolkit), timezone: Intl.DateTimeFormat().resolvedOptions().timeZone || 'UTC',
        }, { headers: { 'Idempotency-Key': crypto.randomUUID() } }))?.data;
        globalThis.toast?.success(f.id ? __('Routine saved.') : __('Routine created.'));
        // Le jeton n'est montré qu'ici : seule son empreinte est gardée.
        if (saved?.api_token) {
          this.routineApiToken = { token: saved.api_token, url: this.routineApiUrl(saved.id) };
          globalThis.modal?.open('routine-token-modal');
        }
        this.closeRoutineForm();
        // Créée depuis un modèle : la nouvelle routine est dans « Les vôtres », on y va.
        this.routinesTab = 'mine';
        await this.loadAgentRoutines();
      } catch (error) {
        this.routineFormError = friendlyError(error);
      } finally {
        this.routineBusy = false;
      }
    },

    /** Les dossiers que la routine acceptera à l'enregistrement, pas tous ceux de l'espace. */
    async loadRoutineFolders() {
      try {
        this.routineFolders = (await agentApi.get('/missions/folders')).data?.data || [];
      } catch {
        this.routineFolders = [];
      }
    },

    async loadRoutineRuns(id) {
      try {
        const runs = (await agentApi.get('/missions/triggers/' + id + '/runs')).data?.data || [];
        if (this.routineForm?.id === id) this.routineRuns = runs;
      } catch {
        if (this.routineForm?.id === id) this.routineRuns = [];
      }
    },

    /**
     * Le budget signé ne monte jamais seul : quand les dernières exécutions
     * coûtent 80 % de ce budget ou plus, on propose de le relever (1,5 fois le
     * plus haut coût, jusqu'au maximum de l'Agent). Enregistrer vaut accord.
     * 24/09 : une routine signée à 54 coûtait 43 dès qu'elle lisait Gmail.
     */
    budgetAdvice() {
      const cap = Number(this.routineForm?.credit_cap);
      const costs = (this.routineRuns || []).filter((run) => run.outcome !== 'running' && run.charged_credits > 0)
        .slice(0, 5).map((run) => run.charged_credits);
      if (!cap || !costs.length) return null;
      const highest = Math.max(...costs);
      const max = this.agentMaxCredits() || Infinity;
      const suggested = Math.ceil(Math.min(1.5 * highest, max));
      return highest >= 0.8 * cap && suggested > cap ? { highest: Math.ceil(highest), cap, suggested } : null;
    },

    /** Ce qui s'est vraiment passé, pas seulement « terminé ». */
    runOutcomeLabel,
    runOutcomeClass,

    runDate(run) {
      return run.created_at ? new Date(run.created_at * 1000).toLocaleString(document.documentElement.lang || undefined, { weekday: 'short', day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' }) : '';
    },

    async renewRoutine(routine) {
      if (await this.routineAction(routine, 'renew')) globalThis.toast?.success(__('Routine extended by one year.'));
    },

    async runRoutineNow(routine) {
      if (await this.routineAction(routine, 'run')) {
        globalThis.toast?.success(__('Run started. The result will be sent to you.'));
        if (this.routineForm?.id === routine.id) this.loadRoutineRuns(routine.id);
      }
    },

    async confirmDeleteRoutine() {
      if (this.routineDeleteTarget && await this.routineAction(this.routineDeleteTarget, 'delete')) {
        globalThis.modal?.close();
        this.routineDeleteTarget = null;
        globalThis.toast?.success(__('Routine deleted.'));
      }
    },

    // « Also tell » (trou n°9): who else gets the alerts, among those who can see the folder.
    alertCandidates: {},
    alertPick: '',

    loadAlertCandidates(folderId) {
      if (!folderId || this.alertCandidates[folderId]) return;
      this.alertCandidates = { ...this.alertCandidates, [folderId]: { people: [], teams: [] } };
      api.get('/alert-recipients', { folder_id: folderId })
        .then((response) => {
          this.alertCandidates = { ...this.alertCandidates, [folderId]: { ...response.data, loaded: true } };
        })
        .catch(() => {
          const { [folderId]: _dropped, ...rest } = this.alertCandidates;
          this.alertCandidates = rest;
        });
    },

    alertChoices(list, folderId, ownerId) {
      const found = this.alertCandidates[folderId] || { people: [], teams: [] };
      return [
        ...found.people.filter((person) => person.id !== ownerId).map((person) => ({ value: `user:${person.id}`, label: person.name || person.email, description: person.name ? person.email : '', icon: null })),
        ...found.teams.map((team) => ({ value: `team:${team.id}`, label: team.name, description: __('Everyone in this team'), icon: 'users' })),
        // Trou n°9 (Yves, 21/10): whoever holds the position when the alert leaves.
        ...(found.positions || []).map((position) => ({ value: `position:${position.id}`, label: position.name, description: __('Whoever holds this position'), icon: 'briefcase' })),
      ].filter((choice) => !(list || []).includes(choice.value));
    },

    alertLabel(entry, folderId) {
      const [type, id] = String(entry).split(':');
      const found = this.alertCandidates[folderId] || { people: [], teams: [] };
      if (type === 'position') {
        return (found.positions || []).find((position) => position.id === id)?.name || __('Position deleted');
      }
      const match = type === 'team' ? found.teams.find((team) => team.id === id) : found.people.find((person) => person.id === id);
      return match ? (match.name || match.email) : __('No longer sees the folder');
    },

    mutedNames(muted, folderId) {
      const people = (this.alertCandidates[folderId] || { people: [] }).people;
      return (muted || []).map((id) => people.find((person) => person.id === id)?.name).filter(Boolean).join(', ');
    },

    addAlertRecipient(list) {
      if (this.alertPick && !list.includes(this.alertPick)) list.push(this.alertPick);
      this.alertPick = '';
    },

    removeAlertRecipient(list, entry) {
      const index = list.indexOf(entry);
      if (index >= 0) list.splice(index, 1);
    },
  }));
}
