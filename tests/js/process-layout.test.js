import { describe, expect, it } from 'vitest';
import { copy, deadNo, fold, framing, goTo, insert, layout, move, readingOrder, remove, unfinished } from '../../resources/assets/js/app/process-layout.js';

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

describe('the drawing laid out from top to bottom (07/11)', () => {
    it('stacks the blocks, puts a yes / no side by side, and a loop back as « Go to »', () => {
        const drawn = layout(loop);
        const at = Object.fromEntries(drawn.cards.map((card) => [card.id, card]));
        expect(at.brief.y).toBeGreaterThan(at.start.y);
        expect(at.check.y).toBeGreaterThan(at.brief.y);
        expect(at.end.y).toBeGreaterThan(at.check.y);
        expect(drawn.jumps).toEqual([expect.objectContaining({ from: 'check', port: 'no', to: 'brief' })]);
        // « Yes » left, « No » right.
        expect(at.end.x + 110).toBeLessThan(drawn.jumps[0].x + 110);
        // A « + » between each two blocks, and on the way to « Go to ».
        expect(drawn.adds.map((add) => add.slot)).toEqual(expect.arrayContaining([
            { from: 'start', port: 'next', to: 'brief' }, { from: 'check', port: 'no', to: 'brief' },
        ]));
    });

    it('draws « at the same time » with its branches, then « Then » below them', () => {
        const drawn = layout({
            nodes: [node('start', 'start'), node('both', 'together'), node('a', 'task'), node('b', 'task'), node('end', 'end')],
            edges: [
                { from: 'start', to: 'both', port: 'next' }, { from: 'both', to: 'a', port: 'next' },
                { from: 'both', to: 'b', port: 'next' }, { from: 'both', to: 'end', port: 'after' },
            ],
        });
        const at = Object.fromEntries(drawn.cards.map((card) => [card.id, card]));
        expect(at.a.y).toBe(at.b.y);
        expect(at.end.y).toBeGreaterThan(at.a.y);
        // One more « + » to add a branch, and the branches each have their own end « + ».
        expect(drawn.adds.filter((add) => add.slot.from === 'both' && add.slot.to === null)).toHaveLength(1);
        expect(drawn.lines.filter((line) => line.to === 'end' && line.dashed).map((line) => line.from).sort()).toEqual(['add:a:0', 'add:b:0']);
    });
});

describe('the gestures', () => {
    it('inserts a block on an arrow, which goes on to where the arrow led', () => {
        const next = insert(loop, { from: 'brief', port: 'next', to: 'check' }, 'notify', 'n1');
        expect(next.edges).toContainEqual({ from: 'brief', to: 'n1', port: 'next' });
        expect(next.edges).toContainEqual({ from: 'n1', to: 'check', port: 'next' });
        expect(next.edges).not.toContainEqual({ from: 'brief', to: 'check', port: 'next' });
        // An approval put there goes on by « yes ».
        expect(insert(loop, { from: 'start', port: 'next', to: 'brief' }, 'approval', 'v').edges).toContainEqual({ from: 'v', to: 'brief', port: 'yes' });
    });

    it('removes a block and joins what led to it to what followed; its own branches go with it', () => {
        const { process, dropped } = remove(loop, 'brief');
        expect(process.edges).toContainEqual({ from: 'start', to: 'check', port: 'next' });
        expect(dropped).toEqual([]);
        const gone = remove(loop, 'check');
        expect(gone.process.edges).toContainEqual({ from: 'brief', to: 'end', port: 'next' });
        const fork = {
            nodes: [node('start', 'start'), node('c', 'choice', { options: ['A', 'B'] }), node('x', 'task'), node('y', 'task'), node('end', 'end')],
            edges: [
                { from: 'start', to: 'c', port: 'next' }, { from: 'c', to: 'x', port: 'option-0' },
                { from: 'c', to: 'y', port: 'option-1' }, { from: 'x', to: 'end', port: 'next' }, { from: 'y', to: 'end', port: 'next' },
            ],
        };
        expect(remove(fork, 'c').dropped).toEqual(['y']);
    });

    it('copies, moves, and goes to a block already drawn', () => {
        expect(copy(loop, 'brief', 'b2').edges).toEqual(expect.arrayContaining([
            { from: 'brief', to: 'b2', port: 'next' }, { from: 'b2', to: 'check', port: 'next' },
        ]));
        const moved = move(insert(loop, { from: 'start', port: 'next', to: 'brief' }, 'notify', 'n'), 'n', { from: 'brief', port: 'next', to: 'check' });
        expect(moved.edges).toEqual(expect.arrayContaining([
            { from: 'start', to: 'brief', port: 'next' }, { from: 'brief', to: 'n', port: 'next' }, { from: 'n', to: 'check', port: 'next' },
        ]));
        const open = { ...loop, edges: loop.edges.filter((edge) => edge.port !== 'no') };
        expect(goTo(open, { from: 'check', port: 'no', to: null }, 'start').edges).toContainEqual({ from: 'check', to: 'start', port: 'no' });
    });

    it('says which blocks are still to set', () => {
        expect(unfinished(node('c', 'choice', { options: ['', ''] }))).toBe(true);
        expect(unfinished(node('a', 'agent'))).toBe(true);
        expect(unfinished(node('t', 'task', { who: { type: 'position', id: null } }))).toBe(true);
        expect(unfinished(node('t', 'task', { who: { type: 'launcher' } }))).toBe(false);
    });
});

