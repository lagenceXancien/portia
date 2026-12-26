import { describe, expect, it, vi } from 'vitest';

vi.mock('alpinejs', () => ({ default: { data: vi.fn(), store: vi.fn() } }));
vi.mock('../../resources/assets/js/base/toast.js', () => ({ toast: {} }));
vi.mock('../../resources/assets/js/app/api.js', () => ({ default: {} }));

describe('the page of a file', () => {
    it('shows a picture, a PDF where the browser can, and the words of anything else', async () => {
        const { previewKind } = await import('../../resources/assets/js/app/document-file.js');
        expect(previewKind('PNG', true)).toBe('picture');
        expect(previewKind('pdf', true)).toBe('pdf');
        expect(previewKind('pdf', false)).toBe('words');
        expect(previewKind('docx', true)).toBe('words');
        expect(previewKind(undefined, true)).toBe('words');
    });
});
