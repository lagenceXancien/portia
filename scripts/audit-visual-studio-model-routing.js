'use strict';

const fs = require('fs');
const path = require('path');

const root = path.resolve(__dirname, '..');
const visualStudioPath = path.join(root, 'resources/assets/js/app/visual-studio.jsx');
const visualStudioRoutingPath = path.join(root, 'resources/assets/js/app/visual-studio-model-routing.js');
const registryPath = path.join(root, 'config/registry/base.json');
const source = fs.readFileSync(visualStudioPath, 'utf8').replace(/\r\n/g, '\n');
const routingSource = fs.readFileSync(visualStudioRoutingPath, 'utf8').replace(/\r\n/g, '\n');
const registry = JSON.parse(fs.readFileSync(registryPath, 'utf8'));
const errors = [];

function fail(message) {
  errors.push(message);
}

function requireSnippet(snippet, message) {
  if (!source.includes(snippet)) {
    fail(message || `visual-studio.jsx is missing ${snippet}`);
  }
}

function requireRoutingSnippet(snippet, message) {
  if (!routingSource.includes(snippet)) {
    fail(message || `visual-studio-model-routing.js is missing ${snippet}`);
  }
}

function productizedFalAiModels() {
  const models = [];

  for (const service of registry.directory || []) {
    if (service.key !== 'falai') {
      continue;
    }

    for (const model of service.models || []) {
      if (model.config?.product) {
        models.push(model);
      }
    }
  }

  return models;
}

const expectedImageWorkflows = new Set();
const expectedVideoWorkflows = new Set();

for (const model of productizedFalAiModels()) {
  for (const workflow of model.config.product.workflows || []) {
    if (workflow.startsWith('image.')) {
      expectedImageWorkflows.add(workflow);
    }
    if (workflow.startsWith('video.')) {
      expectedVideoWorkflows.add(workflow);
    }
  }
}

for (const workflow of expectedImageWorkflows) {
  requireSnippet(`'${workflow}'`, `Visual Studio must mention image workflow ${workflow}`);
}

for (const workflow of expectedVideoWorkflows) {
  requireSnippet(`'${workflow}'`, `Visual Studio must mention video workflow ${workflow}`);
}

for (const snippet of [
  "if (role === 'upscale')",
  "return ['image.upscale'];",
  "return ['image.remove-background'];",
  "return ['image.edit', 'image.remove-object', 'image.pattern'];",
  "return ['image.create', 'image.pattern', 'image.vector'];",
  'filterImageAdaptersForRole(imageAdapters',
  'pickImageAdapterForRole(imageAdapters',
]) {
  requireSnippet(snippet, `Visual Studio image routing must include ${snippet}`);
}

for (const snippet of [
  'function videoWorkflowsForInboundRoles',
  "return ['video.lipsync', 'video.sound-effects', 'video.edit', 'video.upscale'];",
  "return ['video.swap', 'video.edit', 'video.upscale'];",
  "return hasMotionControl\n            ? ['video.motion', 'video.edit', 'video.upscale']\n            : ['video.sound-effects', 'video.edit', 'video.upscale'];",
  "return ['video.motion', 'video.create'];",
  "return ['video.reference', 'video.create'];",
  "return ['video.create'];",
  "return ['video.create', 'video.reference', 'video.motion'];",
  'function filterVideoAdaptersForNode',
  'selectCompatibleVideoAdapter(compatible',
  'preferredKey: canonicalKey(preferredModelKey)',
  'incompatible_video_model',
]) {
  requireSnippet(snippet, `Visual Studio video routing must include ${snippet}`);
}

for (const snippet of [
  'if (requestedKey)',
  'return findByKey(requestedKey);',
  'findByKey(keys.globalKey)',
  'findByKey(keys.preferredKey)',
]) {
  requireRoutingSnippet(snippet, `Visual Studio compatible model selection must include ${snippet}`);
}

for (const snippet of [
  'appendNodeModelParams(body, effectiveImageAdapter',
  'appendNodeModelParams(body, effectiveVideoAdapter',
  'appendConnectedMediaInputs(body, effectiveImageAdapter',
  'appendConnectedMediaInputs(body, effectiveVideoAdapter',
  "body.append('frame_library_item_ids[]'",
  "body.append('frames[]'",
  'frameSet.frames.every((frame) => frame.resourceId)',
  'findMissingRequiredConnectedMediaInput(effectiveImageAdapter',
  'findMissingRequiredConnectedMediaInput(effectiveVideoAdapter',
]) {
  requireSnippet(snippet, `Visual Studio payload routing must include ${snippet}`);
}

for (const snippet of [
  'function VideoAssetInput',
  'function LibraryVideoPicker',
  "api.get('/library/videos'",
  "api.post('/library/videos'",
  'LIBRARY_VIDEO_NODE_ROLES',
]) {
  requireSnippet(snippet, `Visual Studio video source UI must include ${snippet}`);
}

if (source.includes('Add video source')) {
  fail('Visual Studio video source must not expose a raw URL/text placeholder.');
}

const summary = {
  imageWorkflows: [...expectedImageWorkflows].sort(),
  productizedModels: productizedFalAiModels().length,
  videoWorkflows: [...expectedVideoWorkflows].sort(),
};

if (errors.length) {
  console.error(`Visual Studio model routing audit failed with ${errors.length} issue(s):`);
  for (const error of errors) {
    console.error(`- ${error}`);
  }
  process.exit(1);
}

console.log(`Visual Studio model routing audit passed for ${summary.productizedModels} fal.ai productized model(s).`);
console.log(`Image workflows: ${summary.imageWorkflows.join(', ')}`);
console.log(`Video workflows: ${summary.videoWorkflows.join(', ')}`);
