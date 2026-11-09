// @vitest-environment jsdom

import { describe, expect, it } from 'vitest';
import { dueGroup, filterChoices, folderPath, matches, stepLabel, todayDate } from '../../resources/assets/js/app/my-tasks.js';

const at = (text) => new Date(text).getTime() / 1000;

describe('my tasks by moment (lot 2, 09/11)', () => {
    const now = new Date('2026-11-09T10:00:00');

    it('puts each task in its moment', () => {
        expect(dueGroup({ due_at: at('2026-11-02T00:00:00') }, now)).toBe('late');
        expect(dueGroup({ due_at: at('2026-11-09T00:00:00') }, now)).toBe('today');
        expect(dueGroup({ due_at: at('2026-11-09T23:00:00') }, now)).toBe('today');
        expect(dueGroup({ due_at: at('2026-11-10T00:00:00') }, now)).toBe('week');
        expect(dueGroup({ due_at: at('2026-11-15T23:00:00') }, now)).toBe('week');
        expect(dueGroup({ due_at: at('2026-11-16T00:00:00') }, now)).toBe('later');
        expect(dueGroup({ due_at: null }, now)).toBe('none');
    });

    it('writes the folder with its client', () => {
        expect(folderPath({ folder_parent_name: 'Café Aurore', folder_name: 'Lancement' })).toBe('Café Aurore › Lancement');
        expect(folderPath({ folder_name: 'Personnel' })).toBe('Personnel');
    });

    const tasks = [
        { title: 'Valider la proposition', folder_id: 'f1', folder_name: 'Lancement', folder_parent_name: 'Café Aurore', priority: 'high', metadata: { process_name: 'Nouveau prospect' } },
        { title: 'Classer les photos', folder_id: 'f2', folder_name: 'Personnel', priority: 'normal', metadata: null },
        { title: 'Envoyer le devis', folder_id: 'f1', folder_name: 'Lancement', folder_parent_name: 'Café Aurore', priority: 'normal', metadata: { process_name: 'Nouveau prospect' } },
    ];

    it('keeps what the search and the filters ask for', () => {
        expect(tasks.filter((task) => matches(task, 'aurore')).length).toBe(2);
        expect(tasks.filter((task) => matches(task, 'prospect')).length).toBe(2);
        expect(tasks.filter((task) => matches(task, '', { folder: 'f2' })).map((task) => task.title)).toEqual(['Classer les photos']);
        expect(tasks.filter((task) => matches(task, '', { priority: 'high' })).length).toBe(1);
        expect(tasks.filter((task) => matches(task, 'devis', { process: 'Nouveau prospect' })).length).toBe(1);
        expect(tasks.filter((task) => matches(task)).length).toBe(3);
    });

    it('offers each folder and process once, in order', () => {
        expect(filterChoices(tasks)).toEqual({
            folders: [{ id: 'f1', label: 'Café Aurore › Lancement' }, { id: 'f2', label: 'Personnel' }],
            processes: ['Nouveau prospect'],
        });
    });

    it('writes today as a due date is sent', () => {
        expect(todayDate(new Date('2026-11-09T23:30:00'))).toBe('2026-11-09');
        expect(todayDate(new Date('2026-01-05T08:00:00'))).toBe('2026-01-05');
    });

    // Recette 09/11: a process's project bears its name; the process is said only when it adds something.
    it('names the process only when its folder does not already', () => {
        const task = (folder, parent, process) => ({ folder_name: folder, folder_parent_name: parent, metadata: { process_name: process } });
        expect(stepLabel(task('Essai X', 'Client', 'Essai X'))).toBe('');
        expect(stepLabel(task('Lancement', 'Café Aurore', 'Nouveau prospect'))).toBe('Nouveau prospect');
        expect(stepLabel(task('Lancement', 'nouveau prospect ', 'Nouveau prospect'))).toBe('');
        expect(stepLabel({ folder_name: 'Personnel' })).toBe('');
    });
});
