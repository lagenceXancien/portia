import { readFileSync } from 'node:fs';
import { describe, expect, it, vi } from 'vitest';

// #723: POST /ai/videos refuses a source video aimed at an input the model's card does not have for a
// video. The Studio picks that input itself (video.js isSourceVideoInput / sourceVideoTarget) and sends
// it: it must never pick one the server refuses. tests/Fixtures/video-source-inputs.json is the server's
// answer for every real card, kept true by tests/Unit/Presentation/VideoApiSourceVideoTest.php.
vi.mock('alpinejs', () => ({ default: { data: vi.fn(), store: vi.fn(() => null) } }));
vi.mock('../../resources/assets/js/app/api.js', () => ({
    default: { get: vi.fn(), post: vi.fn(), delete: vi.fn() },
}));
vi.mock('../../resources/assets/js/base/toast.js', () => ({
    toast: { show: vi.fn(), success: vi.fn(), error: vi.fn() },
}));
vi.mock('../../resources/assets/js/app/last-used.js', () => ({
    lastUsed: { getLastUsed: vi.fn(() => null), setLastUsed: vi.fn() },
}));

import Alpine from 'alpinejs';
import { videoView } from '../../resources/assets/js/app/video.js';

const read = path => JSON.parse(readFileSync(new URL(path, import.meta.url), 'utf8'));
const registry = read('../../config/registry/base.json');
const serverInputs = read('../Fixtures/video-source-inputs.json');
const serverAudioInputs = read('../Fixtures/audio-source-inputs.json');

const cards = registry.directory.flatMap(service => service.models).filter(card => card.type === 'video');

function studioFor(card) {
    Alpine.data.mockClear();
    videoView();

    const [, factory] = Alpine.data.mock.calls.at(-1);
    const studio = factory(null, [], null);
    studio.adapter = { model: { key: card.key, name: card.key, granted: true, config: card.config } };
    studio.adapters = [studio.adapter];

    return studio;
}

describe('The inputs the Studio offers a source video are inputs the server takes it on', () => {
    it('reads the real cards', () => {
        expect(cards.length).toBeGreaterThan(50);
        expect(Object.keys(serverInputs).length).toBeGreaterThan(10);
    });

    it('never picks an input the server refuses, on any card', () => {
        const disagreements = [];

        for (const card of cards) {
            const studio = studioFor(card);
            const accepted = serverInputs[card.key] || [];
            const offered = (card.config?.media_inputs || []).filter(input => studio.isSourceVideoInput(input));

            for (const input of offered) {
                if (!accepted.includes(input.key)) {
                    disagreements.push(`${card.key}: the Studio offers "${input.key}", the server takes ${JSON.stringify(accepted)}`);
                }
            }
        }

        expect(disagreements).toEqual([]);
    });

    it('never picks an audio input the server refuses for a source voice, on any card', () => {
        const disagreements = [];
        let sent = 0;

        for (const card of cards) {
            const studio = studioFor(card);
            const accepted = serverAudioInputs[card.key] || [];

            for (const input of (card.config?.media_inputs || []).filter(item => studio.isSourceAudioInput(item))) {
                if (!accepted.includes(input.key)) {
                    disagreements.push(`${card.key}: the Studio sees "${input.key}" as an audio input, the server takes ${JSON.stringify(accepted)}`);
                }
            }

            studio.sourceAudio = { id: 'library-audio', url: 'https://cdn.test/library.mp3' };
            if (studio.sourceAudioInUse()) {
                sent += 1;
                const key = studio.sourceAudioTarget().replace(/^media:/, '');
                if (!accepted.includes(key)) {
                    disagreements.push(`${card.key}: the Studio aims the voice at ${studio.sourceAudioTarget()}`);
                }
            }
        }

        expect(sent).toBeGreaterThan(5);
        expect(disagreements).toEqual([]);
    });

    // Audit (4th round): the other way round, a voice the server would place is never left on screen only.
    it('sends the source voice on every card whose audio input the server takes it on', () => {
        const kept = [];

        for (const [key, accepted] of Object.entries(serverAudioInputs)) {
            const card = cards.find(item => item.key === key);
            expect(card, key).toBeDefined();
            const studio = studioFor(card);
            studio.sourceAudio = { id: 'library-audio', url: 'https://cdn.test/library.mp3' };

            if (!studio.sourceAudioInUse() || !accepted.includes(studio.sourceAudioTarget().replace(/^media:/, ''))) {
                kept.push(`${key}: ${studio.sourceAudioInUse() ? studio.sourceAudioTarget() : 'not sent'}`);
            }
        }

        expect(Object.keys(serverAudioInputs).length).toBeGreaterThan(5);
        expect(kept).toEqual([]);
    });

    it('sends a target the server accepts, for every card where it keeps a source video', () => {
        const refused = [];
        let sent = 0;

        for (const card of cards) {
            const studio = studioFor(card);
            studio.sourceVideo = { id: 'library-video', url: 'https://cdn.test/library.mp4' };
            if (!studio.sourceVideoInUse()) {
                continue;
            }

            sent += 1;
            const key = studio.sourceVideoTarget().replace(/^media:/, '');
            if (!(serverInputs[card.key] || []).includes(key)) {
                refused.push(`${card.key}: ${studio.sourceVideoTarget()}`);
            }
        }

        expect(sent).toBeGreaterThan(10);
        expect(refused).toEqual([]);
    });
});
