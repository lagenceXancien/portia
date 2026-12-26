import { afterEach, describe, expect, it, vi } from 'vitest';
import { oneAtATime } from '../../resources/assets/js/base/one-at-a-time.js';

describe('one look at a time', () => {
    afterEach(() => vi.useRealTimers());

    it('looks once more when it was asked during a look, however many times', async () => {
        const answers = [];
        const list = { seen: 0, load: oneAtATime(function () {
            return new Promise((done) => answers.push(done)).then((value) => { this.seen = value; });
        }) };
        const first = list.load();
        const again = Promise.all([list.load(), list.load(), list.load()]);
        answers[0]('running');
        await first;
        await vi.waitFor(() => expect(answers).toHaveLength(2));
        answers[1]('stopped');
        await again;
        expect([list.seen, answers.length]).toEqual(['stopped', 2]);
    });

    it('goes on after a look that failed, and after one that never ends', async () => {
        vi.useFakeTimers();
        const look = vi.fn()
            .mockRejectedValueOnce(new Error('offline'))
            .mockReturnValueOnce(new Promise(() => {}))
            .mockResolvedValue('seen');
        const refresh = oneAtATime(look);
        const failed = refresh();
        const stuck = refresh();
        await expect(failed).rejects.toThrow('offline');
        await vi.advanceTimersByTimeAsync(1);
        expect(look).toHaveBeenCalledTimes(2);
        await vi.advanceTimersByTimeAsync(20_000);
        await stuck;
        expect(await refresh()).toBe('seen');
    });
});
