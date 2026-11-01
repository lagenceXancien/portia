import { describe, expect, it } from 'vitest';
import { actionGroups, linkTimes, openTab, otherTasks, recordingKind, reportNotes, secondsOf, taskForAction, taskOrigin, withTaskOrigin } from '../../resources/assets/js/app/meeting-report.js';

describe('meeting report (29/10)', () => {
    it('keeps the chosen kind, else guesses it from the voices', () => {
        expect(recordingKind({ meta: { kind: 'other' } })).toBe('other');
        expect(recordingKind({ meta: { kind: 'nonsense' }, content: { segments: [{ speaker: 'A' }, { speaker: 'B' }] } })).toBe('meeting');
        expect(recordingKind({ content: { segments: [{ speaker: 'A' }, { speaker: 'A' }] } })).toBe('dictation');
        expect(recordingKind(null)).toBe('dictation');
    });

    it('turns the times of the report into links to the moment', () => {
        expect(secondsOf('12:34')).toBe(754);
        expect(secondsOf('01:02:03')).toBe(3723);
        expect(linkTimes('Budget validé. [12:34] Voir [01:02:03].'))
            .toBe('Budget validé. [12:34](#t=754) Voir [01:02:03](#t=3723).');
        expect(linkTimes('Déjà [12:34](#t=754), pas [A] ni [123:45].')).toBe('Déjà [12:34](#t=754), pas [A] ni [123:45].');
    });

    it('finds the task of an action, and the tasks left without one', () => {
        const tasks = [{ action: 'k1', readable: true }, { action: 'gone', readable: true }, { action: 'hid', readable: false }];
        expect(taskForAction(tasks, { key: 'k1' })).toBe(tasks[0]);
        expect(taskForAction(tasks, { key: 'k2' })).toBeNull();
        expect(otherTasks(tasks, [{ key: 'k1' }])).toEqual([tasks[1]]);
    });

    it('shows a task\'s origin apart from its text, and keeps it on saving', () => {
        const description = '[Issue de la réunion « Budget » · 00:45](/app/transcriber/abc)\n\nRelire avant vendredi';
        const origin = taskOrigin(description);

        expect(origin.link).toEqual({ label: 'Issue de la réunion « Budget » · 00:45', href: '/app/transcriber/abc' });
        expect(origin.text).toBe('Relire avant vendredi');
        expect(withTaskOrigin(origin.link, origin.text)).toBe(description);
        expect(withTaskOrigin(origin.link, '')).toBe('[Issue de la réunion « Budget » · 00:45](/app/transcriber/abc)');

        expect(taskOrigin('Un texte [avec](lien)')).toEqual({ link: null, text: 'Un texte [avec](lien)' });
        expect(taskOrigin(null)).toEqual({ link: null, text: '' });
    });

    it('keeps the notes apart from the closing actions', () => {
        const report = '## Budget\n\n- Validé [00:25]\n\n## Actions\n\n### Koffi\n- Envoyer le devis [00:32]';
        expect(reportNotes(report, 'Actions')).toBe('## Budget\n\n- Validé [00:25]');
        expect(reportNotes(report, null)).toBe(report);
        expect(reportNotes('## Actions', 'Actions')).toBe('## Actions');
    });

    it('groups the actions by person, those left to no one last', () => {
        const groups = actionGroups([
            { key: '1', who: null, voice: null },
            { key: '2', who: 'Speaker B', voice: 'B' },
            { key: '3', who: 'Ismaël', voice: null },
            { key: '4', who: 'Speaker B', voice: 'B' },
        ], () => 'Koffi', 'Non attribué');

        expect(groups.map((group) => group.label)).toEqual(['Koffi', 'Ismaël', 'Non attribué']);
        expect(groups[0].items.map((action) => action.key)).toEqual(['2', '4']);
    });

    it('opens a meeting on its report and leaves a tab that no longer applies', () => {
        expect(openTab(null, { report: true })).toBe('report');
        expect(openTab(null, { report: false })).toBe('transcript');
        expect(openTab('transcript', { report: true })).toBe('transcript');
        expect(openTab('notes', { report: true, notes: false })).toBe('report');
        expect(openTab('report', { report: false })).toBe('transcript');
    });
});
