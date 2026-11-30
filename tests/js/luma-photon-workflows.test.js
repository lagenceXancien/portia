import fs from 'node:fs';
import path from 'node:path';
import { describe, expect, it } from 'vitest';
import { activeModelConfig, adapterMatchesWorkflow } from '../../resources/assets/js/app/model-workflows.js';

/*
 * Luma's Photon models take up to four reference images, which Portia sends as
 * `image_ref`: references steer a new picture, they do not modify a source one.
 * So Photon lives in « Créer » only and is not offered in « Modifier ». These
 * read the real registry cards.
 */
const registry = JSON.parse(fs.readFileSync(path.resolve(__dirname, '../../config/registry/base.json'), 'utf8'));
const cards = registry.directory.flatMap(service => service.models || []);
const adapter = key => {
    const model = cards.find(card => card.key === key);
    if (!model) {
        throw new Error(`no registry card ${key}`);
    }

    return { key, model: { ...model, granted: true } };
};

const PHOTON = ['luma/photon-1', 'luma/photon-flash-1'];

describe('Photon dans les studios', () => {
    it.each(PHOTON)('%s est dans Créer et plus dans Modifier', key => {
        expect(adapterMatchesWorkflow(adapter(key), 'image.create')).toBe(true);
        expect(adapterMatchesWorkflow(adapter(key), 'image.edit')).toBe(false);
    });

    it.each(PHOTON)('%s garde ses quatre références, facultatives, dans Créer', key => {
        const config = activeModelConfig(adapter(key), 'image.create');

        expect(config.images.limit).toBe(4);
        expect(config.images.required).toBe(false);
    });
});
