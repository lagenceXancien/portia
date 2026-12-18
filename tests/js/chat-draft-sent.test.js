import { readFileSync } from 'node:fs';
import { describe, expect, it } from 'vitest';

// Essai 18/12: a process launched from the home page left its sentence in the composer, read back from the
// draft when the conversation took its id. The draft goes at the very moment the message is sent.
describe('the draft of a sent message', () => {
    it('is dropped with the send, before the conversation changes id', () => {
        const source = readFileSync('resources/assets/js/app/chat.js', 'utf8');
        const send = source.indexOf('idempotencyKey: this.queue.find(item => item.id === this.queuedChatItemId)?.chatKey');
        const after = source.slice(send, send + 600);

        expect(send).toBeGreaterThan(-1);
        expect(after).toMatch(/this\.prompt = '';[\s\S]*this\.keepDraft\(''\);/);
    });
});
