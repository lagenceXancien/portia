'use strict';

const fs = require('fs');
const path = require('path');

const root = path.resolve(__dirname, '..');
// Read the reproducible catalogue only; the local override may contain encrypted secrets.
const registryFile = path.join(root, 'config', 'registry', 'base.json');

const kindLabels = { image: 'image', video: 'vidéo', audio: 'audio' };
// The roles a card lets the user give to an image (`frames.roles`).
const roleLabels = { start: 'départ', end: 'fin', reference: 'référence' };

function readRegistry() {
  return JSON.parse(fs.readFileSync(registryFile, 'utf8'));
}

function mimeKinds(mime) {
  const list = Array.isArray(mime) ? mime : (mime ? [mime] : []);
  const kinds = new Set(list.map((entry) => String(entry).split('/')[0]));

  return Object.keys(kindLabels).filter((kind) => kinds.has(kind));
}

// Frames name their own use: one image is a start, a pair is a start and an
// end, a reference endpoint or mode makes them references, more are keyframes.
function framesMode(frames) {
  if (frames.mode === 'reference' || frames.endpoint_reference || frames.reference_mode) {
    return 'référence';
  }

  const limit = frames.limit || 1;

  if (limit === 1) {
    return 'départ';
  }

  return limit === 2 ? 'départ/fin' : 'images clés';
}

function referencesOf(model) {
  const config = model.config || {};
  const references = [];

  if (config.images) {
    references.push({
      source: 'images',
      label: 'Images',
      limit: config.images.limit ?? null,
      kinds: mimeKinds(config.images.mime),
    });
  }

  if (config.frames) {
    references.push({
      source: 'frames',
      label: 'Frames',
      limit: config.frames.limit ?? null,
      mode: framesMode(config.frames),
      roles: (config.frames.roles || []).map((role) => roleLabels[role] || role),
      kinds: mimeKinds(config.frames.mime),
    });
  }

  for (const input of config.media_inputs || []) {
    references.push({
      source: 'media_inputs',
      key: input.key,
      label: input.label || input.key,
      limit: input.limit ?? null,
      kinds: mimeKinds(input.mime),
      required: Boolean(input.required),
    });
  }

  return references;
}

function describeReference(reference) {
  const limit = reference.limit === null ? '' : ` (${reference.limit})`;
  const kinds = reference.kinds.map((kind) => kindLabels[kind]).join('/');

  if (reference.source === 'images') {
    return `Images${limit}${kinds ? `, ${kinds}` : ''}`;
  }

  if (reference.source === 'frames') {
    const roles = reference.roles.length ? `, rôles ${reference.roles.join('/')}` : '';

    return `Frames${limit}, ${reference.mode}${kinds ? `, ${kinds}` : ''}${roles}`;
  }

  return `${reference.label}${limit}${kinds ? `, ${kinds}` : ''}${reference.required ? ', requis' : ''}`;
}

function collectRows(registry) {
  const rows = [];

  for (const service of registry.directory || []) {
    for (const model of service.models || []) {
      if (model.type !== 'image' && model.type !== 'video') {
        continue;
      }

      rows.push({
        name: model.name,
        key: model.key,
        type: model.type,
        service: service.key,
        family: model.config?.product?.family || '',
        references: referencesOf(model),
      });
    }
  }

  return rows.sort((a, b) => a.type.localeCompare(b.type)
    || a.service.localeCompare(b.service)
    || a.key.localeCompare(b.key));
}

function cell(value) {
  return String(value).replace(/\|/g, '\\|');
}

function printMarkdown(rows) {
  console.log('| Modèle | Clé | Type | Service | Famille | Références acceptées |');
  console.log('|---|---|---|---|---|---|');

  for (const row of rows) {
    const references = row.references.map(describeReference).join(' ; ') || 'aucune';

    console.log(`| ${[
      row.name,
      `\`${row.key}\``,
      row.type === 'video' ? 'vidéo' : 'image',
      row.service,
      row.family,
      references,
    ].map(cell).join(' | ')} |`);
  }

  const none = rows.filter((row) => !row.references.length).length;
  console.log('');
  console.log(`${rows.length} modèles image/vidéo, ${none} sans aucune référence.`);
}

printMarkdown(collectRows(readRegistry()));
