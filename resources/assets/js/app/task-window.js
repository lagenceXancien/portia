'use strict';

import Alpine from 'alpinejs';
import api from './api';
import { selectionTitle } from './meeting-report.js';

/**
 * What a page needs to make a task in a window: its project, who can have it, a title
 * for a passage (02/11). The page holds `taskDraft`, `taskAssignees`, `workFolders`.
 */
export function taskWindow() {
    return {
        projects() {
            return this.workFolders.filter((folder) => folder.type === 'project');
        },
        /** The projects to choose from, one's own folder having its line at the top, under its names old and new (« Personal » since 09/11). */
        otherProjects(mine) {
            const names = [].concat(mine);

            return this.projects().filter((folder) => !names.includes(folder.name));
        },
        /** Only the people who see the project can be given the task. */
        async pickTaskFolder(id) {
            const draft = this.taskDraft;
            const tasks = draft.rows || [draft];
            draft.folder_id = id;
            tasks.forEach((task) => { task.assignee_id = ''; });
            this.taskAssignees = [];
            const response = await api.get(`/work-folders/${draft.folder_id}/tasks/assignees`);
            this.taskAssignees = response.data.data || [];
            tasks.forEach((task) => {
                if (this.taskAssignees.some((person) => person.id === task.wanted?.id)) task.assignee_id = task.wanted.id;
            });
        },
        /** The person's own project, made the first time (decision 2); found under a former name (« My tasks » until 09/11), renamed. */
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
            return this.workFolders.find((folder) => folder.id === this.taskDraft?.folder_id)?.name || '';
        },
        taskAssigneeName() {
            const person = this.taskAssignees.find((candidate) => candidate.id === this.taskDraft?.assignee_id);

            return person ? person.name || person.email : '';
        },
        /** The first words at once; the AI's title replaces them unless the person has typed. */
        async suggestTaskTitle(draft, text) {
            const first = selectionTitle(text);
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
