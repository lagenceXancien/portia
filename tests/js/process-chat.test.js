import { describe, expect, it } from 'vitest';
import { answerText, chatQuote, freshIds } from '../../resources/assets/js/app/process-chat.js';

describe('the side chat of the Processes page (12/11)', () => {
    it('hands the assistant the names of the workspace, then the process as it stands', () => {
        const quote = chatQuote('[Processus : Devis]\n[Tâche : Chiffrer]', { positions: [{ name: 'Direction' }], people: [{ name: 'Awa Koné' }], teams: ['Studio'] }, [{ id: 'a', name: 'Lecteur de brief' }]);

        expect(quote).toContain('Positions: Direction');
        expect(quote).toContain('People: Awa Koné');
        expect(quote).toContain('Teams: Studio');
        expect(quote).toContain('AI Agents that may work alone: Lecteur de brief');
        expect(quote.endsWith('[Processus : Devis]\n[Tâche : Chiffrer]')).toBe(true);
        expect(chatQuote('', {}, [])).toContain('AI Agents that may work alone: —');
        // Lot 4: the address to make an Agent is given only to who may.
        expect(chatQuote('', {}, [])).toContain('The person may not make an Agent themself.');
        expect(chatQuote('', { canMakeAgents: true }, [])).toContain('Address: /app/workspace?agent=new&alone=1');
        expect(chatQuote('  ', {}, [])).toContain('The process is empty');
    });

    it('reads the process an answer carries, fenced or not, and nothing from an answer that only talks', () => {
        expect(answerText('J’ai ajouté une validation.\n\n```processus\n[Processus : Devis]\n[Validation : Valider ; qui : @Direction]\n```\nDites-moi.')).toBe('[Processus : Devis]\n[Validation : Valider ; qui : @Direction]');
        // The fences lost on the way: from the head tag to the last bracket.
        expect(answerText('Voici.\n[Processus : Devis]\n[Fin #fin]\nBonne suite.')).toBe('[Processus : Devis]\n[Fin #fin]');
        // A block of something else, then the process: the last block holding tags wins.
        expect(answerText('```\nnote\n```\n```processus\n[Process : A]\n```')).toBe('[Process : A]');
        expect(answerText('Un processus décrit qui fait quoi.')).toBe('');
        expect(answerText(null)).toBe('');
    });

    it('rings the blocks an answer changed or added, whatever their new ids', () => {
        const before = [
            { id: 'start', type: 'start', label: '', config: {} },
            { id: 's0', type: 'task', label: 'Chiffrer', config: { who: 'p1' } },
            { id: 's1', type: 'task', label: 'Envoyer', config: {} },
        ];
        const after = [
            { id: 'start', type: 'start', label: '', config: {} },
            { id: 's0', type: 'task', label: 'Chiffrer', config: { who: 'p1' } },
            { id: 's1', type: 'approval', label: 'Valider', config: {} },
            { id: 's2', type: 'task', label: 'Envoyer', config: { due_days: 2 } },
            { id: 'end', type: 'end', label: '', config: {} },
        ];

        expect(freshIds(before, after)).toEqual(['s1', 's2']);
        expect(freshIds(after, after)).toEqual([]);
    });
});
