import { describe, expect, it } from 'vitest';
import { boardColumns, statusJourney, statusMoves, statusOf, statusSections } from '../../resources/assets/js/app/folder-statuses.js';

const statuses = [
    { id: 'a', name: 'Nouveau prospect', color: 'gray', group: 'open', aliases: ['Lead'] },
    { id: 'b', name: 'Brief', color: 'blue', group: 'open', aliases: [] },
    { id: 'c', name: 'Devis', color: 'yellow', group: 'open', aliases: [] },
    { id: 'w', name: 'Gagné', color: 'green', group: 'won', aliases: [] },
    { id: 'l', name: 'Perdu', color: 'red', group: 'lost', aliases: [] },
];

describe('folder statuses', () => {
    it('reads a status by its name, an old name, or as an unknown open one', () => {
        expect(statusOf(statuses, 'brief').id).toBe('b');
        expect(statusOf(statuses, 'lead').id).toBe('a');
        expect(statusOf(statuses, 'Relance')).toMatchObject({ name: 'Relance', color: 'gray', group: 'open' });
        expect(statusOf(statuses, '')).toBeNull();
    });

    it('lines the board up in the list order, a stray stage after the open ones, the finished apart', () => {
        const folders = [{ id: '1', stage: 'Brief' }, { id: '2', stage: 'Relance' }, { id: '3', stage: 'Perdu' }];
        const board = boardColumns(statuses, ['Nouveau prospect', 'Brief', 'Devis', 'Gagné', 'Perdu', 'Relance'], folders);
        expect(board.open.map((column) => column.stage)).toEqual(['Nouveau prospect', 'Brief', 'Devis', 'Relance']);
        expect(board.done.map((column) => column.stage)).toEqual(['Gagné', 'Perdu']);
        expect(board.open[1].folders.map((folder) => folder.id)).toEqual(['1']);
        expect(board.done[1].folders.map((folder) => folder.id)).toEqual(['3']);
    });

    it('splits the menu in two sections, narrowed to what is typed', () => {
        expect(statusSections(statuses, 'de')).toEqual({ open: [statuses[2]], done: [] });
        expect(statusSections(statuses).done.map((status) => status.id)).toEqual(['w', 'l']);
    });

    it('sends the clients of a removed status along a chain of removals, to none past the list', () => {
        expect(statusMoves({ a: 'b', b: 'c', x: null, y: 'z', z: 'y' }, ['c', 'w'])).toEqual({ a: 'c', b: 'c', x: null, y: null, z: null });
    });

    it('tells the way of a client: past, current, then the open ones ahead', () => {
        const way = statusJourney(statuses, [{ stage: 'Lead', at: 1 }, { stage: 'Brief', at: 2 }], 'Brief');
        expect(way.map((step) => [step.status.id, step.state])).toEqual([['a', 'past'], ['b', 'current'], ['c', 'next']]);
        expect(statusJourney(statuses, [{ stage: 'Brief', at: 2 }, { stage: 'Perdu', at: 3 }], 'Perdu').map((step) => step.state)).toEqual(['past', 'current']);
    });
});
