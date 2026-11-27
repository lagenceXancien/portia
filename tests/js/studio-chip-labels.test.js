import { describe, expect, it, vi } from 'vitest';

vi.mock('alpinejs', () => ({ default: { data: vi.fn() } }));
vi.mock('../../resources/assets/js/app/api.js', () => ({ default: { get: vi.fn(), post: vi.fn(), delete: vi.fn() } }));
vi.mock('../../resources/assets/js/base/toast.js', () => ({ toast: { show: vi.fn(), success: vi.fn(), error: vi.fn() } }));

import { modelParamBindings, sizeOptionShort } from '../../resources/assets/js/app/model-params.js';
import { studioBatchBindings } from '../../resources/assets/js/app/studio-batch.js';

/*
 * #648: the row stays one line, so a chip shows the figures of its value
 * (« 16:9 »), the full wording staying in its tooltip and its menu.
 */
const ratio = { key: 'aspect_ratio', options: [{ value: '16:9' }, { value: '21:9' }, { value: '1:1' }] };
const size = { key: 'image_size', options: [{ value: '1024x768' }, { value: 'square_hd' }] };
const quality = { key: 'quality', options: [{ value: 'high', label: 'High quality' }] };

function studio(params, extra = {}) {
    return { ...modelParamBindings(), ...studioBatchBindings(), paramsList: [ratio, size, quality], params, batchOffered: true, ...extra };
}

describe('the chip\'s short value', () => {
    it('reads a ratio or a size as its figures, the full wording staying in paramLabel()', () => {
        const s = studio({ aspect_ratio: '16:9', image_size: '1024x768' });

        expect(s.paramChipLabel(ratio)).toBe('16:9');
        expect(s.paramLabel(ratio)).toBe('Landscape 16:9');
        expect(s.paramChipLabel(size)).toBe('1024×768');
        expect(s.paramLabel(size)).toBe('Landscape 1024×768');
    });

    it('keeps a named preset\'s own short name and any other value\'s label', () => {
        const s = studio({ image_size: 'square_hd', quality: 'high' });

        expect(s.paramChipLabel(size)).toBe('Square HD');
        expect(s.paramChipLabel(quality)).toBe('High quality');
        expect(sizeOptionShort('square_hd')).toBeNull();
        expect(sizeOptionShort('auto')).toBeNull();
    });

    it('names the setting when nothing is chosen, and counts several formats', () => {
        const none = studio({});
        expect(none.paramChipLabel(ratio)).toBe(none.paramName(ratio));

        const two = studio({ aspect_ratio: '16:9' }, { batchFormats: ['16:9', '21:9'] });
        expect(two.chosenFormats()).toEqual(['16:9', '21:9']);
        expect(two.paramChipLabel(ratio)).toBe('2 formats');
        expect(two.paramLabel(ratio)).toBe('Landscape 16:9, Cinema 21:9');
    });
});
