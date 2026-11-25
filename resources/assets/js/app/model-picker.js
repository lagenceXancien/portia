'use strict';

import { pins } from '../base/pin';
import { lastUsed } from './last-used';
import { __ } from '../base/translate.js';
import { framesMode, referenceKinds, referenceMax } from './model-references.mjs';

/**
 * Le sélecteur de modèles, à la logique Magnific : une recherche, trois
 * filtres (fournisseur, fonctions, idéal pour), « À la une » par rang, puis
 * tous les modèles groupés par marque et repliables.
 *
 * Rien n'est déduit du nom d'un modèle : tout vient de `config.product` du
 * registre (family, features, badges, rank, workflows). L'ancien filtrage
 * par usage devient le filtre « Idéal pour ».
 *
 * Les fonctions pures servent au Visual Studio (React) ; les Studios Image,
 * Vidéo et Musique ont la modale « models » de V5.
 */

const FEATURED_LIMIT = 6;

/** Libellés français des fonctions du registre ; le jeton humanisé sinon. */
const FEATURE_LABELS = {
    'text-to-image': 'Text to image',
    'text-to-video': 'Text to video',
    'image-to-video': 'Image to video',
    'image-to-image': 'Image to image',
    'video-to-video': 'Video to video',
    'image-edit': 'Image editing',
    'instruction-edit': 'Instruction-based editing',
    'edit-video': 'Video editing',
    'mask': 'Brush mask',
    'references': 'References',
    'reference-image': 'Image reference',
    'reference-video': 'Video reference',
    'reference-to-video': 'Reference to video',
    'multi-reference': 'Multiple references',
    'style-reference': 'Style reference',
    'image-reference': 'Image reference',
    'video-reference': 'Video reference',
    'start-end-frame': 'Start and end images',
    'elements': 'Elements',
    'multi-image': 'Multiple images',
    'multi-output': 'Multiple outputs',
    'audio': 'Audio',
    'video-audio-lipsync': 'Lip sync',
    'lip-sync': 'Lip sync',
    'audio-driven': 'Audio-driven',
    'audio-for-video': 'Audio for video',
    'video-sound-effects': 'Sound effects',
    'sound-effects': 'Sound effects',
    'music-generation': 'Music',
    'vocals': 'Vocals',
    'lyrics': 'Lyrics',
    'instrumental': 'Instrumental',
    '4k': '4K',
    'image-upscale': 'Upscaling',
    'video-upscale': 'Video upscaling',
    'enhance': 'Enhancement',
    'face-enhancement': 'Face enhancer',
    'skin-enhance': 'Skin enhancement',
    'retouching': 'Retouching',
    'background-removal': 'Background removal',
    'object-removal': 'Object removal',
    'fast': 'Fast',
    'pro-quality': 'Pro quality',
    'pro-mode': 'Pro mode',
    'design-system': 'Brand guidelines',
    'palette': 'Palette',
    'typography': 'Typography',
    'svg': 'SVG',
    'text-to-vector': 'Vector',
    'tiling': 'Repeatable pattern',
    'transparent-output': 'Transparent background',
    'product-photography': 'Product photo',
    'fashion': 'Fashion',
    'virtual-tryon': 'Virtual try-on',
    'video-swap': 'Replace in video',
    'motion-control': 'Motion control',
    'scene-generation': 'Scene generation',
    'commercial-safe': 'Commercial use',
    'lora': 'LoRA',
    'moodboard': 'Moodboard',
    'batch': 'Batch',
    'loop': 'Loop',
    'promptless': 'No prompt',
    'utility': 'Utility',
    'strength': 'Adjustable strength',
    'image-guidance': 'Image guidance',
};

/** Premier mot d'une famille → marque affichée. */
const BRANDS = {
    kling: 'Kling',
    flux: 'FLUX',
    imagen: 'Google',
    veo: 'Google',
    nano: 'Google',
    google: 'Google',
    gpt: 'OpenAI',
    openai: 'OpenAI',
    seedream: 'Seedream',
    seedance: 'Seedance',
    recraft: 'Recraft',
    ideogram: 'Ideogram',
    minimax: 'Minimax',
    wan: 'Wan',
    hunyuan: 'Hunyuan',
    pika: 'Pika',
    pixverse: 'PixVerse',
    krea: 'Krea',
    topaz: 'Topaz',
    reve: 'Reve',
    aurasr: 'AuraSR',
    luma: 'Luma',
    runway: 'Runway',
    veed: 'VEED',
    musetalk: 'MuseTalk',
    sync: 'Sync',
};

export function featureLabel(token) {
    if (FEATURE_LABELS[token]) {
        return __(FEATURE_LABELS[token]);
    }

    const text = String(token || '').replace(/[-_]+/g, ' ').trim();
    return text.charAt(0).toUpperCase() + text.slice(1);
}

export function adapterProduct(adapter) {
    return adapter?.model?.config?.product || {};
}

