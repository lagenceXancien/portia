// @vitest-environment jsdom
import { describe, expect, it, vi } from 'vitest';
import { WaveElement } from '../../resources/assets/js/base/wave.js';

function player(duration) {
    const listeners = [];
    const wave = {
        getDuration: () => duration.now,
        seekTo: vi.fn(),
        play: vi.fn(),
        once: (name, listener) => listeners.push(listener),
    };
    const element = Object.create(WaveElement.prototype, { wave: { value: wave } });

    return { element, wave, ready: () => listeners.forEach((listener) => listener()) };
}

describe('playAt', () => {
    it('plays from the moment once the audio is known', () => {
        const { element, wave } = player({ now: 100 });
        element.playAt(25);
        expect(wave.seekTo).toHaveBeenCalledWith(0.25);
        expect(wave.play).toHaveBeenCalledOnce();
    });

    it('waits for the audio, and keeps the last moment asked for', () => {
        const duration = { now: 0 };
        const { element, wave, ready } = player(duration);
        element.playAt(25);
        element.playAt(50);
        expect(wave.play).not.toHaveBeenCalled();

        duration.now = 100;
        ready();
        expect(wave.seekTo).toHaveBeenCalledOnce();
        expect(wave.seekTo).toHaveBeenCalledWith(0.5);
        expect(wave.play).toHaveBeenCalledOnce();
    });
});
