'use strict';

function clone(value) {
    return JSON.parse(JSON.stringify(value));
}

function fingerprint(value) {
    const comparable = clone(value);

    // Editor.js refreshes this metadata on every save. It must not turn an
    // unchanged document into an extra undo step.
    if (comparable && typeof comparable === 'object' && !Array.isArray(comparable)) {
        delete comparable.time;
    }

    return JSON.stringify(comparable);
}

export class EditorHistory {
    constructor(limit = 100) {
        this.limit = Math.max(2, Number(limit) || 100);
        this.entries = [];
        this.index = -1;
    }

    get canUndo() {
        return this.index > 0;
    }

    get canRedo() {
        return this.index >= 0 && this.index < this.entries.length - 1;
    }

    reset(value) {
        this.entries = [clone(value)];
        this.index = 0;
    }

    push(value) {
        const next = clone(value);
        const current = this.entries[this.index];

        if (current && fingerprint(current) === fingerprint(next)) {
            return false;
        }

        this.entries = this.entries.slice(0, this.index + 1);
        this.entries.push(next);

        if (this.entries.length > this.limit) {
            this.entries.shift();
        }

        this.index = this.entries.length - 1;
        return true;
    }

    undo() {
        if (!this.canUndo) {
            return null;
        }

        this.index -= 1;
        return clone(this.entries[this.index]);
    }

    redo() {
        if (!this.canRedo) {
            return null;
        }

        this.index += 1;
        return clone(this.entries[this.index]);
    }
}
