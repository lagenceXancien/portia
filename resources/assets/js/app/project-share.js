'use strict';

import api from './api';
import { __ } from '../base/translate';

/**
 * « Partager » (lot 5 of « Projets », 18/11): one window for a project, a folder and a team.
 *  - a project: invite people who can see or change it, confide it to a team, copy its link;
 *  - a folder: who sees it with the project, and people invited to this folder alone;
 *  - a team: its members, who all see and change its projects.
 * It reads and writes the folder's grants (/access/work_folder/{id}); the generic share panel stays for the rest.
 */
export function openProjectShare(detail) {
  window.dispatchEvent(new CustomEvent('project-share-open', { detail }));
}

/** « Invitation envoyée le 15 nov. » (mockup « Équipe »), under an invitation not taken up yet. */
export function invitedText(invitation) {
  const day = invitation.invited_at ? new Intl.DateTimeFormat(document.documentElement.lang || undefined, { day: 'numeric', month: 'short' }).format(new Date(invitation.invited_at * 1000)) : '';
  return day ? __('Invitation sent on :date').replace(':date', day) : __('Invitation sent');
}

/** « Renvoyer »: the invitation goes again, as a new one with the same access. */
export async function resendInvitation(folderId, invitation) {
  await api.delete(`/access/work_folder/${folderId}/invitations/${invitation.id}`, { errorHandler: false });
  await api.post(`/access/work_folder/${folderId}/invitations`, { email: invitation.email, role: String(invitation.role || 'editor').toLowerCase() }, { errorHandler: false });
}

const ROLE_TEXT = {
  VIEWER: () => __('Can view'),
  COMMENTER: () => __('Can comment'),
  EDITOR: () => __('Can edit'),
  MANAGER: () => __('Can manage'),
};

