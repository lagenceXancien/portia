import { describe, expect, it } from 'vitest';
import fs from 'node:fs';
import path from 'node:path';

const root = path.resolve(__dirname, '../..');
const registry = JSON.parse(fs.readFileSync(path.join(root, 'config/registry/base.json'), 'utf8'));

const models = registry.directory
    .flatMap(service => service.models || [])
    .filter(model => model.type === 'image' || model.type === 'video');

// Every reference form a model can declare: images, frames, each media input.
const references = models.flatMap(model => {
    const config = model.config || {};
    const forms = [];

    if (config.images) forms.push({ key: `${model.key} images`, form: config.images });
    if (config.frames) forms.push({ key: `${model.key} frames`, form: config.frames });
    for (const input of config.media_inputs || []) {
        forms.push({ key: `${model.key} media_inputs.${input.key}`, form: input });
    }

    return forms;
});

/**
 * Le tableau des références (qa:references) lit ces champs tels quels :
 * une limite est un nombre de fichiers, le type vient du mime.
 */
describe('the references each model accepts', () => {
    it('covers the image and video catalogue', () => {
        expect(models.length).toBeGreaterThan(0);
        expect(references.length).toBeGreaterThan(0);
    });

    it('gives a positive whole limit when it gives one', () => {
        const offenders = references
            .filter(({ form }) => form.limit !== undefined && !(Number.isInteger(form.limit) && form.limit > 0))
            .map(({ key, form }) => `${key}: ${JSON.stringify(form.limit)}`);

        expect(offenders).toEqual([]);
    });

    it('accepts only image, video or audio files', () => {
        const offenders = references.flatMap(({ key, form }) => {
            if (form.mime === undefined) return [];
            const mimes = Array.isArray(form.mime) ? form.mime : [form.mime];

            return mimes
                .filter(mime => typeof mime !== 'string' || !/^(image|video|audio)\//.test(mime))
                .map(mime => `${key}: ${JSON.stringify(mime)}`);
        });

        expect(offenders).toEqual([]);
    });
});
