'use strict';

import Alpine from 'alpinejs';
import api from './api';
import { selectionTitle } from './meeting-report.js';
import { folderTreeRows, recentPlaces, rememberPlace } from './folder-tree.js';

/**
 * What a page needs to make a task in a window: its project, who can have it, a title
 * for a passage (02/11). The page holds `taskDraft`, `taskAssignees`, `taskMenu`, `workFolders`,
 * `taskPlaces`, `taskProjectQuery` and `taskProjectOpen`.
 */
export function taskWindow() {
    return {
        /**
         * The task's project, in the one picker's tree (folder-tree.js): projects first, their folders folded under
         * them, a search listing matches with their path. One's own folder has its line at the top, under its names
         * old and new (« Personal » since 09/11), so it is left out of the tree.
         */
        taskProjectRows(mine) {
            const names = [].concat(mine);
            const entries = this.taskPlaces.filter((folder) => folder.parent_id || !names.includes(folder.name));
            const me = window.Alpine?.store('user')?.id || '';

            return folderTreeRows(entries, { me, query: this.taskProjectQuery, open: this.taskProjectOpen, recent: recentPlaces() });
        },
        toggleTaskProject(row) {
            this.taskProjectOpen = { ...this.taskProjectOpen, [row.id]: !this.taskProjectOpen[row.id] };
        },
        fetchTaskPlaces() {
            if (this.taskPlaces.length) return;
            api.get('/work-folders/paths', {}, { errorHandler: false })
                .then((response) => { this.taskPlaces = response.data.data || []; })
                .catch(() => { this.taskPlaces = []; });
        },
        /** Only the people who see the project can be given the task. */
        async pickTaskFolder(id) {
            const draft = this.taskDraft;
            const tasks = draft.rows || [draft];
            draft.folder_id = id;
            this.taskMenu = null;
            rememberPlace(id);
            tasks.forEach((task) => { task.assignee_id = ''; });
            this.taskAssignees = [];
            const response = await api.get(`/work-folders/${draft.folder_id}/tasks/assignees`);
            this.taskAssignees = response.data.data || [];
            tasks.forEach((task) => {
                if (this.taskAssignees.some((person) => person.id === task.wanted?.id)) task.assignee_id = task.wanted.id;
            });
        },
        /** The person's own project, made the first time (decision 2). */
        // Found under a former name (« My tasks » until 09/11), the folder is kept and renamed.
        async pickMyTasks(name, former = []) {
            const draft = this.taskDraft;
            const response = await api.post('/work-folders/my-tasks', { name, former });
            const folder = response.data;
            if (!this.workFolders.some((known) => known.id === folder.id)) this.workFolders = [...this.workFolders, folder];
            await this.pickTaskFolder(folder.id);
            const me = this.people?.find((person) => person.me)?.id ?? Alpine.store('user')?.id;
            (draft.rows || [draft]).forEach((task) => {
                if (me && !task.assignee_id) task.assignee_id = me;
            });
        },
        taskProjectName() {
            const id = this.taskDraft?.folder_id;

            return (this.taskPlaces.find((folder) => folder.id === id) || this.workFolders.find((folder) => folder.id === id))?.name || '';
        },
        taskAssigneeName() {
            const person = this.taskAssignees.find((candidate) => candidate.id === this.taskDraft?.assignee_id);

            return person ? person.name || person.email : '';
        },
        /**
         * The whole passage at once, as far as a title holds (a title cut short reads as a fault, 16/12);
         * the AI's title replaces it unless the person has typed.
         */
        async suggestTaskTitle(draft, text) {
            const first = selectionTitle(text, 255);
            draft.title = first;
            // On a word or two the AI invents a subject: the words themselves are better.
            if (first.split(' ').length < 4) return;
            try {
                const response = await api.post('/work-folders/task-title', { text }, { errorHandler: false });
                if (response.data.title && draft.title === first) draft.title = response.data.title;
            } catch { /* the first words stay */ }
        },
    };
}
