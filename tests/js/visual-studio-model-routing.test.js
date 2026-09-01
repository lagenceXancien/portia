import { describe, expect, it } from 'vitest';
import { selectCompatibleVideoAdapter } from '../../resources/assets/js/app/visual-studio-model-routing.js';

const adapter = (key, granted = true) => ({
    model: { key, granted },
});

describe('Visual Studio video model routing', () => {
    const kling = adapter('fal-ai/kling-video/v3/standard');
    const seedance = adapter('bytedance/seedance-2.0/fast/text-to-video');
    const unavailable = adapter('example/unavailable', false);

    it('keeps an explicitly selected compatible node model', () => {
        expect(selectCompatibleVideoAdapter([kling, seedance], {
            requestedKey: seedance.model.key,
            globalKey: kling.model.key,
        })).toBe(seedance);
    });

    it('does not silently replace an explicitly selected incompatible model', () => {
        expect(selectCompatibleVideoAdapter([kling], {
            requestedKey: 'fal-ai/kling-video/lipsync/audio-to-video',
            globalKey: kling.model.key,
        })).toBeNull();
    });

    it('uses the configured default when the saved global model is incompatible', () => {
        expect(selectCompatibleVideoAdapter([seedance, kling], {
            globalKey: 'fal-ai/kling-video/lipsync/audio-to-video',
            preferredKey: kling.model.key,
        })).toBe(kling);
    });

    it('keeps a compatible global model ahead of the configured default', () => {
        expect(selectCompatibleVideoAdapter([seedance, kling], {
            globalKey: seedance.model.key,
            preferredKey: kling.model.key,
        })).toBe(seedance);
    });

    it('falls back only within compatible granted models', () => {
        expect(selectCompatibleVideoAdapter([unavailable, kling], {
            globalKey: 'fal-ai/kling-video/lipsync/audio-to-video',
        })).toBe(kling);
        expect(selectCompatibleVideoAdapter([], {
            globalKey: 'fal-ai/kling-video/lipsync/audio-to-video',
        })).toBeNull();
    });
});
