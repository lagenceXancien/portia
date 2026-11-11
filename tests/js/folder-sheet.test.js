import { describe, expect, it } from 'vitest';
import { boardSheet, boardTable, dayOfStamp, dayText, sheetText, sortRows, stampOfDay } from '../../resources/assets/js/app/folder-sheet.js';

describe('the board as a sheet (11/11)', () => {
    const words = { head: ['Folder', 'Stage', 'Since', 'Process', 'Step', 'With'], yes: 'Oui', no: 'Non', day: (at) => `d${at}` };
    const board = {
        stages: ['Brief', 'Devis'],
        folders: {
            a: {
                stage: 'Devis', at: 30, run: { name: 'Prospect', current: 'Chiffrer' }, people: [{ name: 'Awa' }, { name: 'Bob' }],
                answers: [{ label: 'Taille', type: 'choice', value: 'PME' }, { label: 'Appel', type: 'yesno', value: 'no' }],
                history: [{ stage: 'Brief', at: 10 }, { stage: 'Devis', at: 30 }],
            },
            b: { stage: 'Brief', at: 20, answers: [{ label: 'Secteur', type: 'text', value: 'Banque "privée"' }] },
            hidden: { stage: 'Brief', at: 5 },
        },
    };
    const named = { a: { name: 'Orange' }, b: { name: 'MTN' } };

    it('gives one line per folder shown, a column per answer and per stage', () => {
        expect(boardSheet(board, named, words)).toEqual([
            ['Folder', 'Stage', 'Since', 'Process', 'Step', 'With', 'Taille', 'Appel', 'Secteur', 'Brief', 'Devis'],
            ['Orange', 'Devis', 'd30', 'Prospect', 'Chiffrer', 'Awa, Bob', 'PME', 'Non', '', 'd10', 'd30'],
            ['MTN', 'Brief', 'd20', '', '', '', '', '', 'Banque "privée"', '', ''],
        ]);
    });

    it('writes text a spreadsheet opens', () => {
        expect(sheetText([['a', 'b"c'], [1, null]])).toBe('\uFEFF"a";"b""c"\r\n"1";""');
    });
});

describe('the board as a table (11/11)', () => {
    const words = { head: ['Folder', 'Stage', 'Since', 'Process', 'Step', 'With'], yes: 'Oui', no: 'Non', day: (at) => `d${at}` };
    const board = {
        stages: ['Brief', 'Devis'],
        folders: {
            a: { stage: 'Devis', at: 30, answers: [{ label: 'Livraison', type: 'date', value: '2026-12-05' }], history: [{ stage: 'Brief', at: 10 }] },
            b: { stage: 'Brief', at: 20, answers: [{ label: 'Livraison', type: 'date', value: '2026-11-30' }] },
            c: { stage: 'Brief', at: 25 },
        },
    };
    const named = { a: { name: 'Orange' }, b: { name: 'mtn' }, c: { name: 'Bolt' } };
    const table = boardTable(board, named, words);
    const names = (rows) => rows.map((row) => row.cells[0].text);

    it('shows a date day first and links each line to its folder', () => {
        expect(table.columns).toEqual(['Folder', 'Stage', 'Since', 'Process', 'Step', 'With', 'Livraison', 'Brief', 'Devis']);
        expect(table.rows[0].href).toBe('/app/work-folders/a');
        expect(table.rows[0].cells[6]).toEqual({ text: '05/12/2026', sort: '2026-12-05' });
        expect(table.rows[0].cells[7]).toEqual({ text: 'd10', sort: 10 });
    });

    it('sorts by a column, the empty cells last whichever way', () => {
        expect(names(sortRows(table.rows, -1))).toEqual(['Orange', 'mtn', 'Bolt']);
        expect(names(sortRows(table.rows, 0))).toEqual(['Bolt', 'mtn', 'Orange']);
        expect(names(sortRows(table.rows, 6))).toEqual(['mtn', 'Orange', 'Bolt']);
        expect(names(sortRows(table.rows, 6, true))).toEqual(['Orange', 'mtn', 'Bolt']);
        // The stages in the order of the process: Brief before Devis.
        expect(names(sortRows(table.rows, 1))).toEqual(['mtn', 'Bolt', 'Orange']);
    });

    it('turns the calendar\'s stamp into a day, and back', () => {
        const midnight = Date.UTC(2026, 10, 30) / 1000;
        expect(dayOfStamp(midnight)).toBe('2026-11-30');
        expect(stampOfDay('2026-11-30')).toBe(midnight);
        expect(dayOfStamp(null)).toBe('');
        expect(stampOfDay('')).toBeNull();
        expect(dayText('2026-11-30')).toBe('30/11/2026');
        expect(dayText('bientôt')).toBe('bientôt');
    });
});
