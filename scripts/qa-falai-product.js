'use strict';

const fs = require('fs');
const path = require('path');

const root = path.resolve(__dirname, '..');
const registryFiles = ['base.json', 'registry.json'];
const allowedStudios = ['image', 'video', 'visual', 'audio'];
const allowedWorkflows = [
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
];
const expectedProductizedModels = [
  'fal-ai/bytedance/seedance/v1/pro',
  'bytedance/seedance-2.0/text-to-video',
  'bytedance/seedance-2.0/image-to-video',
  'bytedance/seedance-2.0/reference-to-video',
  'bytedance/seedance-2.0/fast/text-to-video',
  'bytedance/seedance-2.0/fast/image-to-video',
  'bytedance/seedance-2.0/fast/reference-to-video',
  'openai/gpt-image-2',
  'openai/gpt-image-2/edit',
  'ideogram/v4',
  'ideogram/v4/image-to-image',
  'ideogram/v4/lora',
  'ideogram/v4/image-to-image/lora',
  'ideogram/v4/tiling',
  'ideogram/v4/tiling/lora',
  'krea/v2/large/text-to-image',
  'krea/v2/medium/text-to-image',
  'krea/v2/medium/turbo/text-to-image',
  'fal-ai/bytedance/seedream/v5/lite/text-to-image',
  'fal-ai/bytedance/seedream/v5/lite/edit',
  'fal-ai/kling-image/v3/text-to-image',
  'fal-ai/kling-image/v3/image-to-image',
  'fal-ai/kling-image/o1',
  'fal-ai/recraft/v4.1/pro/text-to-image',
  'fal-ai/recraft/v4.1/pro/text-to-vector',
  'fal-ai/recraft/v4.1/text-to-image',
  'fal-ai/recraft/v4.1/text-to-vector',
  'fal-ai/recraft/v4.1/utility/pro/text-to-image',
  'fal-ai/recraft/v4.1/utility/text-to-image',
  'fal-ai/topaz/upscale/image',
  'fal-ai/topaz/upscale/video',
  'blackforestlabs/flux-video-upscale',
  'kling/v4',
  'kling/v4/video-to-video/edit',
  'fal-ai/kling-video/v3/standard',
  'fal-ai/kling-video/v3/pro',
  'fal-ai/kling-video/v3/4k',
  'fal-ai/kling-video/v3/pro/motion-control',
  'fal-ai/kling-video/o3/standard',
  'fal-ai/kling-video/o3/pro',
  'fal-ai/kling-video/o3/4k',
  'fal-ai/kling-video/o1/image-to-video',
  'fal-ai/kling-video/o1/standard/image-to-video',
  'fal-ai/kling-video/o1/reference-to-video',
  'fal-ai/kling-video/o1/standard/reference-to-video',
  'fal-ai/kling-video/o1/video-to-video/edit',
  'fal-ai/kling-video/o1/standard/video-to-video/edit',
  'fal-ai/kling-video/o1/video-to-video/reference',
  'fal-ai/kling-video/o1/standard/video-to-video/reference',
  'cassetteai/music-generator',
  'fal-ai/elevenlabs/music',
  'fal-ai/lyria2',
  'fal-ai/lyria3',
  'fal-ai/lyria3/pro',
  'cassetteai/sound-effects-generator',
  'fal-ai/elevenlabs/sound-effects/v2',
  'fal-ai/latentsync',
  'fal-ai/sync-lipsync/v2',
  'fal-ai/kling-video/lipsync/audio-to-video',
  'fal-ai/sync-lipsync/v3',
  'fal-ai/musetalk',
  'veed/lipsync',
  'fal-ai/imageutils/rembg',
  'fal-ai/bria/background/remove',
  'fal-ai/object-removal',
  'fal-ai/bria/product-shot',
  'fal-ai/image-editing/face-enhancement',
  'fal-ai/retoucher',
  'fal-ai/fashn/tryon/v1.5',
  'fal-ai/pixverse/swap',
  'fal-ai/pixverse/sound-effects',
];

const errors = [];

function fail(message) {
  errors.push(message);
}

function readJson(file) {
  try {
    return JSON.parse(fs.readFileSync(file, 'utf8'));
  } catch (error) {
    fail(`${path.relative(root, file)} is not valid JSON: ${error.message}`);
    return null;
  }
}

