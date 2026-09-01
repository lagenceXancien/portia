import { describe, expect, it } from 'vitest';
import {
    applyReasoningModeDefaults,
    normalizeReasoningForEditing,
    setReasoningProfileEnabled,
    toggleReasoningEffortOption,
} from '../../resources/assets/js/admin/model-reasoning.js';

describe('admin model reasoning configuration', () => {
    it('maps legacy always-on reasoning to the intrinsic profile', () => {
        expect(normalizeReasoningForEditing(true)).toEqual({ mode: 'intrinsic' });
        expect(normalizeReasoningForEditing(false)).toBeNull();
        expect(normalizeReasoningForEditing(null)).toBeNull();
    });

    it('keeps an explicit null tombstone when reasoning is disabled', () => {
        const capabilities = {
            reasoning: {
                mode: 'extended',
                effort: { options: ['high'] },
            },
        };

        setReasoningProfileEnabled(capabilities, false);

        expect(capabilities).toHaveProperty('reasoning', null);
    });

    it('requires an explicit mode after the capability is enabled', () => {
        const capabilities = {};

        setReasoningProfileEnabled(capabilities, true);

        expect(capabilities.reasoning).toEqual({ mode: null });
    });

    it('applies Aikeedo effort defaults and keeps their canonical order', () => {
        const reasoning = { mode: 'extended' };
        applyReasoningModeDefaults(reasoning);
        expect(reasoning.effort.options).toEqual(['low', 'medium', 'high']);

        toggleReasoningEffortOption(reasoning, 'minimal');
        toggleReasoningEffortOption(reasoning, 'xhigh');
        expect(reasoning.effort.options).toEqual([
            'minimal',
            'low',
            'medium',
            'high',
            'xhigh',
        ]);

        reasoning.mode = 'intrinsic';
        applyReasoningModeDefaults(reasoning);
        expect(reasoning).toEqual({ mode: 'intrinsic' });
    });
});
