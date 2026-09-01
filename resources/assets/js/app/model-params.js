'use strict';

import api from './api';
import { toast } from '../base/toast';
import { __ } from '../base/translate';

/**
 * Product presentation layer for model parameters.
 *
 * Maps raw registry fields (config.params / config.json_params) to
 * user-friendly controls, labels, icons and groups. Values produced by the
 * controls keep the exact keys and shapes expected by the fal.ai services:
 * scalar params stay scalar, JSON params are stored as arrays/objects and
 * serialized with JSON.stringify at submit time (existing behavior).
 */

export const PARAM_GROUPS = [
    { key: 'output', label: 'Sortie', icon: 'ti-aspect-ratio' },
    { key: 'quantity', label: 'Quantité', icon: 'ti-stack-2' },
    { key: 'quality', label: 'Qualité', icon: 'ti-sparkles' },
    { key: 'creativity', label: 'Créativité', icon: 'ti-bulb' },
    { key: 'audio', label: 'Audio', icon: 'ti-volume' },
    { key: 'references', label: 'Références', icon: 'ti-photo-plus' },
    { key: 'colors', label: 'Couleurs', icon: 'ti-palette' },
    { key: 'storyboard', label: 'Storyboard', icon: 'ti-timeline' },
    { key: 'restoration', label: 'Restauration', icon: 'ti-wand' },
    { key: 'faces', label: 'Visages', icon: 'ti-user-scan' },
    { key: 'general', label: 'Paramètres du modèle', icon: 'ti-adjustments-horizontal' },
    { key: 'reproducibility', label: 'Reproductibilité', icon: 'ti-dice-5' },
    { key: 'safety', label: 'Sécurité', icon: 'ti-shield-check' },
];

