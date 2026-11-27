import { describe, expect, it } from 'vitest';
import fs from 'node:fs';
import path from 'node:path';
import {
    activeModelConfig,
    adapterMatchesWorkflow,
    workflowAdapters,
} from '../../resources/assets/js/app/model-workflows.js';
import { referencesOf } from '../../resources/assets/js/app/model-references.mjs';

// Recette #445: SD Ultra takes a reference image and a strength in Create, but
// it is not an Edit model. The Edit action of a result sends `source_image_id`,
// which only the fal adapter reads: offered for Edit, SD Ultra would reserve
// credits and run a text-to-image that ignores the source.
const root = path.resolve(__dirname, '../..');
const registry = JSON.parse(fs.readFileSync(path.join(root, 'config/registry/base.json'), 'utf8'));
const adapters = registry.directory
    .flatMap(service => (service.models || []).map(model => ({ model: { ...model, granted: true } })))
    .filter(adapter => adapter.model.type === 'image');
const ultra = adapters.find(adapter => adapter.model.key === 'sd-ultra');

describe('SD Ultra in the studios', () => {
    it('is a Create model and not an Edit model', () => {
        expect(ultra).toBeDefined();
        expect(adapterMatchesWorkflow(ultra, 'image.create', 'image')).toBe(true);
        expect(adapterMatchesWorkflow(ultra, 'image.edit', 'image')).toBe(false);
    });

    it('is not among the models the Edit action can choose from', () => {
        const editors = workflowAdapters(adapters, 'image.edit', 'image').map(adapter => adapter.model.key);

        expect(editors.length).toBeGreaterThan(0);
        expect(editors).not.toContain('sd-ultra');
    });

    it('still shows its one-image reference zone in Create, from the registry alone', () => {
        const config = activeModelConfig(ultra, 'image.create', 'image');

        expect(referencesOf({ config })).toEqual([
            expect.objectContaining({ source: 'images', limit: 1, kinds: ['image'] }),
        ]);
    });

    it('offers the strength slider in Create: the field is not tied to the Edit workflow', () => {
        const config = activeModelConfig(ultra, 'image.create', 'image');
        const strength = (config.params || []).find(field => field.key === 'strength');

        expect(strength).toMatchObject({ type: 'number', min: 0, max: 1 });
    });
});