export function adapterFeatures(adapter) {
    return adapterProduct(adapter).features || [];
}

/**
 * La marque : le fabricant que nomme le registre (`config.product.brand`,
 * « Kuaishou » pour Kling). Sans elle, elle se déduit de la famille
 * (« FLUX.1 [pro] » → FLUX, « Nano Banana Pro » → Google) ; une famille qui
 * n'est pas une marque — « Background Remover » — reste un groupe à son nom
 * complet.
 */
export function adapterBrand(adapter) {
    const brand = String(adapterProduct(adapter).brand || '').trim();
    if (brand) {
        return brand;
    }

    const family = String(adapterProduct(adapter).family || '').trim();
    const provider = String(adapter?.model?.provider?.name || adapter?.model?.provider || adapter?.name || '').trim();
    const first = (family || provider).split(/[\s.]+/)[0]?.toLowerCase() || '';

    if (BRANDS[first]) {
        return BRANDS[first];
    }

    return family || provider || __('Other providers');
}

/** En retrait (exigence 8) : toujours utilisable, plus mis en avant. */
export function adapterRetired(adapter) {
    return Boolean(adapter?.model?.attributes?.deprecated);
}

export const RETIRED_GROUP = 'Retired';

export function adapterRank(adapter) {
    const rank = Number(adapterProduct(adapter).rank);
    return Number.isFinite(rank) ? rank : 100;
}

export function byRankThenName(left, right) {
    return Number(adapterRetired(left)) - Number(adapterRetired(right))
        || adapterRank(left) - adapterRank(right)
        || String(left.model?.name || '').localeCompare(String(right.model?.name || ''), 'fr');
}

/** Le modèle accepte au moins une entrée média : c'est le « Réfs » de Magnific. */
export function configAcceptsReferences(config) {
    return Boolean(config?.images || config?.frames || (config?.media_inputs || []).length > 0);
}

/** Les pastilles à droite d'une ligne : faits du registre, rien d'inventé. */
export function adapterChips(adapter, acceptsReferences) {
    const chips = [];
    const features = new Set(adapterFeatures(adapter));

    if (acceptsReferences) {
        chips.push(__('Refs'));
    }

    if (features.has('mask')) {
        chips.push(__('Mask'));
    }

    if (features.has('4k')) {
        chips.push('4K');
    }

    if (features.has('fast') || adapter.model?.attributes?.turbo) {
        chips.push(__('Fast'));
    }

    return chips;
}

/** Filtres de la barre : marque, fonction, usage ; `workflowsOf` dit les usages d'un modèle. */
export function matchesPickerFilters(adapter, filters, workflowsOf) {
    if (filters.brand && adapterBrand(adapter) !== filters.brand) {
        return false;
    }

    if (filters.feature && !adapterFeatures(adapter).includes(filters.feature)) {
        return false;
    }

    if (filters.bestFor && !(workflowsOf(adapter) || []).includes(filters.bestFor)) {
        return false;
    }

    return true;
}

export function pickerBrandOptions(adapters) {
    const brands = new Map();
    adapters.forEach(adapter => {
        const brand = adapterBrand(adapter);
        brands.set(brand, (brands.get(brand) || 0) + 1);
    });

    return [...brands.entries()]
        .sort((left, right) => left[0].localeCompare(right[0], 'fr'))
        .map(([key, count]) => ({ key, label: key, count }));
}

export function pickerFeatureOptions(adapters) {
    const counts = new Map();
    adapters.forEach(adapter => {
        adapterFeatures(adapter).forEach(token => counts.set(token, (counts.get(token) || 0) + 1));
    });

    return [...counts.entries()]
        .map(([key, count]) => ({ key, label: featureLabel(key), count }))
        .sort((left, right) => left.label.localeCompare(right.label, 'fr'));
}

/**
 * Les mieux classés du registre, ceux du forfait d'abord, une seule entrée
 * par famille : sans cela cinq variantes Ideogram occupaient toute la
 * sélection.
 */
export function featuredAdapters(adapters, limit = FEATURED_LIMIT) {
    const seen = new Set();

    return [...adapters]
        .filter(adapter => adapterRank(adapter) < 100 && !adapterRetired(adapter))
        .sort((left, right) => Number(Boolean(right.model?.granted)) - Number(Boolean(left.model?.granted)) || byRankThenName(left, right))
        .filter(adapter => {
            const family = adapterProduct(adapter).family || adapter.model?.key;
            if (seen.has(family)) {
                return false;
            }
            seen.add(family);
            return true;
        })
        .slice(0, limit);
}

/**
 * La famille d'un modèle : « Kling 3.0 » pour Standard, Pro et 4K.
 *
 * C'est ce qui porte les niveaux qu'on demandait de pouvoir choisir. Une carte
 * sans famille reste seule sous sa marque.
 */
export function adapterFamily(adapter) {
    return String(adapterProduct(adapter).family || '').trim() || adapterBrand(adapter);
}

