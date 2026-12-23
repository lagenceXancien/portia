import { describe, expect, it, vi } from 'vitest';

vi.mock('../../resources/assets/js/base/translate', () => ({ __: (text) => text }));

import { createdBeside, createdIn } from '../../resources/assets/js/app/chat-created.js';

describe('what a conversation created (audit 22/12)', () => {
    const messages = [{
        parts: [
            { type: 'tool', name: 'canvas_create', result: JSON.stringify({ id: 'c1', title: 'Brief' }) },
            { type: 'tool', name: 'canvas_update', params: { id: 'c1' }, result: 'broken' },
            { type: 'tool', name: 'generate_image', result: JSON.stringify({ id: 'i1' }) },
            { type: 'tool', name: 'generate_image', result: JSON.stringify({ id: 'still-working' }) },
        ],
        items: [{ id: 'i1', title: 'Logo', output_file: { url: '/logo.png' } }],
        deliverables: [{ id: 'd1', title: 'Compte rendu' }],
        files: [{ id: 'a1', documentId: 'd1', agent: true, name: 'cr.md' }, { id: 'a2', agent: true, name: 'devis.pdf', url: '/devis.pdf' }, { id: 'mine', name: 'joint.pdf' }],
    }];

    it('lists documents, images and Agents’ files once each', () => {
        expect(createdIn(messages).map((row) => row.key)).toEqual(['art:c1', 'media:i1', 'doc:d1', 'file:a2']);
        expect(createdIn(messages)[1]).toMatchObject({ title: 'Logo', href: '/logo.png', media: 'image' });
        expect(createdIn(undefined)).toEqual([]);
    });

    it('leaves out what the tab already lists', () => {
        expect(createdBeside(messages, [{ id: 'a1', document_id: 'd1' }, { id: 'a2' }]).map((row) => row.key)).toEqual(['art:c1', 'media:i1']);
    });
});
