import { describe, expect, it } from 'vitest';
import { laterSheet } from '../../resources/assets/js/app/chat-sheets.js';

const sheet = (id, name, job) => ({ call_id: id, name: 'agent_sheet', result: JSON.stringify({ status: 'prepared', sheet: { name, job } }) });

describe('an old sheet leads to its last version (audit 22/12)', () => {
    it('finds the same sheet written later, never another one', () => {
        const parts = [sheet('1', 'Relance', 'v1'), sheet('2', 'Devis', 'x'), sheet('3', 'relance ', 'v2')];
        const messages = parts.map(part => ({ parts: [part] }));
        expect(laterSheet(messages, parts[0]).job).toBe('v2');
        expect(laterSheet(messages, parts[1])).toBeNull();
        expect(laterSheet(messages, parts[2])).toBeNull();
    });
});
