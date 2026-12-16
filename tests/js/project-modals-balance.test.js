import { readFileSync } from 'node:fs';
import { describe, expect, it } from 'vitest';

// A <div> left open in one window swallows every window after it: they open hidden (lot 10, « Supprimer »).
describe('project windows', () => {
    for (const file of ['resources/views/templates/app/work-folder.twig', 'resources/views/templates/app/work-folders.twig']) {
        it(`closes every <div> of each window in ${file}`, () => {
            const source = readFileSync(file, 'utf8');
            const windows = [...source.matchAll(/<modal-element name="([^"]+)"([\s\S]*?)<\/modal-element>/g)];
            expect(windows.length).toBeGreaterThan(0);
            for (const [, name, body] of windows) {
                expect(body, name).not.toContain('<modal-element');
                expect((body.match(/<div\b/g) || []).length, name).toBe((body.match(/<\/div>/g) || []).length);
            }
        });
    }
});
