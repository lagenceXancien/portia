'use strict';

import React, { useCallback, useEffect, useMemo, useRef, useState } from 'react';

import api from './api';
import { toast } from '../base/toast';
import { __, p__ } from '../base/translate';

const quiet = { errorHandler: false };
const errorText = (error) => error?.response?.data?.message || __('The request didn’t go through. Your input has been kept: you can try again.');

/** Normalizes the server config from GET /api/processes/:id/webhook into safe form state. */
export function normalizeTriggerConfig(data = {}) {
    const hmacAvailable = data?.hmac_available === true;
    const rawAuth = String(data?.auth_mode || 'token');
    const authMode = !hmacAvailable && rawAuth !== 'token' ? 'token' : (['token', 'hmac', 'either'].includes(rawAuth) ? rawAuth : 'token');
    const targetMode = data?.target_mode === 'create_project' ? 'create_project' : 'fixed';
    const rawMapping = data?.mapping && typeof data.mapping === 'object' && !Array.isArray(data.mapping) ? data.mapping : {};
    const mapping = {};
    Object.entries(rawMapping).forEach(([key, val]) => {
        if (typeof key === 'string' && key.trim()) {
            mapping[key.trim()] = typeof val === 'string' ? val : String(val ?? '');
        }
    });

    return {
        enabled: data?.enabled === true,
        path: String(data?.path || ''),
        target_mode: targetMode,
        on: String(data?.on || ''),
        project_name: String(data?.project_name || ''),
        auth_mode: authMode,
        mapping,
        ai_fallback: data?.ai_fallback === true,
        has_token: data?.has_token === true,
        token_hint: String(data?.token_hint || ''),
        has_hmac: data?.has_hmac === true,
        hmac_hint: String(data?.hmac_hint || ''),
        hmac_available: hmacAvailable,
        capture: {
            listening: data?.capture?.listening === true,
            listening_until: Number(data?.capture?.listening_until || 0),
            sample: data?.capture?.sample || null,
        },
    };
}

/** Builds a clean PUT /api/processes/:id/webhook payload from UI draft state. */
export function buildWebhookSavePayload(draft = {}) {
    const targetMode = draft.target_mode === 'create_project' ? 'create_project' : 'fixed';
    const hmacAvailable = draft.hmac_available === true;
    const authMode = !hmacAvailable && draft.auth_mode !== 'token'
        ? 'token'
        : (['token', 'hmac', 'either'].includes(draft.auth_mode) ? draft.auth_mode : 'token');
    const mapping = {};
    Object.entries(draft.mapping || {}).forEach(([label, path]) => {
        const cleanLabel = String(label || '').trim();
        const cleanPath = String(path || '').trim();
        if (cleanLabel && cleanPath) {
            mapping[cleanLabel] = cleanPath;
        }
    });

    return {
        enabled: draft.enabled === true,
        target_mode: targetMode,
        on: targetMode === 'fixed' ? String(draft.on || '').trim() : '',
        project_name: targetMode === 'create_project' ? String(draft.project_name || '').trim() : '',
        auth_mode: authMode,
        mapping,
        ai_fallback: draft.ai_fallback === true,
    };
}

/** Inserts {Label} cleanly into a project name template without duplicating it. */
export function insertPlaceholder(template, label) {
    const token = `{${String(label || '').trim()}}`;
    const base = String(template || '').trim();
    if (!label || !String(label).trim()) return base;
    if (base.includes(token)) return base;
    return base ? `${base} ${token}` : token;
}

/** Plain-language status label and visual tone for a recent call row. */
export function deliveryStatusInfo(delivery = {}) {
    switch (delivery.status) {
        case 'started':
            return { label: __('Started'), tone: 'success', dot: 'bg-success' };
        case 'failed':
            return { label: __('Failed'), tone: 'failure', dot: 'bg-failure' };
        case 'captured':
            return { label: __('Sample captured'), tone: 'neutral', dot: 'bg-content-dimmed' };
        default:
            return { label: __('Pending'), tone: 'neutral', dot: 'bg-content-super-dimmed' };
    }
}

/** Builds a PUT /webhook payload, forcing enabled: true when a connected-app trigger owns the launch. */
export function buildWebhookPayloadForSave(draft = {}, { appActive = false } = {}) {
    const payload = buildWebhookSavePayload(draft);
    if (appActive) {
        payload.enabled = true;
    }
    return payload;
}

const IGNORED_POLLING_KEYS = new Set(['interval', 'polling_interval', 'poll_interval']);

/**
 * Extracts clean user-facing schema fields for a connected-app trigger:
 * strips deprecated properties and low-level polling intervals, and separates required vs optional fields.
 */
export function extractTriggerSchemaFields(configSchema = null) {
    const props = configSchema?.properties && typeof configSchema.properties === 'object' ? configSchema.properties : {};
    const requiredSet = new Set(Array.isArray(configSchema?.required) ? configSchema.required : []);
    const required = [];
    const optional = [];

    Object.entries(props).forEach(([key, spec]) => {
        if (!spec || typeof spec !== 'object') return;
        if (!['string', 'number', 'integer', 'boolean'].includes(spec.type)) return;
        if (IGNORED_POLLING_KEYS.has(key.toLowerCase())) return;
        if (spec.deprecated === true || /^deprecated\b/i.test(String(spec.description || '').trim())) return;
        const entry = {
            key,
            type: spec.type,
            title: String(spec.title || key),
            description: String(spec.description || '').trim(),
            required: requiredSet.has(key),
        };
        if (entry.required) required.push(entry);
        else optional.push(entry);
    });

    return { required, optional };
}

/** Normalizes a native connected-app trigger binding (PR C). */
export function normalizeComposioTriggerState(data = null) {
    if (!data || typeof data !== 'object') {
        return { toolkit: '', trigger_slug: '', trigger_name: '', enabled: true, config: {} };
    }
    const rawCfg = data.config && typeof data.config === 'object' && !Array.isArray(data.config) ? data.config : {};
    return {
        toolkit: String(data.toolkit || '').trim().toLowerCase(),
        trigger_slug: String(data.trigger_slug || '').trim(),
        trigger_name: String(data.trigger_name || '').trim(),
        enabled: data.status !== 'paused',
        config: { ...rawCfg },
    };
}

