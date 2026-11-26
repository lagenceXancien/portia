'use strict';

const fs = require('fs');
const path = require('path');

const root = path.resolve(__dirname, '..');
// Audit the reproducible catalogue; the local override may contain encrypted secrets.
const registryFiles = ['base.json'];
const args = new Set(process.argv.slice(2));
const printReport = args.has('--report') || args.has('-r');

const allowedWorkflows = new Set([
  'image.create',
  'image.edit',
  'image.pattern',
  'image.vector',
  'image.upscale',
  'image.remove-background',
  'image.remove-object',
  'image.product-shot',
  'image.face-enhance',
  'image.virtual-tryon',
  'video.create',
  'video.reference',
  'video.edit',
  'video.motion',
  'video.upscale',
  'video.lipsync',
  'video.swap',
  'video.sound-effects',
  'audio.music',
  'audio.sound-effect',
]);

const importantProductFacets = new Map([
  ['quality', 'quality'],
  ['output_format', 'output_format'],
  ['num_images', 'num_images'],
  ['max_images', 'max_images'],
  ['seed', 'seed'],
  ['enable_safety_checker', 'safety'],
  ['size', 'size'],
  ['image_size', 'size'],
  ['custom_image_size', 'custom_image_size'],
  ['loras', 'loras'],
  ['styles', 'styles'],
  ['moodboards', 'moodboards'],
  ['colors', 'colors'],
  ['background_color', 'background_color'],
  ['style_references', 'style_references'],
  ['references', 'references'],
  ['elements', 'elements'],
  ['mask', 'mask'],
  ['tile_image', 'tile_image'],
  ['face_enhancement', 'face_enhancement'],
  ['output_format', 'output_format'],
  ['upscale_factor', 'upscale_factor'],
  ['target_fps', 'fps'],
  ['compression', 'compression'],
  ['crop_to_bbox', 'crop_to_bbox'],
  ['mask_expansion', 'mask_expansion'],
  ['object_removal_quality', 'quality'],
  ['num_results', 'num_images'],
  ['num_samples', 'num_images'],
  ['shot_size', 'output_size'],
  ['placement_type', 'placement'],
  ['manual_placement_selection', 'placement'],
  ['optimize_description', 'prompt'],
  ['guidance_scale', 'strength'],
  ['num_inference_steps', 'steps'],
  ['safety_tolerance', 'safety'],
  ['category', 'category'],
  ['garment_photo_type', 'garment_photo_type'],
  ['moderation_level', 'moderation'],
  ['original_sound_switch', 'audio'],
]);

const inputAliases = new Map([
  ['audio', ['generate_audio', 'original_sound_switch']],
  ['voice', ['voice_mode', 'voice_source_id', 'voice_id']],
  ['quality', ['quality', 'object_removal_quality', 'mode']],
  ['num_images', ['num_images', 'num_results', 'num_samples']],
  ['output_size', ['shot_size']],
  ['placement', ['placement_type', 'manual_placement_selection']],
  ['strength', ['guidance_scale', 'strength']],
  ['steps', ['num_inference_steps', 'steps']],
  ['safety', ['enable_safety_checker', 'safety_tolerance', 'moderation_level']],
  ['moderation', ['moderation_level']],
  ['size', ['size', 'image_size']],
  ['duration', ['music_length_ms', 'duration_seconds']],
  ['fps', ['target_fps']],
  ['image', ['images', 'media_image']],
  ['product_image', ['media_product_image']],
  ['model_image', ['media_model_image']],
  ['garment_image', ['media_garment_image']],
  ['reference_image', ['media_reference_image', 'ref_image_url']],
  ['reference_images', ['references']],
  ['start_image', ['frame_start']],
  ['end_image', ['frame_end']],
  ['video', ['media_video']],
]);

const errors = [];
const warnings = [];
const rows = [];

function readJson(file) {
  const fullPath = path.join(root, 'config', 'registry', file);
  try {
    return JSON.parse(fs.readFileSync(fullPath, 'utf8'));
  } catch (error) {
    errors.push(`${relative(fullPath)} is not valid JSON: ${error.message}`);
    return null;
  }
}

function relative(file) {
  return path.relative(root, file).replace(/\\/g, '/');
}

