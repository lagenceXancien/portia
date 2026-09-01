'use strict';

export function productConfig(adapter) {
    return adapter?.model?.config?.product || {};
}

export function isStudioHiddenAdapter(adapter) {
    return Boolean(productConfig(adapter).hidden_in_studios);
}

export function visibleStudioAdapters(adapters = []) {
    return (adapters || []).filter(adapter => !isStudioHiddenAdapter(adapter));
}

export function applyAliasGrants(adapters = []) {
    const grantedCanonicalKeys = new Set();

    for (const adapter of adapters || []) {
        const product = productConfig(adapter);

        if (product.alias_of && adapter?.model?.granted) {
            grantedCanonicalKeys.add(product.alias_of);
        }
    }

    for (const adapter of adapters || []) {
        if (grantedCanonicalKeys.has(adapter?.model?.key)) {
            adapter.model = {
                ...adapter.model,
                granted: true,
            };
        }
    }

    return adapters || [];
}

export function resolveAdapterAlias(adapters = [], key = '') {
    const requestedKey = String(key || '').trim();
    if (!requestedKey) {
        return null;
    }

    const direct = (adapters || []).find(adapter => adapter?.model?.key === requestedKey) || null;
    const aliasOf = direct ? productConfig(direct).alias_of : '';

    if (!aliasOf) {
        return direct;
    }

    return (adapters || []).find(adapter => adapter?.model?.key === aliasOf) || direct;
}

export function adapterWorkflows(adapter, kind = 'image') {
    const workflows = productConfig(adapter).workflows;

    if (Array.isArray(workflows) && workflows.length > 0) {
        return workflows;
    }

    return legacyAdapterWorkflows(adapter, kind);
}

export function legacyAdapterWorkflows(adapter, kind = 'image') {
    const config = adapter?.model?.config || {};

    if (kind === 'video') {
        const workflows = ['video.create'];

        if (config.frames || config.media_inputs?.length) {
            workflows.push('video.reference');
        }

        return workflows;
    }

    const workflows = [];

    if (config.prompt === false && config.images?.required) {
        workflows.push('image.upscale');
        return workflows;
    }

    workflows.push('image.create');

    if (config.images || config.media_inputs?.length) {
        workflows.push('image.edit');
    }

    return workflows;
}

export function adapterMatchesWorkflow(adapter, workflow = 'all', kind = 'image') {
    if (!adapter || isStudioHiddenAdapter(adapter)) {
        return false;
    }

    if (!workflow || workflow === 'all') {
        return true;
    }

    return adapterWorkflows(adapter, kind).includes(workflow);
}

export function workflowAdapters(adapters = [], workflow = 'all', kind = 'image') {
    const visible = visibleStudioAdapters(adapters);
    const filtered = visible.filter(adapter => adapterMatchesWorkflow(adapter, workflow, kind));
    return filtered.length ? filtered : visible;
}

export function workflowCount(adapters = [], workflow = 'all', kind = 'image') {
    return visibleStudioAdapters(adapters).filter(adapter => adapterMatchesWorkflow(adapter, workflow, kind)).length;
}

export function findWorkflowForAdapter(adapter, workflowTabs = [], kind = 'image') {
    if (!adapter || isStudioHiddenAdapter(adapter)) {
        return null;
    }

    const validTabs = new Set((workflowTabs || []).map(tab => tab.key));
    return adapterWorkflows(adapter, kind).find(workflow => validTabs.has(workflow)) || null;
}

export function workflowLabel(workflow = 'all', workflowTabs = []) {
    return (workflowTabs || []).find(tab => tab.key === workflow)?.label || '';
}

export function isWorkflowVariant(adapter, workflow = 'all', workflowTabs = [], kind = 'image') {
    if (!adapter || !workflow || workflow === 'all') {
        return false;
    }

    const validTabs = new Set((workflowTabs || []).map(tab => tab.key));
    const workflows = adapterWorkflows(adapter, kind).filter(item => validTabs.size === 0 || validTabs.has(item));
    return workflows.length > 1;
}

export function productDisplayName(adapter) {
    const product = productConfig(adapter);
    const family = String(product.family || '').trim();
    const variant = String(product.variant_label || '').trim();

    if (family && variant) {
        return `${family} ${variant}`;
    }

    return adapter?.model?.name || '';
}

export function publicModelName(adapter) {
    return productDisplayName(adapter) || cleanModelKeyLabel(adapter?.model?.key || adapter?.model?.name || '');
}

export function publicModelNameForKey(adapters = [], key = '') {
    const value = String(key || '').trim();
    if (!value) {
        return '';
    }

    const adapter = resolveAdapterAlias(adapters, value);
    if (adapter) {
        return publicModelName(adapter);
    }

    return cleanModelKeyLabel(value);
}

export function cleanModelKeyLabel(value = '') {
    const raw = String(value || '').trim();
    if (!raw) {
        return '';
    }

    const last = raw.split('/').filter(Boolean).pop() || raw;
    return last
        .replace(/[_-]+/g, ' ')
        .replace(/\s+/g, ' ')
        .trim()
        .replace(/\b(gpt|ai|hq|hd|sd|v\d+|o\d+|tts)\b/gi, match => match.toUpperCase())
        .replace(/\b\w/g, match => match.toUpperCase());
}

export function adapterDisplayName(adapter, workflow = 'all', workflowTabs = [], kind = 'image') {
    return publicModelName(adapter);
}

export function activeModelConfig(adapter, workflow = 'all', kind = 'image') {
    const config = adapter?.model?.config || {};
    const activeWorkflow = workflow && workflow !== 'all' ? workflow : null;
    const next = {
        ...config,
        params: filterWorkflowItems(config.params || [], activeWorkflow),
        json_params: filterWorkflowItems(config.json_params || [], activeWorkflow),
        media_inputs: filterWorkflowItems(config.media_inputs || [], activeWorkflow),
    };

    if (config.images) {
        next.images = filterWorkflowItem(config.images, activeWorkflow) ? { ...config.images } : null;
    }

    if (config.frames) {
        next.frames = filterWorkflowItem(config.frames, activeWorkflow) ? { ...config.frames } : null;
    }

    if (kind === 'image') {
        if (activeWorkflow === 'image.create') {
            next.images = null;
            next.media_inputs = next.media_inputs.filter(input => input.workflows?.includes('image.create'));
        }

        if (activeWorkflow === 'image.edit' || activeWorkflow === 'image.pattern') {
            if (next.images) {
                next.images = { ...next.images, required: true };
            }
        }
    }

    if (kind === 'video') {
        if (next.frames?.workflow_limits?.[activeWorkflow]) {
            next.frames = {
                ...next.frames,
                limit: next.frames.workflow_limits[activeWorkflow],
            };
        }

        if (activeWorkflow === 'video.create' && next.frames) {
            const requiredInputs = productConfig(adapter).required_inputs || [];
            const requiresFrame = requiredInputs.some(input => [
                'image',
                'frame',
                'frames',
                'start_image',
                'reference_images',
            ].includes(input));

            next.frames = { ...next.frames, required: requiresFrame, mode: 'auto' };
        }

        if (activeWorkflow === 'video.reference' && next.frames) {
            next.frames = { ...next.frames, required: true, mode: 'reference' };
        }
    }

    return next;
}

function filterWorkflowItems(items = [], workflow = null) {
    return (items || []).filter(item => filterWorkflowItem(item, workflow));
}

function filterWorkflowItem(item, workflow = null) {
    if (!workflow) {
        return true;
    }

    const workflows = item?.workflows;
    return !Array.isArray(workflows) || workflows.length === 0 || workflows.includes(workflow);
}
