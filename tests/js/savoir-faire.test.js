// @vitest-environment jsdom
import { describe, expect, it, vi } from 'vitest';

vi.mock('../../resources/assets/js/app/agent-api.js', () => ({ default: { get: vi.fn(), post: vi.fn() } }));
vi.mock('../../resources/assets/js/app/api.js', () => ({ default: { delete: vi.fn() } }));
vi.mock('../../resources/assets/js/base/sidebar.js', () => ({ default: { hasPane: () => true, isOpen: () => false, open: vi.fn(), close: vi.fn() } }));
vi.mock('../../resources/assets/js/base/panel-resize.js', () => ({ resizablePanel: vi.fn() }));
globalThis.crypto ??= { randomUUID: () => 'k' };
import api from '../../resources/assets/js/app/agent-api.js';
import base from '../../resources/assets/js/app/api.js';
import sidebar from '../../resources/assets/js/base/sidebar.js';
import { savoirFaireCard, savoirFaireList, savoirFairePane } from '../../resources/assets/js/app/savoir-faire.js';

describe('savoir-faire made in the chat (lot 7, 15/11)', () => {
    it('shows on the card only a sheet the chat prepared', () => {
        expect(savoirFaireCard({ result: '{"status":"prepared","sheet":{"name":"Relancer"}}' }).sheet).toEqual({ name: 'Relancer' });
        expect(savoirFaireCard({ result: 'How to write a savoir-faire…' }).sheet).toBeNull();
    });

    it('opens the pane once per sheet, makes it with the reach chosen, and does not offer it again', async () => {
        api.get.mockResolvedValue({ data: { savoir_faire: [] } });
        const pane = savoirFairePane();
        await pane.offer({ name: 'Relancer', when: 'Quand…', steps: '1. Lire.\n2. Écrire.', shared: false }, 'call-1');
        expect(sidebar.open).toHaveBeenCalledWith('savoir-faire');
        expect(pane.steps.map((step) => step.n)).toEqual(['1', '2']);

        pane.shared = true;
        pane.agent = 'a1';
        api.post.mockResolvedValueOnce({ data: { savoir_faire: [{ id: 's1', name: 'Relancer', mine: true }], made: { id: 's1', name: 'Relancer' } } });
        await pane.make();
        expect(api.post.mock.calls[0][1]).toEqual({ sheet: { name: 'Relancer', when: 'Quand…', steps: '1. Lire.\n2. Écrire.', shared: true, agent: 'a1' } });
        expect(pane.made).toEqual({ id: 's1', name: 'Relancer' });

        // The page reloads: the same sheet is known, so it shows as made, without « Make » again.
        sidebar.open.mockClear();
        await pane.offer({ name: 'relancer ' }, 'call-2');
        expect(sidebar.open).not.toHaveBeenCalled();
    });

    it('deletes one only on a second click', async () => {
        const list = savoirFaireList();
        list.items = [{ id: 's1', name: 'Relancer', mine: true }];
        await list.remove(list.items[0]);
        expect(base.delete).not.toHaveBeenCalled();
        await list.remove(list.items[0]);
        expect(base.delete).toHaveBeenCalledWith('/library/documents/s1');
        expect(list.items).toEqual([]);
    });
});
