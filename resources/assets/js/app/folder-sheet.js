'use strict';

/** A day kept as 2026-11-30, read day first: 30/11/2026. */
export const dayText = (day) => (/^\d{4}-\d{2}-\d{2}$/.test(day || '') ? day.split('-').reverse().join('/') : (day || ''));

/** The calendar of Portia gives a day as seconds at midnight UTC: the day it is, and back. */
export const dayOfStamp = (stamp) => (stamp ? new Date(Number(stamp) * 1000).toISOString().slice(0, 10) : '');
export const stampOfDay = (day) => (/^\d{4}-\d{2}-\d{2}$/.test(day || '') ? Date.parse(`${day}T00:00:00Z`) / 1000 : null);

/**
 * The board of the folders as a table (11/11): one line per folder, with its stage, what is under way, the
 * answers of its form and the date it reached each stage. Each cell carries the words shown and what it
 * sorts by. The same lines make the sheet a spreadsheet opens, in place of a tracking file kept by hand.
 *
 * @param {{stages: string[], folders: Object<string, object>}} board
 * @param {Object<string, {name: string}>} named the folders shown, by id
 * @param {{head: string[], yes: string, no: string, day: (at: number) => string}} words
 */
export function boardTable(board, named, words) {
    const rows = Object.entries(board.folders || {}).filter(([id]) => named[id]).map(([id, where]) => ({ ...where, id, name: named[id].name }));
    const questions = [...new Set(rows.flatMap((row) => (row.answers || []).map((answer) => answer.label)))];
    const stages = board.stages || [];
    const plain = (text) => ({ text: text || '', sort: (text || '').toLowerCase() });
    const dated = (at) => (at ? { text: words.day(at), sort: at } : { text: '', sort: '' });
    const said = (answer) => {
        if (!answer) return plain('');
        if (answer.type === 'yesno') return plain({ yes: words.yes, no: words.no }[answer.value] || '');
        if (answer.type === 'date') return { text: dayText(answer.value), sort: answer.value || '' };
        return plain(answer.value);
    };
    return {
        columns: [...words.head, ...questions, ...stages],
        rows: rows.map((row) => ({
            id: row.id,
            href: `/app/work-folders/${row.id}`,
            cells: [
                plain(row.name),
                // The stages sort in the order of the process, not of the alphabet.
                { text: row.stage || '', sort: row.stage ? stages.indexOf(row.stage) : '' },
                dated(row.at), plain(row.run?.name), plain(row.run?.current),
                plain((row.people || []).map((person) => person.name).join(', ')),
                ...questions.map((label) => said((row.answers || []).find((answer) => answer.label === label))),
                ...stages.map((stage) => dated((row.history || []).find((one) => one.stage === stage)?.at)),
            ],
        })),
    };
}

/** The lines sorted by a column, the empty cells last whichever way. */
export function sortRows(rows, index, down = false) {
    if (index < 0) return rows;
    const empty = (cell) => cell.sort === '' || cell.sort === null || cell.sort === undefined;
    return [...rows].sort((left, right) => {
        const [one, other] = [left.cells[index], right.cells[index]];
        if (empty(one) || empty(other)) return empty(one) - empty(other);
        const order = typeof one.sort === 'number' && typeof other.sort === 'number'
            ? one.sort - other.sort
            : String(one.sort).localeCompare(String(other.sort));
        return down ? -order : order;
    });
}

/** The head line, then one line per folder: what the sheet holds. */
export function boardSheet(board, named, words) {
    const table = boardTable(board, named, words);
    return [table.columns, ...table.rows.map((row) => row.cells.map((cell) => cell.text))];
}

/** The sheet as text a spreadsheet opens: semicolons, quoted cells, and a mark so accents read right. */
export function sheetText(lines) {
    const cell = (value) => `"${String(value ?? '').replace(/"/g, '""')}"`;
    return '\uFEFF' + lines.map((line) => line.map(cell).join(';')).join('\r\n');
}