export function projectShare() {
  return {
    kind: 'project',
    target: null,
    project: null,
    team: null,
    state: null,
    projectState: null,
    loading: false,
    saving: false,
    query: '',
    picked: [],
    role: 'EDITOR',
    teams: [],
    linkCopied: false,
    // Said in the window, which sits above the toasts: what an invitation did, and an access just taken away.
    notice: '',
    failure: '',
    removed: null,
    transferOpen: false,
    transferTo: '',
    transferArmed: false,
    // A folder's « Qui voit ce dossier ? » (decision 5 of « Projets », mockup « Qui voit… »): a draft until « Enregistrer ».
    choice: 'project',
    keepIds: [],
    draftPending: true,

    openFor(detail = {}) {
      if (!detail.id) return Promise.resolve();
      this.kind = detail.kind || 'project';
      this.target = { id: String(detail.id), name: detail.name || '' };
      this.project = detail.project?.id ? { id: String(detail.project.id), name: detail.project.name || '' } : null;
      this.team = detail.team?.id ? { id: String(detail.team.id), name: detail.team.name || '' } : null;
      this.state = null;
      this.projectState = null;
      this.query = '';
      this.picked = [];
      this.role = this.kind === 'folder' ? 'VIEWER' : 'EDITOR';
      this.teams = [];
      this.notice = '';
      this.failure = '';
      this.removed = null;
      this.transferOpen = false;
      this.transferTo = '';
      this.transferArmed = false;
      this.choice = 'project';
      this.keepIds = [];
      this.draftPending = true;
      window.modal.open('project-share');

      return this.load();
    },

    endpoint(suffix = '', id = this.target?.id) {
      return `/access/work_folder/${id}${suffix}`;
    },

    load() {
      this.loading = true;
      const project = this.kind === 'folder' && this.project
        ? api.get(this.endpoint('', this.project.id), {}, { errorHandler: false }).then((r) => r.data).catch(() => null)
        : Promise.resolve(null);

      return Promise.all([api.get(this.endpoint()).then((r) => r.data), project])
        .then(([state, projectState]) => {
          this.state = state;
          this.projectState = projectState;
          // The draft starts from what is saved, once per opening (an invitation meanwhile keeps it).
          if (this.draftPending) {
            this.draftPending = false;
            this.choice = state?.restricted ? 'restricted' : 'project';
            this.keepIds = this.grants().map((grant) => String(grant.user.id));
          }
          // The team's members and the page's header follow (teamMembers listens).
          window.dispatchEvent(new CustomEvent('resource-access-updated', {
            detail: { type: 'work_folder', id: this.target.id, state },
          }));
          if (this.canEntrust() && !this.teams.length) this.loadTeams();
        })
        .finally(() => { this.loading = false; });
    },

    canShare() {
      return Boolean(this.state?.access?.capabilities?.share && this.state?.grants);
    },

    /** « Peut voir », « Peut modifier »: a team's members all change, so a team offers no choice. */
    roleChoices() {
      return this.kind === 'team' ? [] : ['VIEWER', 'EDITOR'];
    },

    roleText(role) {
      return (ROLE_TEXT[role] || ROLE_TEXT.VIEWER)();
    },

    title() {
      const name = this.target?.name || '';
      if (this.kind === 'folder') return __('Who sees « :name »?').replace(':name', name);
      if (this.kind === 'team') return __('Members of « :name »').replace(':name', name);

      return __('Share « :name »').replace(':name', name);
    },

    subtitle() {
      if (this.kind === 'folder') {
        return this.project
          ? __('A folder of « :name ». Its folders follow.').replace(':name', this.project.name)
          : __('Its folders follow.');
      }
      if (this.kind === 'team') return __('They all see and change every project of the team.');

      return __('The people you invite see the whole project, except the reserved folders.');
    },

    ownerId(state = this.state) {
      return String(state?.owner?.id || '');
    },

    nameOf(user) {
      return user?.name || user?.email || '';
    },

    /** The owner as the workspace knows them: their e-mail under their name, as for everyone else. */
    ownerEmail() {
      const id = this.ownerId();
      return this.state?.owner?.email
        || (this.state?.workspace_members || []).find((member) => String(member.id) === id)?.email || '';
    },

    isMe(user) {
      return String(user?.id || '') === String(window.Alpine?.store('user')?.id || '');
    },

    /** The people invited here, the owner apart. */
    grants() {
      const ownerId = this.ownerId();
      // The server shows who else has access only to who may share: a guest sees themself, with what they may do.
      if (this.state && !this.state.grants) {
        const me = window.Alpine?.store('user');
        const role = this.state.access?.effective_role;

        return me?.id && role && String(me.id) !== ownerId ? [{ user: { id: me.id, name: me.name, email: me.email }, role }] : [];
      }
      return (this.state?.grants?.members || []).filter((grant) => String(grant.user.id) !== ownerId);
    },

    /** « Vous et Awa Mensah »: who sees a folder because they see its project (the team named). */
    projectPeople() {
      const state = this.projectState;
      if (!state) return [];
      const people = [state.owner, ...(state.grants?.members || []).map((grant) => grant.user)].filter(Boolean);
      const seen = new Set();

      return people.filter((user) => !seen.has(String(user.id)) && seen.add(String(user.id)));
    },

    projectPeopleText() {
      const names = this.projectPeople().map((user) => (this.isMe(user) ? __('You') : this.nameOf(user)));
      if (this.team) names.push(__('team « :name »').replace(':name', this.team.name));
      if (this.projectState?.grants?.workspace) names.push(__('the whole workspace'));
      if (!names.length) return __('The project’s people');
      if (names.length === 1) return names[0];

      return __(':list and :last').replace(':list', names.slice(0, -1).join(', ')).replace(':last', names[names.length - 1]);
    },

    /** « Seulement certaines personnes » chosen in the draft. */
    restrictedView() {
      return this.choice === 'restricted';
    },

    /** The project's people, each with what they may do there; its creator first, always kept. */
    projectPeopleWithRoles() {
      const state = this.projectState;
      if (!state) return [];
      const ownerId = String(state.owner?.id || '');
      const rows = state.owner ? [{ ...state.owner, role: 'MANAGER', owner: true }] : [];
      (state.grants?.members || []).forEach((grant) => {
        if (String(grant.user.id) !== ownerId) rows.push({ ...grant.user, role: grant.role, owner: false });
      });

      return rows;
    },

    hasFolderGrant(id) {
      return this.grants().some((grant) => String(grant.user.id) === String(id));
    },

    keeps(person) {
      return person.owner || this.keepIds.includes(String(person.id));
    },

    chooseRestricted() {
      if (this.canShare()) this.choice = 'restricted';
    },

    openToProject() {
      if (this.canShare()) this.choice = 'project';
    },

    toggleKeep(person) {
      if (person.owner || this.saving) return;
      const id = String(person.id);
      this.keepIds = this.keepIds.includes(id) ? this.keepIds.filter((item) => item !== id) : [...this.keepIds, id];
    },

    /** Whether « Enregistrer » has something to save. */
    folderDirty() {
      const saved = this.state?.restricted ? 'restricted' : 'project';
      if (this.choice !== saved) return true;
      if (this.choice !== 'restricted') return false;
      const granted = new Set(this.grants().map((grant) => String(grant.user.id)));
      const people = this.projectPeopleWithRoles().filter((person) => !person.owner).map((person) => String(person.id));

      return people.some((id) => granted.has(id) !== this.keepIds.includes(id));
    },

    /**
     * « Enregistrer »: reserve the folder to the people ticked (they get it themselves, then what is shared above stops
     * reaching it), change who keeps a reserved one, or let it follow its project again.
     */
    async saveFolder() {
      if (this.saving || !this.canShare()) return;
      if (!this.folderDirty()) {
        window.modal.close();
        return;
      }
      this.saving = true;
      this.failure = '';
      const people = this.projectPeopleWithRoles().filter((person) => !person.owner);
      const role = (person) => String(person.role || 'VIEWER').toLowerCase();
      try {
        if (this.choice === 'project') {
          await api.put(this.endpoint('/restriction'), { restricted: false }, { errorHandler: false });
        } else if (!this.state?.restricted) {
          const members = people.filter((person) => this.keepIds.includes(String(person.id))).map((person) => ({ id: person.id, role: role(person) }));
          await api.put(this.endpoint('/restriction'), { restricted: true, members }, { errorHandler: false });
        } else {
          for (const person of people) {
            const id = String(person.id);
            if (this.keepIds.includes(id) && !this.hasFolderGrant(id)) {
              await api.put(this.endpoint(`/members/${id}`), { role: role(person) }, { errorHandler: false });
            } else if (!this.keepIds.includes(id) && this.hasFolderGrant(id)) {
              await api.delete(this.endpoint(`/members/${id}`), { errorHandler: false });
            }
          }
        }
        window.dispatchEvent(new CustomEvent('project-share-moved', { detail: { id: this.target.id } }));
        this.draftPending = true;
        await this.load();
        window.modal.close();
      } catch (error) {
        this.failure = error?.response?.data?.message || __('This folder could not be saved. Try again.');
      } finally {
        this.saving = false;
      }
    },

    /** Members of the workspace not here yet (nor, for a folder, already in its project). */
    available() {
      const taken = new Set([this.ownerId(), ...this.grants().map((grant) => String(grant.user.id))]);
      if (this.kind === 'folder') this.projectPeople().forEach((user) => taken.add(String(user.id)));

      return (this.state?.workspace_members || []).filter((member) => !taken.has(String(member.id)));
    },

    matches() {
      const query = this.query.trim().toLocaleLowerCase();
      return this.available().filter((member) => !query
        || `${member.name || ''} ${member.email || ''}`.toLocaleLowerCase().includes(query));
    },

    /** An address typed for someone outside the workspace: they must join it first. */
    outsider() {
      const query = this.query.trim();
      return /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(query) && this.matches().length === 0
        && !(this.state?.workspace_members || []).some((member) => String(member.email || '').toLowerCase() === query.toLowerCase());
    },

    /** Someone outside the workspace: the owner and managers of the workspace may invite them to it. */
    canInviteOutside() {
      return Boolean(this.state?.can_invite) && this.kind !== 'team';
    },

    /** Invited from outside and not joined yet: they get the access when they join. */
    pending() {
      return this.state?.pending || [];
    },

    inviteOutside() {
      const email = this.query.trim().toLowerCase();
      if (!this.outsider() || !this.canInviteOutside() || this.saving) return Promise.resolve();
      this.saving = true;
      this.failure = '';
      this.notice = '';

      return api.post(this.endpoint('/invitations'), { email, role: this.role.toLowerCase() }, { errorHandler: false })
        .then(() => {
          this.query = '';
          this.notice = __(':email is invited to the workspace: the access comes when they join.').replace(':email', email);
          return this.load();
        })
        .catch((error) => {
          this.failure = error?.response?.data?.message || __('This person could not be invited. Try again.');
        })
        .finally(() => { this.saving = false; });
    },

    invitedText,

    resend(invitation) {
      if (!this.canShare() || this.saving) return Promise.resolve();
      this.saving = true;
      this.failure = '';

      return resendInvitation(this.target.id, invitation)
        .then(() => {
          this.notice = __('Invitation sent again to :email.').replace(':email', invitation.email);
        })
        .catch(() => {
          this.failure = __('The invitation could not be sent again. Try again.');
        })
        .finally(() => {
          this.saving = false;
          return this.load();
        });
    },

    withdraw(invitation) {
      if (!this.canShare() || this.saving) return Promise.resolve();
      this.saving = true;

      return api.delete(this.endpoint(`/invitations/${invitation.id}`), { errorHandler: false })
        .then(() => this.load())
        .catch(() => {
          this.failure = __('This invitation could not be withdrawn. Try again.');
        })
        .finally(() => { this.saving = false; });
    },

    isPicked(member) {
      return this.picked.includes(String(member.id));
    },

    pick(member) {
      const id = String(member.id);
      this.picked = this.isPicked(member) ? this.picked.filter((item) => item !== id) : [...this.picked, id];
      this.query = '';
    },

    pickedPeople() {
      const members = this.state?.workspace_members || [];
      return this.picked.map((id) => members.find((member) => String(member.id) === id)).filter(Boolean);
    },

    invite() {
      const ids = [...this.picked];
      if (!ids.length || !this.canShare() || this.saving) return Promise.resolve();
      this.saving = true;
      this.removed = null;
      const role = (this.kind === 'team' ? 'EDITOR' : this.role).toLowerCase();
      const people = this.pickedPeople();

      return Promise.allSettled(ids.map((id) => api.put(this.endpoint(`/members/${id}`), { role }, { errorHandler: false })))
        .then((results) => {
          const added = people.filter((_, index) => results[index]?.status === 'fulfilled');
          this.picked = ids.filter((_, index) => results[index].status !== 'fulfilled');
          // No message leaves Portia: the person simply finds it in their list.
          this.notice = added.length === 1
            ? __(':name now has access.').replace(':name', this.nameOf(added[0]))
            : (added.length > 1 ? __(':count people now have access.').replace(':count', added.length) : '');
          this.failure = this.picked.length
            ? __('Some people could not be invited. They are still chosen: try again.')
            : '';

          return this.load();
        })
        .finally(() => { this.saving = false; });
    },

    setRole(grant, role) {
      if (grant.role === role || !this.canShare() || this.saving) return Promise.resolve();
      this.saving = true;

      return api.put(this.endpoint(`/members/${grant.user.id}`), { role: role.toLowerCase() })
        .then(() => this.load())
        .finally(() => { this.saving = false; });
    },

    /** Taken away at once; « Annuler », in the window, gives it back. */
    remove(grant) {
      if (!this.canShare() || this.saving) return Promise.resolve();
      this.saving = true;
      this.notice = '';
      const { user, role } = grant;

      return api.delete(this.endpoint(`/members/${user.id}`))
        .then(() => {
          this.removed = { user, role };
          return this.load();
        })
        .finally(() => { this.saving = false; });
    },

    removedText() {
      return __(':name no longer has access.').replace(':name', this.nameOf(this.removed?.user));
    },

    undoRemove() {
      const removed = this.removed;
      if (!removed || this.saving) return Promise.resolve();
      this.saving = true;

      return api.put(this.endpoint(`/members/${removed.user.id}`), { role: removed.role.toLowerCase() })
        .then(() => {
          this.removed = null;
          return this.load();
        })
        .finally(() => { this.saving = false; });
    },

    /** A grant to the whole workspace, from before these windows: it can only be taken away. */
    removeWorkspace() {
      if (!this.canShare() || this.saving) return Promise.resolve();
      this.saving = true;

      return api.delete(this.endpoint('/workspace'))
        .then(() => this.load())
        .finally(() => { this.saving = false; });
    },

    /** « Confier à une équipe »: a project of one's own, not in a team yet, moves into one. */
    canEntrust() {
      return this.kind === 'project' && !this.team && this.canShare()
        && this.state?.access?.capabilities?.move !== false;
    },

    loadTeams() {
      return api.get('/work-folders', { root: 1, type: 'team', limit: 50, sort: 'name:asc' }, { errorHandler: false })
        .then((response) => { this.teams = response.data?.data || []; })
        .catch(() => { this.teams = []; });
    },

    async entrust(team) {
      if (!this.canEntrust() || this.saving) return;
      this.saving = true;
      try {
        const preview = (await api.post(this.endpoint('/move-preview'), { folder_id: team.id })).data;
        await api.post(this.endpoint('/move'), { folder_id: team.id, fingerprint: preview.fingerprint });
        this.team = { id: String(team.id), name: team.name };
        window.dispatchEvent(new CustomEvent('project-share-moved', { detail: { id: this.target.id, team } }));
        await this.load();
      } finally {
        this.saving = false;
      }
    },

    /** The owner may hand a project or a team to another member, who can then do anything with it. */
    canTransfer() {
      return this.kind !== 'folder' && Boolean(this.state?.access?.capabilities?.transfer);
    },

    transferCandidates() {
      const ownerId = this.ownerId();
      return (this.state?.workspace_members || []).filter((member) => String(member.id) !== ownerId);
    },

    /** Irreversible for whoever hands it over: a second click confirms, as the button says. */
    transfer() {
      const id = String(this.transferTo || '');
      if (!id || !this.canTransfer() || this.saving) return Promise.resolve();
      if (!this.transferArmed) {
        this.transferArmed = true;
        setTimeout(() => { this.transferArmed = false; }, 4000);
        return Promise.resolve();
      }
      this.transferArmed = false;
      this.saving = true;

      return api.post(this.endpoint('/transfer'), { user_id: id })
        .then(() => {
          this.transferOpen = false;
          this.transferTo = '';
          this.notice = __('The ownership is handed over.');
          window.dispatchEvent(new CustomEvent('project-share-moved', { detail: { id: this.target.id } }));
          return this.load();
        })
        .finally(() => { this.saving = false; });
    },

    link() {
      return new URL(`app/work-folders/${this.target?.id}`, document.baseURI).toString();
    },

    async copyLink() {
      try {
        await navigator.clipboard.writeText(this.link());
      } catch {
        return;
      }
      this.linkCopied = true;
      setTimeout(() => { this.linkCopied = false; }, 2000);
    },
  };
}
