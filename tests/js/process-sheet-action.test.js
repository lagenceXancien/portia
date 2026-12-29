import { describe, it, expect, vi } from 'vitest';

vi.mock('../../resources/assets/js/base/translate.js', () => ({ __: (text) => text, p__: (context, text) => text }));
vi.mock('../../resources/assets/js/app/agent-api.js', () => ({ default: {} }));
vi.mock('../../resources/assets/js/base/sidebar.js', () => ({ default: {} }));
vi.mock('../../resources/assets/js/base/panel-resize.js', () => ({ resizablePanel: () => {} }));

import { actionTag, plainAction } from '../../resources/assets/js/app/process-sheet.js';

// 08/12: the menus of an « Action » step write its tag again; what they do not set stays.
describe('action tag', () => {
    it('replaces the application, the fields and the approval, and keeps the rest', () => {
        const tag = '[Action #b : Créer le brouillon ; outil : Gmail / X ; avec : a = « 1 » ; rend : Id = id ; si échec → #fin]';
        expect(actionTag(tag, { app: 'outlook', action: 'OUTLOOK_CREATE_DRAFT', values: { subject: 'Devis {Nom}', body: '' }, approve: true }))
            .toBe('[Action #b : Créer le brouillon ; tool : outlook / OUTLOOK_CREATE_DRAFT ; with : subject = « Devis {Nom} » ; approval : yes ; rend : Id = id ; si échec → #fin]');
    });
});

// 08/12: until its name in the reader's language comes, an action reads as words, not as a code.
describe('plain action', () => {
    it('drops the application and the underscores', () => {
        expect(plainAction('OUTLOOK_CREATE_DRAFT', 'Outlook')).toBe('Create draft');
        expect(plainAction('GOOGLEDRIVE_FIND_FILE', 'Google Drive')).toBe('Find file');
        expect(plainAction('GOOGLE_DRIVE_FIND_FILE', 'Google Drive')).toBe('Find file');
        expect(plainAction('send_message', 'slack')).toBe('Send message');
        expect(plainAction('', 'Outlook')).toBe('');
    });
});
