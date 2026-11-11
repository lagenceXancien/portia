'use strict';

/**
 * The board of the folders as a sheet (11/11): one line per folder, with its stage, what is under way, the
 * answers of its form and the date it reached each stage. It opens in a spreadsheet, in place of a tracking
 * file kept by hand.
 *
 * @param {{stages: string[], folders: Object<string, object>}} board
 * @param {Object<string, {name: string}>} named the folders shown, by id
 * @param {{head: string[], yes: string, no: string, day: (at: number) => string}} words
 * @returns {string[][]} the head line, then one line per folder
 */
export function boardSheet(board, named, words) {
    const rows = Object.entries(board.folders || {}).filter(([id]) => named[id]).map(([id, where]) => ({ ...where, name: named[id].name }));
    const questions = [...new Set(rows.flatMap((row) => (row.answers || []).map((answer) => answer.label)))];
    const stages = board.stages || [];
    const said = (answer) => {
        if (!answer) return '';
        return answer.type === 'yesno' ? ({ yes: words.yes, no: words.no }[answer.value] || '') : answer.value;
    };
    const lines = rows.map((row) => [
        row.name, row.stage || '', row.at ? words.day(row.at) : '', row.run?.name || '', row.run?.current || '',
        (row.people || []).map((person) => person.name).join(', '),
        ...questions.map((label) => said((row.answers || []).find((answer) => answer.label === label))),
        ...stages.map((stage) => {
            const mark = (row.history || []).find((one) => one.stage === stage);
            return mark ? words.day(mark.at) : '';
        }),
    ]);
    return [[...words.head, ...questions, ...stages], ...lines];
}

/** The sheet as text a spreadsheet opens: semicolons, quoted cells, and a mark so accents read right. */
export function sheetText(lines) {
    const cell = (value) => `"${String(value ?? '').replace(/"/g, '""')}"`;
    return '\uFEFF' + lines.map((line) => line.map(cell).join(';')).join('\r\n');
}
