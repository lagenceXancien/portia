import { describe, expect, it } from 'vitest';
import fs from 'node:fs';
import path from 'node:path';
import { referencesOf } from '../../resources/assets/js/app/model-references.mjs';

const registry = JSON.parse(fs.readFileSync(path.resolve(__dirname, '../../config/registry/base.json'), 'utf8'));
const seedance = registry.directory.flatMap(service => service.models || []).find(model => model.key === 'bytedance/seedance-2.5');
const framesOf = model => referencesOf(model).find(reference => reference.source === 'frames');

describe('referencesOf and the roles of a card (#443)', () => {
    it('exposes the roles the real Seedance 2.5 card lets the user give', () => {
        expect(framesOf(seedance).roles).toEqual(['start', 'end', 'reference']);
    });

    it('exposes none for a card without roles, so the server keeps deducing', () => {
        const other = registry.directory.flatMap(service => service.models || [])
            .find(model => model.key !== 'bytedance/seedance-2.5' && model.config?.frames);

        expect(framesOf(other).roles).toEqual([]);
        expect(framesOf({ config: { frames: { roles: 'start' } } }).roles).toEqual([]);
    });
});
