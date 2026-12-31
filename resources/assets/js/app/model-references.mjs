/**
 * The references a model card accepts, read from its registry config.
 *
 * The studios' model picker reads it to show « Réfs 9 » on a row. It follows
 * the reading of `scripts/references-table.js` (ticket B1), and adds what the
 * picker needs to count one generation: the provider field of each zone and
 * the tools it belongs to. A change to how a zone is read goes in both.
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
            workflows: workflowsOf(config.images),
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
            workflows: workflowsOf(config.frames),
            label: 'Frames',
            limit: config.frames.limit ?? null,
            mode: framesMode(config.frames),
            // What the user may call an image: start, end, reference. Empty: the server deduces it.
            roles: Array.isArray(config.frames.roles) ? [...config.frames.roles] : [],
            kinds: mimeKinds(config.frames.mime),
        });
    }

    for (const input of config.media_inputs || []) {
        references.push({
            source: 'media_inputs',
            key: input.key,
            field: input.field || input.key,
            workflows: workflowsOf(input),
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
    const references = referencesOf(model);
    const workflows = new Set(references.flatMap((reference) => reference.workflows));

    // Zones tied to different tools never leave together: on the « All » tab
    // Kling O1 offers 2 frames (Create), 7 references (Reference) and a video
    // with 4 images (Edit), but one generation takes 7 at most, not 10.
    if (!workflows.size) {
        return fieldsTotal(references);
    }

    return Math.max(...[...workflows].map((workflow) => fieldsTotal(
        references.filter((reference) => !reference.workflows.length || reference.workflows.includes(workflow)),
    )));
}

function fieldsTotal(references) {
    const fields = new Map();

    for (const reference of references) {
        fields.set(reference.field, Math.max(fields.get(reference.field) || 0, reference.limit ?? 1));
    }

    return [...fields.values()].reduce((sum, limit) => sum + limit, 0);
}

function workflowsOf(zone) {
    return Array.isArray(zone.workflows) ? zone.workflows : [];
}

/** The kinds of file those zones take, in REFERENCE_KINDS order; a zone without a mime list takes images. */
export function referenceKinds(model) {
    const kinds = new Set(referencesOf(model).flatMap((reference) => (reference.kinds.length ? reference.kinds : ['image'])));

    return REFERENCE_KINDS.filter((kind) => kinds.has(kind));
}
