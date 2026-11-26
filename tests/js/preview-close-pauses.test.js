// @vitest-environment jsdom

import { describe, expect, it, vi } from 'vitest';

import { PreviewController } from '../../resources/assets/js/base/preview-element.js';

// 18/11: leaving the viewer (cross, Escape, background) leaves no sound playing.
describe('PreviewController.close()', () => {
    it('pauses the video and empties the viewer', () => {
        const video = { pause: vi.fn() };
        const el = { getVideo: () => video, clear: vi.fn(), classList: { remove: vi.fn() } };
        const controller = new PreviewController(el);
        controller.state = { src: 'https://cdn.test/v.mp4' };
        controller.items = [{ src: 'https://cdn.test/v.mp4' }];

        controller.close();

        expect(video.pause).toHaveBeenCalledTimes(1);
        expect(el.clear).toHaveBeenCalledTimes(1);
        expect(controller.state).toBeNull();
        expect(controller.items).toEqual([]);
    });
});