/**
 * Les modèles groupés par famille, la mieux classée d'abord.
 *
 * Groupés par marque, les trois niveaux de Kling 3.0 étaient dispersés parmi
 * les neuf entrées de Kling, et rien ne disait qu'ils étaient les niveaux d'un
 * même modèle. La marque reste le filtre « Fournisseur ».
 */
export function groupAdaptersByFamily(adapters) {
    const groups = new Map();

    adapters.forEach(adapter => {
        const family = adapterFamily(adapter);

        if (!groups.has(family)) {
            groups.set(family, { key: family, label: family, brand: adapterBrand(adapter), adapters: [] });
        }

        groups.get(family).adapters.push(adapter);
    });

    return [...groups.values()]
        .map(group => ({ ...group, adapters: [...group.adapters].sort(byRankThenName) }))
        .sort((left, right) => byRankThenName(left.adapters[0], right.adapters[0])
            || left.label.localeCompare(right.label, 'fr'));
}

export function groupAdaptersByBrand(adapters) {
    const groups = new Map();

    const retired = { key: '_retired', label: __(RETIRED_GROUP), adapters: [] };

    adapters.forEach(adapter => {
        if (adapterRetired(adapter)) {
            retired.adapters.push(adapter);
            return;
        }

        const brand = adapterBrand(adapter);
        if (!groups.has(brand)) {
            groups.set(brand, { key: brand, label: brand, adapters: [] });
        }
        groups.get(brand).adapters.push(adapter);
    });

    const sorted = [...groups.values()].sort((left, right) => left.label.localeCompare(right.label, 'fr'));

    // Les modèles en retrait ferment la liste, dans un seul groupe : là pour qui les cherche.
    return retired.adapters.length ? [...sorted, retired] : sorted;
}

/**
 * The line a card belongs to: its family without the version, « Kling 4.0 »,
 * « Kling O3 » and « Kling 2.6 Pro » are all Kling; « FLUX.1 [pro] » is FLUX.
 * A card without a family is read from its name the same way.
 */
export function adapterLine(adapter) {
    const text = String(adapterProduct(adapter).family || adapter?.model?.name || '').trim();
    const words = text.split(/\s+/);
    const head = words[0].replace(/\.\d.*$/, '');

    if (head && head !== words[0]) {
        return head;
    }

    const cut = words.findIndex((word, index) => index > 0 && /^[A-Za-z]?\d/.test(word));

    return cut > 0 ? words.slice(0, cut).join(' ') : (text || adapterBrand(adapter));
}

/** The release month of the registry (YYYY-MM), or '' when the card has none. */
export function adapterReleased(adapter) {
    const released = String(adapterProduct(adapter).released || '');

    return /^\d{4}-\d{2}$/.test(released) ? released : '';
}

const familyKey = adapter => String(adapterProduct(adapter).family || adapter?.model?.key || '');

/** The version number a card states (« 2.2 » of « Wan 2.2 5B », « 3.0 » of « Kling 3.0 Turbo Pro »), as numbers; [] when it states none. */
function versionNumbers(adapter) {
    const product = adapterProduct(adapter);
    const text = [product.version, product.family, adapter?.model?.name].find(value => /\d/.test(String(value || '')));
    const found = String(text || '').match(/\d+(?:\.\d+)*/);

    return found ? found[0].split('.').map(Number) : [];
}

/** Whether `left` states a lower version than `right`; false when either states none. */
function olderVersion(left, right) {
    const [a, b] = [versionNumbers(left), versionNumbers(right)];

    if (!a.length || !b.length) {
        return false;
    }

    for (let index = 0; index < Math.max(a.length, b.length); index++) {
        const difference = (a[index] || 0) - (b[index] || 0);
        if (difference) {
            return difference < 0;
        }
    }

    return false;
}

/**
 * The studios' picker: maker, then line, the newest first, the older versions
 * folded away.
 *
 * Inside a line, a card is dated by its own release month, else by its
 * family's (Kling 4.0 Edit is as new as Kling 4.0); undated cards come after
 * dated ones, retired ones last. The line's current version is the family of
 * its first card; every other card is a previous version, unless it is
 * undated and states a version at least as high (a Wan 3.0 that has no
 * month yet is not a previous version of Wan 2.2). A line with no date at
 * all folds nothing.
 *
 * Current and previous are decided on the whole list, before the search: a
 * search for « 2.6 » shows Kling 2.6 among the previous versions, opened,
 * rather than promoting it.
 *
 * `open` holds the keys of the sections that are open. While searching,
 * every section that has a match is open and the others are left out.
 * `selected` marks the sections that hold `selectedKey`, which the picker
 * opens when it opens.
 */
