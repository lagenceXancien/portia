import { afterAll, beforeAll, describe, expect, it, vi } from 'vitest';
import fs from 'node:fs';
import path from 'node:path';

vi.mock('alpinejs', () => ({ default: { data: vi.fn(), store: vi.fn(() => undefined) } }));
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
import { activeModelConfig } from '../../resources/assets/js/app/model-workflows.js';
import { videoView } from '../../resources/assets/js/app/video.js';
import { imagineView } from '../../resources/assets/js/app/imagine.js';
import { composerView } from '../../resources/assets/js/app/composer.js';

const root = path.resolve(__dirname, '../..');
const registry = JSON.parse(fs.readFileSync(path.join(root, 'config/registry/base.json'), 'utf8'));

function card(key) {
    for (const service of registry.directory) {
        const found = (service.models || []).find(model => model.key === key);
        if (found) {
            return found;
        }
    }

    throw new Error(`${key} is missing from the registry`);
}

function adapterOf(key) {
    return { model: { ...card(key), granted: true } };
}

function createStudio(viewFn, adapters) {
    Alpine.data.mockClear();
    viewFn();
    const [, factory] = Alpine.data.mock.calls.at(-1);
    const studio = factory(null, [], null, {});
    studio.adapters = adapters;
    studio.$nextTick = callback => callback();
    studio.$refs = {};
    return studio;
}

describe('category-free activeModelConfig ("all") exposes 100% of every model', () => {
    it('Seedance 2.5 exposes all params, frames, reference_videos and edit video without blocking creation', () => {
        const config = activeModelConfig(adapterOf('bytedance/seedance-2.5'), 'all', 'video');

        expect(config.params.map(p => p.key)).toEqual(['aspect_ratio', 'resolution', 'duration', 'generate_audio']);
        expect(config.frames).toBeTruthy();
        expect(config.frames.required).toBe(false);
        expect(config.media_inputs.map(i => i.key)).toEqual(['reference_videos', 'video']);
        expect(config.media_inputs.find(i => i.key === 'video').required).toBe(false);
        expect(config.media_inputs.find(i => i.key === 'video').fixed).toEqual({ task: 'editing' });
    });

    it('Kling O1 Pro exposes all params, elements, frames, references and edit video without duplicate image_urls slot', () => {
        const config = activeModelConfig(adapterOf('fal-ai/kling-video/o1/image-to-video'), 'all', 'video');

        expect(config.params.map(p => p.key)).toEqual(['duration', 'aspect_ratio', 'keep_audio']);
        expect(config.json_params.map(p => p.key)).toEqual(['elements']);
        expect(config.frames).toBeTruthy();
        expect(config.frames.required).toBe(false);
        expect(config.media_inputs.map(i => i.key)).toEqual(['references', 'video']);
        expect(config.media_inputs.find(i => i.key === 'video').required).toBe(false);
    });

    it('Kling 4.0 exposes all params, elements, multi_prompt, frames and reference_videos', () => {
        const config = activeModelConfig(adapterOf('kling/v4'), 'all', 'video');

        expect(config.params.map(p => p.key)).toEqual(['aspect_ratio', 'resolution', 'duration']);
        expect(config.json_params.map(p => p.key)).toEqual(['multi_prompt', 'elements']);
        expect(config.frames).toBeTruthy();
        expect(config.media_inputs.map(i => i.key)).toContain('reference_videos');
    });

    it('image multi-mode models expose all params, images and mask without blocking text-to-image', () => {
        const gpt = activeModelConfig(adapterOf('openai/gpt-image-2'), 'all', 'image');
        expect(gpt.images).toBeTruthy();
        expect(gpt.images.required).toBe(false);
        expect(gpt.media_inputs.map(i => i.key)).toContain('mask');

        const ideogram = activeModelConfig(adapterOf('ideogram/v4'), 'all', 'image');
        expect(ideogram.params.map(p => p.key)).toContain('strength');
        expect(ideogram.images).toBeTruthy();
        expect(ideogram.images.required).toBe(false);
    });

    it('dedicated single-purpose models still require their mandatory media inputs', () => {
        const lipsync = activeModelConfig(adapterOf('fal-ai/latentsync'), 'all', 'video');
        expect(lipsync.media_inputs.map(i => [i.key, i.required])).toEqual([
            ['video', true],
            ['audio', true],
        ]);

        const tryon = activeModelConfig(adapterOf('fal-ai/fashn/tryon/v1.5'), 'all', 'image');
        expect(tryon.media_inputs.every(i => i.required === true)).toBe(true);

        const removeObj = activeModelConfig(adapterOf('fal-ai/object-removal'), 'all', 'image');
        expect(removeObj.media_inputs.find(i => i.key === 'image').required).toBe(true);
        expect(removeObj.media_inputs.find(i => i.key === 'mask')).toBeTruthy();

        const i2iLora = activeModelConfig(adapterOf('ideogram/v4/image-to-image/lora'), 'all', 'image');
        expect(i2iLora.images.required).toBe(true);
    });
});

