import { readFileSync } from 'node:fs';
import { describe, expect, it } from 'vitest';
import { reviseNotice } from '../../resources/assets/js/app/model-picker.js';

/**
 * Pika 2.2 and Veo 3.1 Lite are retired by fal.ai (#238). A Remix of one of
 * their videos finds no adapter in the catalogue and must show the usual
 * "no longer available" notice, naming the model it was made with.
 */
const registry = JSON.parse(readFileSync(new URL('../../config/registry/base.json', import.meta.url), 'utf8'));
const keys = new Set(registry.directory.flatMap(service => service.models.map(model => model.key)));

describe('remix of a video made with a retired fal.ai model', () => {
    it.each(['fal-ai/pika/v2.2', 'fal-ai/veo3.1/lite'])('%s is not in the catalogue, so the notice names it', (key) => {
        expect(keys.has(key)).toBe(false);
        const notice = reviseNotice(undefined, key, 'Veo 3.1 (Fast)');
        expect(notice).toContain(key);
        expect(notice).toContain('no longer available');
        expect(notice).toContain('Veo 3.1 (Fast)');
    });

    it('Veo 3.1 Fast stays offered', () => {
        expect(keys.has('fal-ai/veo3.1/fast')).toBe(true);
    });
});