const PARAM_UI = {
    size: { label: 'Taille', icon: 'ti-maximize', group: 'output', control: 'size' },
    image_size: { label: 'Taille', icon: 'ti-maximize', group: 'output', control: 'size' },
    aspect_ratio: { label: 'Format', icon: 'ti-crop-portrait', group: 'output', control: 'ratio' },
    resolution: { label: 'Résolution', icon: 'ti-maximize', group: 'output' },
    output_format: { label: 'Format de fichier', icon: 'ti-file-export', group: 'output', advanced: true },
    custom_image_size: { label: 'Taille personnalisée', icon: 'ti-ruler-2', group: 'output', control: 'custom-size', advanced: true, help: 'Remplace la taille prédéfinie par des dimensions en pixels exacts.' },
    crop_to_fill: { label: 'Recadrer', icon: 'ti-crop', group: 'output', advanced: true },
    crop_to_bbox: { label: 'Recadrer autour du sujet', icon: 'ti-crop', group: 'output', control: 'toggle', advanced: true },
    tiling_mode: { label: 'Direction de carrelage', icon: 'ti-texture', group: 'output', control: 'segmented' },
    H264_output: { label: 'Compatibilité H.264', icon: 'ti-movie', group: 'output', control: 'toggle', advanced: true },

    num_images: { label: 'Nombre d\'images', icon: 'ti-stack-2', group: 'quantity', control: 'stepper' },
    num_results: { label: 'Nombre d\'images', icon: 'ti-stack-2', group: 'quantity', control: 'stepper' },
    num_samples: { label: 'Nombre d\'images', icon: 'ti-stack-2', group: 'quantity', control: 'stepper' },
    max_images: { label: 'Nombre max d\'images', icon: 'ti-stack-2', group: 'quantity', control: 'stepper', advanced: true },
    duration: { label: 'Durée', icon: 'ti-clock', group: 'output' },
    music_length_ms: { label: 'Durée', icon: 'ti-clock', group: 'audio', control: 'segmented' },
    duration_seconds: { label: 'Durée', icon: 'ti-clock', group: 'audio', control: 'slider' },
    target_fps: { label: 'FPS cible', icon: 'ti-movie', group: 'quality', control: 'stepper', advanced: true },

    quality: { label: 'Qualité', icon: 'ti-grid-dots', group: 'quality' },
    object_removal_quality: { label: 'Qualité', icon: 'ti-grid-dots', group: 'quality', control: 'segmented' },
    mask_expansion: { label: 'Marge de sélection', icon: 'ti-border-corners', group: 'quality', control: 'slider', advanced: true, minLabel: 'Précis', maxLabel: 'Large' },
    rendering_speed: { label: 'Rendu', icon: 'ti-bolt', group: 'quality' },
    acceleration: { label: 'Accélération', icon: 'ti-rocket', group: 'quality', advanced: true },
    topaz_model: { label: 'Modèle d\'amélioration', icon: 'ti-cpu', group: 'quality', control: 'select' },
    upscale_factor: { label: 'Facteur d\'amélioration', icon: 'ti-zoom-in-area', group: 'quality', control: 'slider', minLabel: '1×', maxLabel: '4×' },
    subject_detection: { label: 'Détection du sujet', icon: 'ti-focus-2', group: 'quality', advanced: true },

    creativity: { label: 'Créativité', icon: 'ti-bulb', group: 'creativity' },
    strength: { label: 'Force', icon: 'ti-adjustments', group: 'creativity', control: 'slider', advanced: true, minLabel: 'Subtil', maxLabel: 'Forte' },
    texture: { label: 'Texture', icon: 'ti-texture', group: 'creativity', control: 'slider', advanced: true },
    detail: { label: 'Récupération des détails', icon: 'ti-wand', group: 'restoration', control: 'slider', advanced: true, minLabel: 'Aucun', maxLabel: 'Maximum' },
    expansion_model: { label: 'Expansion d\'invite', icon: 'ti-text-plus', group: 'creativity', advanced: true },
    autoprompt: { label: 'Invite auto', icon: 'ti-message-bolt', group: 'creativity', advanced: true },
    enhance_prompt: { label: 'Améliorer l\'invite', icon: 'ti-message-bolt', group: 'creativity', control: 'segmented' },
    optimize_description: { label: 'Améliorer la scène', icon: 'ti-message-bolt', group: 'creativity', control: 'toggle' },
    prompt: { label: 'Invite guidée', icon: 'ti-message', group: 'creativity', advanced: true },

    sharpen: { label: 'Affûter', icon: 'ti-triangle', group: 'restoration', control: 'slider', advanced: true, minLabel: 'Aucun', maxLabel: 'Forte' },
    denoise: { label: 'Réduction du bruit', icon: 'ti-grain', group: 'restoration', control: 'slider', advanced: true, minLabel: 'Aucun', maxLabel: 'Forte' },
    fix_compression: { label: 'Réparer la compression', icon: 'ti-file-zip', group: 'restoration', control: 'slider', advanced: true, minLabel: 'Aucun', maxLabel: 'Forte' },
    compression: { label: 'Réparation de la compression', icon: 'ti-file-zip', group: 'restoration', control: 'slider', advanced: true },
    noise: { label: 'Réparation du bruit', icon: 'ti-grain', group: 'restoration', control: 'slider', advanced: true },
    halo: { label: 'Suppression de halo', icon: 'ti-shadow', group: 'restoration', control: 'slider', advanced: true },
    grain: { label: 'Grain', icon: 'ti-grain', group: 'restoration', control: 'slider', advanced: true },
    recover_detail: { label: 'Récupérer les détails', icon: 'ti-wand', group: 'restoration', control: 'slider', advanced: true },

    face_enhancement: { label: 'Amélioration du visage', icon: 'ti-user-scan', group: 'faces' },
    face_enhancement_strength: { label: 'Force du visage', icon: 'ti-user-scan', group: 'faces', control: 'slider', advanced: true, minLabel: 'Subtil', maxLabel: 'Forte' },
    face_enhancement_creativity: { label: 'Créativité du visage', icon: 'ti-user-scan', group: 'faces', control: 'slider', advanced: true, minLabel: 'Fidèle', maxLabel: 'Créatif' },
    num_inference_steps: { label: 'Niveau de détail', icon: 'ti-sparkles', group: 'quality', control: 'slider', advanced: true, minLabel: 'Rapide', maxLabel: 'Détaillé' },
    safety_tolerance: { label: 'Tolérance sécurité', icon: 'ti-shield-check', group: 'safety', control: 'segmented', advanced: true },
    shot_size: { label: 'Taille de sortie', icon: 'ti-resize', group: 'output', control: 'json', advanced: true },
    category: { label: 'Type de vêtement', icon: 'ti-shirt', group: 'general', control: 'segmented' },
    mode: { label: 'Mode', icon: 'ti-adjustments', group: 'quality', control: 'segmented' },
    garment_photo_type: { label: 'Photo du vêtement', icon: 'ti-shirt', group: 'references', control: 'segmented' },
    moderation_level: { label: 'Modération', icon: 'ti-shield-check', group: 'safety', control: 'segmented', advanced: true },
    segmentation_free: { label: 'Préserver le corps', icon: 'ti-user-scan', group: 'faces', control: 'toggle', advanced: true },
    placement_type: { label: 'Placement produit', icon: 'ti-package', group: 'general', control: 'select' },
    manual_placement_selection: { label: 'Position produit', icon: 'ti-layout-align-middle', group: 'general', control: 'select' },
    fast: { label: 'Mode rapide', icon: 'ti-bolt', group: 'quality', control: 'toggle', advanced: true },

    enable_safety_checker: { label: 'Contrôle de sécurité', icon: 'ti-shield-check', group: 'safety', advanced: true },
    sync_mode: { label: 'Mode synchrone', icon: 'ti-refresh', group: 'general', advanced: true },
    seed: { label: 'Graine', icon: 'ti-dice-5', group: 'reproducibility', control: 'seed', advanced: true, help: 'Utilisez la même graine pour reproduire un résultat.' },

    generate_audio: { label: 'Générer l\'audio', icon: 'ti-volume', group: 'audio', control: 'toggle' },
    instrumental: { label: 'Instrumental', icon: 'ti-music', group: 'audio', control: 'toggle' },
    force_instrumental: { label: 'Instrumental', icon: 'ti-music', group: 'audio', control: 'toggle' },
    respect_sections_durations: { label: 'Respecter les sections', icon: 'ti-timeline', group: 'audio', control: 'toggle', advanced: true },
    prompt_influence: { label: 'Influence de l\'invite', icon: 'ti-message-bolt', group: 'creativity', control: 'slider', advanced: true, minLabel: 'Libre', maxLabel: 'Stricte' },
    loop: { label: 'Boucle', icon: 'ti-repeat', group: 'audio', control: 'toggle' },
    original_sound_switch: { label: 'Garder l\'audio original', icon: 'ti-volume', group: 'audio', control: 'toggle' },
    sync_model: { label: 'Mode qualité', icon: 'ti-badge-hd', group: 'quality', control: 'segmented' },
    guidance_scale: { label: 'Force de guidage', icon: 'ti-adjustments', group: 'creativity', control: 'slider', advanced: true, minLabel: 'Libre', maxLabel: 'Fidèle', help: 'Contrôle à quel point le modèle suit l\'invite et les références fournies.' },
    loop_mode: { label: 'Boucler la vidéo', icon: 'ti-repeat', group: 'audio', control: 'toggle', advanced: true },
    voice_id: { label: 'Voix', icon: 'ti-microphone', group: 'audio', control: 'hidden', advanced: true, hidden: true },
    voice_mode: { label: 'Voix', icon: 'ti-microphone', group: 'audio', control: 'voice', help: 'Choisissez comment Avatawork prépare la voix pour l\'audio généré.' },
    voice_source_id: { label: 'Source de voix', icon: 'ti-microphone', group: 'audio', control: 'hidden', advanced: true, hidden: true },
    keep_audio: { label: 'Garder l\'audio', icon: 'ti-volume', group: 'audio' },

    loras: { label: 'Styles LoRA', icon: 'ti-brush', group: 'creativity', control: 'loras', advanced: true, help: 'Utilisez les fichiers de poids LoRA hébergés avec une influence réglable.' },
    styles: { label: 'Styles', icon: 'ti-palette', group: 'creativity', control: 'chips', advanced: true, help: 'Identifiants de style Krea.' },
    moodboards: { label: __('Moodboards'), icon: 'ti-layout-collage', group: 'creativity', control: 'chips', advanced: true, help: 'Identifiants de moodboard Krea.' },
    multi_prompt: { label: 'Storyboard', icon: 'ti-timeline', group: 'storyboard', control: 'timeline', advanced: true, help: 'Décrivez chaque moment de la vidéo sur son propre timestamp.' },
    elements: { label: 'Éléments', icon: 'ti-users-group', group: 'references', control: 'elements', advanced: true, help: 'Les personnages ou objets récurrents que le modèle doit garder cohérents.' },
    colors: { label: 'Couleurs préférées', icon: 'ti-palette', group: 'colors', control: 'color-list', advanced: true },
    background_color: { label: 'Couleur de fond', icon: 'ti-background', group: 'colors', control: 'color', advanced: true },
};