export function groupPickerAdapters(adapters, { query = '', matches = () => true, open = new Set(), selectedKey = null } = {}) {
    const searching = String(query || '').trim() !== '';
    const familyReleased = new Map();

    adapters.forEach(adapter => {
        const released = adapterReleased(adapter);
        if (released > (familyReleased.get(familyKey(adapter)) || '')) {
            familyReleased.set(familyKey(adapter), released);
        }
    });

    const releasedOf = adapter => adapterReleased(adapter) || familyReleased.get(familyKey(adapter)) || '';
    // Months compare as text, newest first; '' sorts below every month, so undated cards follow.
    const newestFirst = (left, right) => Number(adapterRetired(left)) - Number(adapterRetired(right))
        || releasedOf(right).localeCompare(releasedOf(left))
        || byRankThenName(left, right);

    const brands = new Map();
    adapters.forEach(adapter => {
        const brand = adapterBrand(adapter);
        const line = adapterLine(adapter);

        if (!brands.has(brand)) {
            brands.set(brand, new Map());
        }

        const lines = brands.get(brand);
        if (!lines.has(line)) {
            lines.set(line, []);
        }

        lines.get(line).push(adapter);
    });

    const holds = cards => selectedKey !== null && cards.some(adapter => adapter.model?.key === selectedKey);
    const results = [];
    const groups = [];

    [...brands.entries()]
        .sort((left, right) => left[0].localeCompare(right[0], 'fr'))
        .forEach(([brand, lines]) => {
            const brandKey = `brand:${brand}`;
            const shownLines = [...lines.entries()]
                .map(([line, cards]) => {
                    const sorted = [...cards].sort(newestFirst);
                    const lead = sorted[0];
                    // Another family is an older version when it is dated, or when it
                    // states a lower version; an undated Wan 3.0 is not older than Wan 2.2.
                    const older = adapter => familyKey(adapter) !== familyKey(lead)
                        && (releasedOf(adapter) !== '' || !versionNumbers(adapter).length || olderVersion(adapter, lead));
                    // An undated line says nothing of which version came first: nothing is folded.
                    const current = sorted.filter(adapter => (!releasedOf(lead) || !older(adapter))
                        && (!adapterRetired(adapter) || adapterRetired(lead)));
                    const previous = sorted.filter(adapter => !current.includes(adapter));
                    const key = `line:${brand}/${line}`;

                    return {
                        key,
                        label: line,
                        released: releasedOf(lead),
                        current: current.filter(matches),
                        previous: previous.filter(matches),
                        previousKey: `${key}#previous`,
                        previousOpen: searching || open.has(`${key}#previous`),
                        previousSelected: holds(previous),
                    };
                })
                .filter(line => line.current.length || line.previous.length)
                .sort((left, right) => right.released.localeCompare(left.released)
                    || left.label.localeCompare(right.label, 'fr'));

            if (!shownLines.length) {
                return;
            }

            const cards = shownLines.flatMap(line => [...line.current, ...line.previous]);
            const brandOpen = searching || open.has(brandKey);

            groups.push({ key: brandKey, label: brand, open: brandOpen, selected: holds(cards), count: cards.length, lines: shownLines });

            if (brandOpen) {
                shownLines.forEach(line => results.push(...line.current, ...(line.previousOpen ? line.previous : [])));
            }
        });

    return {
        groups,
        // In the order the picker shows them: what Enter picks from.
        results,
        pinned: searching ? [] : adapters.filter(adapter => adapter.pinned && adapter.model?.granted),
    };
}

/** The maker's logo the registry gives the card (assets/icons/monochrome), else its own icon. */
export function adapterLogo(adapter) {
    return adapter?.model?.provider?.icon || adapter?.model?.icon || adapter?.icon || null;
}

/** Recommended by the administrator (Models › a model › Recommended): the picker's first row. */
export function adapterRecommended(adapter) {
    return Boolean(adapter?.model?.attributes?.recommended);
}

/** The longest clip the card offers, in seconds, from its duration setting; 0 when it has none. */
export function adapterMaxDuration(config) {
    const duration = (config?.params || []).find(param => param?.key === 'duration');
    if (!duration) {
        return 0;
    }

    const values = [duration.max, ...(duration.options || []).map(option => option?.value)]
        .map(value => parseInt(String(value ?? ''), 10))
        .filter(Number.isFinite);

    return values.length ? Math.max(...values) : 0;
}

/** The card makes the sound with the picture: a sound switch in its settings, or the « audio » feature. */
export function adapterHasSound(adapter, config = adapter?.model?.config) {
    return (config?.params || []).some(param => param?.key === 'generate_audio')
        || adapterFeatures(adapter).includes('audio');
}

/**
 * At most three facts in plain words (Design V2, 25/11): « Up to 9 images »
 * rather than « Refs 9 », the start and end images, the sound, the length.
 */
