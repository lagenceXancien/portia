import { describe, expect, it } from 'vitest';
import { EditorHistory } from '../../resources/assets/js/app/editor-history.js';

const documentWith = text => ({ blocks: [{ type: 'paragraph', data: { text } }] });

describe('editor undo history', () => {
    it('exposes whether undo and redo are currently available', () => {
        const history = new EditorHistory();

        expect(history.canUndo).toBe(false);
        expect(history.canRedo).toBe(false);

        history.reset(documentWith('A'));
        history.push(documentWith('AB'));
        expect(history.canUndo).toBe(true);
        expect(history.canRedo).toBe(false);

        history.undo();
        expect(history.canUndo).toBe(false);
        expect(history.canRedo).toBe(true);

        history.redo();
        expect(history.canUndo).toBe(true);
        expect(history.canRedo).toBe(false);
    });

    it('undoes and redoes editor snapshots', () => {
        const history = new EditorHistory();
        history.reset(documentWith('A'));
        history.push(documentWith('AB'));
        history.push(documentWith('ABC'));

        expect(history.undo()).toEqual(documentWith('AB'));
        expect(history.undo()).toEqual(documentWith('A'));
        expect(history.redo()).toEqual(documentWith('AB'));
    });

    it('drops the redo branch after a new edit and protects stored snapshots', () => {
        const history = new EditorHistory();
        const initial = documentWith('A');
        history.reset(initial);
        history.push(documentWith('AB'));
        history.undo();
        history.push(documentWith('AC'));
        initial.blocks[0].data.text = 'mutated';

        expect(history.redo()).toBeNull();
        expect(history.undo()).toEqual(documentWith('A'));
    });

    it('does not add an undo step for Editor.js timestamp-only changes', () => {
        const history = new EditorHistory();
        history.reset({ ...documentWith('A'), time: 1 });
        history.push({ ...documentWith('AB'), time: 2 });
        expect(history.push({ ...documentWith('AB'), time: 3 })).toBe(false);

        expect(history.undo()).toMatchObject(documentWith('A'));
    });
});