const JSON_TYPES = ['json', 'array', 'object', 'list'];
const NUMERIC_TYPES = ['integer', 'number', 'float'];

const SIZE_OPTION_META = {
    auto: { label: 'Auto', ratio: null },
    auto_2k: { label: 'Auto 2K', ratio: null },
    auto_3k: { label: 'Auto 3K', ratio: null },
    auto_4k: { label: 'Auto 4K', ratio: null },
    square: { label: 'Carré', ratio: '1:1' },
    square_hd: { label: 'Carré HD', ratio: '1:1' },
    portrait_4_3: { label: 'Portrait 3:4', ratio: '3:4' },
    portrait_16_9: { label: 'Portrait 9:16', ratio: '9:16' },
    landscape_4_3: { label: 'Paysage 4:3', ratio: '4:3' },
    landscape_16_9: { label: 'Paysage 16:9', ratio: '16:9' },
};

const ELEMENT_FIELD_UI = {
    frontal_image_url: {
        label: 'Image principale',
        placeholder: 'Ajouter l\'image du personnage ou objet principal',
    },
    reference_image_urls: {
        label: 'Images de référence',
        placeholder: 'Une image par ligne',
    },
    image_url: {
        label: 'Image',
        placeholder: 'Ajouter une image de référence',
    },
    image_urls: {
        label: 'Images de référence',
        placeholder: 'Une image par ligne',
    },
    text: {
        label: 'Description',
        placeholder: 'Décrivez ce personnage ou objet',
    },
};

const ELEMENT_IMAGE_KEY_PATTERN = /(^|_)(image_url|image_urls)$/i;

const VOICE_MODE_UI = {
    auto: {
        icon: 'ti-sparkles',
        description: 'Laissez Avatawork choisir la configuration vocale la plus sécurisée.',
    },
    avatawork: {
        icon: 'ti-user-check',
        description: 'Utilisez l\'une de vos voix Avatawork enregistrées.',
    },
    record: {
        icon: 'ti-microphone',
        description: 'Enregistrez un court échantillon avec votre microphone.',
    },
    upload: {
        icon: 'ti-upload',
        description: 'Importez un échantillon audio de votre appareil.',
    },
};

export const VOICE_MODE_OPTIONS = [
    { value: 'auto', label: 'Auto', ...VOICE_MODE_UI.auto },
    { value: 'avatawork', label: 'Utiliser une voix Avatawork', ...VOICE_MODE_UI.avatawork },
    { value: 'record', label: 'Enregistrer une voix', ...VOICE_MODE_UI.record },
    { value: 'upload', label: 'Importer un échantillon vocal', ...VOICE_MODE_UI.upload },
];

export function getVoiceModeIcon(value) {
    return VOICE_MODE_UI[value]?.icon || 'ti-microphone';
}

export function getVoiceModeDescription(option) {
    if (option?.description) {
        return option.description;
    }

    return VOICE_MODE_UI[option?.value]?.description || '';
}

export function getVoiceModeLabel(option) {
    return option?.label || option?.value || '';
}

function inferControl(field) {
    const type = field.type || 'string';

    if (field.options?.length) {
        if (field.key === 'aspect_ratio') {
            return 'ratio';
        }

        return field.options.length > 6 ? 'select' : 'segmented';
    }

    if (type === 'boolean') {
        return 'toggle';
    }

    if (field.key === 'seed') {
        return 'seed';
    }

    if (NUMERIC_TYPES.includes(type)) {
        if (field.min === undefined || field.min === null || field.max === undefined || field.max === null) {
            return 'number';
        }

        const step = Number(field.step) || (field.type === 'integer' ? 1 : 1);
        const steps = (Number(field.max) - Number(field.min)) / step;

        return type === 'integer' && steps <= 12 ? 'stepper' : 'slider';
    }

    if (JSON_TYPES.includes(type)) {
        return 'json';
    }

    return 'text';
}

export function describeModelParam(field) {
    const ui = PARAM_UI[field.key] || {};
    const control = ui.control || inferControl(field);
    const isJson = JSON_TYPES.includes(field.type || '');

    return {
        key: field.key,
        control,
        label: ui.label || field.label || field.key,
        icon: ui.icon || 'ti-adjustments',
        group: ui.group || 'general',
        advanced: ui.advanced ?? (isJson || control === 'json'),
        hidden: ui.hidden || field.ui === 'hidden' || control === 'hidden',
        help: ui.help || null,
        minLabel: ui.minLabel || null,
        maxLabel: ui.maxLabel || null,
    };
}

/**
 * Split a model's fields into ordered essential groups plus a single
 * advanced bucket. Returns [{key, label, icon, advanced, fields}].
 */
