'use strict';

const fs = require('fs');
const path = require('path');
// The picker of the studios reads a card's references the same way.
const { referencesOf } = require('../resources/assets/js/app/model-references.mjs');

const root = path.resolve(__dirname, '..');
// Read the reproducible catalogue only; the local override may contain encrypted secrets.
const registryFile = path.join(root, 'config', 'registry', 'base.json');

const kindLabels = { image: 'image', video: 'vidéo', audio: 'audio' };

function readRegistry() {
  return JSON.parse(fs.readFileSync(registryFile, 'utf8'));
}

function describeReference(reference) {
  const limit = reference.limit === null ? '' : ` (${reference.limit})`;
  const kinds = reference.kinds.map((kind) => kindLabels[kind]).join('/');

  if (reference.source === 'images') {
    return `Images${limit}${kinds ? `, ${kinds}` : ''}`;
  }

  if (reference.source === 'frames') {
    return `Frames${limit}, ${reference.mode}${kinds ? `, ${kinds}` : ''}`;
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
