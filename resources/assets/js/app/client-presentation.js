'use strict';

import Alpine from 'alpinejs';
import EditorJS from '@editorjs/editorjs';
import Header from '@editorjs/header';
import List from '@editorjs/list';
import Quote from '@editorjs/quote';
import api from './api';
import { toast } from '../base/toast';
import { __ } from '../base/translate';

const AUTOSAVE_DELAY = 900;
const HISTORY_CAPTURE_DELAY = 350;
const HISTORY_LIMIT = 60;
const LEGACY_TEXTUAL_ASSET_TYPES = new Set([
  'document',
  'note',
  'artifact',
  'task',
  'transcription',
  'code_document',
]);
const MEDIA_ASSET_TYPES = new Set(['image', 'video', 'audio']);
const LIST_STYLES = new Set(['ordered', 'unordered', 'checklist']);

function uid(prefix = 'block') {
  return `${prefix}-${Math.random().toString(16).slice(2)}-${Date.now().toString(16)}`;
}

function plainObject(value) {
  return value && typeof value === 'object' && !Array.isArray(value) ? value : {};
}

function normalizeListStyle(style) {
  const value = String(style || '').trim();

  return LIST_STYLES.has(value) ? value : 'unordered';
}

function firstString(...values) {
  const value = values.find((candidate) => candidate !== undefined && candidate !== null);
  return String(value === undefined || value === null ? '' : value);
}

function firstNonEmptyString(...values) {
  const value = values.find((candidate) => (
    candidate !== undefined
    && candidate !== null
    && String(candidate).trim() !== ''
  ));

  return firstString(value);
}

function escapeHtml(value) {
  const div = document.createElement('div');
  div.textContent = String(value || '');
  return div.innerHTML;
}

function formatInlineText(value) {
  return escapeHtml(value)
    .replace(/\*\*([^*]+)\*\*/g, '<b>$1</b>')
    .replace(/__([^_]+)__/g, '<b>$1</b>')
    .replace(/(^|[^*])\*([^*]+)\*/g, '$1<i>$2</i>');
}

function paragraphBlock(text) {
  return {
    type: 'paragraph',
    data: {
      text: formatInlineText(text).replace(/\n/g, '<br>'),
    },
  };
}

function headerBlock(text, level = 2) {
  return {
    type: 'header',
    data: {
      text: formatInlineText(text),
      level: Math.min(3, Math.max(1, Number(level || 2))),
    },
  };
}

function listBlock(items, style = 'unordered') {
  return {
    type: 'list',
    data: {
      style: normalizeListStyle(style),
      meta: {},
      items: items.map((item) => ({
        content: formatInlineText(item),
        meta: {},
        items: [],
      })),
    },
  };
}

function quoteBlock(text) {
  return {
    type: 'quote',
    data: {
      text: formatInlineText(text).replace(/\n/g, '<br>'),
      caption: '',
      alignment: 'left',
    },
  };
}