export function groupModelParams(fields) {
    const described = (fields || [])
        .map(field => ({ field, meta: describeModelParam(field) }))
        .filter(item => !item.meta.hidden);
    const groups = [];

    for (const group of PARAM_GROUPS) {
        const matches = described.filter(item => !item.meta.advanced && item.meta.group === group.key);
        if (matches.length) {
            groups.push({ ...group, advanced: false, fields: matches.map(item => item.field) });
        }
    }

    const orphans = described.filter(item => !item.meta.advanced && !PARAM_GROUPS.some(group => group.key === item.meta.group));
    if (orphans.length) {
        groups.push({ key: 'general', label: 'Paramètres du modèle', icon: 'ti-adjustments-horizontal', advanced: false, fields: orphans.map(item => item.field) });
    }

    const advanced = described.filter(item => item.meta.advanced);
    if (advanced.length) {
        groups.push({ key: 'advanced', label: 'Avancés', icon: 'ti-adjustments', advanced: true, fields: advanced.map(item => item.field) });
    }

    return groups;
}

export function randomSeed(field = {}) {
    const min = Number.isFinite(Number(field.min)) ? Number(field.min) : 0;
    const max = Number.isFinite(Number(field.max)) ? Number(field.max) : 2147483647;

    return Math.floor(Math.random() * (max - min + 1)) + min;
}

export function parseJsonParam(value, fallback) {
    if (value === undefined || value === null || value === '') {
        return fallback;
    }

    if (typeof value === 'object') {
        return value;
    }

    try {
        const parsed = JSON.parse(value);
        return parsed === null ? fallback : parsed;
    } catch (error) {
        return fallback;
    }
}

export function sizeOptionMeta(value) {
    return SIZE_OPTION_META[String(value).toLowerCase()] || { label: null, ratio: null };
}

export function ratioPreviewStyle(ratio) {
    const parts = String(ratio || '').split(':').map(Number);
    if (parts.length !== 2 || !parts[0] || !parts[1]) {
        return null;
    }

    const max = 20;
    const scale = max / Math.max(parts[0], parts[1]);

    return {
        width: `${Math.max(6, Math.round(parts[0] * scale))}px`,
        height: `${Math.max(6, Math.round(parts[1] * scale))}px`,
    };
}

export function rangeProgress(field = {}, value = null) {
    const min = Number.isFinite(Number(field.min)) ? Number(field.min) : 0;
    const max = Number.isFinite(Number(field.max)) ? Number(field.max) : 100;
    const numeric = Number.isFinite(Number(value)) ? Number(value) : min;
    const span = max - min;

    if (!span) {
        return '0%';
    }

    const percent = Math.max(0, Math.min(100, ((numeric - min) / span) * 100));
    return `${percent}%`;
}

export function elementFieldLabel(key) {
    if (ELEMENT_FIELD_UI[key]?.label) {
        return ELEMENT_FIELD_UI[key].label;
    }

    const label = String(key || '')
        .replace(/_urls?$/i, '')
        .replace(/_/g, ' ')
        .trim();

    if (!label) {
        return 'Reference';
    }

    return label.replace(/\b\w/g, letter => letter.toUpperCase());
}

export function elementFieldPlaceholder(key, isList = false) {
    if (ELEMENT_FIELD_UI[key]?.placeholder) {
        return ELEMENT_FIELD_UI[key].placeholder;
    }

    if (isList || /_urls$/i.test(String(key || ''))) {
        return 'One item per line';
    }

    if (/_url$/i.test(String(key || ''))) {
        return 'Add a media reference';
    }

    return elementFieldLabel(key);
}

export function isElementMediaField(key) {
    return ELEMENT_IMAGE_KEY_PATTERN.test(String(key || ''));
}

export function isElementMediaListField(key, value = null) {
    return Array.isArray(value) || /_urls$/i.test(String(key || ''));
}

export function elementMediaUrls(value) {
    if (Array.isArray(value)) {
        return value.filter(Boolean);
    }

    return value ? [value] : [];
}

export function uploadedImageUrl(resource) {
    return resource?.output_file?.url
        || resource?.outputFile?.url
        || resource?.file?.url
        || resource?.url
        || '';
}

export async function uploadImageToLibrary(file, title = null) {
    if (!file || !String(file.type || '').startsWith('image/')) {
        throw new Error('Please choose an image file.');
    }

    const body = new FormData();
    body.append('file', file);
    body.append('title', String(title || file.name || 'Uploaded image').replace(/\.[^.]+$/, '').trim() || 'Uploaded image');

    const response = await api.post('/library/images', body, { errorHandler: false });
    const resource = response.data || await response.json();
    const url = uploadedImageUrl(resource);

    if (!url) {
        throw new Error('The uploaded image has no output file.');
    }

    return { resource, url };
}

export function isAudioSampleFile(file) {
    const extension = String(file?.name || '').split('.').pop().toLowerCase();
    return !!file
        && (String(file.type || '').startsWith('audio/')
            || ['mp3', 'wav', 'm4a', 'aac', 'ogg'].includes(extension));
}

export function supportedAudioRecordingMimeType() {
    const candidates = [
        'audio/webm;codecs=opus',
        'audio/webm',
        'audio/mp4;codecs=mp4a.40.2',
        'audio/mp4',
    ];

    if (!window.MediaRecorder?.isTypeSupported) {
        return '';
    }

    return candidates.find(type => window.MediaRecorder.isTypeSupported(type)) || '';
}

export function audioRecordingExtension(mimeType) {
    return String(mimeType || '').includes('mp4') ? 'm4a' : 'webm';
}

export function formatRecordingTime(seconds) {
    const value = Math.max(0, Number(seconds) || 0);
    const minutes = Math.floor(value / 60);
    const remainingSeconds = value % 60;

    return `${minutes.toString().padStart(2, '0')}:${remainingSeconds.toString().padStart(2, '0')}`;
}

export async function prepareKlingVoiceSample(mode, payload = {}) {
    const body = new FormData();
    body.append('mode', mode);

    if (payload.voiceId) {
        body.append('voice_id', payload.voiceId);
    }

    if (payload.file) {
        body.append('file', payload.file, payload.file.name || 'voice_sample.wav');
    }

    if (payload.label) {
        body.append('label', payload.label);
    }

    const response = await api.post('/ai/falai/kling-voices', body, { errorHandler: false });
    return response.data || await response.json();
}

