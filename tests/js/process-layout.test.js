import { describe, expect, it } from 'vitest';
import { readingOrder } from '../../resources/assets/js/app/process-layout.js';

const node = (id, type, config = {}) => ({ id, type, label: id, config });
const loop = {
    nodes: [node('start', 'start'), node('brief', 'task'), node('check', 'approval'), node('end', 'end')],
    edges: [
        { from: 'start', to: 'brief', port: 'next' },
        { from: 'brief', to: 'check', port: 'next' },
        { from: 'check', to: 'end', port: 'yes' },
        { from: 'check', to: 'brief', port: 'no' },
    ],
};

describe('readingOrder (11/11)', () => {
    it('keeps each phase in one piece when two ways run side by side', () => {
        const step = (id, phase) => ({ id, type: 'task', config: { phase } });
        const process = {
            nodes: [
                { id: 'start', type: 'start' }, { id: 'if', type: 'if', config: { phase: 'Accueil' } },
                step('devis1', 'Devis'), step('offre1', 'Offre'), step('devis2', 'Devis'), step('offre2', 'Offre'),
                step('reco', 'Reco'), { id: 'end', type: 'end' },
            ],
            edges: [
                { from: 'start', to: 'if', port: 'next' }, { from: 'if', to: 'offre1', port: 'yes' },
                { from: 'if', to: 'devis1', port: 'no' }, { from: 'offre1', to: 'offre2', port: 'next' },
                { from: 'devis1', to: 'devis2', port: 'next' }, { from: 'offre2', to: 'reco', port: 'next' },
                { from: 'devis2', to: 'reco', port: 'next' }, { from: 'reco', to: 'end', port: 'next' },
            ],
        };
        expect(readingOrder(process).map((node) => node.id)).toEqual(['if', 'offre1', 'offre2', 'devis1', 'devis2', 'reco']);
    });

    it('lists the blocks started together before what follows them', () => {
        const process = {
            nodes: [{ id: 'start', type: 'start' }, { id: 'fork', type: 'together' }, { id: 'after', type: 'task' }, { id: 'a', type: 'task' }, { id: 'b', type: 'task' }],
            edges: [
                { from: 'start', to: 'fork', port: 'next' }, { from: 'fork', to: 'after', port: 'after' },
                { from: 'fork', to: 'a', port: 'next' }, { from: 'fork', to: 'b', port: 'next' },
            ],
        };
        expect(readingOrder(process).map((node) => node.id)).toEqual(['fork', 'a', 'b', 'after']);
    });

    it('leaves a process without phases in the order of its arrows', () => {
        const process = {
            nodes: [{ id: 'start', type: 'start' }, { id: 'a', type: 'task' }, { id: 'b', type: 'task' }, { id: 'end', type: 'end' }],
            edges: [{ from: 'start', to: 'a', port: 'next' }, { from: 'a', to: 'b', port: 'next' }, { from: 'b', to: 'end', port: 'next' }],
        };
        expect(readingOrder(process).map((node) => node.id)).toEqual(['a', 'b']);
    });
});