function markdownLikeTextToEditorBlocks(text, options = {}) {
  const normalized = firstString(text).replace(/\r\n?/g, '\n').trim();
  if (!normalized) {
    return [];
  }

  const blocks = [];
  const paragraphLines = [];
  const quoteLines = [];
  let listItems = [];
  let listStyle = null;
  const headingOffset = Number(options.headingOffset || 0);

  const flushParagraph = () => {
    const value = paragraphLines.join('\n').trim();
    paragraphLines.length = 0;

    if (value) {
      blocks.push(paragraphBlock(value));
    }
  };

  const flushList = () => {
    if (listItems.length > 0) {
      blocks.push(listBlock(listItems, listStyle || 'unordered'));
    }

    listItems = [];
    listStyle = null;
  };

  const flushQuote = () => {
    const value = quoteLines.join('\n').trim();
    quoteLines.length = 0;

    if (value) {
      blocks.push(quoteBlock(value));
    }
  };

  normalized
    .split('\n')
    .forEach((line) => {
      const trimmed = line.trim();

      if (!trimmed) {
        flushParagraph();
        flushList();
        flushQuote();
        return;
      }

      const header = trimmed.match(/^(#{1,3})\s+(.+)$/);
      if (header) {
        flushParagraph();
        flushList();
        flushQuote();
        blocks.push(headerBlock(header[2], header[1].length + headingOffset));
        return;
      }

      const bullet = trimmed.match(/^[-*+]\s+(.+)$/);
      if (bullet) {
        flushParagraph();
        flushQuote();

        if (listStyle && listStyle !== 'unordered') {
          flushList();
        }

        listStyle = 'unordered';
        listItems.push(bullet[1]);
        return;
      }

      const ordered = trimmed.match(/^\d+[.)]\s+(.+)$/);
      if (ordered) {
        flushParagraph();
        flushQuote();

        if (listStyle && listStyle !== 'ordered') {
          flushList();
        }

        listStyle = 'ordered';
        listItems.push(ordered[1]);
        return;
      }

      const quote = trimmed.match(/^>\s?(.+)$/);
      if (quote) {
        flushParagraph();
        flushList();
        quoteLines.push(quote[1]);
        return;
      }

      flushList();
      flushQuote();
      paragraphLines.push(trimmed);
    });

  flushParagraph();
  flushList();
  flushQuote();

  return blocks;
}

function editorHtmlToMarkdownLikeText(value) {
  const html = firstString(value);
  if (!html.includes('<')) {
    return html;
  }

  const wrapper = document.createElement('div');
  wrapper.innerHTML = html.replace(/<br\s*\/?>/gi, '\n');

  const serialize = (node) => {
    if (node.nodeType === 3) {
      return node.textContent || '';
    }

    if (node.nodeType !== 1) {
      return '';
    }

    const tag = node.tagName.toLowerCase();
    const children = Array.from(node.childNodes).map(serialize).join('');

    if (tag === 'br') {
      return '\n';
    }

    if (tag === 'strong' || tag === 'b') {
      return `**${children}**`;
    }

    if (tag === 'em' || tag === 'i') {
      return `*${children}*`;
    }

    if (/^h[1-3]$/.test(tag)) {
      return `${'#'.repeat(Number(tag.slice(1)))} ${children}\n\n`;
    }

    if (tag === 'p' || tag === 'div' || tag === 'section' || tag === 'article') {
      return `${children}\n\n`;
    }

    if (tag === 'blockquote') {
      return `${children.split('\n').filter(Boolean).map((line) => `> ${line}`).join('\n')}\n\n`;
    }

    if (tag === 'li') {
      return `- ${children}\n`;
    }

    if (tag === 'ul' || tag === 'ol') {
      return `${children}\n`;
    }

    return children;
  };

  return Array.from(wrapper.childNodes).map(serialize).join('').replace(/\n{3,}/g, '\n\n');
}

function hasMarkdownBlockMarkers(value) {
  return editorHtmlToMarkdownLikeText(value)
    .split(/\r?\n/)
    .some((line) => /^(#{1,3}|[-*+]|\d+[.)]|>)\s+\S/.test(line.trim()));
}

function expandMarkdownParagraphBlock(block = {}) {
  if (block.type !== 'paragraph' || !hasMarkdownBlockMarkers(block.data?.text)) {
    return [block];
  }

  const blocks = markdownLikeTextToEditorBlocks(editorHtmlToMarkdownLikeText(block.data.text), {
    headingOffset: 1,
  });

  return blocks.length > 0 ? blocks : [block];
}

function assetText(asset = {}) {
  const text = firstNonEmptyString(
    asset.metadata?.text,
    asset.metadata?.excerpt,
    asset.description
  ).trim();

  return text.includes('<') ? editorHtmlToMarkdownLikeText(text).trim() : text;
}

function assetPresentationMode(asset = {}) {
  const type = asset.type || asset.asset_type || asset.snapshot?.media_type || '';
  const explicitMode = firstString(
    asset.presentation_mode,
    asset.snapshot?.presentation_mode,
    asset.metadata?.presentation_mode
  ).trim();

  if (['native_text', 'media', 'attachment'].includes(explicitMode)) {
    return explicitMode;
  }

  if (LEGACY_TEXTUAL_ASSET_TYPES.has(type)) {
    return 'native_text';
  }

  return MEDIA_ASSET_TYPES.has(type) ? 'media' : 'attachment';
}

function nativeBlocksForAsset(asset = {}) {
  if (assetPresentationMode(asset) !== 'native_text') {
    return [];
  }

  const blocks = [];
  const title = firstString(asset.title).trim();
  const text = assetText(asset);

  if (title) {
    blocks.push(headerBlock(title, 2));
  }

  blocks.push(...markdownLikeTextToEditorBlocks(text, {
    headingOffset: title ? 1 : 0,
  }));

  if (blocks.length === 1 && firstString(asset.description).trim()) {
    blocks.push(paragraphBlock(asset.description));
  }

  return blocks;
}

function expandNativeAssetBlock(block = {}) {
  if (block.type !== 'avataworkAsset') {
    return [block];
  }

  const data = block.data || {};
  const snapshot = data.snapshot || {};
  const asset = {
    id: data.asset_id || '',
    type: data.asset_type || snapshot.media_type || 'asset',
    presentation_mode: data.presentation_mode || snapshot.presentation_mode || '',
    title: data.title || snapshot.title || '',
    description: data.caption || snapshot.description || '',
    source: data.source || '',
    metadata: snapshot.metadata || {},
    snapshot,
  };

  const nativeBlocks = nativeBlocksForAsset(asset);
  return nativeBlocks.length > 0 ? nativeBlocks : [block];
}

function cleanEditorValue(value = {}) {
  const blocks = Array.isArray(value.blocks) ? value.blocks : [];

  return {
    time: Number(value.time || Date.now()),
    blocks: blocks
      .map((block) => normalizeEditorBlock(block))
      .filter(Boolean)
      .flatMap((block) => expandNativeAssetBlock(block))
      .flatMap((block) => expandMarkdownParagraphBlock(block)),
    version: String(value.version || '2.0.0'),
  };
}

function normalizeEditorBlock(block = {}) {
  const data = block.data || {};
  const id = block.id || data?.block_id || uid(block.type || 'block');

  if (block.type === 'paragraph') {
    return {
      ...block,
      id,
      data: {
        text: firstString(data.text, data.content),
      },
    };
  }

  if (block.type === 'header') {
    return {
      ...block,
      id,
      data: {
        text: firstString(data.text, data.content),
        level: Number(data.level || 2),
      },
    };
  }

  if (block.type === 'quote') {
    return {
      ...block,
      id,
      data: {
        text: firstString(data.text, data.content),
        caption: firstString(data.caption),
        alignment: data.alignment || 'left',
      },
    };
  }

  if (block.type === 'checklist') {
    const items = normalizeListItems(data.items || [], 'checklist');
    if (items.length === 0) {
      return null;
    }

    return {
      ...block,
      type: 'list',
      id,
      data: {
        style: 'checklist',
        meta: {},
        items,
      },
    };
  }

  if (block.type === 'list') {
    const style = normalizeListStyle(data.style);
    const items = normalizeListItems(data.items || [], style);
    if (items.length === 0) {
      return null;
    }

    return {
      ...block,
      id,
      data: {
        style,
        meta: normalizeListMeta(data.meta, style),
        items,
      },
    };
  }

  return {
    ...block,
    id,
    data,
  };
}

function normalizeListItems(items = [], style = 'unordered') {
  if (!Array.isArray(items)) {
    return [];
  }

  return items.map((item) => {
    if (typeof item === 'string') {
      return {
        content: item,
        meta: normalizeListItemMeta({}, style),
        items: [],
      };
    }

    if (item && typeof item === 'object') {
      const meta = plainObject(item.meta);

      return {
        content: firstString(item.content, item.text),
        meta: normalizeListItemMeta({ ...item, meta }, style),
        items: normalizeListItems(item.items || [], style),
      };
    }

    return {
      content: String(item || ''),
      meta: normalizeListItemMeta({}, style),
      items: [],
    };
  }).filter((item) => item.content.trim() || item.items.length > 0);
}

function normalizeListMeta(meta = {}, style = 'unordered') {
  const normalized = plainObject(meta);

  if (style === 'ordered') {
    return {
      start: Number.isFinite(Number(normalized.start)) ? Math.max(1, Number(normalized.start)) : 1,
      counterType: typeof normalized.counterType === 'string' && normalized.counterType.trim()
        ? normalized.counterType.trim()
        : 'numeric',
    };
  }

  return { ...normalized };
}

function normalizeListItemMeta(item = {}, style = 'unordered') {
  const meta = plainObject(item.meta);
  const normalized = Object.keys(meta).length > 0 ? { ...meta } : {};

  if (style === 'checklist') {
    normalized.checked = Boolean(item.checked ?? meta.checked);
  }

  return normalized;
}

function assetBlockData(asset = {}) {
  const fileId = asset.file_id || asset.metadata?.file_id || '';
  const coverFileId = asset.cover_file_id || asset.metadata?.cover_file_id || '';
  const text = assetText(asset);
  const metadata = {
    ...(asset.metadata || {}),
    file_id: fileId,
    cover_file_id: coverFileId,
    text,
  };

  return {
    block_id: uid('asset'),
    asset_id: asset.id || '',
    asset_type: asset.type || 'asset',
    presentation_mode: assetPresentationMode(asset),
    layout: asset.type === 'image' ? 'image-feature' : 'card',
    title: asset.title || __('Asset'),
    caption: asset.description || '',
    thumbnail_url: asset.thumbnail_url || '',
    preview_url: asset.preview_url || '',
    file_id: fileId,
    cover_file_id: coverFileId,
    width: asset.width || asset.metadata?.width || null,
    height: asset.height || asset.metadata?.height || null,
    source: asset.source || '',
    snapshot: {
      title: asset.title || '',
      description: asset.description || '',
      file_id: fileId,
      cover_file_id: coverFileId,
      width: asset.width || asset.metadata?.width || null,
      height: asset.height || asset.metadata?.height || null,
      media_type: asset.type || 'asset',
      presentation_mode: assetPresentationMode(asset),
      metadata,
      text,
    },
  };
}

function dateFromTimestamp(timestamp) {
  if (!timestamp) {
    return '';
  }

  const date = new Date(Number(timestamp) * 1000);
  if (Number.isNaN(date.getTime())) {
    return '';
  }

  return date.toISOString().slice(0, 10);
}

function parseDownloadFilename(response, fallback = 'presentation-client') {
  const disposition = response.headers.get('Content-Disposition') || '';
  const utf8Match = disposition.match(/filename\*=UTF-8''([^;]+)/i);
  if (utf8Match?.[1]) {
    try {
      return decodeURIComponent(utf8Match[1]);
    } catch {
      return utf8Match[1];
    }
  }

  const asciiMatch = disposition.match(/filename="([^"]+)"/i);
  return asciiMatch?.[1] || fallback;
}

function downloadBlob(blob, filename) {
  const url = URL.createObjectURL(blob);
  const anchor = document.createElement('a');
  anchor.href = url;
  anchor.download = filename;
  document.body.append(anchor);
  anchor.click();
  anchor.remove();
  URL.revokeObjectURL(url);
}

class AvataworkAssetBlock {
  static get toolbox() {
    return {
      title: __('Asset'),
      icon: '<i class="ti ti-package"></i>',
    };
  }

  constructor({ data }) {
    this.data = {
      block_id: data?.block_id || uid('asset'),
      asset_id: data?.asset_id || '',
      asset_type: data?.asset_type || 'asset',
      presentation_mode: assetPresentationMode(data || {}),
      layout: data?.layout || 'card',
      title: data?.title || __('Asset'),
      caption: data?.caption || '',
      thumbnail_url: data?.thumbnail_url || '',
      preview_url: data?.preview_url || '',
      file_id: data?.file_id || data?.snapshot?.file_id || data?.snapshot?.metadata?.file_id || '',
      cover_file_id: data?.cover_file_id || data?.snapshot?.cover_file_id || data?.snapshot?.metadata?.cover_file_id || '',
      width: data?.width || data?.snapshot?.width || data?.snapshot?.metadata?.width || null,
      height: data?.height || data?.snapshot?.height || data?.snapshot?.metadata?.height || null,
      source: data?.source || '',
      snapshot: data?.snapshot || {},
    };
  }

  render() {
    const root = document.createElement('article');
    root.className = `avata-presentation-asset avata-presentation-asset--${this.data.asset_type} avata-presentation-asset--${this.data.presentation_mode}`;
    root.dataset.presentationBlockId = this.data.block_id;
    root.dataset.assetType = this.data.asset_type;
    root.innerHTML = this.markup();

    root.querySelector('[data-field="title"]')?.addEventListener('input', (event) => {
      this.data.title = event.target.textContent || '';
    });
    root.querySelector('[data-field="caption"]')?.addEventListener('input', (event) => {
      this.data.caption = event.target.textContent || '';
    });

    return root;
  }

  save() {
    return this.data;
  }

  markup() {
    const media = this.mediaMarkup();
    const typeLabel = this.typeLabel();

    return `
      <div class="avata-presentation-asset__inner">
        <div class="avata-presentation-asset__media">
          ${media}
        </div>
        <div class="avata-presentation-asset__body">
          <div class="avata-presentation-asset__eyebrow">
            <i class="ti ${this.icon()}" aria-hidden="true"></i>
            <span>${this.escape(typeLabel)}</span>
          </div>
          <h3 class="avata-presentation-asset__title" contenteditable="true" data-field="title">${this.escape(this.data.title)}</h3>
          <p class="avata-presentation-asset__caption" contenteditable="true" data-field="caption">${this.escape(this.data.caption)}</p>
        </div>
      </div>
    `;
  }

  mediaMarkup() {
    const url = this.data.preview_url || this.data.thumbnail_url;
    if (this.data.presentation_mode === 'attachment') {
      const tag = url ? 'a' : 'div';
      const href = url ? ` href="${this.escapeAttr(url)}" target="_blank" rel="noreferrer"` : '';
      const title = url ? ` title="${this.escapeAttr(__('Ouvrir la pièce jointe'))}"` : '';

      return `<${tag}${href}${title} class="avata-presentation-asset__attachment">
        <i class="ti ${this.icon()}" aria-hidden="true"></i>
      </${tag}>`;
    }

    if (this.data.asset_type === 'video' && url) {
      return `<video src="${this.escapeAttr(url)}" poster="${this.escapeAttr(this.data.thumbnail_url)}" controls class="avata-presentation-asset__video"></video>`;
    }

    if (this.data.asset_type === 'audio' && url) {
      return `
        <div class="avata-presentation-asset__audio">
          <div class="avata-presentation-asset__audio-head">
            <i class="ti ti-music" aria-hidden="true"></i>
            <span>${this.escape(__('Audio'))}</span>
          </div>
          <div class="avata-presentation-asset__wave" aria-hidden="true">
            <span></span><span></span><span></span><span></span><span></span>
          </div>
          <audio src="${this.escapeAttr(url)}" controls></audio>
        </div>
      `;
    }

    if (this.data.asset_type === 'image' && url) {
      return `<img src="${this.escapeAttr(url)}" alt="" class="avata-presentation-asset__image">`;
    }

    const tag = url ? 'a' : 'div';
    const href = url ? ` href="${this.escapeAttr(url)}" target="_blank" rel="noreferrer"` : '';

    return `<${tag}${href} class="avata-presentation-asset__placeholder">
      <i class="ti ${this.icon()}" aria-hidden="true"></i>
    </${tag}>`;
  }

  icon() {
    return {
      image: 'ti-photo',
      video: 'ti-video',
      audio: 'ti-music',
      document: 'ti-file-text',
      transcription: 'ti-file-description',
      conversation: 'ti-messages',
      task: 'ti-list-check',
      note: 'ti-note',
      artifact: 'ti-sparkles',
      folder_context: 'ti-folders',
      memory: 'ti-brain',
      code_document: 'ti-code',
      classification: 'ti-list-details',
      assistant: 'ti-robot',
      link: 'ti-link',
      file: 'ti-paperclip',
      file_unit: 'ti-paperclip',
      link_unit: 'ti-link',
      contact: 'ti-user',
      visual_studio: 'ti-vector',
      work_folder: 'ti-folders',
    }[this.data.asset_type] || 'ti-package';
  }

  typeLabel() {
    return {
      image: __('Image'),
      video: __('Vidéo'),
      audio: __('Audio'),
      document: __('Document'),
      transcription: __('Réunion'),
      conversation: __('Conversation'),
      task: __('Tâche'),
      note: __('Note'),
      artifact: __('Production IA'),
      folder_context: __('Contexte du dossier'),
      memory: __('Mémoire'),
      code_document: __('Code'),
      classification: __('Classification'),
      assistant: __('Assistant'),
      link: __('Lien'),
      file: __('Fichier'),
      file_unit: __('Fichier'),
      link_unit: __('Lien'),
      contact: __('Contact'),
      visual_studio: __('Canvas'),
      work_folder: __('Dossier'),
    }[this.data.asset_type] || __('Asset');
  }

  escape(value) {
    return escapeHtml(value);
  }

  escapeAttr(value) {
    return this.escape(value).replace(/"/g, '&quot;');
  }
}

export function clientPresentationView() {
  Alpine.data('clientPresentationView', (initialPresentation = {}) => ({
    presentation: initialPresentation,
    title: initialPresentation.title || '',
    assets: [],
    templates: [],
    comments: initialPresentation.comments || [],
    recipients: initialPresentation.recipients || [],
    assetQuery: '',
    assetsLoading: false,
    templatesLoading: false,
    isLoading: false,
    isSaving: false,
    isPublishing: false,
    isSending: false,
    isApplyingTemplate: false,
    saveLabel: __('Enregistré'),
    saveTimer: null,
    historyTimer: null,
    historyPast: [],
    historyFuture: [],
    isRestoringHistory: false,
    keydownHandler: null,
    editor: null,
    share: {
      contact_id: '',
      name: '',
      email: '',
      expires_at: '',
      password_enabled: false,
      password: '',
      branding_title: '',
      branding_note: '',
    },

    get canUndo() {
      return this.historyPast.length > 1 && !this.isRestoringHistory;
    },

    get canRedo() {
      return this.historyFuture.length > 0 && !this.isRestoringHistory;
    },

    init() {
      this.syncShareOptions();
      this.loadAssets();
      this.loadTemplates();
      this.$nextTick(() => this.initEditor());
      this.keydownHandler = (event) => this.handleKeydown(event);
      window.addEventListener('keydown', this.keydownHandler);
      window.addEventListener('beforeunload', () => this.saveNow());
    },

    destroy() {
      clearTimeout(this.saveTimer);
      clearTimeout(this.historyTimer);
      if (this.keydownHandler) {
        window.removeEventListener('keydown', this.keydownHandler);
      }
    },

    get filteredAssets() {
      const query = this.assetQuery.trim().toLowerCase();
      const presentableAssets = this.assets;

      if (!query) {
        return presentableAssets;
      }

      return presentableAssets.filter((asset) => [
        asset.title,
        asset.description,
        asset.type,
      ].some((value) => String(value || '').toLowerCase().includes(query)));
    },

    get contactsWithEmail() {
      return this.assets
        .filter((asset) => asset.source === 'client_contact' && asset.metadata?.email)
        .map((asset) => ({
          id: asset.metadata.contact_id,
          name: asset.title,
          email: asset.metadata.email,
        }));
    },

    get analytics() {
      return this.presentation.analytics || {};
    },

    get history() {
      return this.presentation.history?.published_versions || [];
    },

    historyVersionIsRestorable(version) {
      return Array.isArray(version?.content?.blocks);
    },

    get openComments() {
      return this.comments.filter((comment) => comment.status === 'open').length;
    },

    syncShareOptions() {
      const options = this.presentation.share_options || {};
      this.share.expires_at = dateFromTimestamp(this.presentation.expires_at);
      this.share.password_enabled = Boolean(options.password_enabled);
      this.share.password = '';
      this.share.branding_title = options.branding_title || '';
      this.share.branding_note = options.branding_note || '';
    },

    initEditor() {
      if (this.editor) {
        return;
      }

      const holder = this.$refs.editorHolder;
      if (!holder) {
        window.setTimeout(() => this.initEditor(), 0);
        return;
      }

      this.editor = new EditorJS({
        holder,
        autofocus: false,
        data: cleanEditorValue(this.presentation.content || {}),
        tools: {
          header: Header,
          list: List,
          quote: Quote,
          avataworkAsset: AvataworkAssetBlock,
        },
        onChange: () => {
          if (!this.isRestoringHistory) {
            this.scheduleHistoryCapture();
            this.queueSave();
          }
        },
      });

      this.editor.isReady
        .then(() => this.captureHistory({ clearFuture: false }))
        .catch(() => {
          this.editor = null;
          this.saveLabel = __('Erreur de chargement');
        });
    },

    scheduleHistoryCapture() {
      clearTimeout(this.historyTimer);
      this.historyTimer = setTimeout(() => this.captureHistory(), HISTORY_CAPTURE_DELAY);
    },

    async editorSnapshot() {
      if (!this.editor) {
        return '';
      }

      await this.editor.isReady;
      return JSON.stringify(cleanEditorValue(await this.editor.save()));
    },

    async captureHistory(options = {}) {
      if (!this.editor || this.isRestoringHistory) {
        return;
      }

      const clearFuture = options.clearFuture !== false;
      const snapshot = await this.editorSnapshot();
      if (!snapshot || this.historyPast[this.historyPast.length - 1] === snapshot) {
        return;
      }

      this.historyPast.push(snapshot);
      if (this.historyPast.length > HISTORY_LIMIT) {
        this.historyPast.shift();
      }

      if (clearFuture) {
        this.historyFuture = [];
      }
    },

    async renderEditorSnapshot(snapshot) {
      if (!this.editor || !snapshot) {
        return;
      }

      this.isRestoringHistory = true;
      try {
        await this.editor.isReady;
        await this.editor.render(cleanEditorValue(JSON.parse(snapshot)));
      } finally {
        this.isRestoringHistory = false;
      }

      this.queueSave();
    },

    async undo() {
      clearTimeout(this.historyTimer);
      await this.captureHistory({ clearFuture: false });
      if (!this.canUndo) {
        return;
      }

      const current = this.historyPast.pop();
      this.historyFuture.push(current);
      await this.renderEditorSnapshot(this.historyPast[this.historyPast.length - 1]);
    },

    async redo() {
      clearTimeout(this.historyTimer);
      if (!this.canRedo) {
        return;
      }

      const next = this.historyFuture.pop();
      this.historyPast.push(next);
      await this.renderEditorSnapshot(next);
    },

    handleKeydown(event) {
      if (!this.$el?.contains(event.target) || event.altKey || !(event.ctrlKey || event.metaKey)) {
        return;
      }

      if (this.isEditableTarget(event.target)) {
        return;
      }

      const key = String(event.key || '').toLowerCase();
      if (key === 'z' && event.shiftKey) {
        event.preventDefault();
        this.redo();
      } else if (key === 'z') {
        event.preventDefault();
        this.undo();
      } else if (key === 'y') {
        event.preventDefault();
        this.redo();
      }
    },

    isEditableTarget(target) {
      return Boolean(target?.closest?.('input, textarea, select, [contenteditable="true"]'));
    },

    async loadPresentation() {
      this.isLoading = true;
      try {
        const response = await api.get(`/presentations/${this.presentation.id}`);
        this.setPresentation(response.data);
      } finally {
        this.isLoading = false;
      }
    },

    async loadAssets() {
      this.assetsLoading = true;
      try {
        const response = await api.get(`/presentations/${this.presentation.id}/assets`);
        this.assets = response.data.data || [];
      } finally {
        this.assetsLoading = false;
      }
    },

    async loadTemplates() {
      this.templatesLoading = true;
      try {
        const response = await api.get('/presentations/templates');
        this.templates = response.data.data || [];
      } finally {
        this.templatesLoading = false;
      }
    },

    setPresentation(data) {
      this.presentation = data;
      this.title = data.title || this.title;
      this.comments = data.comments || [];
      this.recipients = data.recipients || [];
      this.syncShareOptions();
    },

    dragAsset(event, asset) {
      event.dataTransfer.effectAllowed = 'copy';
      event.dataTransfer.setData('application/json', JSON.stringify(asset));
    },

    dropAsset(event) {
      const raw = event.dataTransfer.getData('application/json');
      if (!raw) {
        return;
      }

      try {
        this.insertAsset(JSON.parse(raw));
      } catch {
        // Ignore invalid drag payloads.
      }
    },

    async insertEditorBlocks(blocks) {
      await this.editor?.isReady;
      if (!this.editor || !Array.isArray(blocks) || blocks.length === 0) {
        return;
      }

      const startIndex = this.editor.blocks.getBlocksCount?.();
      blocks.forEach((block, offset) => {
        const index = Number.isInteger(startIndex) ? startIndex + offset : undefined;
        this.editor.blocks.insert(block.type, block.data || {}, {}, index, false);
      });
    },

    async insertAsset(asset) {
      await this.editor?.isReady;
      await this.captureHistory({ clearFuture: false });

      const nativeBlocks = nativeBlocksForAsset(asset);
      if (nativeBlocks.length > 0) {
        await this.insertEditorBlocks(nativeBlocks);
      } else {
        this.editor.blocks.insert('avataworkAsset', assetBlockData(asset));
      }

      await this.captureHistory();
      this.queueSave();
    },

    async insertAssetFromPicker(asset) {
      await this.insertAsset(asset);
      this.$refs.presentationBlockMenu?.removeAttribute('data-open');
    },

    async applyTemplateFromPicker(templateKey) {
      await this.applyTemplate(templateKey);
      this.$refs.presentationBlockMenu?.removeAttribute('data-open');
    },

    async applyTemplate(templateKey) {
      this.isApplyingTemplate = true;
      try {
        await this.captureHistory({ clearFuture: false });
        const response = await api.post(`/presentations/${this.presentation.id}/template`, {
          template: templateKey,
        });
        this.setPresentation(response.data);
        await this.editor?.isReady;
        await this.renderEditorSnapshot(JSON.stringify(cleanEditorValue(response.data.content || {})));
        await this.captureHistory();
        toast.success(__('Template appliqué.'));
      } finally {
        this.isApplyingTemplate = false;
      }
    },

    queueSave() {
      this.saveLabel = __('Modifications en attente');
      clearTimeout(this.saveTimer);
      this.saveTimer = setTimeout(() => this.saveNow(), AUTOSAVE_DELAY);
    },

    async saveNow() {
      if (!this.editor || this.isSaving) {
        return;
      }

      clearTimeout(this.saveTimer);
      this.isSaving = true;
      this.saveLabel = __('Enregistrement...');
      try {
        await this.editor.isReady;
        const content = await this.editor.save();
        const response = await api.patch(`/presentations/${this.presentation.id}`, {
          title: this.title,
          content: cleanEditorValue(content),
        });
        this.setPresentation(response.data);
        this.saveLabel = __('Enregistré');
      } catch (error) {
        this.saveLabel = __('Erreur de sauvegarde');
        throw error;
      } finally {
        this.isSaving = false;
      }
    },

    sharePayload() {
      return {
        expires_at: this.share.expires_at ? `${this.share.expires_at} 23:59:59` : null,
        password_enabled: this.share.password_enabled,
        password: this.share.password_enabled ? this.share.password : '',
        branding_title: this.share.branding_title,
        branding_note: this.share.branding_note,
      };
    },

    shareRecipientPayload() {
      const contactId = this.$refs.shareContactInput?.value ?? this.share.contact_id;
      const name = this.$refs.shareNameInput?.value ?? this.share.name;
      const email = this.$refs.shareEmailInput?.value ?? this.share.email;

      this.share.contact_id = contactId;
      this.share.name = name;
      this.share.email = email;

      return {
        contact_id: contactId,
        name,
        email,
      };
    },

    hasExistingSharePassword() {
      return Boolean(this.presentation.share_options?.password_enabled);
    },

    validateShareOptions() {
      if (
        this.share.password_enabled
        && !this.hasExistingSharePassword()
        && !String(this.share.password || '').trim()
      ) {
        toast.error(__('Saisissez un mot de passe pour protéger la présentation.'));
        return false;
      }

      return true;
    },

    shareModalErrorHandler(response, message) {
      toast.error(message || __('Une erreur est survenue.'));
    },

    async saveShareOptions({ showToast = true } = {}) {
      if (!this.validateShareOptions()) {
        return null;
      }

      const response = await api.patch(
        `/presentations/${this.presentation.id}/share-options`,
        this.sharePayload(),
        { errorHandler: (response, message) => this.shareModalErrorHandler(response, message) }
      );
      this.setPresentation(response.data);

      if (showToast) {
        toast.show(__('Options de partage enregistrées.'), 'ti ti-settings');
      }

      return response;
    },

    async publish() {
      if (!this.validateShareOptions()) {
        return null;
      }

      await this.saveNow();
      this.isPublishing = true;
      try {
        const response = await api.post(
          `/presentations/${this.presentation.id}/publish`,
          this.sharePayload(),
          { errorHandler: (response, message) => this.shareModalErrorHandler(response, message) }
        );
        this.setPresentation(response.data);
        toast.success(__('Lien public généré.'));
        return response;
      } finally {
        this.isPublishing = false;
      }
    },

    async openSharePanel() {
      if (!this.presentation.public_url) {
        const published = await this.publish();
        if (!published) {
          return;
        }
      }
      window.modal.open('client-presentation-share-modal');
    },

    async disablePublicLink() {
      if (!this.presentation.public_url) {
        return;
      }

      const response = await api.patch(`/presentations/${this.presentation.id}`, {
        status: 'disabled',
      });

      this.setPresentation(response.data);
      toast.show(__('Lien désactivé.'), 'ti ti-link-off');
    },

    async sendShare() {
      this.isSending = true;
      try {
        const saved = await this.saveShareOptions({ showToast: false });
        if (!saved) {
          return;
        }

        const response = await api.post(
          `/presentations/${this.presentation.id}/send`,
          this.shareRecipientPayload(),
          { errorHandler: (response, message) => this.shareModalErrorHandler(response, message) }
        );
        this.setPresentation(response.data);
        toast.success(__('Présentation envoyée.'));
        window.modal.close();
      } finally {
        this.isSending = false;
      }
    },

    async requestReview() {
      try {
        const response = await api.post(
          `/presentations/${this.presentation.id}/review-request`,
          {},
          {
            errorHandler: (response, message) => {
              toast.error(message || __('Ajoutez un destinataire pour demander une validation.'));
              if (response.status === 422) {
                this.openSharePanel();
              }
            },
          }
        );
        this.setPresentation(response.data);
        toast.success(__('Demande de validation envoyée.'));
      } catch (error) {
        // The API error handler already displayed the actionable message.
      }
    },

    async setReviewStatus(status) {
      const response = await api.patch(`/presentations/${this.presentation.id}`, {
        review_status: status,
      });
      this.setPresentation(response.data);
      toast.show(__('Statut de validation mis à jour.'), 'ti ti-check');
    },

    async restoreHistoryVersion(version) {
      if (!this.historyVersionIsRestorable(version)) {
        toast.show(__('Cette version ne contient pas encore de contenu restaurable.'), 'ti ti-alert-circle');
        return;
      }

      await this.editor?.isReady;
      await this.captureHistory({ clearFuture: false });
      await this.renderEditorSnapshot(JSON.stringify(cleanEditorValue(version.content || {})));
      this.title = version.title || this.title;
      await this.captureHistory();
      this.queueSave();
      toast.show(__('Version chargée dans l’éditeur.'), 'ti ti-history');
    },

    async updateCommentStatus(comment, status) {
      const response = await api.patch(`/presentations/${this.presentation.id}/comments/${comment.id}`, {
        status,
      });
      this.setPresentation(response.data);
    },

    absolutePublicUrl() {
      if (!this.presentation.public_url) {
        return '';
      }

      return new URL(this.presentation.public_url, window.location.origin).toString();
    },

    async copyPublicLink() {
      const url = this.absolutePublicUrl();
      if (!url) {
        toast.error(__('Aucun lien public à copier.'));
        return;
      }

      if (!navigator.clipboard?.writeText) {
        toast.error(__('La copie du lien n’est pas disponible dans ce navigateur.'));
        return;
      }

      try {
        await navigator.clipboard.writeText(url);
        toast.show(__('Lien copié.'), 'ti ti-copy');
      } catch (error) {
        toast.error(__('Impossible de copier le lien.'));
      }
    },

    async exportPresentation(format) {
      const normalizedFormat = String(format || '').toLowerCase();
      if (!['html', 'pdf'].includes(normalizedFormat)) {
        return;
      }

      await this.saveNow();

      const response = await api.get(
        `/presentations/${this.presentation.id}/export/${normalizedFormat}`,
        {}
      );
      const blob = await response.blob();
      const filename = parseDownloadFilename(response, `${this.title || 'presentation-client'}.${normalizedFormat}`);
      downloadBlob(blob, filename);
    },

    statusLabel() {
      return {
        draft: __('Brouillon'),
        published: __('Publié'),
        disabled: __('Lien désactivé'),
      }[this.presentation.status] || this.presentation.status;
    },

    reviewStatusLabel() {
      return {
        open: __('Ouvert'),
        requested: __('Validation demandée'),
        approved: __('Approuvé'),
        changes_requested: __('Modifications demandées'),
      }[this.presentation.review_status] || this.presentation.review_status;
    },

    assetIcon(asset) {
      return {
        image: 'ti-photo',
        video: 'ti-video',
        audio: 'ti-music',
        document: 'ti-file-text',
        transcription: 'ti-file-description',
        conversation: 'ti-messages',
        task: 'ti-list-check',
        note: 'ti-note',
        artifact: 'ti-sparkles',
        folder_context: 'ti-folders',
        memory: 'ti-brain',
        code_document: 'ti-code',
        classification: 'ti-list-details',
        assistant: 'ti-robot',
        link: 'ti-link',
        file: 'ti-paperclip',
        file_unit: 'ti-paperclip',
        link_unit: 'ti-link',
        contact: 'ti-user',
        visual_studio: 'ti-vector',
        work_folder: 'ti-folders',
      }[asset.type] || 'ti-package';
    },

    assetTypeLabel(asset) {
      return {
        image: __('Image'),
        video: __('Vidéo'),
        audio: __('Audio'),
        document: __('Document'),
        transcription: __('Réunion'),
        conversation: __('Conversation'),
        task: __('Tâche'),
        note: __('Note'),
        artifact: __('Production IA'),
        folder_context: __('Contexte du dossier'),
        memory: __('Mémoire'),
        code_document: __('Code'),
        classification: __('Classification'),
        assistant: __('Assistant'),
        link: __('Lien'),
        file: __('Fichier'),
        file_unit: __('Fichier'),
        link_unit: __('Lien'),
        contact: __('Contact'),
        visual_studio: __('Canvas'),
        work_folder: __('Dossier'),
      }[asset.type] || asset.type || __('Asset');
    },
  }));
}
