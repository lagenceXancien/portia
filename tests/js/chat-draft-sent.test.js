import { readFileSync } from 'node:fs';
import { describe, expect, it } from 'vitest';

// Essai 18/12: a process launched from the home page left its sentence in the composer. The watcher kept
// the value it was queued with, after the send had emptied the composer; it keeps what is there now.
describe('the draft of the composer', () => {
    it('is kept from what the composer holds when the watcher runs', () => {
        const source = readFileSync('resources/assets/js/app/chat.js', 'utf8');

        expect(source).toContain("this.$watch('prompt', () => this.keepDraft(this.prompt));");
        expect(source).not.toContain("this.$watch('prompt', text => this.keepDraft(text));");
    });
});
