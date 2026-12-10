// @vitest-environment jsdom

import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { describe, expect, it, vi } from 'vitest';

vi.mock('../../resources/assets/js/app/api', () => ({
  default: { get: vi.fn(), post: vi.fn(), put: vi.fn() },
}));
vi.mock('../../resources/assets/js/base/toast', () => ({
  toast: { success: vi.fn(), error: vi.fn() },
}));
vi.mock('../../resources/assets/js/base/translate', () => ({
  __: (text, vars) => Object.entries(vars || {}).reduce((acc, [k, v]) => acc.replaceAll(k, String(v)), text),
  p__: (_ctx, text) => text,
}));

import {
  buildComposioTriggerPayload,
  buildTechnicalExample,
  buildWebhookPayloadForSave,
  buildWebhookSavePayload,
  deliveryStatusInfo,
  extractTriggerSchemaFields,
  insertPlaceholder,
  normalizeComposioTriggerState,
  normalizeTriggerConfig,
} from '../../resources/assets/js/app/process-trigger-panel.jsx';

describe('PR B — Process Trigger panel (helpers & UX contracts)', () => {
  it('normalizes webhook config from GET /api/processes/:id/webhook with safe defaults', () => {
    const normalized = normalizeTriggerConfig({
      enabled: true,
      path: '/api/processes/p1/call',
      target_mode: 'create_project',
      on: '',
      project_name: 'Prospect — {Nom du prospect}',
      auth_mode: 'hmac',
      mapping: { 'Nom du prospect': 'client.name' },
      ai_fallback: true,
      has_token: true,
      token_hint: '…9a8b',
      has_hmac: false,
      hmac_hint: '',
      hmac_available: false,
      capture: { listening: false, listening_until: 0, sample: null },
    });

    expect(normalized.enabled).toBe(true);
    expect(normalized.target_mode).toBe('create_project');
    // When HMAC is unavailable on the server, safe auth_mode falls back to token for editing.
    expect(normalized.hmac_available).toBe(false);
    expect(normalized.auth_mode).toBe('token');
    expect(normalized.mapping).toEqual({ 'Nom du prospect': 'client.name' });
    expect(normalized.ai_fallback).toBe(true);
  });

  it('builds a clean PUT payload with trimmed fields and non-empty mappings only', () => {
    const payload = buildWebhookSavePayload({
      enabled: true,
      target_mode: 'create_project',
      on: 'folder-1',
      project_name: '  Prospect — {Nom}  ',
      auth_mode: 'either',
      hmac_available: true,
      mapping: {
        Nom: ' data.name ',
        Email: '   ',
      },
      ai_fallback: true,
    });

    expect(payload).toEqual({
      enabled: true,
      target_mode: 'create_project',
      on: '',
      project_name: 'Prospect — {Nom}',
      auth_mode: 'either',
      mapping: { Nom: 'data.name' },
      ai_fallback: true,
    });
  });

  it('inserts a question placeholder cleanly into the project name template', () => {
    expect(insertPlaceholder('', 'Nom du prospect')).toBe('{Nom du prospect}');
    expect(insertPlaceholder('Prospect —', 'Nom du prospect')).toBe('Prospect — {Nom du prospect}');
    expect(insertPlaceholder('Prospect — {Nom du prospect}', 'Nom du prospect')).toBe('Prospect — {Nom du prospect}');
  });

  it('maps delivery statuses to calm plain-language labels and tones', () => {
    expect(deliveryStatusInfo({ status: 'started' })).toEqual(expect.objectContaining({ tone: 'success' }));
    expect(deliveryStatusInfo({ status: 'failed' })).toEqual(expect.objectContaining({ tone: 'failure' }));
    expect(deliveryStatusInfo({ status: 'captured' })).toEqual(expect.objectContaining({ tone: 'neutral' }));
    expect(deliveryStatusInfo({ status: 'pending' })).toEqual(expect.objectContaining({ tone: 'neutral' }));
  });

  it('builds a copyable technical example only inside the collapsed developer section', () => {
    const example = buildTechnicalExample(
      'https://recette.avatawork.com',
      '/api/processes/p1/call',
      { ask: [{ label: 'Nom du prospect' }] },
      'token',
      'tok_live_123',
    );
    expect(example).toContain('https://recette.avatawork.com/api/processes/p1/call');
    expect(example).toContain('Authorization: Bearer tok_live_123');
    expect(example).toContain('Nom du prospect');
  });

  it('keeps front-facing UI copy free of raw developer jargon and uses ProcessTriggerPanel in processes.jsx', () => {
    const panelSrc = readFileSync(resolve(process.cwd(), 'resources/assets/js/app/process-trigger-panel.jsx'), 'utf8');
    const processesSrc = readFileSync(resolve(process.cwd(), 'resources/assets/js/app/processes.jsx'), 'utf8');

    expect(processesSrc).toContain('ProcessTriggerPanel');
    // Single central scroll in ProcessWindow (zero nested scroll between .modal and steps list / trigger panel)
    // with horizontal/vertical breathing room so left borders and focus rings are never clipped.
    expect(processesSrc).toContain('!overflow-hidden max-h-[85vh]');
    expect(processesSrc).toContain('data-testid="process-window-body"');
    expect(processesSrc).toContain('-mx-2 px-2 py-0.5');
    expect(processesSrc).not.toContain('overflow-y-auto flex-col gap-3 max-h-80');
    expect(panelSrc).not.toContain('overflow-y-auto max-h-[60vh]');
    // Save button stays pinned in the fixed footer of ProcessWindow, not buried inside the scroll body.
    expect(processesSrc).toContain('data-testid="trigger-save-btn"');
    // Project selector MUST bind folder.name (never folder.id UUID) and use V5 select-enhanced inside a dedicated keyed wrapper (zero React removeChild crash).
    expect(panelSrc).toContain('value={folder.name}');
    expect(panelSrc).not.toContain('value={folder.id}');
    expect(panelSrc).toContain('key="trigger-fixed-folder"');
    expect(panelSrc).toContain('data-select-search="true"');
    expect(panelSrc).not.toContain('data-select-native');
    // Empty recent calls section is hidden when trigger is OFF (both external and connected-app modes).
    expect(panelSrc).toContain('(draft.enabled || config?.enabled || Boolean(savedAppTrigger) || deliveries.length > 0)');
    expect(panelSrc).toContain('data-testid="process-trigger-panel"');
    expect(panelSrc).toContain('data-testid="trigger-capture-btn"');
    expect(panelSrc).toContain('data-testid="trigger-deliveries"');
    expect(panelSrc).toContain('<details');

    // No raw "Webhook", "HMAC", "Composio", or "slug" in user-facing translation strings.
    const translatedStrings = [...panelSrc.matchAll(/(?:__|p__)\((?:['"][^'"]+['"],\s*)?(['"])([^'"]+)\1/g)].map((m) => m[2]);
    for (const text of translatedStrings) {
      expect(text.toLowerCase()).not.toContain('webhook');
      expect(text.toLowerCase()).not.toContain('hmac');
      expect(text.toLowerCase()).not.toContain('json');
      expect(text.toLowerCase()).not.toContain('bearer');
      expect(text.toLowerCase()).not.toContain('composio');
    }
  });

  it('normalizes and builds typed connected-app trigger payloads, strips deprecated/polling fields, and persists starts when app trigger is active (PR C)', () => {
    const schema = {
      type: 'object',
      required: ['folderId'],
      properties: {
        folderId: { type: 'string', title: 'Folder ID' },
        interval: { type: 'integer', title: 'Interval', description: 'Deprecated: use polling_interval instead.' },
        oldField: { type: 'string', deprecated: true, title: 'Old field' },
        maxResults: { type: 'integer', title: 'Max results' },
        includeSubfolders: { type: 'boolean', title: 'Include subfolders' },
      },
    };

    const { required, optional } = extractTriggerSchemaFields(schema);
    expect(required.map((f) => f.key)).toEqual(['folderId']);
    expect(optional.map((f) => f.key)).toEqual(['maxResults', 'includeSubfolders']);

    const state = normalizeComposioTriggerState({
      toolkit: 'google_drive',
      trigger_slug: 'GOOGLEDRIVE_FILE_CREATED',
      trigger_name: 'File Created',
      status: 'active',
      config: { folderId: 'root', maxResults: '25', includeSubfolders: true },
    });
    const payload = buildComposioTriggerPayload(state, schema);
    expect(payload).toEqual({
      toolkit: 'google_drive',
      trigger_slug: 'GOOGLEDRIVE_FILE_CREATED',
      trigger_name: 'File Created',
      enabled: true,
      config: { folderId: 'root', maxResults: 25, includeSubfolders: true },
    });

    // When a connected-app trigger is saved on a manual process (draft.enabled === false),
    // PUT /webhook MUST send enabled: true so target_mode/on/mapping/ai_fallback are persisted.
    const webhookPayload = buildWebhookPayloadForSave(
      { enabled: false, target_mode: 'fixed', on: 'Prospects', mapping: { Nom: 'sender' }, ai_fallback: true },
      { appActive: true },
    );
    expect(webhookPayload.enabled).toBe(true);
    expect(webhookPayload.on).toBe('Prospects');
    expect(webhookPayload.mapping).toEqual({ Nom: 'sender' });
    expect(webhookPayload.ai_fallback).toBe(true);
  });
});