function falAiModelsByKey(registry) {
  const models = new Map();

  for (const service of registry?.directory || []) {
    if (service.key !== 'falai') {
      continue;
    }

    for (const model of service.models || []) {
      if (models.has(model.key)) {
        errors.push(`Duplicate fal.ai model key ${model.key}`);
      }

      models.set(model.key, model);
    }
  }

  return models;
}

function implementedInputs(model) {
  const config = model.config || {};
  const inputs = new Set();

  if (config.prompt !== false || (config.params || []).some((param) => param.key === 'prompt')) {
    inputs.add('prompt');
  }

  for (const param of config.params || []) {
    inputs.add(param.key);
    inputs.add(param.field || param.key);
  }

  for (const param of config.json_params || []) {
    inputs.add(param.key);
    inputs.add(param.field || param.key);
  }

  if (config.images) {
    inputs.add('image');
    inputs.add('images');
    inputs.add(config.images.field || (config.images.limit > 1 ? 'image_urls' : 'image_url'));
  }

  if (config.frames) {
    inputs.add('frame_start');
    inputs.add('start_image');
    inputs.add(config.frames.field || 'image_url');

    if ((config.frames.limit || 1) > 1 || config.frames.endpoint_2 || config.frames.last_field) {
      inputs.add('frame_end');
      inputs.add('end_image');
      inputs.add(config.frames.last_field || 'end_image_url');
    }

    if (config.frames.mode === 'reference' || config.frames.endpoint_reference || config.frames.reference_field) {
      inputs.add('reference_images');
      inputs.add(config.frames.reference_field || 'image_urls');
    }
  }

  for (const input of config.media_inputs || []) {
    inputs.add(input.key);
    inputs.add(input.field);
    inputs.add(`media_${input.key}`);

    if (input.key === 'video' || input.field === 'video_url') {
      inputs.add('video');
      inputs.add('media_video');
    }
  }

  for (const [publicName, aliases] of inputAliases) {
    if (aliases.some((alias) => inputs.has(alias))) {
      inputs.add(publicName);
    }
  }

  return inputs;
}

function declaredInputs(model) {
  const product = model.config?.product || {};
  return new Set([
    ...(product.required_inputs || []),
    ...(product.optional_inputs || []),
  ]);
}

function importantFacets(model) {
  const config = model.config || {};
  const facets = new Set();

  for (const param of [...(config.params || []), ...(config.json_params || [])]) {
    const facet = importantProductFacets.get(param.key);
    if (facet) {
      facets.add(facet);
    }
  }

  for (const input of config.media_inputs || []) {
    const facet = importantProductFacets.get(input.key) || input.key;
    facets.add(facet);
  }

  if (config.images) {
    facets.add('image');
  }

  return facets;
}

function validateProductizedModel(file, model, testSource) {
  const product = model.config?.product;
  if (!product) {
    return;
  }

  const key = model.key;
  const workflows = product.workflows || [];
  const inputs = implementedInputs(model);
  const declared = declaredInputs(model);
  const missingRequired = [];
  const missingOptional = [];
  const undeclaredFacets = [];

  if (!product.family) {
    errors.push(`${key} needs config.product.family`);
  }

  if (!Array.isArray(product.studios) || !product.studios.length) {
    errors.push(`${key} needs config.product.studios`);
  }

  if (!Array.isArray(workflows) || !workflows.length) {
    errors.push(`${key} needs config.product.workflows`);
  }

  for (const workflow of workflows) {
    if (!allowedWorkflows.has(workflow)) {
      errors.push(`${key} declares unknown workflow ${workflow}`);
    }
  }

  // A version is left out when the maker publishes none, rather than guessed.
  if ('version' in product && (typeof product.version !== 'string' || !product.version.trim())) {
    errors.push(`${key} config.product.version must be a non-empty string`);
  }

  if ('released' in product && (typeof product.released !== 'string' || !/^\d{4}-(0[1-9]|1[0-2])$/.test(product.released))) {
    errors.push(`${key} config.product.released must be YYYY-MM`);
  }

  if ('brand' in product && (typeof product.brand !== 'string' || !product.brand.trim())) {
    errors.push(`${key} config.product.brand must be a non-empty string`);
  }

  for (const required of product.required_inputs || []) {
    if (!inputs.has(required)) {
      missingRequired.push(required);
      errors.push(`${key} requires ${required} but no matching registry input implements it`);
    }
  }

  for (const optional of product.optional_inputs || []) {
    if (!inputs.has(optional)) {
      missingOptional.push(optional);
      errors.push(`${key} exposes optional input ${optional} but no matching registry input implements it`);
    }
  }

  for (const facet of importantFacets(model)) {
    if (!declared.has(facet)) {
      undeclaredFacets.push(facet);
      warnings.push(`${key} implements ${facet} but product.optional_inputs does not list it`);
    }
  }

  rows.push({
    key,
    family: product.family || '',
    workflows: workflows.join(', '),
    required: (product.required_inputs || []).join(', ') || '-',
    optional: (product.optional_inputs || []).join(', ') || '-',
    payload: testSource.includes(key) ? 'direct' : 'generic',
    status: missingRequired.length || missingOptional.length ? 'FAIL' : 'OK',
    warnings: undeclaredFacets.length ? undeclaredFacets.join(', ') : '-',
  });
}

