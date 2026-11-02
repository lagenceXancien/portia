// @vitest-environment jsdom
import { beforeEach, describe, expect, it, vi } from 'vitest';
import api from '../../resources/assets/js/app/api';
import { taskWindow } from '../../resources/assets/js/app/task-window.js';

vi.mock('../../resources/assets/js/app/api', () => ({ default: { post: vi.fn(), get: vi.fn() } }));

describe('suggestTaskTitle', () => {
    beforeEach(() => { api.post.mockReset(); });

    it('replaces the first words with the title proposed', async () => {
        api.post.mockResolvedValue({ data: { title: 'Envoyer le devis' } });
        const draft = {};
        await taskWindow().suggestTaskTitle(draft, 'il faudra envoyer le devis au client');
        expect(draft.title).toBe('Envoyer le devis');
    });

    it('keeps what the person typed meanwhile', async () => {
        let answer;
        api.post.mockReturnValue(new Promise((resolve) => { answer = resolve; }));
        const typed = {};
        const asked = taskWindow().suggestTaskTitle(typed, 'un passage assez long ici');
        typed.title = 'Mon titre';
        answer({ data: { title: 'Autre titre' } });
        await asked;
        expect(typed.title).toBe('Mon titre');
    });

    it('keeps the first words on a failure', async () => {
        api.post.mockImplementation(() => Promise.reject(new Error('no model')));
        const failed = {};
        await taskWindow().suggestTaskTitle(failed, 'un passage assez long ici');
        expect(failed.title).toBe('un passage assez long ici');
    });

    it('asks nothing for a word or two', async () => {
        const short = {};
        await taskWindow().suggestTaskTitle(short, 'sécurité');
        expect(short.title).toBe('sécurité');
        expect(api.post).not.toHaveBeenCalled();
    });
});