export async function audioBlobToWavFile(blob, filename = 'voice_sample.wav') {
    const AudioContextClass = window.AudioContext || window.webkitAudioContext;
    if (!AudioContextClass) {
        return new File([blob], filename.replace(/\.wav$/i, '.ogg'), { type: blob.type || 'audio/ogg' });
    }

    const audioContext = new AudioContextClass();
    const arrayBuffer = await blob.arrayBuffer();
    const buffer = await audioContext.decodeAudioData(arrayBuffer);
    const numberOfChannels = buffer.numberOfChannels;
    const sampleRate = buffer.sampleRate;
    const length = buffer.length * numberOfChannels * 2;
    const arrayBufferOut = new ArrayBuffer(44 + length);
    const view = new DataView(arrayBufferOut);
    const writeString = (target, offset, string) => {
        for (let i = 0; i < string.length; i++) {
            target.setUint8(offset + i, string.charCodeAt(i));
        }
    };

    writeString(view, 0, 'RIFF');
    view.setUint32(4, 36 + length, true);
    writeString(view, 8, 'WAVE');
    writeString(view, 12, 'fmt ');
    view.setUint32(16, 16, true);
    view.setUint16(20, 1, true);
    view.setUint16(22, numberOfChannels, true);
    view.setUint32(24, sampleRate, true);
    view.setUint32(28, sampleRate * numberOfChannels * 2, true);
    view.setUint16(32, numberOfChannels * 2, true);
    view.setUint16(34, 16, true);
    writeString(view, 36, 'data');
    view.setUint32(40, length, true);

    const channelData = [];
    for (let channel = 0; channel < numberOfChannels; channel++) {
        channelData[channel] = buffer.getChannelData(channel);
    }

    let position = 44;
    for (let i = 0; i < buffer.length; i++) {
        for (let channel = 0; channel < numberOfChannels; channel++) {
            const sample = Math.max(-1, Math.min(1, channelData[channel][i]));
            view.setInt16(position, sample < 0 ? sample * 0x8000 : sample * 0x7fff, true);
            position += 2;
        }
    }

    return new File([new Blob([view], { type: 'audio/wav' })], filename, { type: 'audio/wav' });
}

export function rgbToHex(color) {
    if (!color || typeof color !== 'object') {
        return '#ffffff';
    }

    const channel = value => Math.max(0, Math.min(255, Math.round(Number(value) || 0))).toString(16).padStart(2, '0');
    return `#${channel(color.r)}${channel(color.g)}${channel(color.b)}`;
}

export function hexToRgb(hex) {
    const value = String(hex || '').replace('#', '');
    if (value.length !== 6) {
        return { r: 255, g: 255, b: 255 };
    }

    return {
        r: parseInt(value.slice(0, 2), 16),
        g: parseInt(value.slice(2, 4), 16),
        b: parseInt(value.slice(4, 6), 16),
    };
}

/**
 * Infer the per-item template of a JSON list builder from the field's
 * placeholder example (e.g. Kling O1 elements vs Kling O3 elements).
 */
export function jsonItemTemplate(field, fallback = {}) {
    const example = parseJsonParam(field?.placeholder, null);
    const sample = Array.isArray(example) ? example[0] : example;

    if (!sample || typeof sample !== 'object') {
        return { ...fallback };
    }

    const template = {};
    for (const key of Object.keys(sample)) {
        template[key] = Array.isArray(sample[key]) ? [] : (typeof sample[key] === 'number' ? 0 : '');
    }

    return template;
}

/**
 * Shared Alpine bindings for the Image and Video studios. Spread into the
 * component data object; methods operate on `this.params`.
 */