function printTable() {
  const columns = [
    ['status', 'Status'],
    ['key', 'Model'],
    ['workflows', 'Workflows'],
    ['required', 'Required'],
    ['optional', 'Optional'],
    ['payload', 'Payload'],
    ['warnings', 'Undeclared Facets'],
  ];
  const widths = Object.fromEntries(
    columns.map(([field, label]) => [
      field,
      Math.min(52, Math.max(label.length, ...rows.map((row) => String(row[field] || '').length))),
    ])
  );
  const line = columns
    .map(([field, label]) => label.padEnd(widths[field]))
    .join(' | ');

  console.log(line);
  console.log(columns.map(([field]) => '-'.repeat(widths[field])).join('-|-'));

  for (const row of rows.sort((a, b) => a.key.localeCompare(b.key))) {
    console.log(columns
      .map(([field]) => clip(String(row[field] || ''), widths[field]).padEnd(widths[field]))
      .join(' | '));
  }
}

function clip(value, width) {
  return value.length <= width ? value : `${value.slice(0, Math.max(0, width - 1))}…`;
}

const registries = Object.fromEntries(registryFiles.map((file) => [file, readJson(file)]));
const baseModels = falAiModelsByKey(registries['base.json']);
const testSource = fs.readFileSync(path.join(root, 'tests/Unit/Ai/FalAiPayloadBuilderTest.php'), 'utf8');

/*
 * The model picker groups and sorts image and video models by maker, family
 * and release month (backlog C2): every offered one names all three. A month
 * nobody published is not made up; the card is listed here instead.
 */
const UNDATED = new Set([
  'fal-ai/topaz/upscale/image', // neither fal nor Topaz dates this endpoint
]);

function validatePickerFacts(model) {
  if (!['image', 'video'].includes(model.type) || model.enabled === false || model.attributes?.deprecated) {
    return;
  }

  const product = model.config?.product || {};
  for (const field of ['brand', 'family', 'released']) {
    if (field === 'released' && UNDATED.has(model.key)) {
      continue;
    }

    if (typeof product[field] !== 'string' || !product[field].trim()) {
      errors.push(`${model.key} needs config.product.${field}`);
    }
  }
}

for (const [key, model] of baseModels) {
  validatePickerFacts(model);

  if (!model.config?.product) {
    continue;
  }

  validateProductizedModel('base.json', model, testSource);
}

if (!testSource.includes('testEveryProductizedFalAiModelCanBuildRepresentativePayload')) {
  errors.push('FalAiPayloadBuilderTest.php must include representative payload coverage for every productized model');
}

if (printReport) {
  printTable();
  console.log('');
}

if (warnings.length) {
  console.warn(`fal.ai model audit produced ${warnings.length} warning(s):`);
  for (const warning of warnings) {
    console.warn(`- ${warning}`);
  }
}

if (errors.length) {
  console.error(`fal.ai model audit failed with ${errors.length} issue(s):`);
  for (const error of errors) {
    console.error(`- ${error}`);
  }
  process.exit(1);
}

console.log(`fal.ai base catalogue audit passed for ${rows.length} productized model(s).`);
