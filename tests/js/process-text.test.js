import { describe, it, expect, vi } from 'vitest';

vi.mock('../../resources/assets/js/base/translate', () => {
    const fill = (text, values = {}) => Object.entries(values).reduce((out, [key, value]) => out.replace(key, value), text);
    return { __: fill, p__: (context, text, values) => fill(text, values) };
});

import { startsText } from '../../resources/assets/js/app/process-blocks.js';
import { toText } from '../../resources/assets/js/app/process-text.jsx';

// 05/11, lot 1: a drawing written back as tags, read again by the server the same way.
describe('process text', () => {
    const choices = { positions: [{ id: 'pos-bum', name: 'BUM' }], people: [] };
    const agents = [{ id: 'agent-1', name: 'Lecteur' }];

    it('writes the way a block takes when it fails (verrou 6, 08/12)', () => {
        const text = toText({
            name: 'Secours',
            nodes: [
                { id: 'start', type: 'start', label: '', config: {} },
                { id: 'a', type: 'agent', label: 'Rédiger', config: { agent_id: 'agent-1', prompt: 'Écris.' } },
                { id: 'm', type: 'task', label: 'Rédiger à la main', config: { who: { type: 'launcher' } } },
                { id: 'e', type: 'end', label: '', config: {} },
            ],
            edges: [
                { from: 'start', to: 'a', port: 'next' }, { from: 'a', to: 'e', port: 'next' },
                { from: 'a', to: 'm', port: 'failed' }, { from: 'm', to: 'e', port: 'next' },
            ],
        }, choices, agents);

        expect(text.split('\n')).toContain('[Agent : Rédiger ; agent : @Lecteur ; instruction : « Écris. » ; → #end ; if it fails → #rediger-a]');
    });

    it('writes an action with its application, fields, approval and what it hands on, and the folder a run opens (08/12)', () => {
        const text = toText({
            name: 'Prospect',
            nodes: [
                { id: 'start', type: 'start', label: '', config: {} },
                { id: 'f', type: 'folder', label: '{Nom}', config: { name: '{Nom}', subfolders: ['Brief', 'Devis'], team: '' } },
                { id: 'o', type: 'action', label: 'Brouillon', config: {
                    tool: { app: 'Outlook', action: 'OUTLOOK_CREATE_DRAFT' },
                    arguments: { to_recipients: '{E-mail}', subject: 'Votre « devis »', body: '' },
                    approve: true, gives: [{ label: 'Id', path: 'id' }],
                } },
                { id: 'e', type: 'end', label: '', config: {} },
            ],
            edges: [{ from: 'start', to: 'f', port: 'next' }, { from: 'f', to: 'o', port: 'next' }, { from: 'o', to: 'e', port: 'next' }],
        }, choices, agents);

        const lines = text.split('\n');
        expect(lines).toContain('[Folder : {Nom} ; folder name : {Nom} ; subfolders : Brief, Devis]');
        expect(lines).toContain('[Action : Brouillon ; tool : Outlook / OUTLOOK_CREATE_DRAFT ; with : to_recipients = « {E-mail} » | subject = « Votre "devis" » ; approval : yes ; gives : Id = id]');
    });

    it('writes each block as a tag, with marks only where an arrow jumps', () => {
        const text = toText({
            name: 'Prospect',
            nodes: [
                { id: 'start', type: 'start', label: '', config: {} },
                { id: 'a', type: 'agent', label: 'Lire le brief', config: { agent_id: 'agent-1', prompt: 'Liste « ce qui » manque' } },
                { id: 'v', type: 'approval', label: 'La Big Idea', config: { who: { type: 'position', id: 'pos-bum' }, due_days: 2 } },
                { id: 'w', type: 'wait', label: '', config: { days: 1, hours: 2 } },
                { id: 'c', type: 'todo', label: 'Quelle BU ?', config: { title: 'Choix', tag: '[Choix : Quelle BU ? ; si « Stop » → #stop ; si « Go » → #go]' } },
                { id: 'g', type: 'task', label: 'Suite', config: { who: { type: 'launcher' } } },
                { id: 'e', type: 'end', label: '', config: {} },
            ],
            edges: [
                { from: 'start', to: 'a', port: 'next' },
                { from: 'a', to: 'v', port: 'next' },
                { from: 'v', to: 'w', port: 'yes' },
                { from: 'v', to: 'a', port: 'no' },
                { from: 'w', to: 'c', port: 'next' },
                { from: 'c', to: 'e', port: 'next', label: 'Stop' },
                { from: 'c', to: 'g', port: 'next', label: 'Go' },
                { from: 'g', to: 'e', port: 'next' },
            ],
        }, choices, agents);

        const lines = text.split('\n');
        expect(lines[0]).toBe('[Process : Prospect]');
        expect(lines).toContain('[Agent #lire-le : Lire le brief ; agent : @Lecteur ; instruction : « Liste "ce qui" manque »]');
        expect(lines).toContain('[Approval : La Big Idea ; who : @BUM ; due : 2 days ; if yes → #wait ; if no → #lire-le]');
        expect(lines).toContain('[Wait #wait ; for : 26 hours]');
        expect(lines).toContain('[Choix : Quelle BU ? ; si « Stop » → #stop ; si « Go » → #go]');
        expect(lines).toContain('[Task #go : Suite ; who : @launcher]');
        expect(lines[lines.length - 1]).toBe('[End #stop]');
    });

    it('writes what an Agent hands on, like the questions of the head (verrou 2)', () => {
        const text = toText({
            name: 'Qualification',
            nodes: [
                { id: 'start', type: 'start', label: 'Départ' },
                { id: 'q', type: 'agent', label: 'Qualifier', config: { agent_id: 'agent-1', prompt: 'Qualifie', gives: [
                    { label: 'Statut', type: 'choice', options: ['Gagné', 'Perdu'] }, { label: 'Relancer', type: 'yesno' }, { label: 'Montant', type: 'text' },
                ] } },
                { id: 'end', type: 'end', label: 'Fin' },
            ],
            edges: [{ from: 'start', to: 'q', port: 'next' }, { from: 'q', to: 'end', port: 'next' }],
        }, choices, agents);

        expect(text).toContain('gives : Statut (Gagné / Perdu), Relancer yes/no, Montant]');
    });

    it('writes a designation with whom it picks among and the role it gives (lot 2)', () => {
        const text = toText({
            name: 'Reco',
            nodes: [
                { id: 'start', type: 'start', label: '', config: {} },
                { id: 'd', type: 'designate', label: 'Qui mène la reco ?', config: { who: { type: 'position', id: 'pos-bum' }, among: [{ type: 'position', id: 'pos-bum' }, { type: 'launcher' }], becomes: 'responsable reco' } },
                { id: 't', type: 'task', label: 'Envoyer le brief', config: { who: { type: 'role', id: 'responsable reco' } } },
                { id: 'e', type: 'end', label: '', config: {} },
            ],
            edges: [
                { from: 'start', to: 'd', port: 'next' },
                { from: 'd', to: 't', port: 'next' },
                { from: 't', to: 'e', port: 'next' },
            ],
        }, choices, agents);

        expect(text).toContain('[Designate : Qui mène la reco ? ; who : @BUM ; among : @BUM, @launcher ; becomes : @responsable reco]');
        expect(text).toContain('[Task : Envoyer le brief ; who : @responsable reco]');
    });

    it('writes an approval by several people with its type (lot 2)', () => {
        const text = toText({
            name: 'Visuels',
            nodes: [
                { id: 'start', type: 'start', label: '', config: {} },
                { id: 'v', type: 'approval', label: 'Les visuels', config: { who: { type: 'position', id: 'pos-bum' }, mode: 'chain', others: [{ type: 'launcher' }] } },
                { id: 'e', type: 'end', label: '', config: {} },
            ],
            edges: [
                { from: 'start', to: 'v', port: 'next' },
                { from: 'v', to: 'e', port: 'yes' },
            ],
        }, choices, agents);

        expect(text).toContain('[Approval : Les visuels ; type : in turn ; who : @BUM, @launcher');
    });

    it('writes « the first to come » with the blocks it starts inside it, each with its arrow (lot 2)', () => {
        const text = toText({
            name: 'Promesse',
            nodes: [
                { id: 'start', type: 'start', label: '', config: {} },
                { id: 'r', type: 'race', label: 'Promesse ou relance', config: {} },
                { id: 'doc', type: 'wait', label: '', config: { event: 'folder.document_added' } },
                { id: 'week', type: 'wait', label: '', config: { days: 7, hours: 0 } },
                { id: 'chase', type: 'task', label: 'Relancer', config: { who: { type: 'launcher' } } },
                { id: 'go', type: 'task', label: 'Préparer l’arrivée', config: { who: { type: 'launcher' } } },
                { id: 'e', type: 'end', label: '', config: {} },
            ],
            edges: [
                { from: 'start', to: 'r', port: 'next' },
                { from: 'r', to: 'doc', port: 'next' },
                { from: 'r', to: 'week', port: 'next' },
                { from: 'doc', to: 'go', port: 'next' },
                { from: 'week', to: 'chase', port: 'next' },
                { from: 'chase', to: 'go', port: 'next' },
                { from: 'go', to: 'e', port: 'next' },
            ],
        }, choices, agents);

        const lines = text.split('\n');
        const at = lines.indexOf('[The first to come : Promesse ou relance');
        expect(at).toBeGreaterThan(0);
        expect(lines[at + 1]).toMatch(/^ {2}\[Wait ; for : a document added ; → #/);
        expect(lines[at + 2]).toMatch(/^ {2}\[Wait ; for : 7 days ; → #relancer\]$/);
        expect(lines[at + 3]).toBe(']');
        expect(text).toContain('[Task #relancer : Relancer');
    });

    it('writes « at the same time » with its blocks inside it, then the block that waits for them (lot 3)', () => {
        const text = toText({
            name: 'Recommandation',
            nodes: [
                { id: 'start', type: 'start', label: '', config: {} },
                { id: 'both', type: 'together', label: 'Production', config: {} },
                { id: 'media', type: 'task', label: 'Plan média', config: { who: { type: 'launcher' } } },
                { id: 'visuals', type: 'task', label: 'Visuels', config: { who: { type: 'launcher' } } },
                { id: 'check', type: 'task', label: 'Relire', config: { who: { type: 'launcher' } } },
                { id: 'e', type: 'end', label: '', config: {} },
            ],
            edges: [
                { from: 'start', to: 'both', port: 'next' },
                { from: 'both', to: 'check', port: 'after' },
                { from: 'both', to: 'media', port: 'next' },
                { from: 'both', to: 'visuals', port: 'next' },
                { from: 'check', to: 'e', port: 'next' },
            ],
        }, choices, agents);

        const lines = text.split('\n');
        const at = lines.indexOf('[At the same time : wait for all ; Production');
        expect(at).toBeGreaterThan(0);
        expect(lines.slice(at + 1, at + 4)).toEqual([
            '  [Task : Plan média ; who : @launcher]', '  [Task : Visuels ; who : @launcher]', ']',
        ]);
        expect(lines[at + 4]).toBe('[Task : Relire ; who : @launcher]');
    });

    it('writes a reminder, who is told when late, the people forbidden, and several people told (lot 2)', () => {
        const text = toText({
            name: 'Poste',
            nodes: [
                { id: 'start', type: 'start', label: '', config: {} },
                { id: 'v', type: 'approval', label: 'Ouvrir le poste', config: { who: { type: 'position', id: 'pos-bum' }, due_days: 2, remind_days: 3, late_who: { type: 'launcher' }, forbidden: [{ type: 'launcher' }] } },
                { id: 'w', type: 'wait', label: '', config: { event: 'folder.document_added', remind_days: 1, remind_who: { type: 'position', id: 'pos-bum' } } },
                { id: 'n', type: 'notify', label: 'Ouvert', config: { who: { type: 'launcher' }, others: [{ type: 'position', id: 'pos-bum' }], message: 'Le poste est ouvert.' } },
                { id: 'e', type: 'end', label: '', config: {} },
            ],
            edges: [
                { from: 'start', to: 'v', port: 'next' },
                { from: 'v', to: 'w', port: 'yes' },
                { from: 'w', to: 'n', port: 'next' },
                { from: 'n', to: 'e', port: 'next' },
            ],
        }, choices, agents);

        expect(text).toContain('[Approval : Ouvrir le poste ; who : @BUM ; due : 2 days ; reminder : every 3 days ; if late : → @launcher ; forbidden : @launcher');
        expect(text).toContain('[Wait #wait ; reminder : every 1 day → @BUM ; for : a document added]');
        expect(text).toContain('[Notify : Ouvert ; who : @launcher, @BUM ; message : « Le poste est ouvert. »]');
    });

    it('writes a choice with one « if » per answer (lot 2)', () => {
        const text = toText({
            name: 'BU',
            nodes: [
                { id: 'start', type: 'start', label: '', config: {} },
                { id: 'c', type: 'choice', label: 'Quelle BU ?', config: { who: { type: 'position', id: 'pos-bum' }, options: ['Corporate', 'Pas de suite'] } },
                { id: 'b', type: 'task', label: 'Lire le brief', config: { who: { type: 'launcher' } } },
                { id: 'e', type: 'end', label: '', config: {} },
            ],
            edges: [
                { from: 'start', to: 'c', port: 'next' },
                { from: 'c', to: 'b', port: 'option-0' },
                { from: 'c', to: 'e', port: 'option-1' },
                { from: 'b', to: 'e', port: 'next' },
            ],
        }, choices, agents);

        expect(text).toContain('[Choice : Quelle BU ? ; who : @BUM ; if « Corporate » → #lire-le ; if « Pas de suite » → #');
        expect(text).toContain('[Task #lire-le : Lire le brief');
    });

    it('writes the head: who launches and the process that follows (07/11)', () => {
        const text = toText({
            name: 'Prospect', launched_by: [{ type: 'position', id: 'pos-bum' }], then: 'p-quote',
            nodes: [{ id: 'start', type: 'start', label: '', config: {} }, { id: 'e', type: 'end', label: '', config: {} }],
            edges: [{ from: 'start', to: 'e', port: 'next' }],
        }, { ...choices, processes: [{ id: 'p-quote', name: 'Devis' }] }, agents);
        expect(text.split('\n')[0]).toBe('[Process : Prospect ; launched by : @BUM ; next process : « Devis »]');
    });

    it('writes the form at launch in the head (07/11)', () => {
        const text = toText({
            name: 'Prospect', ask: [{ label: 'nom du prospect', type: 'text' }, { label: 'digital', type: 'yesno' }, { label: ' ', type: 'text' }],
            nodes: [{ id: 'start', type: 'start', label: '', config: {} }, { id: 'e', type: 'end', label: '', config: {} }],
            edges: [{ from: 'start', to: 'e', port: 'next' }],
        }, choices, agents);
        expect(text.split('\n')[0]).toBe('[Process : Prospect ; ask at launch : nom du prospect, digital yes/no]');
    });

    it('writes « If » with its condition and both arrows (07/11)', () => {
        const text = toText({
            name: 'Prospect', ask: [{ label: 'digital', type: 'yesno' }],
            nodes: [
                { id: 'start', type: 'start', label: '', config: {} },
                { id: 'if', type: 'if', label: '{digital} = yes', config: { question: 'digital', op: '=', value: 'yes' } },
                { id: 'plan', type: 'task', label: 'Media plan', config: { who: { type: 'launcher' } } },
                { id: 'e', type: 'end', label: '', config: {} },
            ],
            edges: [
                { from: 'start', to: 'if', port: 'next' }, { from: 'if', to: 'plan', port: 'yes' },
                { from: 'if', to: 'e', port: 'no' }, { from: 'plan', to: 'e', port: 'next' },
            ],
        }, choices, agents);
        expect(text).toMatch(/\[If : \{digital\} = yes ; if yes → #(\S+) ; if no → #(\S+)\]/);
    });

    it('writes what starts the process alone in the head (07/11)', () => {
        const text = toText({
            name: 'Prospect', starts: { event: 'folder.created', folder_type: 'top' },
            nodes: [{ id: 'start', type: 'start', label: '', config: {} }, { id: 'e', type: 'end', label: '', config: {} }],
            edges: [{ from: 'start', to: 'e', port: 'next' }],
        }, choices, agents);
        expect(text.split('\n')[0]).toBe('[Process : Prospect ; starts : when a project is created]');
    });

    it('writes the hour of a process on a date, 8 a.m. for one saved before it could be chosen (30/12)', () => {
        const starts = { event: 'schedule', at: '2026-12-01', every: 'week', on: 'RH / Paie' };
        expect(startsText({ ...starts, time: '14:30' })).toBe('Every week from 01/12/2026 at 14:30, on RH / Paie');
        expect(startsText(starts)).toBe('Every week from 01/12/2026 at 08:00, on RH / Paie');
    });

    it('writes the blocks of a phase inside it (07/11)', () => {
        const who = { type: 'launcher' };
        const text = toText({
            name: 'Prospect',
            nodes: [
                { id: 'start', type: 'start', label: '', config: {} },
                { id: 'q', type: 'task', label: 'Qualify', config: { who } },
                { id: 'r', type: 'task', label: 'Write', config: { who, phase: 'Reco' } },
                { id: 'a', type: 'approval', label: 'Check', config: { who, phase: 'Reco' } },
                { id: 'e', type: 'end', label: '', config: {} },
            ],
            edges: [
                { from: 'start', to: 'q', port: 'next' }, { from: 'q', to: 'r', port: 'next' }, { from: 'r', to: 'a', port: 'next' },
                { from: 'a', to: 'e', port: 'yes' }, { from: 'a', to: 'r', port: 'no' },
            ],
        }, choices, agents);
        const lines = text.split('\n');
        const open = lines.indexOf('[Phase : Reco');
        expect(open).toBeGreaterThan(0);
        expect(lines[open + 1]).toMatch(/^ {2}\[Task #\S+ : Write/);
        expect(lines[open + 2]).toMatch(/^ {2}\[Approval : Check/);
        expect(lines[open + 3]).toBe(']');
        expect(lines[open + 4]).toMatch(/^\[End/);
    });

    it('writes the blocks « For each » repeats inside it, one after the other (08/11)', () => {
        const who = { type: 'launcher' };
        const text = toText({
            name: 'Interviews', ask: [{ label: 'candidates', type: 'text' }],
            nodes: [
                { id: 'start', type: 'start', label: '', config: {} },
                { id: 'x', type: 'each', label: '{candidates}', config: { list: 'candidates', mode: 'one_by_one' } },
                { id: 'c', type: 'task', label: 'Call {candidates}', config: { who } },
                { id: 'n', type: 'task', label: 'Note {candidates}', config: { who } },
                { id: 'e', type: 'end', label: '', config: {} },
            ],
            edges: [
                { from: 'start', to: 'x', port: 'next' }, { from: 'x', to: 'c', port: 'next' }, { from: 'c', to: 'n', port: 'next' },
                { from: 'x', to: 'e', port: 'after' },
            ],
        }, choices, agents);
        const lines = text.split('\n');
        const open = lines.indexOf('[For each : {candidates} ; one after the other');
        expect(open).toBeGreaterThan(0);
        expect(lines[open + 1]).toBe('  [Task : Call {candidates} ; who : @launcher]');
        expect(lines[open + 2]).toBe('  [Task : Note {candidates} ; who : @launcher]');
        expect(lines[open + 3]).toBe(']');
        expect(lines[open + 4]).toMatch(/^\[End/);
    });
});