export function adapterPlainTags(adapter, config = adapter?.model?.config || {}) {
    const features = new Set(adapterFeatures(adapter));
    const tags = [];
    // A pair of frames is a start and an end image, not two references (Hailuo H3, Wan 3.0).
    const startEnd = features.has('start-end-frame') || (config.frames && framesMode(config.frames) === 'départ/fin');
    const rest = startEnd && config.frames && !config.frames.reference_mode ? { ...config, frames: undefined } : config;
    const references = referenceMax({ config: rest });
    const kinds = referenceKinds({ config: rest });

    if (startEnd) {
        tags.push({ key: 'frames', label: __('Start and end images') });
    }

    if (references > 1) {
        tags.push(kinds.length === 1 && kinds[0] === 'image'
            ? { key: 'refs', label: __('Up to :count images').replace(':count', references) }
            : { key: 'refs', label: __('Up to :count reference files').replace(':count', references) });
    } else if (references === 1 && !features.has('start-end-frame')) {
        tags.push({ key: 'refs', label: kinds[0] === 'video' ? __('From a video') : __('From an image') });
    }

    if (adapterHasSound(adapter, config)) {
        tags.push({ key: 'sound', label: __('Sound included') });
    }

    const seconds = adapterMaxDuration(config);
    if (seconds > 0) {
        tags.push({ key: 'duration', label: __('Up to :count s').replace(':count', seconds) });
    }

    if (features.has('4k')) {
        tags.push({ key: '4k', label: __('Up to 4K') });
    }

    if (features.has('mask')) {
        tags.push({ key: 'mask', label: __('Brush editing') });
    }

    if (features.has('fast') || adapter?.model?.attributes?.turbo) {
        tags.push({ key: 'fast', label: __('Fast') });
    }

    return tags.slice(0, 3);
}

/** « New » for two months after the release month of the registry. */
export function adapterIsNew(adapter, now = new Date()) {
    const released = adapterReleased(adapter);
    if (!released) {
        return false;
    }

    const limit = new Date(now.getFullYear(), now.getMonth() - 2, 1);
    const cut = `${limit.getFullYear()}-${String(limit.getMonth() + 1).padStart(2, '0')}`;

    return released >= cut;
}

/** The filters above the list, in what one wants to do; a filter shows only when it narrows the list. */
export function pickerFilters(adapters, configOf = adapter => adapter?.model?.config || {}) {
    const product = adapter => adapterProduct(adapter);
    const definitions = [
        {
            key: 'text', label: __('From a text'), icon: 'ti-align-left',
            test: adapter => adapterFeatures(adapter).some(token => /^text-to-/.test(token))
                || (product(adapter).required_inputs || []).includes('prompt'),
        },
        {
            key: 'image', label: __('From an image'), icon: 'ti-photo',
            test: adapter => adapterFeatures(adapter).some(token => ['image-to-video', 'image-to-image', 'image-edit', 'start-end-frame'].includes(token)),
        },
        {
            key: 'refs', label: __('With references'), icon: 'ti-stack-2',
            test: adapter => referenceMax({ config: configOf(adapter) }) > 1,
        },
        {
            key: 'sound', label: __('With sound'), icon: 'ti-volume',
            test: adapter => adapterHasSound(adapter, configOf(adapter)),
        },
    ];

    return definitions.filter(filter => {
        const count = adapters.filter(filter.test).length;
        return count > 0 && count < adapters.length;
    });
}

/**
 * The V2 list: one row per line of every maker, newest line first, its older
 * versions one click away; no maker to unfold. The grouping itself stays
 * groupPickerAdapters().
 */
export function pickerLines(adapters, options = {}) {
    const brands = new Set(adapters.map(adapter => `brand:${adapterBrand(adapter)}`));
    const open = new Set([...(options.open || []), ...brands]);
    const grouped = groupPickerAdapters(adapters, { ...options, open });

    const selectedKey = options.selectedKey ?? null;
    // One row per family (25/11): its newest card leads, every other one, a
    // variant of the same version (Hailuo H3 beside H3 Max) or an older
    // version, folds under it.
    const lines = grouped.groups
        .flatMap(group => group.lines.map(line => {
            const cards = [...line.current, ...line.previous];
            const others = cards.slice(1);

            return {
                ...line,
                brand: group.label,
                current: cards.slice(0, 1),
                previous: others,
                previousSelected: selectedKey !== null && others.some(adapter => adapter.model?.key === selectedKey),
            };
        }))
        .filter(line => line.current.length)
        .sort((left, right) => right.released.localeCompare(left.released)
            || left.label.localeCompare(right.label, 'fr'));

    return {
        ...grouped,
        lines,
        // In the order the rows show: what Enter picks from.
        results: lines.flatMap(line => [...line.current, ...(line.previousOpen ? line.previous : [])]),
    };
}

const OPEN_GROUPS_KEY = 'studio.models.open';

function readOpenGroups() {
    try {
        const saved = JSON.parse(window.localStorage.getItem(OPEN_GROUPS_KEY) || '[]');

        return new Set(Array.isArray(saved) ? saved.filter(key => typeof key === 'string') : []);
    } catch {
        return new Set();
    }
}