/** Builds a clean, schema-typed PUT /api/processes/:id/composio-trigger payload. */
export function buildComposioTriggerPayload(state = {}, configSchema = null) {
    const props = configSchema?.properties && typeof configSchema.properties === 'object' ? configSchema.properties : {};
    const cleanConfig = {};
    Object.entries(state.config || {}).forEach(([k, v]) => {
        const key = typeof k === 'string' ? k.trim() : '';
        if (!key || v === '' || v === null || v === undefined) return;
        const type = props[key]?.type;
        if (type === 'boolean') {
            cleanConfig[key] = Boolean(v);
        } else if (type === 'integer') {
            const parsed = Number.parseInt(String(v), 10);
            if (Number.isFinite(parsed)) cleanConfig[key] = parsed;
        } else if (type === 'number') {
            const parsed = Number(v);
            if (Number.isFinite(parsed)) cleanConfig[key] = parsed;
        } else {
            cleanConfig[key] = v;
        }
    });
    return {
        toolkit: String(state.toolkit || '').trim().toLowerCase(),
        trigger_slug: String(state.trigger_slug || '').trim(),
        trigger_name: String(state.trigger_name || '').trim(),
        enabled: state.enabled !== false,
        config: cleanConfig,
    };
}

/** Technical snippet kept tucked inside the collapsed developer disclosure. */
export function buildTechnicalExample(origin, path, version, authMode = 'token', revealedToken = '') {
    const url = `${origin || ''}${path || ''}`;
    const answers = Object.fromEntries((version?.ask || []).map((q) => [q.label, '…']));
    const body = JSON.stringify(Object.keys(answers).length ? { answers } : { source: 'form' });
    const lines = [`curl -X POST ${url}`];
    if (authMode === 'hmac') {
        lines.push('  -H "webhook-id: msg_123"');
        lines.push('  -H "webhook-timestamp: $(date +%s)"');
        lines.push('  -H "webhook-signature: v1,<signature>"');
    } else {
        lines.push(`  -H "Authorization: Bearer ${revealedToken || '<your-key>'}"`);
    }
    lines.push('  -H "Content-Type: application/json"');
    lines.push(`  -d '${body}'`);
    return lines.join(' \\\n');
}

function formatShortDate(seconds) {
    if (!seconds) return '';
    const date = new Date(Number(seconds) * 1000);
    return date.toLocaleString(document.documentElement.lang || undefined, {
        day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit',
    });
}

async function copyText(text, okMessage) {
    try {
        await navigator.clipboard.writeText(text);
        toast.success(okMessage);
    } catch {
        toast.error(__('Copy it manually.'));
    }
}

/**
 * Calm, plain-language external trigger & recent calls panel inside ProcessWindow.
 * Zero developer jargon in front-facing copy; technical example tucked behind <details>.
 */