// 08/11: a straight phase folds into one card; one with two ways out does not; the process is untouched.
describe('fold', () => {
    const node = (id, type, phase) => ({ id, type, label: id, config: phase ? { phase } : {} });
    const process = {
        nodes: [node('start', 'start'), node('a', 'task', 'Reco'), node('b', 'task', 'Reco'), node('c', 'task'), node('end', 'end')],
        edges: [
            { from: 'start', to: 'a', port: 'next' }, { from: 'a', to: 'b', port: 'next' },
            { from: 'b', to: 'c', port: 'next' }, { from: 'c', to: 'end', port: 'next' },
        ],
    };

    it('shows a straight phase as one card', () => {
        const folded = fold(process, ' reco ');
        expect(folded.nodes.map((one) => one.id)).toEqual(['start', 'fold:reco', 'c', 'end']);
        expect(folded.nodes[1]).toMatchObject({ type: 'phase', label: 'Reco', config: { count: 2 } });
        expect(folded.edges).toEqual([
            { from: 'start', to: 'fold:reco', port: 'next' }, { from: 'fold:reco', to: 'c', port: 'next' },
            { from: 'c', to: 'end', port: 'next' },
        ]);
        expect(process.nodes).toHaveLength(5);
    });

    it('leaves a phase with a yes / no inside it', () => {
        const branching = { ...process, nodes: process.nodes.map((one) => (one.id === 'b' ? { ...one, type: 'approval' } : one)) };
        expect(fold(branching, 'Reco')).toBeNull();
        expect(fold(process, 'Nowhere')).toBeNull();
    });
});

describe('deadNo (11/11)', () => {
    it('names the yes/no blocks whose « No » leads nowhere', () => {
        const process = {
            nodes: [{ id: 'a', type: 'approval' }, { id: 'b', type: 'if' }, { id: 'c', type: 'task' }],
            edges: [{ from: 'a', to: 'c', port: 'yes' }, { from: 'b', to: 'c', port: 'no' }],
        };
        expect(deadNo(process).map((node) => node.id)).toEqual(['a']);
    });
});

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

describe('the client may refuse (11/11)', () => {
    it('draws a third way beside yes and no', () => {
        const process = {
            nodes: [{ id: 'start', type: 'start' }, { id: 'avis', type: 'client', config: {} }, { id: 'lost', type: 'task', config: {} }, { id: 'end', type: 'end' }],
            edges: [
                { from: 'start', to: 'avis', port: 'next' }, { from: 'avis', to: 'end', port: 'yes' },
                { from: 'avis', to: 'lost', port: 'refused' }, { from: 'lost', to: 'end', port: 'next' },
            ],
        };
        const drawn = layout(process);
        expect(drawn.cards.map((card) => card.id)).toContain('lost');
    });
});

describe('framing (11/11)', () => {
    const box = { width: 900, height: 600 };

    it('keeps a narrow drawing whole in width on opening, from its top', () => {
        const seen = framing({ left: 0, right: 600, top: 0, bottom: 3000 }, box, false, 300);
        expect(seen.zoom).toBe(0.75);
        expect(seen.x).toBe(300);
        expect(seen.y).toBe(-40 + 300 / 0.75);
    });

    it('keeps a very wide drawing readable on opening, from its start', () => {
        const seen = framing({ left: 0, right: 6000, top: 0, bottom: 3000 }, box, false, 2400);
        expect(seen.zoom).toBe(0.6);
        expect(seen.x).toBe(2400);
    });

    it('shows the whole drawing when asked', () => {
        const seen = framing({ left: 0, right: 6000, top: 0, bottom: 3000 }, box, true, 2400);
        expect(seen.zoom).toBe(0.2);
        expect(seen.x).toBe(3000);
        expect(seen.y).toBe(1500);
    });
});