function isObject(value) {
  return value && typeof value === 'object' && !Array.isArray(value);
}

function validateRegistry(file) {
  const fullPath = path.join(root, 'config', 'registry', file);
  if (!fs.existsSync(fullPath)) {
    fail(`config/registry/${file} is missing`);
    return;
  }

  const registry = readJson(fullPath);
  if (!registry) {
    return;
  }

  const allKeys = new Set();
  const falAiModels = new Map();
  let productCount = 0;

  for (const service of registry.directory || []) {
    for (const model of service.models || []) {
      const key = String(model.key || '');
      if (!key) {
        fail(`${file} has a model without key`);
        continue;
      }
      if (allKeys.has(key)) {
        fail(`${file} has duplicate model key ${key}`);
      }
      allKeys.add(key);

      if (service.key === 'falai') {
        falAiModels.set(key, model);
        validateFalAiModel(file, model);
      }

      if (model.config?.product) {
        productCount += 1;
        validateProductContract(file, model);
      }
    }
  }

  for (const expected of expectedProductizedModels) {
    if (!falAiModels.has(expected)) {
      fail(`${file} is missing productized fal.ai model ${expected}`);
    }
  }

  if (productCount === 0) {
    fail(`${file} has no productized models`);
  }
}

function validateProductContract(file, model) {
  const key = model.key;
  const product = model.config.product;
  const studios = product.studios || [];
  const workflows = product.workflows || [];

  if (!product.family) {
    fail(`${key} in ${file} needs product.family`);
  }
  if (!Array.isArray(studios) || studios.length === 0) {
    fail(`${key} in ${file} needs product.studios`);
  }
  if (!Array.isArray(workflows) || workflows.length === 0) {
    fail(`${key} in ${file} needs product.workflows`);
  }
  for (const studio of studios) {
    if (!allowedStudios.includes(studio)) {
      fail(`${key} in ${file} has unknown studio ${studio}`);
    }
  }
  for (const workflow of workflows) {
    if (!allowedWorkflows.includes(workflow)) {
      fail(`${key} in ${file} has unknown workflow ${workflow}`);
    }
  }
  if (['image', 'video', 'composition'].includes(model.type)) {
    const nativeStudio = model.type === 'composition' ? 'audio' : model.type;
    if (!studios.includes(nativeStudio)) {
      fail(`${key} in ${file} must include native ${nativeStudio} studio`);
    }
  }
  for (const listKey of ['features', 'required_inputs', 'optional_inputs', 'badges']) {
    if (Object.prototype.hasOwnProperty.call(product, listKey) && !Array.isArray(product[listKey])) {
      fail(`${key} in ${file} product.${listKey} must be an array`);
    }
  }
  if (Object.prototype.hasOwnProperty.call(product, 'rank') && Number.isNaN(Number(product.rank))) {
    fail(`${key} in ${file} product.rank must be numeric`);
  }
}

function validateFalAiModel(file, model) {
  const fieldKeys = new Set();
  const params = [...(model.config?.params || []), ...(model.config?.json_params || [])];

  for (const param of params) {
    const key = String(param.key || '');
    if (!key) {
      fail(`${model.key} in ${file} has a parameter without key`);
      continue;
    }
    if (fieldKeys.has(key)) {
      fail(`${model.key} in ${file} repeats parameter ${key}`);
    }
    fieldKeys.add(key);

    for (const option of param.options || []) {
      if (!Object.prototype.hasOwnProperty.call(option, 'value')) {
        fail(`${model.key}.${key} in ${file} has option without value`);
      }
      if (String(option.label || '') === '') {
        fail(`${model.key}.${key} in ${file} has option without label`);
      }
    }

    if (key === 'enhance_prompt') {
      const labels = Object.fromEntries((param.options || []).map((option) => [String(option.value), option.label]));
      if (labels['1'] !== 'On' || labels['0'] !== 'Off') {
        fail(`${model.key}.enhance_prompt in ${file} must use On/Off labels`);
      }
    }
  }

  for (const param of model.config?.json_params || []) {
    const type = param.type || '';
    if (!['json', 'array', 'object', 'list'].includes(type)) {
      fail(`${model.key}.${param.key} in ${file} must use a JSON-compatible type`);
    }
    if (typeof param.placeholder === 'string' && param.placeholder.trim() !== '') {
      try {
        JSON.parse(param.placeholder);
      } catch (error) {
        fail(`${model.key}.${param.key} in ${file} has invalid JSON placeholder`);
      }
    }
  }

  for (const input of model.config?.media_inputs || []) {
    const key = String(input.key || '');
    if (!key) {
      fail(`${model.key} in ${file} has media input without key`);
    }
    if (String(input.field || '') === '') {
      fail(`${model.key} media input ${key} in ${file} needs field`);
    }
    if (String(input.label || '') === '') {
      fail(`${model.key} media input ${key} in ${file} needs label`);
    }
    if (Object.prototype.hasOwnProperty.call(input, 'limit') && Number(input.limit) <= 0) {
      fail(`${model.key} media input ${key} in ${file} needs positive limit`);
    }
  }
}

