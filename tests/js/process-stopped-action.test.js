// @vitest-environment jsdom
import { beforeEach, describe, expect, it, vi } from 'vitest';

const mocks = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), error: vi.fn() }));
vi.mock('../../resources/assets/js/app/api', () => ({ default: { get: mocks.get, post: mocks.post } }));
vi.mock('../../resources/assets/js/base/toast', () => ({ toast: { success: vi.fn(), error: mocks.error } }));
vi.mock('../../resources/assets/js/base/confirm', () => ({ confirmWindow: vi.fn() }));
vi.mock('../../resources/assets/js/base/translate', () => ({
    __: (text, vars) => Object.entries(vars || {}).reduce((out, [key, value]) => out.replaceAll(key, String(value)), text), p__: (_context, text) => text,
}));

import { folderProcesses } from '../../resources/assets/js/app/process-runs.js';

const run = { id: 'r1' };
const item = { node: { id: 'write', label: 'Préparer un brouillon', type: 'action' }, step: {
    status: 'blocked', reason: 'action_failed', reason_detail: 'L’étape « Lire » n’a pas donné « Référence ».',
    stop: { name: 'Référence', from: 'read', step: 'Lire', redo: ['Lire', 'Préparer un brouillon'] },
} };

// Plan « 4 correctifs », lots A1 and A2 (28/12): a stopped action says what it misses, and is taken up again from there.
describe('an action stopped for a value', () => {
    let panel;
    beforeEach(() => {
        vi.clearAllMocks();
        mocks.get.mockResolvedValue({ data: { data: [] } });
        mocks.post.mockResolvedValue({ data: {} });
        panel = folderProcesses('f1');
        Object.assign(panel, { load: vi.fn(), notifyRunUpdated: vi.fn() });
    });

    it('says why in the words of the server, not that « the process stopped here »', () => {
        expect(panel.reason('action_failed', item.step)).toBe(item.step.reason_detail);
        expect(panel.reason('no_choice')).toBe('The task was closed without picking an answer.');
        expect(panel.reason('unheard_of')).toBe('The process stopped here.');
    });

    it('sends the value written, once, and forgets it only when it was taken', async () => {
        await panel.giveValue(run, item);
        expect(mocks.post).not.toHaveBeenCalled();

        panel.reasons.r1write = '  FAC-42 ';
        mocks.post.mockRejectedValueOnce({ response: { data: { message: 'Non' } } });
        await panel.giveValue(run, item);
        expect([panel.reasons.r1write, mocks.error.mock.calls[0][0]]).toEqual(['  FAC-42 ', 'Non']);

        await panel.giveValue(run, item);
        expect(mocks.post).toHaveBeenLastCalledWith('/processes/runs/r1/give', { node: 'write', value: 'FAC-42' }, { errorHandler: false });
        expect(panel.reasons.r1write || '').toBe('');
    });

    it('goes back to the step the value comes from', async () => {
        panel.resuming = 'r1write';
        await panel.resumeFrom(run, item);

        expect(mocks.post).toHaveBeenLastCalledWith('/processes/runs/r1/resume_from', { node: 'write' }, { errorHandler: false });
        expect(panel.resuming).toBe('');
    });

    it('names the applications an Agent worked without', () => {
        expect(panel.stateLabel({ ...item, step: { status: 'active', left_out: ['Outlook'] } })).toContain('Works without Outlook, not connected');
        expect(panel.stateLabel({ ...item, step: { status: 'active' } })).not.toContain('Works without');
    });
});