export function modelParamBindings() {
    return {
        showAdvanced: false,
        seedLocks: {},
        voiceControl: {
            voices: null,
            loadingVoices: false,
            preparing: false,
            status: 'idle',
            error: null,
            avataworkVoiceId: '',
            recording: false,
            recorder: null,
            chunks: [],
            recordedFile: null,
            recordedUrl: null,
            recordingStartedAt: null,
            recordingMimeType: '',
            recordingPaused: false,
            recordingTime: '00:00',
            recordingSeconds: 0,
            recordingLevel: 0,
            recordingTimer: null,
            recordingStream: null,
            audioContext: null,
            analyser: null,
            animationFrame: null,
        },

        modelConfig() {
            return typeof this.activeModelConfig === 'function'
                ? this.activeModelConfig()
                : (this.adapter?.model?.config || {});
        },

        paramGroups() {
            const config = this.modelConfig();
            const fields = [...(config.params || []), ...(config.json_params || [])]
                .filter(field => this.shouldShowModelParam(field));

            return groupModelParams(fields);
        },

        shouldShowModelParam(field) {
            const meta = describeModelParam(field);
            if (meta.hidden) {
                return false;
            }

            if (field.key === 'voice_mode') {
                return this.isGenerateAudioEnabled();
            }

            return true;
        },

        isGenerateAudioEnabled() {
            const value = this.params?.generate_audio;
            return value === true || value === 1 || value === '1' || value === 'true';
        },

        paramMeta(field) {
            return describeModelParam(field);
        },

        sizeMeta(value) {
            return sizeOptionMeta(value);
        },

        ratioStyle(ratio) {
            return ratioPreviewStyle(ratio);
        },

        rangeProgress(field, value) {
            return rangeProgress(field, value);
        },

        voiceOptions(field) {
            return field.options?.length ? field.options : VOICE_MODE_OPTIONS;
        },

        voiceModeIcon(option) {
            return option?.icon || getVoiceModeIcon(option?.value);
        },

        voiceModeDescription(option) {
            return getVoiceModeDescription(option);
        },

        voiceModeLabel(option) {
            return getVoiceModeLabel(option);
        },

        toggleEnumParam(field, value) {
            if (this.params[field.key] == value) {
                delete this.params[field.key];
            } else {
                this.params[field.key] = value;
            }

            if (field.key === 'generate_audio' && !this.isGenerateAudioEnabled()) {
                this.resetVoiceControl();
            }
        },

        toggleBooleanParam(field) {
            this.params[field.key] = !this.params[field.key];

            if (field.key === 'generate_audio' && !this.isGenerateAudioEnabled()) {
                this.resetVoiceControl();
            }
        },

        selectedVoiceMode() {
            return this.params.voice_mode || 'auto';
        },

        setVoiceMode(mode) {
            this.params.voice_mode = mode;
            delete this.params.voice_source_id;
            this.voiceControl.status = mode === 'auto' ? 'idle' : 'pending';
            this.voiceControl.error = null;

            if (mode === 'auto') {
                this.resetVoiceControl(false);
                return;
            }

            if (mode === 'avatawork') {
                this.loadAvataworkVoices();
            }
        },

        resetVoiceControl(clearMode = true) {
            if (clearMode) {
                delete this.params.voice_mode;
            }

            delete this.params.voice_source_id;
            this.voiceControl.status = 'idle';
            this.voiceControl.error = null;
            this.voiceControl.avataworkVoiceId = '';
            this.cleanupVoiceRecording();
            this.voiceControl.recordedFile = null;
            if (this.voiceControl.recordedUrl) {
                URL.revokeObjectURL(this.voiceControl.recordedUrl);
            }
            this.voiceControl.recordedUrl = null;
        },

        async loadAvataworkVoices() {
            if (this.voiceControl.voices || this.voiceControl.loadingVoices) {
                return;
            }

            this.voiceControl.loadingVoices = true;
            try {
                const response = await api.get('/voices', { limit: 100 });
                this.voiceControl.voices = response.data?.data || [];
            } catch (error) {
                this.voiceControl.voices = [];
                this.voiceControl.error = error.message || 'Unable to load voices.';
            } finally {
                this.voiceControl.loadingVoices = false;
            }
        },

        async prepareAvataworkVoice(voiceId) {
            this.voiceControl.avataworkVoiceId = voiceId || '';
            delete this.params.voice_source_id;

            if (!voiceId) {
                this.voiceControl.status = 'pending';
                return;
            }

            await this.prepareVoiceSample('avatawork', { voiceId });
        },

        async prepareVoiceUpload($event, mode) {
            const file = $event.target.files?.[0] || null;
            $event.target.value = null;
            if (!file) {
                return;
            }

            if (!isAudioSampleFile(file)) {
                toast.error('Please choose an audio file.');
                return;
            }

            await this.prepareVoiceSample(mode, { file, label: file.name?.replace(/\.[^.]+$/, '') || null });
        },

        async prepareRecordedVoice() {
            if (!this.voiceControl.recordedFile) {
                toast.error('Record a voice sample first.');
                return;
            }

            if (this.voiceControl.recordingSeconds < 5) {
                toast.error('Record at least 5 seconds for Kling voice control.');
                return;
            }

            await this.prepareVoiceSample('record', {
                file: this.voiceControl.recordedFile,
                label: 'Voix enregistrée',
            });
        },

        async prepareVoiceSample(mode, payload = {}) {
            this.voiceControl.preparing = true;
            this.voiceControl.status = 'preparing';
            this.voiceControl.error = null;

            try {
                const prepared = await prepareKlingVoiceSample(mode, payload);
                this.params.voice_mode = mode;
                this.params.voice_source_id = prepared.id;
                this.voiceControl.status = 'ready';
            } catch (error) {
                delete this.params.voice_source_id;
                this.voiceControl.status = 'error';
                this.voiceControl.error = error.message || 'Impossible de préparer la voix.';
                toast.error(this.voiceControl.error);
            } finally {
                this.voiceControl.preparing = false;
            }
        },

        voiceStatusLabel() {
            if (this.voiceControl.status === 'preparing') {
                return 'Préparation de la voix';
            }
            if (this.voiceControl.status === 'ready') {
                return 'Voix prête';
            }
            if (this.voiceControl.status === 'error') {
                return 'Impossible de préparer la voix';
            }

            return null;
        },

        voiceStatusIcon() {
            if (this.voiceControl.status === 'preparing') {
                return 'ti-loader animate-spin';
            }
            if (this.voiceControl.status === 'ready') {
                return 'ti-circle-check';
            }
            if (this.voiceControl.status === 'error') {
                return 'ti-alert-circle';
            }

            return 'ti-microphone';
        },

        microphoneUnavailableMessage() {
            if (!window.isSecureContext) {
                return 'Microphone recording requires HTTPS or localhost.';
            }

            if (!navigator.mediaDevices?.getUserMedia || !window.MediaRecorder) {
                return 'Audio recording is not supported in this browser.';
            }

            return null;
        },

        tickVoiceRecording() {
            if (this.voiceControl.recordingPaused) {
                return;
            }

            this.voiceControl.recordingSeconds += 1;
            this.voiceControl.recordingTime = formatRecordingTime(this.voiceControl.recordingSeconds);

            if (this.voiceControl.recordingSeconds >= 30) {
                toast.show('Recording stopped at the 30 second voice sample limit.', 'ti ti-microphone');
                this.stopVoiceRecording();
            }
        },

        setupVoiceLevelMeter(stream) {
            const AudioContextClass = window.AudioContext || window.webkitAudioContext;
            if (!AudioContextClass) {
                return;
            }

            if (!this.voiceControl.audioContext) {
                this.voiceControl.audioContext = new AudioContextClass();
            }

            if (this.voiceControl.audioContext.state === 'suspended') {
                this.voiceControl.audioContext.resume();
            }

            const source = this.voiceControl.audioContext.createMediaStreamSource(stream);
            this.voiceControl.analyser = this.voiceControl.audioContext.createAnalyser();
            this.voiceControl.analyser.fftSize = 32;
            source.connect(this.voiceControl.analyser);

            const data = new Uint8Array(this.voiceControl.analyser.frequencyBinCount);
            const loop = () => {
                if (!this.voiceControl.recording || !this.voiceControl.analyser) {
                    return;
                }

                this.voiceControl.analyser.getByteFrequencyData(data);
                const average = data.slice(0, 10).reduce((sum, value) => sum + value, 0) / 10;
                this.voiceControl.recordingLevel = this.voiceControl.recordingPaused ? 0 : Math.min(1, average / 180);
                this.voiceControl.animationFrame = requestAnimationFrame(loop);
            };

            loop();
        },

        cleanupVoiceRecording() {
            this.voiceControl.recording = false;
            this.voiceControl.recordingPaused = false;
            this.voiceControl.recordingLevel = 0;

            if (this.voiceControl.recordingTimer) {
                clearInterval(this.voiceControl.recordingTimer);
                this.voiceControl.recordingTimer = null;
            }

            if (this.voiceControl.animationFrame) {
                cancelAnimationFrame(this.voiceControl.animationFrame);
                this.voiceControl.animationFrame = null;
            }

            if (this.voiceControl.recordingStream) {
                this.voiceControl.recordingStream.getTracks().forEach(track => track.stop());
                this.voiceControl.recordingStream = null;
            }

            if (this.voiceControl.audioContext) {
                this.voiceControl.audioContext.close().catch(() => {});
                this.voiceControl.audioContext = null;
                this.voiceControl.analyser = null;
            }
        },

        discardRecordedVoice() {
            this.voiceControl.recordedFile = null;
            if (this.voiceControl.recordedUrl) {
                URL.revokeObjectURL(this.voiceControl.recordedUrl);
            }
            this.voiceControl.recordedUrl = null;
            this.voiceControl.recordingTime = '00:00';
            this.voiceControl.recordingSeconds = 0;
            this.voiceControl.status = this.selectedVoiceMode() === 'record' ? 'pending' : this.voiceControl.status;
            delete this.params.voice_source_id;
        },

        startVoiceRecording() {
            const message = this.microphoneUnavailableMessage();
            if (message) {
                toast.error(message);
                return;
            }

            navigator.mediaDevices.getUserMedia({ audio: true })
                .then(stream => {
                    const mimeType = supportedAudioRecordingMimeType();
                    if (!mimeType) {
                        stream.getTracks().forEach(track => track.stop());
                        toast.error('Audio recording is not supported in this browser.');
                        return;
                    }

                    let recorder;
                    try {
                        recorder = new MediaRecorder(stream, {
                            mimeType,
                            audioBitsPerSecond: 32000,
                        });
                    } catch (error) {
                        stream.getTracks().forEach(track => track.stop());
                        toast.error('Could not start audio recording.');
                        return;
                    }

                    this.discardRecordedVoice();
                    this.voiceControl.recorder = recorder;
                    this.voiceControl.recordingStream = stream;
                    this.voiceControl.recordingMimeType = mimeType;
                    this.voiceControl.chunks = [];
                    this.voiceControl.recording = true;
                    this.voiceControl.recordingPaused = false;
                    this.voiceControl.recordingStartedAt = Date.now();
                    this.voiceControl.recordingSeconds = 0;
                    this.voiceControl.recordingTime = '00:00';
                    this.voiceControl.recordingTimer = setInterval(() => this.tickVoiceRecording(), 1000);
                    this.setupVoiceLevelMeter(stream);

                    recorder.ondataavailable = event => {
                        if (event.data?.size) {
                            this.voiceControl.chunks.push(event.data);
                        }
                    };

                    recorder.onstop = async () => {
                        this.cleanupVoiceRecording();

                        try {
                            const type = String(this.voiceControl.recordingMimeType || mimeType).split(';')[0] || 'audio/webm';
                            const blob = new Blob(this.voiceControl.chunks, { type });
                            const extension = audioRecordingExtension(type);
                            const file = new File([blob], `voice-sample-${Date.now()}.${extension}`, { type });
                            this.voiceControl.recordedFile = file;
                            if (this.voiceControl.recordedUrl) {
                                URL.revokeObjectURL(this.voiceControl.recordedUrl);
                            }
                            this.voiceControl.recordedUrl = URL.createObjectURL(file);
                            this.voiceControl.status = 'pending';
                        } catch (error) {
                            this.voiceControl.error = 'Unable to process the recording.';
                            this.voiceControl.status = 'error';
                            toast.error(this.voiceControl.error);
                        }
                    };

                    recorder.start();
                })
                .catch(() => {
                    toast.error('Could not access the microphone.');
                });
        },

        stopVoiceRecording() {
            if (this.voiceControl.recorder && this.voiceControl.recording) {
                this.voiceControl.recorder.stop();
                this.cleanupVoiceRecording();
            }
        },

        pauseVoiceRecording() {
            if (this.voiceControl.recorder?.state === 'recording') {
                this.voiceControl.recorder.pause();
                this.voiceControl.recordingPaused = true;
            }
        },

        resumeVoiceRecording() {
            if (this.voiceControl.recorder?.state === 'paused') {
                this.voiceControl.recorder.resume();
                this.voiceControl.recordingPaused = false;
            }
        },

        stepParam(field, direction) {
            const step = Number(field.step) || 1;
            const fallback = Number(field.placeholder ?? field.min ?? 0);
            const current = this.params[field.key] === undefined || this.params[field.key] === ''
                ? fallback
                : Number(this.params[field.key]);

            let next = current + direction * step;
            if (field.min !== undefined && field.min !== null) {
                next = Math.max(Number(field.min), next);
            }
            if (field.max !== undefined && field.max !== null) {
                next = Math.min(Number(field.max), next);
            }

            this.params[field.key] = field.type === 'integer' ? Math.round(next) : Number(next.toFixed(2));
        },

        sliderValue(field) {
            const value = this.params[field.key];
            if (value === undefined || value === null || value === '') {
                return Number(field.placeholder ?? field.min ?? 0);
            }

            return Number(value);
        },

        randomizeSeed(field) {
            if (this.seedLocks[field.key]) {
                return;
            }

            this.params[field.key] = randomSeed(field);
        },

        toggleSeedLock(field) {
            this.seedLocks = { ...this.seedLocks, [field.key]: !this.seedLocks[field.key] };
        },

        jsonItems(key, fallback = []) {
            return parseJsonParam(this.params[key], fallback);
        },

        setJsonParam(key, value) {
            const empty = value === null
                || (Array.isArray(value) && value.length === 0)
                || (typeof value === 'object' && !Array.isArray(value) && Object.keys(value).length === 0);

            if (empty) {
                delete this.params[key];
            } else {
                this.params[key] = value;
            }
        },

        addJsonItem(field, item = null) {
            const list = this.jsonItems(field.key);
            list.push(item ?? jsonItemTemplate(field));
            this.setJsonParam(field.key, list);
        },

        removeJsonItem(field, index) {
            const list = this.jsonItems(field.key);
            list.splice(index, 1);
            this.setJsonParam(field.key, list);
        },

        updateJsonItem(field, index, key, value) {
            const list = this.jsonItems(field.key);
            if (!list[index]) {
                return;
            }

            list[index] = { ...list[index], [key]: value };
            this.setJsonParam(field.key, list);
        },

        updateJsonItemNumber(field, index, key, value) {
            this.updateJsonItem(field, index, key, value === '' ? '' : Number(value));
        },

        updateJsonItemList(field, index, key, value) {
            const items = String(value || '')
                .split(/\n|,/)
                .map(part => part.trim())
                .filter(Boolean);

            this.updateJsonItem(field, index, key, items);
        },

        joinJsonItemList(field, index, key) {
            const list = this.jsonItems(field.key);
            const value = list[index]?.[key];
            return Array.isArray(value) ? value.join('\n') : (value || '');
        },

        elementUploadKey(field, index, key) {
            return `${field.key}:${index}:${key}`;
        },

        elementUploadId(field, index, key) {
            return `element-media-${this.elementUploadKey(field, index, key).replace(/[^a-z0-9_-]/gi, '-')}`;
        },

        elementUploads: {},

        isElementMediaField(key) {
            return isElementMediaField(key);
        },

        isElementMediaListField(key, value = null) {
            return isElementMediaListField(key, value);
        },

        elementMediaUrls(field, index, key) {
            const list = this.jsonItems(field.key);
            return elementMediaUrls(list[index]?.[key]);
        },

        isElementMediaUploading(field, index, key) {
            return !!this.elementUploads[this.elementUploadKey(field, index, key)];
        },

        elementMediaButtonLabel(field, index, key) {
            const current = this.elementMediaUrls(field, index, key);
            if (this.isElementMediaListField(key)) {
                return current.length ? 'Add more' : 'Add images';
            }

            return current.length ? 'Replace' : 'Add image';
        },

        async uploadElementMedia($event, field, index, key) {
            const files = Array.from($event.target.files || []);
            $event.target.value = null;

            if (!files.length) {
                return;
            }

            const uploadKey = this.elementUploadKey(field, index, key);
            this.elementUploads = { ...this.elementUploads, [uploadKey]: true };

            try {
                const uploaded = [];
                for (const file of files) {
                    const { url } = await uploadImageToLibrary(file, elementFieldLabel(key));
                    uploaded.push(url);
                }

                const list = this.jsonItems(field.key);
                const current = list[index]?.[key];
                const nextValue = this.isElementMediaListField(key, current)
                    ? [...elementMediaUrls(current), ...uploaded]
                    : (uploaded[0] || current || '');

                this.updateJsonItem(field, index, key, nextValue);
            } catch (error) {
                toast.error(error.message || 'Unable to upload image.');
            } finally {
                const uploads = { ...this.elementUploads };
                delete uploads[uploadKey];
                this.elementUploads = uploads;
            }
        },

        removeElementMedia(field, index, key, mediaIndex = 0) {
            const list = this.jsonItems(field.key);
            const current = list[index]?.[key];

            if (this.isElementMediaListField(key, current)) {
                this.updateJsonItem(field, index, key, elementMediaUrls(current).filter((_, i) => i !== mediaIndex));
                return;
            }

            this.updateJsonItem(field, index, key, '');
        },

        elementFieldLabel(key) {
            return elementFieldLabel(key);
        },

        elementFieldPlaceholder(key, isList = false) {
            return elementFieldPlaceholder(key, isList);
        },

        addChip(field, value) {
            const chip = String(value || '').trim();
            if (!chip) {
                return;
            }

            const list = this.jsonItems(field.key);
            if (!list.includes(chip)) {
                list.push(chip);
                this.setJsonParam(field.key, list);
            }
        },

        removeChip(field, value) {
            this.setJsonParam(field.key, this.jsonItems(field.key).filter(item => item !== value));
        },

        addLora(field) {
            const list = this.jsonItems(field.key);
            list.push({ path: '', scale: 0.8 });
            this.setJsonParam(field.key, list);
        },

        addTimelineSegment(field) {
            const list = this.jsonItems(field.key);
            const last = list[list.length - 1];
            list.push({ timestamp: last ? Number(last.timestamp || 0) + 2 : 0, prompt: '' });
            this.setJsonParam(field.key, list);
        },

        addColor(field) {
            const list = this.jsonItems(field.key);
            list.push({ r: 255, g: 255, b: 255 });
            this.setJsonParam(field.key, list);
        },

        colorHex(field, index = null) {
            if (index === null) {
                return rgbToHex(parseJsonParam(this.params[field.key], null));
            }

            return rgbToHex(this.jsonItems(field.key)[index]);
        },

        setColor(field, hex, index = null) {
            if (index === null) {
                this.setJsonParam(field.key, hexToRgb(hex));
                return;
            }

            const list = this.jsonItems(field.key);
            list[index] = hexToRgb(hex);
            this.setJsonParam(field.key, list);
        },

        customSizeValue(field, dimension) {
            const value = parseJsonParam(this.params[field.key], null);
            return value?.[dimension] ?? '';
        },

        setCustomSize(field, dimension, raw) {
            const current = parseJsonParam(this.params[field.key], {}) || {};
            const value = raw === '' ? undefined : Number(raw);

            const next = { ...current };
            if (value === undefined || Number.isNaN(value)) {
                delete next[dimension];
            } else {
                next[dimension] = value;
            }

            this.setJsonParam(field.key, Object.keys(next).length ? next : null);
        },
    };
}
