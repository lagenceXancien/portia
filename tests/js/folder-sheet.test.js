import { describe, expect, it } from 'vitest';
import { boardSheet, sheetText } from '../../resources/assets/js/app/folder-sheet.js';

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