export function ProcessTriggerPanel({ process, version, onSaved, onSaveStateChange }) {
    const [loading, setLoading] = useState(true);
    const [saving, setSaving] = useState(false);
    const [rotating, setRotating] = useState(null);
    const [capturing, setCapturing] = useState(false);
    const [config, setConfig] = useState(null);
    const [draft, setDraft] = useState(null);
    const [folders, setFolders] = useState([]);
    const [deliveries, setDeliveries] = useState([]);
    const [deliveriesLoading, setDeliveriesLoading] = useState(false);
    const [showAllDeliveries, setShowAllDeliveries] = useState(false);
    const [revealedToken, setRevealedToken] = useState('');
    const [revealedHmac, setRevealedHmac] = useState('');
    const [activeQuestion, setActiveQuestion] = useState('');
    const [replayingId, setReplayingId] = useState(null);
    const [replayOpenId, setReplayOpenId] = useState(null);
    const [replayDrafts, setReplayDrafts] = useState({});
    // PR C: native connected-app trigger state
    const [triggerSource, setTriggerSource] = useState('external'); // 'external' | 'app'
    const [appCatalog, setAppCatalog] = useState({ configured: false, webhook_configured: false, apps: [] });
    const [savedAppTrigger, setSavedAppTrigger] = useState(null);
    const [appDraft, setAppDraft] = useState(normalizeComposioTriggerState(null));
    const [removingApp, setRemovingApp] = useState(false);
    const pollRef = useRef(null);

    const questions = useMemo(() => (version?.ask || []).filter((q) => q && q.label), [version]);

    const stopPolling = useCallback(() => {
        if (pollRef.current) {
            clearInterval(pollRef.current);
            pollRef.current = null;
        }
    }, []);

    const loadDeliveries = useCallback(async () => {
        setDeliveriesLoading(true);
        try {
            const response = await api.get(`/processes/${process.id}/webhook/deliveries`, {}, quiet);
            setDeliveries(response.data?.data || []);
        } catch {
            setDeliveries([]);
        } finally {
            setDeliveriesLoading(false);
        }
    }, [process.id]);

    const loadAll = useCallback(async () => {
        setLoading(true);
        setRevealedToken('');
        setRevealedHmac('');
        setReplayOpenId(null);
        setShowAllDeliveries(false);
        try {
            const [cfgRes, foldersRes, delRes, catRes, appRes] = await Promise.all([
                api.get(`/processes/${process.id}/webhook`, {}, quiet),
                api.get('/work-folders', { root: 1, limit: 100 }, quiet).catch(() => ({ data: { data: [] } })),
                api.get(`/processes/${process.id}/webhook/deliveries`, {}, quiet).catch(() => ({ data: { data: [] } })),
                api.get('/processes/composio-triggers', {}, quiet).catch(() => ({ data: { configured: false, webhook_configured: false, apps: [] } })),
                api.get(`/processes/${process.id}/composio-trigger`, {}, quiet).catch(() => ({ data: { trigger: null, webhook_configured: false } })),
            ]);
            const normalized = normalizeTriggerConfig(cfgRes.data || {});
            const rootFolders = foldersRes.data?.data || [];
            // Server resolves `on` strictly by folder name (never by UUID); match case-insensitively to canonical name.
            if (normalized.on) {
                const byName = rootFolders.find((f) => String(f.name || '').trim().toLowerCase() === normalized.on.trim().toLowerCase());
                if (byName) normalized.on = byName.name;
            }
            setConfig(normalized);
            setDraft(normalized);
            setFolders(rootFolders);
            setDeliveries(delRes.data?.data || []);
            const catalogData = catRes.data || { configured: false, webhook_configured: false, apps: [] };
            setAppCatalog({
                configured: catalogData.configured === true,
                webhook_configured: catalogData.webhook_configured === true,
                apps: Array.isArray(catalogData.apps) ? catalogData.apps : [],
            });
            const bound = appRes.data?.trigger || null;
            setSavedAppTrigger(bound);
            setAppDraft(normalizeComposioTriggerState(bound));
            if (bound && !normalized.enabled) {
                setTriggerSource('app');
            } else {
                setTriggerSource('external');
            }
        } catch (error) {
            toast.error(errorText(error));
        } finally {
            setLoading(false);
        }
    }, [process.id]);

    useEffect(() => {
        loadAll();
        return stopPolling;
    }, [loadAll, stopPolling]);

    // Poll capture endpoint while listening is active; clean up immediately when stopped or unmounted.
    useEffect(() => {
        stopPolling();
        if (!draft?.capture?.listening) return undefined;
        pollRef.current = setInterval(async () => {
            try {
                const res = await api.get(`/processes/${process.id}/webhook/capture`, {}, quiet);
                const cap = res.data || {};
                setDraft((prev) => (prev ? { ...prev, capture: { listening: cap.listening === true, listening_until: Number(cap.listening_until || 0), sample: cap.sample || prev.capture?.sample || null } } : prev));
                setConfig((prev) => (prev ? { ...prev, capture: { listening: cap.listening === true, listening_until: Number(cap.listening_until || 0), sample: cap.sample || prev.capture?.sample || null } } : prev));
                if (!cap.listening) {
                    stopPolling();
                    if (cap.sample) {
                        toast.success(__('Sample received.'));
                        loadDeliveries();
                    }
                }
            } catch {
                stopPolling();
            }
        }, 2500);
        return stopPolling;
    }, [draft?.capture?.listening, process.id, stopPolling, loadDeliveries]);

    const webhookDirty = useMemo(() => {
        if (!config || !draft) return false;
        return JSON.stringify(buildWebhookSavePayload(config)) !== JSON.stringify(buildWebhookSavePayload(draft));
    }, [config, draft]);

    const selectedApp = useMemo(
        () => appCatalog.apps.find((a) => a.slug === appDraft.toolkit) || null,
        [appCatalog.apps, appDraft.toolkit],
    );
    const availableEvents = selectedApp?.triggers || [];
    const selectedEvent = useMemo(
        () => availableEvents.find((t) => t.slug === appDraft.trigger_slug) || null,
        [availableEvents, appDraft.trigger_slug],
    );
    const { required: requiredEventFields, optional: optionalEventFields } = useMemo(
        () => extractTriggerSchemaFields(selectedEvent?.config_schema || null),
        [selectedEvent],
    );

    const appDirty = useMemo(() => {
        if (triggerSource !== 'app' || (!appCatalog.webhook_configured && !savedAppTrigger)) return false;
        if (!savedAppTrigger && !appDraft.toolkit && !appDraft.trigger_slug) return false;
        return JSON.stringify(buildComposioTriggerPayload(normalizeComposioTriggerState(savedAppTrigger), selectedEvent?.config_schema || null))
            !== JSON.stringify(buildComposioTriggerPayload(appDraft, selectedEvent?.config_schema || null));
    }, [triggerSource, appCatalog.webhook_configured, savedAppTrigger, appDraft, selectedEvent]);

    const dirty = webhookDirty || appDirty;

    const save = useCallback(async ({ silent = false } = {}) => {
        if (!draft || saving) return false;
        const appActive = Boolean(appDirty || savedAppTrigger);
        const payload = buildWebhookPayloadForSave(draft, { appActive });
        if (payload.enabled && payload.target_mode === 'fixed' && !payload.on) {
            toast.error(__('Choose a project before saving.'));
            return false;
        }
        if (appDirty && (!appDraft.toolkit || !appDraft.trigger_slug)) {
            toast.error(__('Choose a connected app and an event.'));
            return false;
        }
        setSaving(true);
        try {
            if (webhookDirty || appDirty || payload.enabled) {
                const response = await api.put(`/processes/${process.id}/webhook`, payload, quiet);
                const normalized = normalizeTriggerConfig(response.data || {});
                setConfig(normalized);
                setDraft(normalized);
            }
            if (appDirty) {
                const appRes = await api.put(
                    `/processes/${process.id}/composio-trigger`,
                    buildComposioTriggerPayload(appDraft, selectedEvent?.config_schema || null),
                    quiet,
                );
                const bound = appRes.data?.trigger || null;
                setSavedAppTrigger(bound);
                setAppDraft(normalizeComposioTriggerState(bound));
            }
            if (!silent) toast.success(__('Trigger settings saved.'));
            onSaved?.();
            return true;
        } catch (error) {
            toast.error(errorText(error));
            return false;
        } finally {
            setSaving(false);
        }
    }, [draft, saving, process.id, onSaved, webhookDirty, appDirty, appDraft, savedAppTrigger, selectedEvent]);

    const removeAppTrigger = async () => {
        if (removingApp || !savedAppTrigger) return;
        setRemovingApp(true);
        try {
            await api.delete(`/processes/${process.id}/composio-trigger`, quiet);
            setSavedAppTrigger(null);
            setAppDraft(normalizeComposioTriggerState(null));
            toast.success(__('Connected app trigger removed.'));
            onSaved?.();
        } catch (error) {
            toast.error(errorText(error));
        } finally {
            setRemovingApp(false);
        }
    };

    useEffect(() => {
        onSaveStateChange?.({ dirty, saving, save });
    }, [dirty, saving, save, onSaveStateChange]);

    useEffect(() => () => onSaveStateChange?.(null), [onSaveStateChange]);

    const toggleEnabled = (enabled) => {
        setDraft((prev) => {
            if (!prev) return prev;
            const nextOn = enabled && prev.target_mode === 'fixed' && !prev.on && folders[0]?.name
                ? folders[0].name
                : prev.on;
            return { ...prev, enabled, on: nextOn };
        });
    };

    const setTargetMode = (mode) => {
        setDraft((prev) => {
            if (!prev) return prev;
            const nextOn = mode === 'fixed' && !prev.on && folders[0]?.name ? folders[0].name : prev.on;
            return { ...prev, target_mode: mode, on: nextOn };
        });
    };

    const rotate = async (action) => {
        if (rotating || saving) return;
        if (dirty || !config?.enabled) {
            const ok = await save({ silent: true });
            if (!ok) return;
        }
        setRotating(action);
        try {
            const response = await api.put(`/processes/${process.id}/webhook`, { action }, quiet);
            const data = response.data || {};
            const normalized = normalizeTriggerConfig(data);
            setConfig(normalized);
            setDraft((prev) => (prev ? {
                ...prev,
                has_token: normalized.has_token,
                token_hint: normalized.token_hint,
                has_hmac: normalized.has_hmac,
                hmac_hint: normalized.hmac_hint,
                path: normalized.path || prev.path,
            } : normalized));
            if (data.token) setRevealedToken(String(data.token));
            if (data.hmac_secret) setRevealedHmac(String(data.hmac_secret));
            toast.success(action === 'rotate_hmac' ? __('New signing secret created.') : __('New key created.'));
        } catch (error) {
            toast.error(errorText(error));
        } finally {
            setRotating(null);
        }
    };

    const startCapture = async () => {
        if (capturing || saving) return;
        if (dirty || !config?.enabled) {
            const ok = await save({ silent: true });
            if (!ok) return;
        }
        setCapturing(true);
        try {
            const response = await api.post(`/processes/${process.id}/webhook/capture`, {}, quiet);
            const cap = response.data || {};
            const nextCap = { listening: cap.listening === true, listening_until: Number(cap.listening_until || 0), sample: cap.sample || draft?.capture?.sample || null };
            setDraft((prev) => (prev ? { ...prev, capture: nextCap } : prev));
            setConfig((prev) => (prev ? { ...prev, capture: nextCap } : prev));
            toast.success(__('Listening for a test call for 5 minutes.'));
        } catch (error) {
            toast.error(errorText(error));
        } finally {
            setCapturing(false);
        }
    };

    const assignCapturedPath = (path) => {
        if (!draft || !questions.length) return;
        const targetLabel = activeQuestion
            || questions.find((q) => !String(draft.mapping?.[q.label] || '').trim())?.label
            || questions[0].label;
        setDraft((prev) => ({
            ...prev,
            mapping: { ...(prev.mapping || {}), [targetLabel]: path },
        }));
        const idx = questions.findIndex((q) => q.label === targetLabel);
        const nextEmpty = questions.slice(idx + 1).find((q) => !String(draft.mapping?.[q.label] || '').trim());
        setActiveQuestion(nextEmpty ? nextEmpty.label : '');
    };

    const openReplay = (delivery) => {
        if (replayOpenId === delivery.id) {
            setReplayOpenId(null);
            return;
        }
        const initial = { ...(delivery.mapped_answers || {}) };
        (delivery.missing || []).forEach((label) => {
            if (!(label in initial)) initial[label] = '';
        });
        setReplayDrafts((prev) => ({ ...prev, [delivery.id]: initial }));
        setReplayOpenId(delivery.id);
    };

    const replayDelivery = async (delivery, customAnswers = null) => {
        if (replayingId) return;
        setReplayingId(delivery.id);
        try {
            const payload = customAnswers ? { answers: customAnswers } : {};
            const response = await api.post(`/processes/${process.id}/webhook/deliveries/${delivery.id}/replay`, payload, quiet);
            if (response.data?.status === 'started') {
                toast.success(__('Call replayed. The process has started.'));
                setReplayOpenId(null);
                window.dispatchEvent(new CustomEvent('task-changed', { detail: { delivery: response.data } }));
                window.Alpine?.store?.('waiting')?.load?.();
            } else {
                toast.error(response.data?.error_message || __('The call could not start the process.'));
            }
            await loadDeliveries();
        } catch (error) {
            toast.error(errorText(error));
        } finally {
            setReplayingId(null);
        }
    };

    if (loading || !draft) {
        return (
            <div className="flex flex-col gap-3 py-2" data-testid="process-trigger-panel">
                <div className="h-10 rounded-xl loading"></div>
                <div className="h-24 rounded-xl loading"></div>
                <div className="h-20 rounded-xl loading"></div>
            </div>
        );
    }

    const fullUrl = `${globalThis.location?.origin || ''}${draft.path}`;
    const samplePaths = draft.capture?.sample?.paths || [];
    const visibleDeliveries = showAllDeliveries ? deliveries : deliveries.slice(0, 6);
    const technicalExample = buildTechnicalExample(globalThis.location?.origin || '', draft.path, version, draft.auth_mode, revealedToken);
    const canConfigureApp = appCatalog.webhook_configured || Boolean(savedAppTrigger);
    const showSharedDestinationAndMapping = (triggerSource === 'external' && draft.enabled)
        || (triggerSource === 'app' && canConfigureApp && Boolean(savedAppTrigger || (appDraft.toolkit && appDraft.trigger_slug)));

    const renderEventField = (field) => (
        <div key={field.key} className="flex flex-col gap-1">
            {field.type === 'boolean' ? (
                <label className="flex gap-2 items-center text-xs cursor-pointer">
                    <input
                        type="checkbox"
                        className="checkbox"
                        checked={Boolean(appDraft.config?.[field.key])}
                        onChange={(e) => setAppDraft({
                            ...appDraft,
                            config: { ...(appDraft.config || {}), [field.key]: e.target.checked },
                        })}
                    />
                    <span>{field.title}</span>
                </label>
            ) : (
                <>
                    <label className="text-xs font-medium text-content-dimmed">{field.title}</label>
                    <input
                        type={field.type === 'number' || field.type === 'integer' ? 'number' : 'text'}
                        className="input input-sm"
                        value={appDraft.config?.[field.key] ?? ''}
                        placeholder={field.description}
                        onChange={(e) => setAppDraft({
                            ...appDraft,
                            config: { ...(appDraft.config || {}), [field.key]: e.target.value },
                        })}
                    />
                </>
            )}
        </div>
    );

    return (
        <div className="flex flex-col gap-5" data-testid="process-trigger-panel">
            {appCatalog.configured && (
                <div className="tabs tabs-sm self-start" role="tablist" data-testid="trigger-source-tabs">
                    <button
                        type="button"
                        role="tab"
                        aria-selected={triggerSource === 'external'}
                        className={triggerSource === 'external' ? 'active' : ''}
                        onClick={() => setTriggerSource('external')}
                        data-testid="trigger-source-external"
                    >
                        {__('External call')}
                    </button>
                    <button
                        type="button"
                        role="tab"
                        aria-selected={triggerSource === 'app'}
                        className={triggerSource === 'app' ? 'active' : ''}
                        onClick={() => setTriggerSource('app')}
                        data-testid="trigger-source-app"
                    >
                        {savedAppTrigger?.status === 'active' && <span className="rounded-full size-1.5 bg-success me-1.5" aria-hidden="true"></span>}
                        {__('Connected app')}
                    </button>
                </div>
            )}

            {/* 1. Activation & Source */}
            <section className="flex flex-col gap-3">
                {triggerSource === 'app' && appCatalog.configured ? (
                    <div className="flex flex-col gap-3" data-testid="trigger-app-section">
                        {!canConfigureApp ? (
                            <p className="p-3.5 text-xs rounded-xl bg-intermediate text-content-dimmed" data-testid="trigger-app-unconfigured">
                                {__('Connected app triggers are not enabled on this platform yet. Ask an administrator to finish the setup.')}
                            </p>
                        ) : appCatalog.apps.length === 0 ? (
                            <div className="flex flex-col gap-2.5 items-start p-3.5 rounded-xl bg-intermediate">
                                <p className="text-sm font-medium">{__('No connected app yet')}</p>
                                <p className="text-xs text-content-dimmed">{__('Connect Gmail, Slack, HubSpot, or another tool in Settings to start this process automatically when an event happens.')}</p>
                                <a className="button button-sm button-outline bg-main" href="/app/settings/connectors">
                                    <i className="ti ti-plug"></i> {__('Connect an app')}
                                </a>
                            </div>
                        ) : (
                            <div className="flex flex-col gap-3">
                                {!appCatalog.webhook_configured && (
                                    <p className="p-3 text-xs rounded-xl bg-intermediate text-content-dimmed">
                                        {__('Connected app triggers are not enabled on this platform yet. Ask an administrator to finish the setup.')}
                                    </p>
                                )}
                                <div key="trigger-app-select" className="flex flex-col gap-1.5">
                                    <label className="text-[11px] font-semibold tracking-wide uppercase text-content-dimmed">{__('Connected app')}</label>
                                    <select
                                        className="input input-sm"
                                        data-select-search="true"
                                        value={appDraft.toolkit}
                                        onChange={(e) => {
                                            const nextToolkit = e.target.value;
                                            setAppDraft({ toolkit: nextToolkit, trigger_slug: '', trigger_name: '', enabled: true, config: {} });
                                        }}
                                        aria-label={__('Connected app')}
                                        data-testid="trigger-app-select"
                                    >
                                        <option value="" disabled data-placeholder="true">{__('Choose an app…')}</option>
                                        {appCatalog.apps.map((app) => (
                                            <option key={app.slug} value={app.slug}>{app.label}</option>
                                        ))}
                                    </select>
                                </div>

                                {appDraft.toolkit && (
                                    <div key={`trigger-event-select-${appDraft.toolkit}`} className="flex flex-col gap-1.5">
                                        <label className="text-[11px] font-semibold tracking-wide uppercase text-content-dimmed">{__('When this happens')}</label>
                                        {availableEvents.length === 0 ? (
                                            <p className="text-xs text-content-dimmed">{__('This app does not offer automatic events yet.')}</p>
                                        ) : (
                                            <select
                                                className="input input-sm"
                                                data-select-search="true"
                                                value={appDraft.trigger_slug}
                                                onChange={(e) => {
                                                    const slug = e.target.value;
                                                    const found = availableEvents.find((t) => t.slug === slug);
                                                    setAppDraft({
                                                        ...appDraft,
                                                        trigger_slug: slug,
                                                        trigger_name: found?.name || slug,
                                                        config: {},
                                                    });
                                                    // Preselect first project if fixed mode has no target yet so saving never fails with 422.
                                                    setDraft((prev) => (prev && prev.target_mode === 'fixed' && !prev.on && folders[0]?.name
                                                        ? { ...prev, on: folders[0].name }
                                                        : prev));
                                                }}
                                                aria-label={__('When this happens')}
                                                data-testid="trigger-event-select"
                                            >
                                                <option value="" disabled data-placeholder="true">{__('Choose an event…')}</option>
                                                {availableEvents.map((ev) => (
                                                    <option key={ev.slug} value={ev.slug}>{ev.name}</option>
                                                ))}
                                            </select>
                                        )}
                                        {selectedEvent?.description && (
                                            <p className="text-xs text-content-dimmed">{selectedEvent.description}</p>
                                        )}
                                    </div>
                                )}

                                {requiredEventFields.length > 0 && (
                                    <div className="flex flex-col gap-2 pt-1">
                                        {requiredEventFields.map(renderEventField)}
                                    </div>
                                )}

                                {optionalEventFields.length > 0 && (
                                    <details className="text-xs text-content-dimmed">
                                        <summary className="cursor-pointer select-none hover:text-content">{__('Advanced options')}</summary>
                                        <div className="flex flex-col gap-2 mt-2 text-content">
                                            {optionalEventFields.slice(0, 6).map(renderEventField)}
                                        </div>
                                    </details>
                                )}

                                {savedAppTrigger && (
                                    <div className="flex flex-wrap gap-3 justify-between items-center pt-1 text-xs">
                                        <label className="flex gap-2 items-center cursor-pointer">
                                            <span className="relative inline-flex items-center shrink-0">
                                                <input
                                                    type="checkbox"
                                                    className="sr-only"
                                                    checked={appDraft.enabled}
                                                    onChange={(e) => setAppDraft({ ...appDraft, enabled: e.target.checked })}
                                                />
                                                <span className={`relative block w-[34px] h-[20px] rounded-[7px] transition-colors ${appDraft.enabled ? 'bg-button' : 'bg-line'}`} aria-hidden="true">
                                                    <span className={`block absolute top-[2px] left-[2px] w-[16px] h-[16px] rounded-[5px] bg-main shadow-[0_1px_2px_rgba(0,0,0,0.2)] transition-transform ${appDraft.enabled ? 'translate-x-[14px]' : 'translate-x-0'}`} />
                                                </span>
                                            </span>
                                            <span>{appDraft.enabled ? __('Active') : __('Paused')}</span>
                                        </label>
                                        <button
                                            type="button"
                                            className="text-xs text-content-dimmed hover:text-failure cursor-pointer"
                                            disabled={removingApp}
                                            onClick={removeAppTrigger}
                                            data-testid="trigger-app-remove"
                                        >
                                            {p__('button', 'Remove trigger')}
                                        </button>
                                    </div>
                                )}
                            </div>
                        )}
                    </div>
                ) : (
                <label className="flex gap-3 justify-between items-center p-3 rounded-xl bg-intermediate cursor-pointer">
                    <span className="flex flex-col gap-0.5 min-w-0">
                        <span className="text-sm font-medium">{__('Start from an external tool')}</span>
                        <span className="text-xs text-content-dimmed">{__('A form, a CRM, or another app can launch this process automatically.')}</span>
                    </span>
                    <span className="relative inline-flex items-center shrink-0">
                        <input
                            type="checkbox"
                            className="sr-only"
                            checked={draft.enabled}
                            onChange={(e) => toggleEnabled(e.target.checked)}
                            data-testid="trigger-enabled-toggle"
                        />
                        <span
                            className={`relative block w-[34px] h-[20px] rounded-[7px] transition-colors ${draft.enabled ? 'bg-button' : 'bg-line'}`}
                            aria-hidden="true"
                        >
                            <span
                                className={`block absolute top-[2px] left-[2px] w-[16px] h-[16px] rounded-[5px] bg-main shadow-[0_1px_2px_rgba(0,0,0,0.2)] transition-transform ${draft.enabled ? 'translate-x-[14px]' : 'translate-x-0'}`}
                            />
                        </span>
                    </span>
                </label>
                )}

                {showSharedDestinationAndMapping && (
                    <div className="flex flex-col gap-4 pt-1">
                        {/* Destination */}
                        <div className="flex flex-col gap-2">
                            <span className="text-[11px] font-semibold tracking-wide uppercase text-content-dimmed">{__('Where to run it')}</span>
                            <div className="tabs tabs-sm self-start" role="tablist">
                                <button
                                    type="button"
                                    role="tab"
                                    aria-selected={draft.target_mode === 'fixed'}
                                    className={draft.target_mode === 'fixed' ? 'active' : ''}
                                    onClick={() => setTargetMode('fixed')}
                                    data-testid="trigger-mode-fixed"
                                >
                                    {__('In an existing project')}
                                </button>
                                <button
                                    type="button"
                                    role="tab"
                                    aria-selected={draft.target_mode === 'create_project'}
                                    className={draft.target_mode === 'create_project' ? 'active' : ''}
                                    onClick={() => setTargetMode('create_project')}
                                    data-testid="trigger-mode-create"
                                >
                                    {__('Create a new project')}
                                </button>
                            </div>

                            {draft.target_mode === 'fixed' ? (
                                <div key="trigger-fixed-folder">
                                    <select
                                        className="input input-sm"
                                        data-select-search="true"
                                        value={draft.on}
                                        onChange={(e) => setDraft({ ...draft, on: e.target.value })}
                                        aria-label={__('Project')}
                                        data-testid="trigger-folder-select"
                                    >
                                        <option value="" disabled data-placeholder="true">{__('Choose a project…')}</option>
                                        {draft.on && !folders.some((f) => f.name === draft.on) && (
                                            <option value={draft.on}>{draft.on}</option>
                                        )}
                                        {folders.map((folder) => (
                                            <option key={folder.id} value={folder.name}>{folder.name}</option>
                                        ))}
                                    </select>
                                </div>
                            ) : (
                                <div key="trigger-create-folder" className="flex flex-col gap-2">
                                    <input
                                        type="text"
                                        className="input input-sm"
                                        maxLength={160}
                                        value={draft.project_name}
                                        onChange={(e) => setDraft({ ...draft, project_name: e.target.value })}
                                        placeholder={__('Example: Lead — {Client name}')}
                                        aria-label={__('New project name')}
                                        data-testid="trigger-project-name"
                                    />
                                    {questions.length > 0 && (
                                        <div className="flex flex-wrap gap-1.5 items-center">
                                            <span className="text-xs text-content-dimmed">{__('Insert:')}</span>
                                            {questions.map((q) => (
                                                <button
                                                    key={q.label}
                                                    type="button"
                                                    className="px-2 py-0.5 text-xs rounded-md bg-intermediate hover:bg-line-dimmed text-content cursor-pointer"
                                                    onClick={() => setDraft({ ...draft, project_name: insertPlaceholder(draft.project_name, q.label) })}
                                                >
                                                    {`{${q.label}}`}
                                                </button>
                                            ))}
                                        </div>
                                    )}
                                </div>
                            )}
                        </div>

                        {/* Address & Security (only for external HTTP call mode) */}
                        {triggerSource === 'external' && (
                        <div className="flex flex-col gap-2.5 pt-3 border-t border-line-dimmed">
                            <span className="text-[11px] font-semibold tracking-wide uppercase text-content-dimmed">{__('Call address and security')}</span>
                            <div className="flex gap-2 items-center">
                                <input
                                    type="text"
                                    readOnly
                                    className="input input-sm grow font-mono text-xs bg-intermediate"
                                    value={fullUrl}
                                    aria-label={__('Call address')}
                                    data-testid="trigger-address-input"
                                />
                                <button
                                    type="button"
                                    className="button button-sm button-outline shrink-0"
                                    onClick={() => copyText(fullUrl, __('Address copied.'))}
                                >
                                    <i className="ti ti-copy"></i> {p__('button', 'Copy')}
                                </button>
                            </div>

                            {draft.hmac_available && (
                                <div className="flex flex-wrap gap-2 items-center">
                                    <span className="text-xs text-content-dimmed">{__('Protection:')}</span>
                                    <div className="tabs tabs-sm" role="tablist">
                                        {[
                                            ['token', __('Secret key')],
                                            ['hmac', __('Secure signature')],
                                            ['either', __('Both')],
                                        ].map(([mode, label]) => (
                                            <button
                                                key={mode}
                                                type="button"
                                                role="tab"
                                                aria-selected={draft.auth_mode === mode}
                                                className={draft.auth_mode === mode ? 'active' : ''}
                                                onClick={() => setDraft({ ...draft, auth_mode: mode })}
                                            >
                                                {label}
                                            </button>
                                        ))}
                                    </div>
                                </div>
                            )}

                            <div className="flex flex-wrap gap-2 justify-between items-center text-xs">
                                <span className="text-content-dimmed">
                                    {draft.has_token
                                        ? __('Active key (:hint)', { ':hint': draft.token_hint || '••••' })
                                        : __('No secret key yet.')}
                                </span>
                                <div className="flex flex-wrap gap-2">
                                    {draft.auth_mode !== 'hmac' && (
                                        <button
                                            type="button"
                                            className="button button-xs button-outline"
                                            disabled={Boolean(rotating)}
                                            onClick={() => rotate('rotate_token')}
                                            data-testid="trigger-rotate-token"
                                        >
                                            <i className="ti ti-key"></i> {draft.has_token ? p__('button', 'Replace key') : p__('button', 'Create key')}
                                        </button>
                                    )}
                                    {draft.hmac_available && draft.auth_mode !== 'token' && (
                                        <button
                                            type="button"
                                            className="button button-xs button-outline"
                                            disabled={Boolean(rotating)}
                                            onClick={() => rotate('rotate_hmac')}
                                            data-testid="trigger-rotate-hmac"
                                        >
                                            <i className="ti ti-shield-lock"></i> {draft.has_hmac ? p__('button', 'Replace secret') : p__('button', 'Create secret')}
                                        </button>
                                    )}
                                </div>
                            </div>

                            {revealedToken && (
                                <div className="flex flex-col gap-1.5 p-3 rounded-xl bg-intermediate text-xs" data-testid="trigger-revealed-token">
                                    <span className="font-medium">{__('Keep this key: it is shown only once.')}</span>
                                    <div className="flex gap-2 items-center">
                                        <code className="overflow-x-auto grow font-mono text-xs">{revealedToken}</code>
                                        <button type="button" className="button button-xs button-outline shrink-0" onClick={() => copyText(revealedToken, __('Key copied.'))}>
                                            {p__('button', 'Copy')}
                                        </button>
                                    </div>
                                </div>
                            )}

                            {revealedHmac && (
                                <div className="flex flex-col gap-1.5 p-3 rounded-xl bg-intermediate text-xs" data-testid="trigger-revealed-hmac">
                                    <span className="font-medium">{__('Keep this signing secret: it is shown only once.')}</span>
                                    <div className="flex gap-2 items-center">
                                        <code className="overflow-x-auto grow font-mono text-xs">{revealedHmac}</code>
                                        <button type="button" className="button button-xs button-outline shrink-0" onClick={() => copyText(revealedHmac, __('Secret copied.'))}>
                                            {p__('button', 'Copy')}
                                        </button>
                                    </div>
                                </div>
                            )}

                            <details className="text-xs text-content-dimmed">
                                <summary className="cursor-pointer select-none hover:text-content">{__('Technical sending example')}</summary>
                                <div className="flex flex-col gap-2 mt-2">
                                    <pre className="overflow-x-auto p-3 text-xs whitespace-pre rounded-lg bg-intermediate text-content">{technicalExample}</pre>
                                    <div className="flex justify-end">
                                        <button type="button" className="button button-xs button-outline" onClick={() => copyText(technicalExample, __('Example copied.'))}>
                                            <i className="ti ti-copy"></i> {p__('button', 'Copy')}
                                        </button>
                                    </div>
                                </div>
                            </details>
                        </div>
                        )}

                        {/* Capture & Field mapping */}
                        <div className="flex flex-col gap-2.5 pt-3 border-t border-line-dimmed">
                            <div className="flex flex-wrap gap-2 justify-between items-center">
                                <span className="text-[11px] font-semibold tracking-wide uppercase text-content-dimmed">{__('Match received answers')}</span>
                                <button
                                    type="button"
                                    className="button button-xs button-outline"
                                    disabled={capturing}
                                    onClick={startCapture}
                                    data-testid="trigger-capture-btn"
                                >
                                    {draft.capture?.listening ? (
                                        <>
                                            <span className="rounded-full size-2 bg-success animate-pulse"></span>
                                            {__('Listening…')}
                                        </>
                                    ) : (
                                        <>
                                            <i className="ti ti-radar"></i>
                                            {__('Capture a sample')}
                                        </>
                                    )}
                                </button>
                            </div>

                            {draft.capture?.sample && (
                                <div className="flex flex-col gap-2 p-3 rounded-xl bg-intermediate text-xs" data-testid="trigger-capture-sample">
                                    <span className="text-content-dimmed">
                                        {__('Latest sample received (:date)', { ':date': formatShortDate(draft.capture.sample.received_at) })}
                                    </span>
                                    {samplePaths.length > 0 && (
                                        <div className="flex flex-wrap gap-1.5">
                                            {samplePaths.slice(0, 18).map((item) => (
                                                <button
                                                    key={item.path}
                                                    type="button"
                                                    className="inline-flex gap-1 items-center px-2 py-1 rounded-md bg-main hover:bg-line-dimmed text-content cursor-pointer max-w-full"
                                                    title={item.preview ? `${item.path}: ${item.preview}` : item.path}
                                                    onClick={() => assignCapturedPath(item.path)}
                                                >
                                                    <span className="font-mono text-[11px] truncate">{item.path}</span>
                                                    {item.preview && <span className="text-content-dimmed truncate max-w-28">· {item.preview}</span>}
                                                </button>
                                            ))}
                                        </div>
                                    )}
                                </div>
                            )}

                            {questions.length > 0 ? (
                                <div className="flex flex-col gap-2">
                                    {questions.map((q) => (
                                        <div key={q.label} className="grid gap-2 items-center sm:grid-cols-12">
                                            <label className="text-xs font-medium truncate sm:col-span-5" title={q.label}>{q.label}</label>
                                            <input
                                                type="text"
                                                className="input input-sm sm:col-span-7"
                                                value={draft.mapping?.[q.label] || ''}
                                                onFocus={() => setActiveQuestion(q.label)}
                                                onChange={(e) => setDraft({
                                                    ...draft,
                                                    mapping: { ...(draft.mapping || {}), [q.label]: e.target.value },
                                                })}
                                                placeholder={__('Field name in the received call')}
                                            />
                                        </div>
                                    ))}
                                </div>
                            ) : (
                                <p className="text-xs text-content-dimmed">{__('This process has no launch questions to match.')}</p>
                            )}

                            <label className="flex gap-2.5 items-center text-xs cursor-pointer pt-1">
                                <input
                                    type="checkbox"
                                    className="checkbox"
                                    checked={draft.ai_fallback}
                                    onChange={(e) => setDraft({ ...draft, ai_fallback: e.target.checked })}
                                    data-testid="trigger-ai-fallback"
                                />
                                <span>{__('Let AI fill in any missing answer automatically')}</span>
                            </label>
                        </div>
                    </div>
                )}

            </section>

            {/* 2. Recent calls (hidden when trigger is OFF and history is empty to keep OFF state ultra-clean) */}
            {(draft.enabled || config?.enabled || Boolean(savedAppTrigger) || deliveries.length > 0) && (
            <section className="flex flex-col gap-2.5 pt-3 border-t border-line-dimmed" data-testid="trigger-deliveries">
                <div className="flex justify-between items-center">
                    <span className="text-[11px] font-semibold tracking-wide uppercase text-content-dimmed">{__('Recent calls')}</span>
                    <button type="button" className="text-xs text-content-dimmed hover:text-content cursor-pointer" onClick={loadDeliveries} disabled={deliveriesLoading}>
                        <i className="ti ti-refresh"></i> {p__('button', 'Refresh')}
                    </button>
                </div>

                {deliveries.length === 0 ? (
                    <p className="text-xs text-content-dimmed">{__('No external call received yet.')}</p>
                ) : (
                    <ul className="flex flex-col gap-1.5 text-xs">
                        {visibleDeliveries.map((delivery) => {
                            const info = deliveryStatusInfo(delivery);
                            const isFailed = delivery.status === 'failed';
                            const missing = Array.isArray(delivery.missing) ? delivery.missing : [];
                            const editOpen = replayOpenId === delivery.id;
                            const answersDraft = replayDrafts[delivery.id] || {};
                            return (
                                <li key={delivery.id} className="flex flex-col gap-2 p-2.5 rounded-xl bg-intermediate/70">
                                    <div className="flex flex-wrap gap-2 justify-between items-center">
                                        <div className="flex gap-2 items-center min-w-0">
                                            <span className={`rounded-full size-2 shrink-0 ${info.dot}`} aria-hidden="true"></span>
                                            <span className={`font-medium ${info.tone === 'failure' ? 'text-failure' : ''}`}>{info.label}</span>
                                            <span className="text-content-dimmed">{formatShortDate(delivery.received_at)}</span>
                                            {delivery.source && <span className="truncate text-content-dimmed max-w-28">· {delivery.source}</span>}
                                        </div>
                                        <div className="flex gap-2 items-center shrink-0">
                                            {delivery.folder_id && (
                                                <a className="text-xs underline text-content-dimmed hover:text-content" href={`/app/work-folders/${delivery.folder_id}`}>
                                                    {delivery.folder_name || __('Open project')}
                                                </a>
                                            )}
                                            {isFailed && (
                                                <button
                                                    type="button"
                                                    className="button button-xs button-outline bg-main"
                                                    disabled={replayingId === delivery.id}
                                                    onClick={() => (missing.length > 0 ? openReplay(delivery) : replayDelivery(delivery))}
                                                    data-testid="trigger-delivery-replay"
                                                >
                                                    <i className="ti ti-player-play"></i> {p__('button', 'Replay')}
                                                </button>
                                            )}
                                        </div>
                                    </div>

                                    {isFailed && delivery.error_message && (
                                        <p className="text-xs text-failure">{delivery.error_message}</p>
                                    )}

                                    {isFailed && editOpen && (
                                        <div className="flex flex-col gap-2 pt-2 border-t border-line-dimmed">
                                            {missing.map((label) => (
                                                <div key={label} className="flex flex-col gap-1">
                                                    <label className="text-[11px] font-medium text-content-dimmed">{label}</label>
                                                    <input
                                                        type="text"
                                                        className="input input-sm bg-main"
                                                        value={answersDraft[label] || ''}
                                                        onChange={(e) => setReplayDrafts((prev) => ({
                                                            ...prev,
                                                            [delivery.id]: { ...(prev[delivery.id] || {}), [label]: e.target.value },
                                                        }))}
                                                    />
                                                </div>
                                            ))}
                                            <div className="flex gap-2 justify-end">
                                                <button type="button" className="button button-xs button-ghost" onClick={() => setReplayOpenId(null)}>
                                                    {p__('button', 'Cancel')}
                                                </button>
                                                <button
                                                    type="button"
                                                    className="button button-xs"
                                                    disabled={replayingId === delivery.id}
                                                    onClick={() => replayDelivery(delivery, answersDraft)}
                                                >
                                                    <i className="ti ti-player-play"></i> {p__('button', 'Replay')}
                                                </button>
                                            </div>
                                        </div>
                                    )}
                                </li>
                            );
                        })}
                    </ul>
                )}

                {deliveries.length > 6 && (
                    <button
                        type="button"
                        className="self-start text-xs text-content-dimmed hover:text-content cursor-pointer"
                        onClick={() => setShowAllDeliveries(!showAllDeliveries)}
                    >
                        {showAllDeliveries ? __('Show less') : __('Show all (:count)', { ':count': deliveries.length })}
                    </button>
                )}
            </section>
            )}
        </div>
    );
}
