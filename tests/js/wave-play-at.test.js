// @vitest-environment jsdom
import { describe, expect, it, vi } from 'vitest';
import { WaveElement } from '../../resources/assets/js/base/wave.js';

function player(readyState) {
    const listeners = [];
    const media = { readyState, addEventListener: (name, listener) => listeners.push(listener) };
    const wave = { getMediaElement: () => media, setTime: vi.fn(), play: vi.fn() };
    const element = Object.create(WaveElement.prototype, { wave: { value: wave } });

    return { element, media, wave, loaded: () => listeners.forEach((listener) => listener()) };
}

describe('playAt', () => {
    it('plays from the moment, even when the length is still unknown', () => {
        const { element, wave } = player(1);
        element.playAt(25);
        expect(wave.setTime).toHaveBeenCalledWith(25);
        expect(wave.play).toHaveBeenCalledOnce();
    });

    it('waits for the audio, and keeps the last moment asked for', () => {
        const { element, media, wave, loaded } = player(0);
        element.playAt(25);
        element.playAt(50);
        expect(wave.play).not.toHaveBeenCalled();

        media.readyState = 1;
        loaded();
        expect(wave.setTime).toHaveBeenCalledOnce();
        expect(wave.setTime).toHaveBeenCalledWith(50);
        expect(wave.play).toHaveBeenCalledOnce();
    });
});