describe('studios expose every visible model directly without category tabs', () => {
    beforeAll(() => {
        vi.stubGlobal('window', {
            location: { href: 'http://portia.test/app/video' },
            history: { pushState: vi.fn() },
            modal: { close: vi.fn() },
        });
    });
    afterAll(() => vi.unstubAllGlobals());

    it('Video studio lists all visible models (create, edit, lipsync, upscale, swap) with zero workflow tabs', () => {
        const adapters = [
            adapterOf('bytedance/seedance-2.5'),
            adapterOf('fal-ai/kling-video/o1/image-to-video'),
            adapterOf('fal-ai/latentsync'),
            adapterOf('fal-ai/topaz/upscale/video'),
            adapterOf('fal-ai/pixverse/swap'),
        ];
        const studio = createStudio(videoView, adapters);
        studio.selectModel('bytedance/seedance-2.5');

        expect(studio.workflow).toBe('all');
        expect(studio.visibleWorkflowTabs()).toEqual([]);
        expect(studio.workflowAdapters().map(a => a.model.key)).toEqual([
            'bytedance/seedance-2.5',
            'fal-ai/kling-video/o1/image-to-video',
            'fal-ai/latentsync',
            'fal-ai/topaz/upscale/video',
            'fal-ai/pixverse/swap',
        ]);

        // Every option of Seedance 2.5 is active and prompt-only generation is allowed.
        studio.prompt = 'A cinematic drone shot';
        expect(studio.canSubmit()).toBe(true);
        expect(studio.paramsList.map(p => p.key)).toEqual(
            expect.arrayContaining(['aspect_ratio', 'resolution', 'duration', 'generate_audio'])
        );

        // Source video routing on Seedance 2.5 targets the edit slot (`media:video`), never hijacking reference_videos.
        studio.sourceVideo = { id: 'vid-42', url: 'https://cdn.test/v.mp4' };
        expect(studio.sourceVideoTarget()).toBe('media:video');
        expect(studio.sourceVideoInUse()).toBe(true);
        expect(studio.takesLibraryVideo(studio.activeModelConfig().media_inputs.find(i => i.key === 'video'))).toBe(true);
        expect(studio.takesLibraryVideo(studio.activeModelConfig().media_inputs.find(i => i.key === 'reference_videos'))).toBe(false);

        // Selecting a lipsync model immediately activates its video + audio inputs and requires them.
        studio.sourceVideo = null;
        studio.selectModel('fal-ai/latentsync');
        expect(studio.workflow).toBe('all');
        expect(studio.missingRequiredInputs().length).toBe(2);
        studio.sourceVideo = { id: 'vid-1', url: 'https://cdn.test/v.mp4' };
        studio.sourceAudio = { id: 'aud-1', url: 'https://cdn.test/a.mp3' };
        expect(studio.sourceVideoInUse()).toBe(true);
        expect(studio.sourceAudioInUse()).toBe(true);
        expect(studio.missingRequiredInputs()).toEqual([]);
    });

    it('Imagine studio lists all visible models and exposes mask editing without categories', () => {
        const adapters = [
            adapterOf('openai/gpt-image-2'),
            adapterOf('fal-ai/object-removal'),
            adapterOf('fal-ai/fashn/tryon/v1.5'),
            adapterOf('fal-ai/topaz/upscale/image'),
        ];
        const studio = createStudio(imagineView, adapters);
        studio.selectModel('openai/gpt-image-2');

        expect(studio.workflow).toBe('all');
        expect(studio.visibleWorkflowTabs()).toEqual([]);
        expect(studio.workflowAdapters().map(a => a.model.key)).toEqual([
            'openai/gpt-image-2',
            'fal-ai/object-removal',
            'fal-ai/fashn/tryon/v1.5',
            'fal-ai/topaz/upscale/image',
        ]);
        expect(studio.supportsTargetedEdit()).toBe(true);

        // Selecting a dedicated model immediately activates its specific inputs.
        studio.selectModel('fal-ai/fashn/tryon/v1.5');
        expect(studio.workflow).toBe('all');
        expect(studio.referenceSlots().map(s => s.inputKey)).toEqual(['model_image', 'garment_image']);
    });

    it('Composer studio lists music and sound-effect models together and adapts wording to the selected model', () => {
        const musicModel = {
            model: {
                key: 'music/default',
                name: 'Music Pro',
                granted: true,
                config: { product: { workflows: ['audio.music'] }, params: [] },
            },
        };
        const sfxModel = {
            model: {
                key: 'sfx/default',
                name: 'SFX Pro',
                granted: true,
                config: { product: { workflows: ['audio.sound-effect'] }, params: [] },
            },
        };

        const studio = createStudio(composerView, [musicModel, sfxModel]);
        studio.applyModel('music/default');

        expect(studio.workflow).toBe('all');
        expect(studio.visibleWorkflowTabs()).toEqual([]);
        expect(studio.workflowAdapters().map(a => a.model.key)).toEqual(['music/default', 'sfx/default']);
        expect(studio.isSoundEffectModel()).toBe(false);

        studio.applyModel('sfx/default');
        expect(studio.workflow).toBe('all');
        expect(studio.isSoundEffectModel()).toBe(true);
        expect(studio.promptPlaceholder()).toContain('sound');

        // Compatibility: editor.js calling selectWorkflow('audio.sound-effect') picks an SFX model while keeping workflow='all'.
        studio.applyModel('music/default');
        studio.selectWorkflow('audio.sound-effect');
        expect(studio.workflow).toBe('all');
        expect(studio.adapter.model.key).toBe('sfx/default');
    });
});