function writeOpenGroups(open) {
    try {
        window.localStorage.setItem(OPEN_GROUPS_KEY, JSON.stringify([...open]));
    } catch {
        // Private window or blocked storage: the groups are open for this visit only.
    }
}

// Literal calls, so that the locale build finds the three words.
const kindLabel = kind => ({ image: __('Image'), video: __('Video'), audio: __('Audio') })[kind];

/**
 * The studios' « models » modal (studio-models-modal.twig), spread into
 * Imagine, Video and Music. The host provides workflowAdapters(),
 * search(query, adapter, 'adapter'), chooseAdapter(), adapter and query;
 * activeModelConfig() when it has one, so that the references counted are
 * those its own form offers.
 */
export function studioModelPickerBindings() {
    return {
        pickerOpen: readOpenGroups(),
        // What the user chose to keep open, apart from what the picker opened itself.
        pickerSaved: readOpenGroups(),
        pickerHover: null,
        // The filter chip above the list (Design V2): '' is « All ».
        pickerFilter: '',

        /** The configuration the row describes: the one the studio's own form offers, when it has one. */
        pickerConfig(adapter) {
            return this.activeModelConfig?.(adapter) || adapter?.model?.config || {};
        },

        pickerFilterOptions() {
            return pickerFilters(this.workflowAdapters(), adapter => this.pickerConfig(adapter));
        },

        groupedWorkflowAdapters(query = this.query) {
            const filter = this.pickerFilterOptions().find(option => option.key === this.pickerFilter);
            const grouped = pickerLines(this.workflowAdapters(), {
                query,
                matches: adapter => this.pickerMatches(query, adapter) && (!filter || filter.test(adapter)),
                open: this.pickerOpen,
                selectedKey: this.adapter?.model?.key || null,
            });
            const searching = String(query || '').trim() !== '';

            return {
                ...grouped,
                // At most three, those of the plan first; not while searching or filtering.
                recommended: searching || filter ? [] : this.workflowAdapters()
                    .filter(adapterRecommended)
                    .sort((left, right) => Number(Boolean(right.model?.granted)) - Number(Boolean(left.model?.granted)))
                    .slice(0, 3),
            };
        },

        adapterLogo(adapter) {
            return adapterLogo(adapter);
        },

        adapterBrand(adapter) {
            return adapterBrand(adapter);
        },

        adapterTags(adapter) {
            return adapterPlainTags(adapter, this.pickerConfig(adapter));
        },

        adapterIsNew(adapter) {
            return adapterIsNew(adapter);
        },

        /** « ByteDance · July 2026 »: the maker and the release month, in the page's language. */
        adapterByline(adapter) {
            const released = adapterReleased(adapter);
            const month = released
                ? new Date(Number(released.slice(0, 4)), Number(released.slice(5, 7)) - 1, 1)
                    .toLocaleDateString(document.documentElement.lang || undefined, { month: 'long', year: 'numeric' })
                : '';

            return [adapterBrand(adapter), month].filter(Boolean).join(' · ');
        },

        /** What the preview says the model accepts, in a sentence. */
        adapterAccepts(adapter) {
            const config = this.pickerConfig(adapter);
            const count = referenceMax({ config });
            const kinds = referenceKinds({ config });

            if (!count) {
                return __('A text');
            }

            if (kinds.length === 1 && kinds[0] === 'image') {
                return count === 1
                    ? __('A text, or a text and an image')
                    : __('A text, then up to :count images').replace(':count', count);
            }

            return __('A text, then up to :count files (:kinds)')
                .replace(':count', count)
                .replace(':kinds', kinds.map(kindLabel).join(', ').toLowerCase());
        },

        adapterDuration(adapter) {
            const seconds = adapterMaxDuration(this.pickerConfig(adapter));

            return seconds > 0 ? __('Up to :count seconds').replace(':count', seconds) : '';
        },

        adapterSound(adapter) {
            return adapterHasSound(adapter, this.pickerConfig(adapter));
        },

        /** The studio's own search, or the maker, line or version the row shows. */
        pickerMatches(query, adapter) {
            const needle = String(query || '').trim().toLowerCase();

            if (!needle || this.search(needle, adapter, 'adapter')) {
                return true;
            }

            return [adapterBrand(adapter), adapterLine(adapter), adapterProduct(adapter).version]
                .some(value => typeof value === 'string' && value.toLowerCase().includes(needle));
        },

        togglePickerGroup(key) {
            const open = new Set(this.pickerOpen);
            open.has(key) ? open.delete(key) : open.add(key);
            this.pickerOpen = open;

            // Only what the user opened or closed is written down: the selected
            // model's sections, opened for this visit, do not follow along.
            const saved = new Set(this.pickerSaved);
            open.has(key) ? saved.add(key) : saved.delete(key);
            this.pickerSaved = saved;
            writeOpenGroups(saved);
        },

        /** Enter in the search box: the first model the search shows that the plan includes. */
        pickFirstAdapter(query = this.query) {
            if (!String(query || '').trim()) {
                return null;
            }

            const first = this.groupedWorkflowAdapters(query).results.find(adapter => adapter.model?.granted) || null;
            if (first) {
                this.chooseAdapter(first);
            }

            return first;
        },

        /** The version beside the name, unless the name already says it. */
        adapterVersion(adapter) {
            const version = String(adapterProduct(adapter).version || '').trim();

            return version && !String(this.adapterDisplayName(adapter) || '').includes(version) ? version : '';
        },

        /** At most two chips here, the cost is the third: the references, and the kinds of file they take. */
        adapterRowChips(adapter) {
            const config = this.activeModelConfig?.(adapter) || adapter?.model?.config || {};
            const count = referenceMax({ config });

            if (!count) {
                return [{ key: 'refs', label: __('No refs') }];
            }

            return [
                { key: 'refs', label: __('Refs :count').replace(':count', count) },
                { key: 'kinds', label: referenceKinds({ config }).map(kindLabel).join(' · ') },
            ];
        },

        previousVersionsLabel(count) {
            return count === 1
                ? __('1 other version')
                : __(':n other versions').replace(':n', count);
        },

        /** The side panel's model: the row under the pointer, else the selected one. */
        pickerDetail() {
            return this.pickerHover || this.adapter || null;
        },

        /** On opening: the sections that hold the selected model open, for this visit. */
        openSelectedGroups() {
            const open = new Set(this.pickerOpen);

            // The selected model folded under its family's lead: that family opens.
            this.groupedWorkflowAdapters('').lines
                .filter(line => line.previousSelected)
                .forEach(line => open.add(line.previousKey));

            this.pickerOpen = open;
        },

        /** On opening: the selected model's row in view, once its section is open. */
        revealSelectedAdapter(root) {
            const key = this.adapter?.model?.key;
            const row = key ? [...root.querySelectorAll('[data-model-key]')].find(element => element.dataset.modelKey === key) : null;

            row?.scrollIntoView?.({ block: 'nearest' });
        },

        /** The modal opens by gaining `open` (base/modal.js), with no event of its own. */
        watchModelPicker(element) {
            const observer = new MutationObserver(() => {
                if (element.classList.contains('open') && !element.dataset.pickerShown) {
                    element.dataset.pickerShown = '1';
                    this.pickerHover = null;
                    this.openSelectedGroups();
                    this.$nextTick(() => this.revealSelectedAdapter(element));
                } else if (!element.classList.contains('open')) {
                    delete element.dataset.pickerShown;
                }
            });

            observer.observe(element, { attributes: true, attributeFilter: ['class'] });
        },
    };
}