function validateFrontendPresentation() {
  const modelParams = fs.readFileSync(path.join(root, 'resources/assets/js/app/model-params.js'), 'utf8');
  const modelWorkflows = fs.readFileSync(path.join(root, 'resources/assets/js/app/model-workflows.js'), 'utf8');
  const imagine = fs.readFileSync(path.join(root, 'resources/assets/js/app/imagine.js'), 'utf8');
  const video = fs.readFileSync(path.join(root, 'resources/assets/js/app/video.js'), 'utf8');
  const visualStudio = fs.readFileSync(path.join(root, 'resources/assets/js/app/visual-studio.jsx'), 'utf8');
  const modelParamField = fs.readFileSync(path.join(root, 'resources/views/snippets/model-param-field.twig'), 'utf8');

  for (const snippet of [
    "enhance_prompt: { label: 'Améliorer l\\'invite'",
    "tiling_mode: { label: 'Direction de carrelage'",
    "H264_output: { label: 'Compatibilité H.264'",
    "control: 'toggle'",
    'elementFieldLabel',
    'isElementMediaField',
    'uploadImageToLibrary',
    "'Image principale'",
    "'Images de référence'",
    "'Une image par ligne'",
    'export function rangeProgress',
  ]) {
    if (!modelParams.includes(snippet)) {
      fail(`model-params.js is missing ${snippet}`);
    }
  }

  for (const snippet of [
    '...(adapter?.model?.config?.json_params || [])',
    'createModelParamSummaryItem',
    'summarizeModelJsonParam',
    'Storyboard ${count}',
    "LoRA${count > 1 ? 's' : ''}",
    'elementFieldLabel(key)',
    'elementFieldPlaceholder(key, true)',
    'isElementMediaField(key)',
    'uploadElementFiles',
    'RangeControl',
    'className="range-control"',
    "'--range-progress'",
  ]) {
    if (!visualStudio.includes(snippet)) {
      fail(`visual-studio.jsx is missing ${snippet}`);
    }
  }

  if (!modelParamField.includes('class="range-control"') || !modelParamField.includes('class="range-input"')) {
    fail('model-param-field.twig must use the Avatawork range-control primitive');
  }

  if (!modelParamField.includes('class="color-control"') || !modelParamField.includes('class="color-control-input"')) {
    fail('model-param-field.twig must use the Avatawork color-control primitive');
  }

  if (!visualStudio.includes('className="color-control"') || !visualStudio.includes('className="color-control-input"')) {
    fail('visual-studio.jsx must use the Avatawork color-control primitive');
  }

  if (!modelParamField.includes('uploadElementMedia($event, f, index, key)')
    || !modelParamField.includes('isElementMediaField(key)')
    || !modelParamField.includes('type="file"')
  ) {
    fail('model-param-field.twig must render element image fields with upload controls');
  }

  if (!visualStudio.includes('uploadElementFiles(event, index, key, item[key])')
    || !visualStudio.includes('isElementMediaField(key)')
    || !visualStudio.includes('type="file"')
  ) {
    fail('visual-studio.jsx must render element image fields with upload controls');
  }

  if (!modelWorkflows.includes('export function legacyAdapterWorkflows(adapter, kind =')
    || !modelWorkflows.includes("workflows.push('image.create')")
    || !modelWorkflows.includes("workflows.push('image.edit')")
    || !modelWorkflows.includes("workflows.push('image.upscale')")
    || !modelWorkflows.includes("const workflows = ['video.create']")
    || !modelWorkflows.includes("workflows.push('video.reference')")
    || !modelWorkflows.includes("activeWorkflow === 'image.create'")
    || !modelWorkflows.includes("activeWorkflow === 'video.create'")
    || !modelWorkflows.includes('next.frames =')
  ) {
    fail('model-workflows.js must preserve workflow visibility for legacy models without config.product');
  }

  // image.create used to null out `images` and drop every media input that did
  // not name the workflow explicitly, which hid a model's reference slots behind
  // the Modifier tab. Beta feedback: generating from references is creation, not
  // modification. The slots stay, optional, and the painted mask stays out —
  // there is nothing to paint on before there is a source image.
  if (modelWorkflows.includes('next.images = null')
    || !modelWorkflows.includes('next.images = { ...next.images, required: false }')
    || !modelWorkflows.includes('.filter(input => !isMaskInput(input))')
    || !modelWorkflows.includes('function isMaskInput(input)')
  ) {
    fail('model-workflows.js must keep a model whole in image.create: optional references, no mask');
  }

  if (!imagine.includes("from './model-workflows'")
    || !imagine.includes('workflowActiveModelConfig')
    || !imagine.includes('visibleWorkflowAdapters')
    || !imagine.includes('resolveAdapterAlias')
  ) {
    fail('imagine.js must use the shared model workflow helper');
  }

  if (!video.includes("from './model-workflows'")
    || !video.includes('workflowActiveModelConfig')
    || !video.includes('visibleWorkflowAdapters')
    || !video.includes('resolveAdapterAlias')
    || !video.includes('hasAnyReferenceInput()')
    || !video.includes('data.frame_type = framesConfig.mode')
  ) {
    fail('video.js must use the shared model workflow helper and preserve video reference behavior');
  }

  const imagineTemplate = fs.readFileSync(path.join(root, 'resources/views/templates/app/imagine.twig'), 'utf8');
  const videoTemplate = fs.readFileSync(path.join(root, 'resources/views/templates/app/video.twig'), 'utf8');

  for (const snippet of ['activeImagesConfig()', 'activeMediaInputs()', 'adapterDisplayName()']) {
    if (!imagineTemplate.includes(snippet)) {
      fail(`imagine.twig is missing workflow-aware variant presentation (${snippet})`);
    }
  }

  for (const snippet of ['activeFramesConfig()', 'activeMediaInputs()', 'adapterDisplayName()']) {
    if (!videoTemplate.includes(snippet)) {
      fail(`video.twig is missing workflow-aware variant presentation (${snippet})`);
    }
  }

  for (const [file, contents] of [
    ['resources/views/snippets/model-param-field.twig', modelParamField],
    ['resources/assets/js/app/visual-studio.jsx', visualStudio],
  ]) {
    for (const forbidden of ['One URL per line', 'Video URL', 'Copy URL', 'URL copied', 'Unable to copy URL', 'https://...safetensors', 'type="url"', 'type="range" class="w-full"', 'class="range"', 'className="w-full"', 'className="range"', "key.replace(/_/g, ' ')"]) {
      if (contents.includes(forbidden)) {
        fail(`${file} should not expose raw product-control wording (${forbidden})`);
      }
    }
  }
}

function validatePublicManifestIfPresent() {
  const manifestPath = path.join(root, 'public/.vite/manifest.json');
  if (!fs.existsSync(manifestPath)) {
    return;
  }

  const manifest = readJson(manifestPath);
  if (!manifest) {
    return;
  }

  const manifestText = JSON.stringify(manifest);
  const entries = [
    'resources/assets/js/app/imagine.js',
    'resources/assets/js/app/video.js',
    'resources/assets/js/app/visual-studio.jsx',
  ];

  for (const entry of entries) {
    if (!isObject(manifest[entry])) {
      fail(`public manifest is missing ${entry}`);
    }
  }
  if (!manifestText.includes('model-params') && !manifestText.includes('model-workflows')) {
    fail('public manifest is missing shared model parameter/workflow chunk');
  }
}

for (const file of registryFiles) {
  validateRegistry(file);
}
validateFrontendPresentation();
validatePublicManifestIfPresent();

if (errors.length) {
  console.error(`fal.ai QA failed with ${errors.length} issue(s):`);
  for (const error of errors) {
    console.error(`- ${error}`);
  }
  process.exit(1);
}

console.log('fal.ai product QA passed.');
