/**
 * The references a model card accepts, read from its registry config.
 *
 * One reading for two readers: `scripts/references-table.js` prints the table
 * of the catalogue, and the studios' model picker shows « Réfs 9 » on a row.
 * Had each kept its own copy, the picker could have said a model takes
 * references that the table, and the studio's own form, do not offer.
 *
 * `.mjs` so that the Node script can require it as well as Vite import it.
 */

/** The media kinds a reference zone takes, from its mime list. */
export const REFERENCE_KINDS = ['image', 'video', 'audio'];

export function mimeKinds(mime) {
    const list = Array.isArray(mime) ? mime : (mime ? [mime] : []);
    const kinds = new Set(list.map((entry) => String(entry).split('/')[0]));

    return REFERENCE_KINDS.filter((kind) => kinds.has(kind));
}

// Frames name their own use: one image is a start, a pair is a start and an
// end, a reference endpoint or mode makes them references, more are keyframes.
export function framesMode(frames) {
    if (frames.mode === 'reference' || frames.endpoint_reference || frames.reference_mode) {
        return 'référence';
    }

    const limit = frames.limit || 1;

    if (limit === 1) {
        return 'départ';
    }

    return limit === 2 ? 'départ/fin' : 'images clés';
}

/** Every zone of the card that takes a file: its main images, its frames, its media inputs. */
export function referencesOf(model) {
    const config = model?.config || {};
    const references = [];

    if (config.images) {
        references.push({
            source: 'images',
            field: config.images.field || 'images',
            label: 'Images',
            limit: config.images.limit ?? null,
            kinds: mimeKinds(config.images.mime),
        });
    }

    if (config.frames) {
        references.push({
            source: 'frames',
            // In reference mode the frames leave on that field, which a media input may name too.
            field: config.frames.reference_mode || 'frames',
            label: 'Frames',
            limit: config.frames.limit ?? null,
            mode: framesMode(config.frames),
            kinds: mimeKinds(config.frames.mime),
        });
    }

    for (const input of config.media_inputs || []) {
        references.push({
            source: 'media_inputs',
            key: input.key,
            field: input.field || input.key,
            label: input.label || input.key,
            limit: input.limit ?? null,
            kinds: mimeKinds(input.mime),
            required: Boolean(input.required),
        });
    }

    return references;
}

/**
 * The most files one generation can take: the « Réfs 9 » of the picker.
 *
 * Zones that feed the same provider field are one limit, not two: Kling 4.0's
 * frames and its reference images both leave as `image_urls`, which takes 10,
 * not 20. A zone without a limit takes one.
 */
export function referenceMax(model) {
    const fields = new Map();

    for (const reference of referencesOf(model)) {
        fields.set(reference.field, Math.max(fields.get(reference.field) || 0, reference.limit ?? 1));
    }

    return [...fields.values()].reduce((sum, limit) => sum + limit, 0);
}

/** The kinds of file those zones take, in REFERENCE_KINDS order; a zone without a mime list takes images. */
export function referenceKinds(model) {
    const kinds = new Set(referencesOf(model).flatMap((reference) => (reference.kinds.length ? reference.kinds : ['image'])));

    return REFERENCE_KINDS.filter((kind) => kinds.has(kind));
}