/**
 * On reusing a creation: says whether its model is no longer offered, or
 * retired, so a Remix never changes tool in silence.
 */
export function reviseNotice(original, modelKey, chosenName) {
    if (!original) {
        return __('Created with :model, which is no longer available. Its settings carry over to :chosen.')
            .replace(':model', modelKey).replace(':chosen', chosenName);
    }

    if (adapterRetired(original)) {
        return __(':name is retired: you can still use it, but a newer model will often do better.')
            .replace(':name', original.model?.name || modelKey);
    }

    return null;
}

/**
 * Model selection shared by the chat composer and the preset wizard.
 *
 * Spread into an Alpine component that provides `adapters`, `adapter` and
 * `config.model`; an `assistant`, when present, scopes the remembered choice to
 * that assistant.
 *
 * This exists as a module rather than as two copies because both pickers must
 * remember the same choice — they write the same `chat.model` key, and a user
 * who picks a model in one expects the other to open on it. A comment could not
 * hold that agreement together.
 */
export const modelPicker = {
    /**
     * A model the page's own subject nominates — the preset's recommendation.
     * Set it before findModel() runs; pages without one leave it null.
     */
    recommendation: null,

    /**
     * The model this page should open on: an explicit `?model=` first, then the
     * subject's recommendation, then the last one the user chose, then the
     * assistant's or the configured default.
     */
    findModel() {
        let url = new URL(window.location.href);
        let m = url.searchParams.get('model');

        if (m) {
            let adapter = this.findAdapter(m);

            if (adapter) {
                return adapter.model.key;
            }
        }

        // Above last-used, because last-used here is whatever the user picked
        // in some unrelated chat, and the preset's author knows what their
        // prompt needs. Below `?model=`, which is this visit's own intent.
        if (this.recommendation) {
            let adapter = this.findAdapter(this.recommendation);

            // A recommendation the workspace cannot use is not an error to
            // report — it just does not apply, so the chain carries on.
            if (adapter && adapter.model.granted) {
                return adapter.model.key;
            }
        }

        const savedModel = lastUsed.getLastUsed(this.modelNamespace());
        if (savedModel) {
            let adapter = this.findAdapter(savedModel);
            if (adapter) {
                return adapter.model.key;
            }
        }

        return this.assistant?.model || this.config.model;
    },

    modelNamespace() {
        let namespace = 'chat.model';

        if (this.assistant) {
            namespace += '.' + this.assistant.id;
        }

        return namespace;
    },

    findAdapter(key) {
        for (let i = 0; i < this.adapters.length; i++) {
            const adapter = this.adapters[i];

            if (adapter.model.key == key) {
                return adapter;
            }
        }

        return null;
    },

    isModelGranted(key) {
        const adapter = this.findAdapter(key);

        if (adapter) {
            return adapter.model.granted;
        }

        return false;
    },

    /**
     * Point the picker at a model, without remembering it. Returns the adapter
     * that ended up selected, which is not always the one asked for.
     *
     * Selecting is not remembering. Most calls here are the page deciding what
     * to open on -- a template's recommendation, a reopened conversation's
     * model -- and even a deliberate pick from the grid is only an intention
     * until something is sent with it. Nothing here writes last-used; see
     * rememberModel.
     */
    applyModel(key) {
        const adapter = this.findAdapter(key);
        if (!adapter) {
            return null;
        }

        if (!adapter.model.granted) {
            // Model is not accessible, find first granted model
            const grantedAdapter = this.adapters.find(adapter => adapter.model.granted);

            return grantedAdapter
                ? this.applyModel(grantedAdapter.model.key)
                : null;
        }

        this.adapter = adapter;
        // As Claude does: a model that takes an effort opens on the recommended one.
        this.reasoning = this.recommendedEffort(adapter.model)
            ?? adapter.model.capabilities?.reasoning?.mode === 'intrinsic';

        return adapter;
    },

    /**
     * The effort stops the chat's slider offers for a model, slowest last:
     * false (no thinking) when the model can answer without, then its efforts.
     * A switch-only model gets [false, true]; one that cannot be tuned, none.
     */
    effortStops(model) {
        const reasoning = model?.capabilities?.reasoning;
        const options = reasoning?.effort?.options || [];

        if (reasoning?.mode === 'optional') {
            return [false, true];
        }

        if (['adaptive', 'extended'].includes(reasoning?.mode)) {
            return [false, ...options];
        }

        return reasoning?.mode === 'intrinsic' && options.length > 1 ? options : [];
    },

    /** Medium when the model has it, else its middle effort; null without a slider. */
    recommendedEffort(model) {
        const stops = this.effortStops(model).filter(stop => stop !== false);

        if (stops.length === 0) {
            return null;
        }

        return stops.includes('medium') ? 'medium' : stops[Math.floor((stops.length - 1) / 2)];
    },

    /**
     * Record the selected model as this user's last-used. Call it where the
     * model is actually put to work -- handed to the server to generate
     * something -- and nowhere else. Merely opening a page, reopening a
     * conversation or browsing the model grid is not use, and a last-used that
     * moved on any of those would stop describing what the user actually
     * chats with.
     */
    rememberModel() {
        if (this.adapter) {
            lastUsed.setLastUsed(this.adapter.model.key, this.modelNamespace());
        }
    },

    /**
     * Pin toggling for the model grid. The chat component defines its own,
     * which also handles assistants and wins over this one — the spread goes
     * first in the object literal.
     */
    togglePin(object) {
        pins.toggle(object.model.key, 'model');
        object.pinned = !object.pinned;
        this.sortAdapters();
    },

    /** Matches the model grid's search box against an adapter. */
    searchAdapter(query, adapter) {
        query = (query || '').trim().toLowerCase();

        if (!query) {
            return true;
        }

        const fields = [
            'name',
            'model.name',
            'model.provider?.name',
            'model.description',
        ];

        for (let field of fields) {
            const value = this.getNestedValue(adapter, field);
            if (value && typeof value === 'string' && value.toLowerCase().includes(query)) {
                return true;
            }
        }

        return false;
    },

    getNestedValue(obj, path) {
        if (!obj || !path) return null;

        // Handle optional chaining syntax (?.)
        const cleanPath = path.replace(/\?\./g, '.');
        const keys = cleanPath.split('.');

        let current = obj;
        for (let key of keys) {
            if (current === null || current === undefined) return null;
            current = current[key];
        }

        return current;
    },

    /** Granted first, then pinned (in pin order), then registry order. */
    sortAdapters() {
        this.adapters.sort((a, b) => {
            const grantedA = a.model.granted || false;
            const grantedB = b.model.granted || false;

            if (grantedA !== grantedB) {
                return grantedB - grantedA;
            }

            const pinnedA = a.pinned || false;
            const pinnedB = b.pinned || false;

            if (pinnedA !== pinnedB) {
                return pinnedB - pinnedA;
            }

            if (pinnedA && pinnedB) {
                const orderA = pins.getPinOrder(a.model.key, 'model');
                const orderB = pins.getPinOrder(b.model.key, 'model');
                return orderA - orderB;
            }

            return 0;
        });
    },
};
