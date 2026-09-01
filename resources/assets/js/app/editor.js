'use strict';

import Alpine from 'alpinejs';
import EditorJS from '@editorjs/editorjs';
import Header from '@editorjs/header';
import List from '@editorjs/list';
import Quote from '@editorjs/quote';
import CodeTool from '@editorjs/code';
import Table from '@editorjs/table';
import Marker from '@editorjs/marker';
import Underline from '@editorjs/underline';
import InlineCode from '@editorjs/inline-code';
import { EventSourceParserStream } from 'eventsource-parser/stream';
import api from './api';
import { toast } from '../base/toast';
import { __ } from '../base/translate';
import { EditorHistory } from './editor-history';
import { inlineAiStreamDelta } from './editor-inline-ai';

const AUTOSAVE_DELAY = 900;
const AUTOSAVE_MAX_DELAY = 30000;

const EDITOR_AI_ACTIONS = [
    { id: 'improve', label: __('Improve writing'), icon: 'ti-sparkles' },
    { id: 'longer', label: __('Make longer'), icon: 'ti-text-plus' },
    { id: 'shorter', label: __('Make shorter'), icon: 'ti-text-size' },
    { id: 'fix', label: __('Fix spelling & grammar'), icon: 'ti-check' },
    { id: 'simplify', label: __('Simplify language'), icon: 'ti-feather' },
    { id: 'translate', label: __('Translate'), icon: 'ti-language' },
    { id: 'continue', label: __('Continue writing'), icon: 'ti-arrow-forward-up' },
];

const EDITOR_TRANSLATE_LANGUAGES = [
    { code: 'fr', name: __('French'), native: 'Francais' },
    { code: 'en', name: __('English'), native: 'English' },
    { code: 'es', name: __('Spanish'), native: 'Espanol' },
    { code: 'de', name: __('German'), native: 'Deutsch' },
    { code: 'it', name: __('Italian'), native: 'Italiano' },
    { code: 'pt', name: __('Portuguese'), native: 'Portugues' },
    { code: 'nl', name: __('Dutch'), native: 'Nederlands' },
    { code: 'ar', name: __('Arabic'), native: 'Arabic' },
    { code: 'zh-Hans', name: __('Chinese Simplified'), native: 'Chinese Simplified' },
    { code: 'zh-Hant', name: __('Chinese Traditional'), native: 'Chinese Traditional' },
    { code: 'ja', name: __('Japanese'), native: 'Japanese' },
    { code: 'ko', name: __('Korean'), native: 'Korean' },
    { code: 'ru', name: __('Russian'), native: 'Russian' },
    { code: 'uk', name: __('Ukrainian'), native: 'Ukrainian' },
    { code: 'pl', name: __('Polish'), native: 'Polski' },
    { code: 'tr', name: __('Turkish'), native: 'Turkce' },
    { code: 'ro', name: __('Romanian'), native: 'Romana' },
    { code: 'cs', name: __('Czech'), native: 'Cestina' },
    { code: 'hu', name: __('Hungarian'), native: 'Magyar' },
    { code: 'el', name: __('Greek'), native: 'Greek' },
    { code: 'he', name: __('Hebrew'), native: 'Hebrew' },
    { code: 'hi', name: __('Hindi'), native: 'Hindi' },
    { code: 'id', name: __('Indonesian'), native: 'Bahasa Indonesia' },
    { code: 'vi', name: __('Vietnamese'), native: 'Tieng Viet' },
    { code: 'th', name: __('Thai'), native: 'Thai' },
    { code: 'sv', name: __('Swedish'), native: 'Svenska' },
    { code: 'da', name: __('Danish'), native: 'Dansk' },
    { code: 'no', name: __('Norwegian'), native: 'Norsk' },
    { code: 'fi', name: __('Finnish'), native: 'Suomi' },
    { code: 'bg', name: __('Bulgarian'), native: 'Bulgarian' },
    { code: 'hr', name: __('Croatian'), native: 'Hrvatski' },
    { code: 'sr', name: __('Serbian'), native: 'Srpski' },
    { code: 'sk', name: __('Slovak'), native: 'Slovencina' },
    { code: 'sl', name: __('Slovenian'), native: 'Slovenscina' },
    { code: 'lt', name: __('Lithuanian'), native: 'Lietuviu' },
    { code: 'lv', name: __('Latvian'), native: 'Latviesu' },
    { code: 'et', name: __('Estonian'), native: 'Eesti' },
    { code: 'fa', name: __('Persian'), native: 'Persian' },
    { code: 'ur', name: __('Urdu'), native: 'Urdu' },
    { code: 'sw', name: __('Swahili'), native: 'Kiswahili' },
];

const editorCommands = {
    comment: {
        icon: 'ti-message-plus',
        label: __('Comment'),
        shortcut: '⌘⇧M',
        contexts: ['block', 'selection', 'topbar'],
    },
    ask_ai: {
        icon: 'ti-sparkles',
        label: __('Ask AI'),
        shortcut: '⌘J',
        contexts: ['block', 'selection', 'slash'],
    },
    copy: {
        icon: 'ti-copy',
        label: __('Copy Markdown'),
        contexts: ['topbar'],
    },
    download: {
        icon: 'ti-download',
        label: __('Download Markdown'),
        contexts: ['topbar'],
    },
};

function tablerIcon(name) {
    return `<i class="ti ${name}" aria-hidden="true"></i>`;
}

class AvataworkBlockTune {
    static get isTune() {
        return true;
    }

    constructor({ api, block, config }) {
        this.api = api;
        this.block = block;
        this.config = config || {};
    }

    run(command, payload = {}) {
        this.config.onCommand?.(command, {
            source: 'block-tune',
            api: this.api,
            block: this.block,
            ...payload,
        });
    }

    render() {
        return [
            {
                icon: tablerIcon(editorCommands.comment.icon),
                label: editorCommands.comment.label,
                closeOnActivate: true,
                onActivate: () => this.run('comment'),
            },
            {
                icon: tablerIcon(editorCommands.ask_ai.icon),
                label: editorCommands.ask_ai.label,
                closeOnActivate: true,
                onActivate: () => this.run('ask_ai'),
            },
        ];
    }
}

class AvataworkInlineCommandTool {
    static get isInline() {
        return true;
    }

    constructor({ api, config }) {
        this.api = api;
        this.config = config || {};
        this.button = null;
    }

    render() {
        this.button = document.createElement('button');
        this.button.type = 'button';
        this.button.classList.add(this.api.styles.inlineToolButton);
        this.button.innerHTML = tablerIcon(this.config.icon || 'ti-dots');
        this.button.setAttribute('aria-label', this.config.label || '');
        return this.button;
    }

    surround(range) {
        this.config.onCommand?.(this.config.command, {
            source: 'inline-toolbar',
            range: range?.cloneRange?.() || null,
        });
    }

    checkState() {
        this.button?.classList.remove(this.api.styles.inlineToolButtonActive);
    }
}

class AvataworkInlineAiTool extends AvataworkInlineCommandTool {
    static get title() {
        return __('Ask AI');
    }
}

class AvataworkInlineCommentTool extends AvataworkInlineCommandTool {
    static get title() {
        return __('Comment');
    }
}

class AvataworkInlineCopyTool extends AvataworkInlineCommandTool {
    static get title() {
        return __('Copy');
    }
}

class AvataworkAiCommandTool {
    static get toolbox() {
        return {
            icon: tablerIcon('ti-file-text-spark'),
            title: __('Ask AI'),
        };
    }

    static get isReadOnlySupported() {
        return true;
    }

    constructor({ api, block, config }) {
        this.api = api;
        this.block = block;
        this.config = config || {};
        this.opened = false;
    }

    render() {
        const wrapper = document.createElement('div');
        wrapper.className = 'avata-editor-ai-transient';
        wrapper.textContent = __('Opening AI commands...');
        this.openTransient();
        return wrapper;
    }

    openTransient() {
        if (this.opened) {
            return;
        }

        this.opened = true;

        setTimeout(() => {
            this.config.onCommand?.('ask_ai', {
                source: 'toolbox',
                block: this.block,
            });

            const index = this.api.blocks.getCurrentBlockIndex();
            if (index >= 0) {
                this.api.blocks.delete(index);
            }
        }, 0);
    }

    rendered() {
        this.openTransient();
    }

    save() {
        return {};
    }

    validate() {
        return true;
    }
}

function stripTags(value = '') {
    const div = document.createElement('div');
    div.innerHTML = String(value);
    return div.textContent || div.innerText || '';
}

function normalizeString(value = '') {
    return String(value)
        .toLowerCase()
        .normalize('NFD')
        .replace(/[\u0300-\u036f]/g, '')
        .trim();
}

function htmlToMarkdown(value = '') {
    let text = String(value);
    text = text.replace(/<\s*(strong|b)\s*>(.*?)<\s*\/\s*\1\s*>/gis, '**$2**');
    text = text.replace(/<\s*(em|i)\s*>(.*?)<\s*\/\s*\1\s*>/gis, '*$2*');
    text = text.replace(/<\s*(s|strike|del)\s*>(.*?)<\s*\/\s*\1\s*>/gis, '~~$2~~');
    text = text.replace(/<\s*code\s*>(.*?)<\s*\/\s*code\s*>/gis, '`$1`');
    text = text.replace(/<\s*mark\b[^>]*>(.*?)<\s*\/\s*mark\s*>/gis, '==$1==');
    text = text.replace(/<\s*a\b[^>]*href=["']([^"']+)["'][^>]*>(.*?)<\s*\/\s*a\s*>/gis, '[$2]($1)');
    text = text.replace(/<br\s*\/?>/gi, '\n');
    return stripTags(text).trim();
}

function markdownInlineToHtml(value = '') {
    const div = document.createElement('div');
    div.textContent = String(value);
    let text = div.innerHTML;
    text = text.replace(/\*\*(.+?)\*\*/g, '<b>$1</b>');
    text = text.replace(/\*(.+?)\*/g, '<i>$1</i>');
    text = text.replace(/`(.+?)`/g, '<code>$1</code>');
    text = text.replace(/\[([^\]]+)\]\(([^)]+)\)/g, '<a href="$2">$1</a>');
    return text;
}

function normalizeInlineAiOutput(value = '') {
    let text = String(value || '').replace(/\r\n/g, '\n').trim();

    text = text.replace(/^```(?:markdown|md|text)?\s*\n([\s\S]*?)\n```$/i, '$1').trim();
    text = text.replace(/^(?:contenu|content|result|résultat|reponse|réponse|texte|output)\s*:\s*/i, '').trimStart();
    text = text.replace(/^(?:voici|here is|here's)\s+(?:le\s+)?(?:texte|contenu|résultat|result|content)\s*:?\s*/i, '').trimStart();
    text = text.replace(/^(?:voici|here is|here's)[^\n:]{0,120}:\s*/i, '').trimStart();

    if (/^(?:contenu|content|result|résultat|reponse|réponse|texte|output)\s*:?\s*$/i.test(text)) {
        return '';
    }

    return text;
}

function editorDataToMarkdown(data = {}) {
    const blocks = Array.isArray(data.blocks) ? data.blocks : [];
    const parts = [];

    blocks.forEach((block) => {
        const type = block?.type || '';
        const data = block?.data || {};
        let markdown = '';

        if (type === 'header') {
            const level = Math.max(1, Math.min(3, Number(data.level || 2)));
            markdown = `${'#'.repeat(level)} ${htmlToMarkdown(data.text || '')}`;
        } else if (type === 'list') {
            const items = Array.isArray(data.items) ? data.items : [];
            const ordered = data.style === 'ordered';
            markdown = items.map((item, index) => {
                const content = typeof item === 'object'
                    ? (item.content || item.text || '')
                    : item;
                if (data.style === 'checklist') {
                    const checked = Boolean(item?.meta?.checked ?? item?.checked);
                    return `- [${checked ? 'x' : ' '}] ${htmlToMarkdown(content)}`;
                }
                return `${ordered ? `${index + 1}.` : '-'} ${htmlToMarkdown(content)}`;
            }).join('\n');
        } else if (type === 'checklist') {
            const items = Array.isArray(data.items) ? data.items : [];
            markdown = items.map((item) => {
                const checked = item?.checked ? 'x' : ' ';
                return `- [${checked}] ${htmlToMarkdown(item?.text || '')}`;
            }).join('\n');
        } else if (type === 'quote') {
            const lines = htmlToMarkdown(data.text || '').split('\n').map(line => `> ${line}`);
            if (data.caption) {
                lines.push(`> - ${htmlToMarkdown(data.caption)}`);
            }
            markdown = lines.join('\n');
        } else if (type === 'code') {
            markdown = `\`\`\`\n${String(data.code || '').trimEnd()}\n\`\`\``;
        } else if (type === 'table') {
            const rows = Array.isArray(data.content) ? data.content : [];
            const [header, ...body] = rows;
            if (Array.isArray(header) && header.length > 0) {
                const clean = (cell) => htmlToMarkdown(cell || '').replace(/\|/g, '\\|');
                const separator = header.map(() => '---');
                markdown = [
                    `| ${header.map(clean).join(' | ')} |`,
                    `| ${separator.join(' | ')} |`,
                    ...body.map(row => `| ${header.map((_, index) => clean(row?.[index] || '')).join(' | ')} |`),
                ].join('\n');
            }
        } else if (type === 'delimiter') {
            markdown = '---';
        } else {
            markdown = htmlToMarkdown(data.text || '');
        }

        if (markdown.trim() !== '') {
            parts.push(markdown.trim());
        }
    });

    return parts.join('\n\n').trim();
}

function markdownToEditorData(markdown = '') {
    const lines = String(markdown || '').split(/\r?\n/);
    const blocks = [];
    let paragraph = [];
    let code = [];
    let inCode = false;

    const pushParagraph = () => {
        if (paragraph.length === 0) return;
        blocks.push({
            type: 'paragraph',
            data: { text: markdownInlineToHtml(paragraph.join(' ')) },
        });
        paragraph = [];
    };

    lines.forEach((line) => {
        const trimmed = line.trim();

        if (trimmed.startsWith('```')) {
            if (inCode) {
                blocks.push({ type: 'code', data: { code: code.join('\n') } });
                code = [];
                inCode = false;
                return;
            }

            pushParagraph();
            inCode = true;
            return;
        }

        if (inCode) {
            code.push(line);
            return;
        }

        if (!trimmed) {
            pushParagraph();
            return;
        }

        const header = trimmed.match(/^(#{1,3})\s+(.+)$/);
        if (header) {
            pushParagraph();
            blocks.push({
                type: 'header',
                data: {
                    level: header[1].length,
                    text: markdownInlineToHtml(header[2]),
                },
            });
            return;
        }

        const quote = trimmed.match(/^>\s?(.+)$/);
        if (quote) {
            pushParagraph();
            blocks.push({
                type: 'quote',
                data: { text: markdownInlineToHtml(quote[1]), caption: '', alignment: 'left' },
            });
            return;
        }

        const checklist = trimmed.match(/^- \[( |x|X)\]\s+(.+)$/);
        if (checklist) {
            pushParagraph();
            blocks.push({
                type: 'list',
                data: {
                    style: 'checklist',
                    meta: {},
                    items: [{
                        content: markdownInlineToHtml(checklist[2]),
                        meta: { checked: checklist[1].toLowerCase() === 'x' },
                        items: [],
                    }],
                },
            });
            return;
        }

        const bullet = trimmed.match(/^[-*]\s+(.+)$/);
        if (bullet) {
            pushParagraph();
            blocks.push({ type: 'list', data: { style: 'unordered', items: [markdownInlineToHtml(bullet[1])] } });
            return;
        }

        const ordered = trimmed.match(/^\d+\.\s+(.+)$/);
        if (ordered) {
            pushParagraph();
            blocks.push({ type: 'list', data: { style: 'ordered', items: [markdownInlineToHtml(ordered[1])] } });
            return;
        }

        paragraph.push(trimmed);
    });

    if (inCode) {
        blocks.push({ type: 'code', data: { code: code.join('\n') } });
    }
    pushParagraph();

    return {
        time: Date.now(),
        blocks,
        version: '2.0.0',
    };
}

function blankEditorData() {
    return {
        time: Date.now(),
        blocks: [],
        version: '2.0.0',
    };
}

function hasInlineContent(value = '') {
    return stripTags(value).trim() !== '';
}

function plainClone(value, fallback = null) {
    if (value === undefined) {
        return fallback;
    }

    try {
        return JSON.parse(JSON.stringify(value));
    } catch {
        return fallback;
    }
}

function normalizeListMeta(meta, style = 'unordered') {
    const cloned = plainClone(meta, {});
    const value = cloned && typeof cloned === 'object' && !Array.isArray(cloned) ? cloned : {};

    if (style === 'ordered') {
        return {
            start: Number.isFinite(Number(value.start)) ? Number(value.start) : 1,
            counterType: typeof value.counterType === 'string' ? value.counterType : 'numeric',
        };
    }

    return value;
}

function normalizeListItem(item, style = 'unordered') {
    if (typeof item !== 'object' || item === null) {
        const content = String(item || '');
        return hasInlineContent(content)
            ? { content, meta: style === 'checklist' ? { checked: false } : {}, items: [] }
            : null;
    }

    const plainItem = plainClone(item, {}) || {};
    const content = String(plainItem.content ?? plainItem.text ?? '');
    const children = Array.isArray(plainItem.items)
        ? plainItem.items.map(child => normalizeListItem(child, style)).filter(Boolean)
        : [];

    if (!hasInlineContent(content) && children.length === 0) {
        return null;
    }

    const meta = normalizeListMeta(plainItem.meta);
    if (style === 'checklist') {
        meta.checked = Boolean(plainItem.checked ?? plainItem.meta?.checked);
    }

    return {
        content,
        meta,
        items: children,
    };
}

function sanitizeEditorBlock(block) {
    if (!block || typeof block !== 'object') {
        return null;
    }

    const type = String(block.type || '');
    const data = block.data && typeof block.data === 'object' ? block.data : {};

    if (type === 'paragraph') {
        const text = String(data.text || '');
        return hasInlineContent(text)
            ? { ...block, data: { ...data, text } }
            : null;
    }

    if (type === 'header') {
        const text = String(data.text || '');
        const level = Math.max(1, Math.min(3, Number(data.level || 2)));
        return hasInlineContent(text)
            ? { ...block, data: { ...data, text, level } }
            : null;
    }

    if (type === 'list') {
        const style = ['ordered', 'unordered', 'checklist'].includes(data.style) ? data.style : 'unordered';
        const items = Array.isArray(data.items)
            ? data.items.map(item => normalizeListItem(item, style)).filter(Boolean)
            : [];
        if (items.length === 0) {
            return null;
        }

        const normalized = {
            type: 'list',
            data: {
                style,
                meta: normalizeListMeta(data.meta, style),
                items,
            },
        };

        if (block.id) {
            normalized.id = block.id;
        }

        return normalized;
    }

    if (type === 'checklist') {
        const items = Array.isArray(data.items)
            ? data.items
                .map((item) => ({
                    content: String(item?.content ?? item?.text ?? ''),
                    meta: { checked: Boolean(item?.meta?.checked ?? item?.checked) },
                    items: [],
                }))
                .filter((item) => hasInlineContent(item.content))
            : [];
        if (items.length === 0) {
            return null;
        }

        const normalized = {
            type: 'list',
            data: { style: 'checklist', meta: {}, items },
        };

        if (block.id) {
            normalized.id = block.id;
        }

        return normalized;
    }

    if (type === 'quote') {
        const text = String(data.text || '');
        const caption = String(data.caption || '');
        return hasInlineContent(text) || hasInlineContent(caption)
            ? { ...block, data: { ...data, text, caption, alignment: data.alignment || 'left' } }
            : null;
    }

    if (type === 'code') {
        const code = String(data.code || '');
        return code.trim() !== '' ? { ...block, data: { ...data, code } } : null;
    }

    if (type === 'table') {
        const content = Array.isArray(data.content)
            ? data.content
                .filter(Array.isArray)
                .map((row) => row.map((cell) => String(cell || '')))
            : [];
        return content.length > 0 ? { ...block, data: { ...data, content } } : null;
    }

    if (type === 'delimiter') {
        return { ...block, data };
    }

    return null;
}

function sanitizeEditorData(data = {}) {
    data = plainClone(data, {}) || {};
    const blocks = Array.isArray(data)
        ? data
        : (Array.isArray(data?.blocks) ? data.blocks : []);

    return {
        time: Number(data?.time || Date.now()),
        blocks: blocks.map(sanitizeEditorBlock).filter(Boolean),
        version: data?.version || '2.0.0',
    };
}

function compactListBlocks(data) {
    data = plainClone(data, {}) || {};
    const blocks = Array.isArray(data.blocks) ? data.blocks : [];
    const compacted = [];

    blocks.forEach((block) => {
        const previous = compacted[compacted.length - 1];
        if (
            previous?.type === 'list'
            && block?.type === 'list'
            && previous.data?.style === block.data?.style
        ) {
            previous.data.items = [
                ...(previous.data.items || []),
                ...(block.data.items || []),
            ];
            return;
        }

        compacted.push(plainClone(block, block));
    });

    return { ...data, blocks: compacted };
}

function editorStorageKey(documentId, suffix) {
    return `avatawork:editor:${documentId}:${suffix}`;
}

function currentTabId() {
    const key = 'avatawork:editor:tab-id';
    let value = sessionStorage.getItem(key);

    if (!value) {
        value = `${Date.now()}-${Math.random().toString(36).slice(2)}`;
        sessionStorage.setItem(key, value);
    }

    return value;
}

function isRetriableSaveError(error) {
    if (!error?.response) {
        return true;
    }

    return [408, 425, 429, 500, 502, 503, 504].includes(error.response.status);
}

function saveRetryDelay(attempt = 0) {
    return Math.min(AUTOSAVE_MAX_DELAY, 1200 * (2 ** Math.max(0, attempt)));
}

function getSelectionNode(node) {
    if (!node) return null;

    return node.nodeType === Node.TEXT_NODE
        ? node.parentElement
        : node;
}

function closestBlockElement(holder, node) {
    const element = getSelectionNode(node);

    if (!holder || !element || !holder.contains(element)) {
        return null;
    }

    return element.closest('.ce-block');
}

function rangeIntersectsElement(range, element) {
    if (!range || !element) {
        return false;
    }

    const node = getSelectionNode(range.commonAncestorContainer);

    if (node && element.contains(node)) {
        return true;
    }

    try {
        return range.intersectsNode(element);
    } catch (error) {
        return false;
    }
}

function selectionBlockRangeFromRange(holder, range) {
    if (!holder || !range) {
        return null;
    }

    const blocks = Array.from(holder.querySelectorAll('.ce-block'));
    const intersecting = [];

    blocks.forEach((block, index) => {
        try {
            if (range.intersectsNode(block)) {
                intersecting.push(index);
            }
        } catch (error) {
            // Some browser-created ranges can briefly reference detached nodes.
        }
    });

    if (intersecting.length > 0) {
        return {
            start: Math.min(...intersecting),
            end: Math.max(...intersecting),
        };
    }

    const startBlock = closestBlockElement(holder, range.startContainer);
    const endBlock = closestBlockElement(holder, range.endContainer);
    const startIndex = blocks.indexOf(startBlock);
    const endIndex = blocks.indexOf(endBlock);

    if (startIndex < 0 || endIndex < 0) {
        return null;
    }

    return {
        start: Math.min(startIndex, endIndex),
        end: Math.max(startIndex, endIndex),
    };
}

function selectionBlockRange(holder, selection = window.getSelection()) {
    if (!selection || selection.rangeCount === 0 || !holder) {
        return null;
    }

    const blocks = Array.from(holder.querySelectorAll('.ce-block'));
    const anchorBlock = closestBlockElement(holder, selection.anchorNode);
    const focusBlock = closestBlockElement(holder, selection.focusNode);
    const anchorIndex = blocks.indexOf(anchorBlock);
    const focusIndex = blocks.indexOf(focusBlock);

    if (anchorIndex < 0 || focusIndex < 0) {
        return selectionBlockRangeFromRange(holder, selection.getRangeAt(0));
    }

    return {
        start: Math.min(anchorIndex, focusIndex),
        end: Math.max(anchorIndex, focusIndex),
    };
}

function normalizeCommentText(value = '') {
    return String(value || '').replace(/\s+/g, ' ').trim();
}

function commentTextRoot(blockElement) {
    return blockElement?.querySelector('.ce-block__content') || blockElement || null;
}

function commentTextMap(root) {
    const map = [];
    let normalized = '';
    let lastWasSpace = true;

    if (!root) {
        return { normalized, map };
    }

    const walker = document.createTreeWalker(root, NodeFilter.SHOW_TEXT, {
        acceptNode(node) {
            const parent = node.parentElement;
            if (!parent || parent.closest('.avata-editor-comment-bubble, .ce-toolbar, .ce-popover, .ce-settings')) {
                return NodeFilter.FILTER_REJECT;
            }

            return node.nodeValue ? NodeFilter.FILTER_ACCEPT : NodeFilter.FILTER_REJECT;
        },
    });

    while (walker.nextNode()) {
        const node = walker.currentNode;
        const text = node.nodeValue || '';

        for (let offset = 0; offset < text.length; offset += 1) {
            const char = text[offset];

            if (/\s/.test(char)) {
                if (!lastWasSpace) {
                    normalized += ' ';
                    map.push({ node, offset });
                    lastWasSpace = true;
                }
                continue;
            }

            normalized += char;
            map.push({ node, offset });
            lastWasSpace = false;
        }
    }

    if (normalized.endsWith(' ')) {
        normalized = normalized.slice(0, -1);
        map.pop();
    }

    return { normalized, map };
}

function rangeFromCommentMap(map, start, end) {
    const safeStart = Math.max(0, Math.floor(start));
    const safeEnd = Math.min(map.length, Math.floor(end));

    if (safeEnd <= safeStart || !map[safeStart] || !map[safeEnd - 1]) {
        return null;
    }

    const range = document.createRange();
    const startRef = map[safeStart];
    const endRef = map[safeEnd - 1];
    range.setStart(startRef.node, startRef.offset);
    range.setEnd(endRef.node, endRef.offset + 1);

    return range;
}

function findCommentRange(blockElement, comment = {}) {
    const root = commentTextRoot(blockElement);
    const { normalized, map } = commentTextMap(root);
    const excerpt = normalizeCommentText(comment.excerpt);

    if (!excerpt || map.length === 0) {
        return null;
    }

    const rangeStart = Number(comment.range?.start);
    const rangeEnd = Number(comment.range?.end);

    if (Number.isFinite(rangeStart) && Number.isFinite(rangeEnd) && rangeEnd > rangeStart) {
        const ranged = rangeFromCommentMap(map, rangeStart, rangeEnd);
        if (ranged) {
            return ranged;
        }
    }

    const candidates = [
        excerpt,
        excerpt.slice(0, 160).trim(),
        excerpt.slice(0, 96).trim(),
    ].filter((candidate, index, list) => candidate.length > 2 && list.indexOf(candidate) === index);

    for (const candidate of candidates) {
        let index = normalized.indexOf(candidate);

        if (index < 0) {
            index = normalized.toLocaleLowerCase().indexOf(candidate.toLocaleLowerCase());
        }

        if (index >= 0) {
            return rangeFromCommentMap(map, index, index + candidate.length);
        }
    }

    return null;
}

function commentBlockIndex(comment = {}) {
    const value = Number(comment.block_index ?? comment.target?.block_index);

    return Number.isFinite(value) && value >= 0 ? Math.floor(value) : null;
}

function commentBlockId(comment = {}) {
    return String(comment.block_id ?? comment.target?.block_id ?? '').trim();
}

function commentMatchesBlock(comment = {}, blockId = '', index = 0, range = null) {
    const storedBlockId = commentBlockId(comment);
    if (storedBlockId && storedBlockId === blockId) {
        return true;
    }

    const storedIndex = commentBlockIndex(comment);
    if (storedIndex !== null && storedIndex === index) {
        return true;
    }

    const hasStoredAnchor = Boolean(storedBlockId) || storedIndex !== null;

    return !hasStoredAnchor && Boolean(normalizeCommentText(comment.excerpt) && range);
}

function selectedCommentRangeMeta(root, range) {
    const excerpt = normalizeCommentText(range?.toString() || '');

    if (!root || !range || !excerpt) {
        return null;
    }

    try {
        const before = document.createRange();
        before.selectNodeContents(root);
        before.setEnd(range.startContainer, range.startOffset);
        const start = String(before.toString() || '')
            .replace(/\s+/g, ' ')
            .trimStart()
            .length;

        return {
            start,
            end: start + excerpt.length,
        };
    } catch {
        return null;
    }
}

function clearCommentHighlights() {
    if (window.CSS?.highlights) {
        CSS.highlights.delete('avata-editor-comment-marker');
        CSS.highlights.delete('avata-editor-comment-marker-active');
    }
}

function clearAiSelectionHighlight() {
    window.CSS?.highlights?.delete('avata-editor-ai-selection');
}

function highlightAiSelection(range) {
    clearAiSelectionHighlight();

    if (!range || !window.CSS?.highlights || typeof window.Highlight !== 'function') {
        return;
    }

    try {
        CSS.highlights.set('avata-editor-ai-selection', new Highlight(range));
    } catch {
        // The saved range can briefly reference a node Editor.js just replaced.
    }
}

function clearCommentDomMarkers(holder) {
    holder?.querySelectorAll('.avata-editor-comment-marker').forEach((marker) => {
        const parent = marker.parentNode;
        if (!parent) return;

        while (marker.firstChild) {
            parent.insertBefore(marker.firstChild, marker);
        }

        marker.remove();
        parent.normalize();
    });

    clearCommentHighlights();
}

function wrapCommentRange(range, isActive = false, commentId = null) {
    if (!range || range.collapsed) return;

    const marker = document.createElement('span');
    marker.className = `avata-editor-comment-marker${isActive ? ' is-active' : ''}`;
    marker.dataset.editorCommentMarker = 'true';
    if (commentId) {
        marker.dataset.commentId = commentId;
    }

    if (
        range.startContainer === range.endContainer
        && range.startContainer.nodeType === Node.TEXT_NODE
    ) {
        try {
            const textNode = range.startContainer;
            const parent = textNode.parentNode;
            const tail = textNode.splitText(range.endOffset);
            const selected = textNode.splitText(range.startOffset);

            marker.appendChild(selected);
            parent.insertBefore(marker, tail);
            return;
        } catch {
            // Fall through to the range-based wrapper for complex editor DOM.
        }
    }

    try {
        range.surroundContents(marker);
    } catch {
        try {
            const fragment = range.extractContents();
            marker.appendChild(fragment);
            range.insertNode(marker);
        } catch {
            marker.remove();
        }
    }
}

function applyCommentHighlights(commentRanges) {
    clearCommentHighlights();

    commentRanges.forEach(({ range, comment, isActive }) => {
        wrapCommentRange(range, isActive, comment?.id || null);
    });
}

function commentButtonTop(blockElement, ranges = []) {
    const blockRect = blockElement.getBoundingClientRect();
    const range = ranges[0] || null;
    const rect = range
        ? Array.from(range.getClientRects()).find(item => item.width > 0 || item.height > 0)
        : null;

    if (!rect) {
        return 0;
    }

    return Math.max(0, rect.top - blockRect.top - 2);
}

function selectedInlineHtml(markdown) {
    return markdownInlineToHtml(markdown).replace(/\n/g, '<br>');
}

function unwrapElement(element) {
    if (!element?.parentNode) return;

    const parent = element.parentNode;
    while (element.firstChild) {
        parent.insertBefore(element.firstChild, element);
    }

    element.remove();
    parent.normalize?.();
}

function editorAiDraftHtml(markdown) {
    return selectedInlineHtml(markdown).trim();
}

function uniqueId(prefix = 'id') {
    if (window.crypto?.randomUUID) {
        return `${prefix}-${window.crypto.randomUUID()}`;
    }

    return `${prefix}-${Date.now()}-${Math.random().toString(36).slice(2)}`;
}

export function editorView() {
    Alpine.data('editorView', (initialDocument = null, services = [], model = null) => ({
        document: initialDocument,
        services,
        model,
        editor: null,
        conversation: null,
        conversationLoadFailed: false,
        contextEnabled: true,
        isCreating: false,
        isSaving: false,
        saveState: 'saved',
        characterCount: String(initialDocument?.content || '').length,
        saveTimer: null,
        retryTimer: null,
        retryAttempt: 0,
        isDecoratingComments: false,
        decoratingCommentsUntil: 0,
        commentMarkerClicksBound: false,
        commentPanelDismissalBound: false,
        toolboxCommandClicksBound: false,
        toolboxObserver: null,
        lastToolboxAiOpenAt: 0,
        saveAgain: false,
        isOnline: navigator.onLine,
        conflict: null,
        isApplyingRemote: false,
        tabId: null,
        documentChannel: null,
        queueKey: null,
        lastBroadcastVersion: 0,
        lastSavedContent: '',
        lastSavedEditorValue: sanitizeEditorData(initialDocument?.editor?.value || blankEditorData()),
        collaborationSessions: [],
        collaborationTimer: null,
        collaborationPollTimer: null,
        selectedText: '',
        selectionCaptureEventsBound: false,
        selectionCaptureFrame: null,
        multiBlockInlineTimer: null,
        editorHistory: new EditorHistory(100),
        editorHistoryTimer: null,
        isApplyingHistory: false,
        isSteppingHistory: false,
        reviewState: { comments: [], suggestions: [] },
        reviewVersion: 0,
        reviewLoaded: false,
        revisionsOpen: false,
        revisionsLoading: false,
        revisions: [],
        commentComposerOpen: false,
        commentDraft: '',
        commentTarget: null,
        commentPanelAnchor: null,
        commentPanelPosition: { top: 160, left: 24 },
        commentOpenedAt: 0,
        commentPanelActionAt: 0,
        commentOpenRequestId: 0,
        activeCommentId: null,
        replyDrafts: {},
        aiActions: EDITOR_AI_ACTIONS,
        aiTranslateLanguages: EDITOR_TRANSLATE_LANGUAGES,
        aiTranslateMenuOpen: false,
        aiTranslateQuery: '',
        aiTranslateLanguage: null,
        aiPopoverOpen: false,
        aiPrompt: '',
        aiResult: '',
        aiAction: 'custom',
        aiStatus: 'idle',
        aiError: '',
        aiTarget: null,
        aiDraft: null,
        aiPopoverPosition: { top: 160, left: 24 },
        aiAbortController: null,
        aiOpenedAt: 0,
        floatingListenersBound: false,
        floatingRepositionFrame: null,

        toolLabels: {
            editor_document_context: __('Document context'),
            generate_image: __('Generated image'),
            generate_document: __('Generated document'),
            generate_pdf: __('Generated PDF'),
            web_scrap: __('Scraped website'),
            web_read: __('Read web page'),
            web_extract: __('Extracted web data'),
            site_map: __('Mapped website'),
            site_crawl: __('Crawled website'),
            web_monitor: __('Checked web monitor'),
            google_search: __('Searched Google'),
            web_search: __('Searched web'),
            youtube: __('Retrieved YouTube video'),
            embedding_search: __('Searched uploaded files'),
            key_facts: __('Retrieved key facts'),
            get_memory: __('Retrieved memories'),
            save_memory: __('Updated memory'),
            chat_history: __('Retrieved chat history'),
            knowledge_base: __('Searched knowledge base'),
            client_context: __('Retrieved client context'),
            work_folder_context: __('Retrieved work folder context'),
        },

        toolProcessingLabels: {
            editor_document_context: __('Reading document...'),
            generate_image: __('Generating image...'),
            generate_document: __('Generating document...'),
            generate_pdf: __('Generating PDF...'),
            web_scrap: __('Scraping website...'),
            web_read: __('Reading web page...'),
            web_extract: __('Extracting web data...'),
            site_map: __('Mapping website...'),
            site_crawl: __('Crawling website...'),
            web_monitor: __('Checking web monitor...'),
            google_search: __('Searching Google...'),
            web_search: __('Searching web...'),
            youtube: __('Retrieving YouTube video...'),
            embedding_search: __('Searching uploaded files...'),
            key_facts: __('Retrieving key facts...'),
            get_memory: __('Retrieving memories...'),
            save_memory: __('Saving memory...'),
            chat_history: __('Retrieving chat history...'),
            knowledge_base: __('Searching knowledge base...'),
            client_context: __('Retrieving client context...'),
            work_folder_context: __('Retrieving work folder context...'),
        },

        async init() {
            this.tabId = currentTabId();

            window.addEventListener('editor-insert-assistant', (event) => {
                this.insertMarkdown(event.detail?.content || '');
            });
            window.addEventListener('editor-replace-selection', (event) => {
                this.replaceSelection(event.detail?.content || '');
            });
            window.addEventListener('avatawork:embedded-chat-model-selected', (event) => {
                const selectedModel = event.detail?.model;
                if (this.isAvailableEditorModel(selectedModel)) {
                    this.model = selectedModel;
                }
            });
            this.bindSelectionCaptureEvents();
            document.addEventListener('keydown', (event) => this.handleEditorShortcut(event));
            window.addEventListener('online', () => this.handleOnline());
            window.addEventListener('offline', () => this.handleOffline());
            window.addEventListener('storage', (event) => this.handleStorageEvent(event));
            window.addEventListener('beforeunload', () => this.stopCollaboration());
            window.addEventListener('avatawork:sidebar-layout-changed', () => this.handleEditorLayoutChanged());
            this.$watch('activeCommentId', () => this.renderCommentBubbles());

            if (!this.document?.id) {
                await this.createDocument();
            }

            this.model = this.resolveEditorModel(this.model);
            this.primeReviewFromDocument();
            this.updateCharacterCount(this.document?.content || '');
            this.preparePersistence();
            await this.$nextTick();
            this.bindCommentMarkerClicks();
            this.bindCommentPanelDismissal();
            this.bindToolboxCommandClicks();
            this.bindFloatingPanelReposition();
            this.mountEditor();
            this.loadConversation();
            this.loadReview();
            this.startCollaboration();
            this.flushQueuedSave();
        },

        handleEditorLayoutChanged() {
            this.repositionFloatingPanels();
            this.queueCommentBubbleRender();
            this.renderCollaborationBubbles();
        },

        primeReviewFromDocument() {
            const review = this.document?.review || null;

            if (!review) {
                return;
            }

            this.reviewState = {
                comments: [],
                suggestions: [],
                ...(review.state || {}),
            };
            this.reviewVersion = review.version || 0;
            this.reviewLoaded = true;
        },

        handleEditorShortcut(event) {
            if (!this.editor || event.defaultPrevented) return;

            if (event.key === 'Escape' && (this.commentComposerOpen || this.activeComment)) {
                event.preventDefault();
                this.closeCommentPanels();
                return;
            }

            const target = event.target;
            const selection = window.getSelection();
            const selectedNode = selection?.rangeCount ? getSelectionNode(selection.anchorNode) : null;
            const isEditorTarget = this.$refs.holder?.contains(target)
                || this.$refs.holder?.contains(selectedNode);

            if (!isEditorTarget && !this.aiPopoverOpen) {
                return;
            }

            const mod = event.metaKey || event.ctrlKey;
            const key = String(event.key || '').toLowerCase();
            const isOutsideEditable = !this.$refs.holder?.contains(target)
                && (target?.matches?.('input, textarea') || target?.isContentEditable);

            if (mod && !isOutsideEditable && (key === 'z' || key === 'y')) {
                event.preventDefault();
                const direction = key === 'y' || event.shiftKey ? 'redo' : 'undo';
                this.stepEditorHistory(direction);
                return;
            }

            if (mod && key === 'j') {
                event.preventDefault();
                this.runEditorCommand('ask_ai', { source: 'shortcut' });
                return;
            }

            if (mod && event.shiftKey && key === 'm') {
                event.preventDefault();
                this.runEditorCommand('comment', { source: 'shortcut' });
            }
        },

        scheduleEditorHistoryCapture() {
            if (this.isApplyingHistory || !this.editor) {
                return;
            }

            clearTimeout(this.editorHistoryTimer);
            this.editorHistoryTimer = setTimeout(
                () => this.captureEditorHistory(),
                250
            );
        },

        async captureEditorHistory() {
            if (this.isApplyingHistory || !this.editor) {
                return;
            }

            clearTimeout(this.editorHistoryTimer);
            this.editorHistoryTimer = null;

            try {
                const value = sanitizeEditorData(compactListBlocks(await this.editor.save()));
                this.editorHistory.push(value);
            } catch (error) {
                console.warn('Unable to capture Editor.js history snapshot', error);
            }
        },

        get canUndo() {
            return Boolean(this.editor && !this.isSteppingHistory && this.editorHistory.canUndo);
        },

        get canRedo() {
            return Boolean(this.editor && !this.isSteppingHistory && this.editorHistory.canRedo);
        },

        undo() {
            return this.stepEditorHistory('undo');
        },

        redo() {
            return this.stepEditorHistory('redo');
        },

        async stepEditorHistory(direction = 'undo') {
            if (!this.editor || this.isSteppingHistory) {
                return;
            }

            this.isSteppingHistory = true;

            try {
                await this.editor.isReady;
                await this.captureEditorHistory();
                const value = direction === 'redo'
                    ? this.editorHistory.redo()
                    : this.editorHistory.undo();

                if (!value) {
                    return;
                }

                this.isApplyingHistory = true;
                clearAiSelectionHighlight();
                await this.editor.render(value);
                this.selectedText = '';
                this.refreshCharacterCountFromDom();
                this.scheduleSave();
                await this.renderCommentBubbles();
            } finally {
                this.isApplyingHistory = false;
                this.isSteppingHistory = false;
            }
        },

        get title() {
            return this.document?.title || '';
        },

        set title(value) {
            if (!this.document) return;
            this.document.title = value;
            this.scheduleSave();
        },

        get statusLabel() {
            if (this.isSaving || this.saveState === 'saving') return __('Saving...');
            if (this.saveState === 'retrying') return __('Retrying save...');
            if (this.saveState === 'queued') return __('Save queued');
            if (this.saveState === 'offline') return __('Offline');
            if (this.saveState === 'conflict') return __('Conflict detected');
            if (this.saveState === 'error') return __('Save error');
            if (this.saveState === 'dirty') return __('Unsaved changes');
            return __('Saved');
        },

        get comments() {
            return Array.isArray(this.reviewState?.comments)
                ? this.reviewState.comments
                : [];
        },

        get unresolvedComments() {
            return this.comments.filter(comment => !comment.resolved_at);
        },

        get activeComment() {
            return this.comments.find(comment => comment.id === this.activeCommentId) || null;
        },

        get activeCollaborators() {
            const byUser = new Map();

            this.collaborationSessions
                .filter(session => session.tab_id !== this.tabId)
                .forEach(session => {
                    const key = session.user?.id || session.tab_id;
                    if (!byUser.has(key)) {
                        byUser.set(key, session);
                    }
                });

            return Array.from(byUser.values()).slice(0, 5);
        },

        get remoteEditingSessions() {
            return this.collaborationSessions.filter(session => (
                session.tab_id !== this.tabId
                && session.mode === 'editing'
                && session.focused_block_id
            ));
        },

        get aiPopoverStyle() {
            return {
                top: `${this.aiPopoverPosition.top}px`,
                left: `${this.aiPopoverPosition.left}px`,
            };
        },

        get commentPanelStyle() {
            return {
                top: `${this.commentPanelPosition.top}px`,
                left: `${this.commentPanelPosition.left}px`,
            };
        },

        get aiIsGenerating() {
            return this.aiStatus === 'generating';
        },

        get aiDraftActive() {
            return !!this.aiDraft?.element?.isConnected;
        },

        get availableEditorModels() {
            return (this.services || [])
                .flatMap(service => service.models || [])
                .filter(model => model?.key && model.granted !== false);
        },

        isAvailableEditorModel(key) {
            if (!key) {
                return false;
            }

            return this.availableEditorModels.some(model => model.key === key);
        },

        resolveEditorModel(preferred = null) {
            if (this.isAvailableEditorModel(preferred)) {
                return preferred;
            }

            return this.availableEditorModels[0]?.key || preferred || null;
        },

        get filteredTranslateLanguages() {
            const query = normalizeString(this.aiTranslateQuery || '');

            if (!query) {
                return this.aiTranslateLanguages;
            }

            return this.aiTranslateLanguages.filter(language => {
                const haystack = normalizeString(`${language.name} ${language.native} ${language.code}`);
                return haystack.includes(query);
            });
        },

        currentUserSnapshot() {
            const user = Alpine.store('user') || window.state?.user || {};
            const name = [user.first_name, user.last_name].filter(Boolean).join(' ').trim()
                || user.name
                || user.email
                || __('You');

            return {
                id: user.id || null,
                name,
                avatar: user.avatar || null,
            };
        },

        commentAuthorName(message = {}) {
            return message.author?.name
                || (message.role === 'assistant' ? (this.conversation?.assistant?.name || __('Assistant')) : this.currentUserSnapshot().name);
        },

        collaboratorName(session = {}) {
            const user = session.user || {};
            return [user.first_name, user.last_name].filter(Boolean).join(' ').trim()
                || user.name
                || user.email
                || __('Collaborator');
        },

        collaboratorInitials(session = {}) {
            const source = String(this.collaboratorName(session)).split('@')[0] || '';
            return source
                .split(/[\s._-]+/)
                .filter(Boolean)
                .slice(0, 2)
                .map(part => part[0]?.toUpperCase())
                .join('') || 'U';
        },

        commentInitials(message = {}) {
            const name = String(this.commentAuthorName(message) || '');
            const source = name.includes('@') ? name.split('@')[0] : name;
            return source
                ? source
                .split(/[\s._-]+/)
                .filter(Boolean)
                .slice(0, 2)
                .map(part => part[0]?.toUpperCase())
                .join('')
                : 'U';
        },

        commentHasAvatar(message = {}) {
            return false;
        },

        commentAvatarStyle(message = {}, index = 0) {
            const gradients = [
                'linear-gradient(135deg, #ffc2a3 0%, #ff9d66 100%)',
                'linear-gradient(135deg, #b6a3ff 0%, #7057ff 100%)',
                'linear-gradient(135deg, #7ee7ff 0%, #26b6d9 100%)',
                'linear-gradient(135deg, #f8d87a 0%, #f09b2d 100%)',
            ];

            return `background: ${gradients[index % gradients.length]};`;
        },

        commentAge(value) {
            if (!value) return '';

            const elapsed = Date.now() - new Date(value).getTime();
            if (!Number.isFinite(elapsed)) return '';

            const minute = 60 * 1000;
            const hour = 60 * minute;
            const day = 24 * hour;

            if (elapsed < minute) return '<1m';
            if (elapsed < hour) return `${Math.floor(elapsed / minute)}m`;
            if (elapsed < day) return `${Math.floor(elapsed / hour)}h`;
            return `${Math.floor(elapsed / day)}d`;
        },

        bindCommentMarkerClicks() {
            if (this.commentMarkerClicksBound || !this.$refs.holder) {
                return;
            }

            this.commentMarkerClicksBound = true;
            this.$refs.holder.addEventListener('pointerdown', (event) => {
                const marker = event.target.closest?.('.avata-editor-comment-marker');
                const commentId = marker?.dataset.commentId;

                if (!commentId) {
                    return;
                }

                event.preventDefault();
                event.stopPropagation();
                event.stopImmediatePropagation();
                this.openActiveComment(commentId, {
                    rect: marker.getBoundingClientRect(),
                });
            }, true);
        },

        bindCommentPanelDismissal() {
            if (this.commentPanelDismissalBound) {
                return;
            }

            this.commentPanelDismissalBound = true;
            const dismiss = (event) => {
                this.dismissCommentPanelFromPointer(event);
            };

            document.addEventListener('pointerdown', dismiss, true);
            document.addEventListener('click', (event) => {
                this.dismissCommentPanelFromPointer(event);
            }, true);
        },

        dismissCommentPanelFromPointer(event) {
            if (!this.commentComposerOpen && !this.activeComment) {
                return;
            }

            if (Date.now() - this.commentOpenedAt <= 250) {
                return;
            }

            const target = event.target;

            if (!(target instanceof Element)) {
                return;
            }

            if (target.closest('[data-editor-comment-close]')) {
                if (Date.now() - this.commentPanelActionAt < 200) {
                    return;
                }

                this.commentPanelActionAt = Date.now();
                event.preventDefault();
                event.stopPropagation();
                this.closeCommentPanels();
                return;
            }

            if (target.closest('[data-editor-comment-resolve]')) {
                if (Date.now() - this.commentPanelActionAt < 200) {
                    return;
                }

                this.commentPanelActionAt = Date.now();
                event.preventDefault();
                event.stopPropagation();
                this.resolveComment(this.activeComment);
                return;
            }

            if (target.closest([
                '[data-editor-comment-panel]',
                '[data-editor-comment-trigger]',
                '.avata-editor-comment-bubble',
                '.avata-editor-comment-marker',
                '.ce-inline-toolbar',
                '.ce-toolbar',
                '.ce-popover',
                '.ce-settings',
                '.modal',
                'modal-element',
            ].join(','))) {
                return;
            }

            this.closeCommentPanels();
        },

        bindFloatingPanelReposition() {
            if (this.floatingListenersBound) {
                return;
            }

            this.floatingListenersBound = true;
            const queue = () => this.queueFloatingPanelReposition();

            window.addEventListener('resize', queue, { passive: true });
            window.addEventListener('scroll', queue, { passive: true, capture: true });
        },

        bindSelectionCaptureEvents() {
            if (this.selectionCaptureEventsBound) {
                return;
            }

            this.selectionCaptureEventsBound = true;
            const queue = () => this.queueSelectionCapture();

            document.addEventListener('selectionchange', queue);
            document.addEventListener('pointerup', queue, true);
            document.addEventListener('mouseup', queue, true);
            document.addEventListener('keyup', queue, true);
        },

        queueSelectionCapture() {
            if (this.selectionCaptureFrame) {
                window.cancelAnimationFrame(this.selectionCaptureFrame);
            }

            this.selectionCaptureFrame = window.requestAnimationFrame(() => {
                this.selectionCaptureFrame = null;
                this.captureSelection();
            });
        },

        cancelMultiBlockInlineToolbar() {
            if (!this.multiBlockInlineTimer) {
                return;
            }

            window.clearTimeout(this.multiBlockInlineTimer);
            this.multiBlockInlineTimer = null;
        },

        queueMultiBlockInlineToolbar(snapshot = null) {
            if (!this.editor?.inlineToolbar || !snapshot?.text?.trim()) {
                return;
            }

            this.cancelMultiBlockInlineToolbar();
            this.multiBlockInlineTimer = window.setTimeout(async () => {
                this.multiBlockInlineTimer = null;

                const latest = this.selectionSnapshot();

                if (!latest.text.trim() || !latest.isMultiBlock) {
                    return;
                }

                if (document.querySelector('.ce-inline-toolbar .ce-popover--opened')) {
                    return;
                }

                try {
                    await this.editor.isReady;

                    const selection = window.getSelection();
                    const anchorNode = getSelectionNode(selection?.anchorNode || latest.range?.startContainer);
                    const anchorBlock = closestBlockElement(this.$refs.holder, anchorNode)
                        || this.blockElementFromIndex(latest.blockStart);

                    this.editor.moduleInstances?.BlockManager?.setCurrentBlockByChildNode?.(anchorBlock || anchorNode);
                    await this.editor.inlineToolbar.open();
                } catch (error) {
                    console.warn('Unable to open Editor.js inline toolbar for multi-block selection', error);
                }
            }, 120);
        },

        queueFloatingPanelReposition() {
            if (!this.aiPopoverOpen && !this.commentComposerOpen && !this.activeComment) {
                return;
            }

            if (this.floatingRepositionFrame) {
                return;
            }

            this.floatingRepositionFrame = window.requestAnimationFrame(() => {
                this.floatingRepositionFrame = null;
                this.repositionFloatingPanels();
            });
        },

        repositionFloatingPanels() {
            if (this.aiPopoverOpen) {
                this.positionAiPopover();
            }

            if (this.commentComposerOpen || this.activeComment) {
                this.positionCommentPanel();
            }
        },

        bindToolboxCommandClicks() {
            if (this.toolboxCommandClicksBound || !this.$refs.holder) {
                return;
            }

            this.toolboxCommandClicksBound = true;
            document.addEventListener('pointerdown', (event) => this.openAiFromToolboxEvent(event), true);
            document.addEventListener('mousedown', (event) => this.openAiFromToolboxEvent(event), true);
            document.addEventListener('mouseup', (event) => this.openAiFromToolboxEvent(event), true);
            document.addEventListener('click', (event) => this.openAiFromToolboxEvent(event), true);

            this.toolboxObserver = new MutationObserver(() => this.wireAiToolboxItems());
            this.toolboxObserver.observe(document.body, { childList: true, subtree: true });
            this.wireAiToolboxItems();
        },

        wireAiToolboxItems() {
            document.querySelectorAll('.ce-popover-item[data-item-name="aiCommand"]').forEach((item) => {
                const handler = (event) => this.openAiFromToolboxEvent(event);
                item.onpointerdown = handler;
                item.onmousedown = handler;
                item.onmouseup = handler;
                item.onclick = handler;

                if (item.dataset.avataAiBound === 'true') {
                    return;
                }

                item.dataset.avataAiBound = 'true';
                item.addEventListener('pointerdown', handler, true);
                item.addEventListener('mousedown', handler, true);
                item.addEventListener('mouseup', handler, true);
                item.addEventListener('click', handler, true);
            });
        },

        openAiFromToolboxEvent(event) {
            const target = getSelectionNode(event.target);
            const item = target?.closest?.('.ce-popover-item[data-item-name="aiCommand"]');

            if (!item || !this.$refs.holder?.contains(item)) {
                return;
            }

            const now = Date.now();
            if (now - this.lastToolboxAiOpenAt < 350) {
                return;
            }

            this.lastToolboxAiOpenAt = now;
            const rect = item.getBoundingClientRect();

            setTimeout(() => {
                if (!this.aiPopoverOpen) {
                    this.runEditorCommand('ask_ai', { source: 'toolbox', rect });
                }

                this.removeTransientAiBlocks();
            }, 120);
        },

        removeTransientAiBlocks() {
            if (!this.editor || !this.$refs.holder) {
                return;
            }

            const blocks = Array.from(this.$refs.holder.querySelectorAll('.ce-block'));
            const indexes = Array.from(this.$refs.holder.querySelectorAll('.avata-editor-ai-transient'))
                .map(element => blocks.indexOf(element.closest('.ce-block')))
                .filter(index => index >= 0)
                .sort((a, b) => b - a);

            indexes.forEach((index) => {
                this.editor.blocks.delete(index);
            });
        },

        async createDocument() {
            if (this.isCreating) return;
            this.isCreating = true;

            try {
                const response = await api.post('/editor/documents', {
                    title: null,
                    content: '',
                    editor_value: blankEditorData(),
                });
                this.document = response.data;
                this.updateCharacterCount(this.document.content || '');
                const url = new URL(window.location.href);
                url.pathname = `/app/editor/${this.document.id}`;
                window.history.replaceState({}, '', url);
                this.preparePersistence();
            } finally {
                this.isCreating = false;
            }
        },

        preparePersistence() {
            if (!this.document?.id) return;

            this.queueKey = editorStorageKey(this.document.id, 'save-queue');
            this.lastBroadcastVersion = Number(this.document.editor?.version || 0);
            this.lastSavedEditorValue = sanitizeEditorData(this.document.editor?.value || blankEditorData());

            if (this.documentChannel) {
                this.documentChannel.close();
                this.documentChannel = null;
            }

            if ('BroadcastChannel' in window) {
                this.documentChannel = new BroadcastChannel(editorStorageKey(this.document.id, 'broadcast'));
                this.documentChannel.onmessage = (event) => this.handleDocumentBroadcast(event.data);
            }
        },

        startCollaboration() {
            if (!this.document?.id) return;

            clearInterval(this.collaborationTimer);
            clearInterval(this.collaborationPollTimer);
            this.sendPresence();
            this.loadCollaboration();
            this.collaborationTimer = setInterval(() => this.sendPresence(), 15000);
            this.collaborationPollTimer = setInterval(() => this.loadCollaboration(), 10000);
        },

        stopCollaboration() {
            clearInterval(this.collaborationTimer);
            clearInterval(this.collaborationPollTimer);
            this.collaborationTimer = null;
            this.collaborationPollTimer = null;

            if (!this.document?.id || !this.tabId) {
                return;
            }

            try {
                fetch(`/api/editor/documents/${this.document.id}/presence/${encodeURIComponent(this.tabId)}`, {
                    method: 'DELETE',
                    keepalive: true,
                    credentials: 'same-origin',
                });
            } catch (error) {
                // Best effort on page unload.
            }
        },

        async loadCollaboration() {
            if (!this.document?.id) return;

            try {
                const response = await api.get(`/editor/documents/${this.document.id}/collaboration`);
                this.applyCollaborationState(response.data);
            } catch (error) {
                console.error(error);
            }
        },

        async sendPresence() {
            if (!this.document?.id || !this.tabId) return;

            try {
                const payload = await this.presencePayload();
                const response = await api.post(`/editor/documents/${this.document.id}/presence`, payload);
                this.applyCollaborationState(response.data);
            } catch (error) {
                console.error(error);
            }
        },

        async presencePayload() {
            const payload = {
                tab_id: this.tabId,
                mode: 'viewing',
                focused_block_id: null,
                selection_excerpt: '',
            };

            if (!this.editor || !this.$refs.holder) {
                return payload;
            }

            await this.editor.isReady;

            const selection = window.getSelection();
            const selectedNode = selection?.rangeCount ? getSelectionNode(selection.anchorNode) : null;
            const hasEditorFocus = this.$refs.holder.contains(document.activeElement)
                || this.$refs.holder.contains(selectedNode);
            const range = selectionBlockRange(this.$refs.holder, selection);
            let index = range?.start ?? this.editor.blocks.getCurrentBlockIndex();

            if (index < 0) {
                return payload;
            }

            clearCommentDomMarkers(this.$refs.holder);
            const data = sanitizeEditorData(compactListBlocks(await this.editor.save()));
            const block = data.blocks?.[index] || null;

            if (!block) {
                await this.renderCommentBubbles();
                return payload;
            }

            payload.mode = hasEditorFocus ? 'editing' : 'viewing';
            payload.focused_block_id = block.id || `block-${index}`;
            payload.selection_excerpt = (selection?.toString?.() || editorDataToMarkdown({
                ...blankEditorData(),
                blocks: [block],
            })).slice(0, 220);

            await this.renderCommentBubbles();
            return payload;
        },

        applyCollaborationState(data = {}) {
            this.collaborationSessions = Array.isArray(data.sessions) ? data.sessions : [];
            this.renderCollaborationBubbles();
        },

        mountEditor() {
            if (!this.$refs.holder || this.editor || !this.document) return;

            this.editor = new EditorJS({
                holder: this.$refs.holder,
                data: sanitizeEditorData(this.document.editor?.value || blankEditorData()),
                autofocus: true,
                placeholder: __('Start writing...'),
                i18n: {
                    messages: {
                        ui: {
                            blockTunes: {
                                toggler: {
                                    'Click to tune': __('Open block menu'),
                                    'or drag to move': __('Drag to move'),
                                },
                            },
                            inlineToolbar: {
                                converter: {
                                    'Convert to': __('Convert to'),
                                },
                            },
                            toolbar: {
                                toolbox: {
                                    Add: __('Add'),
                                },
                            },
                            popover: {
                                Filter: __('Filter'),
                                'Nothing found': __('Nothing found'),
                                'Convert to': __('Convert to'),
                                'Insert below': __('Insérer en dessous'),
                            },
                        },
                        toolNames: {
                            Text: __('Text'),
                            Heading: __('Heading'),
                            'Unordered List': __('Unordered List'),
                            'Ordered List': __('Ordered List'),
                            Checklist: __('Checklist'),
                            avataworkInlineAi: __('Ask AI'),
                            avataworkInlineComment: __('Comment'),
                            avataworkInlineCopy: __('Copy'),
                        },
                        tools: {
                            list: {
                                Unordered: __('Unordered'),
                                Ordered: __('Ordered'),
                                Checklist: __('Checklist'),
                                'Start with': __('Start with'),
                                'Counter type': __('Counter type'),
                            },
                            quote: {
                                'Align Left': __('Align Left'),
                                'Align Center': __('Align Center'),
                            },
                            table: {
                                'Add row above': __('Ajouter une ligne au-dessus'),
                                'Add row below': __('Insérer en dessous'),
                                'Insert below': __('Insérer en dessous'),
                                'Delete row': __('Supprimer la ligne'),
                                'Add column to left': __('Ajouter une colonne à gauche'),
                                'Add column to right': __('Ajouter une colonne à droite'),
                                'Delete column': __('Supprimer la colonne'),
                                'With headings': __('Avec en-têtes'),
                                'Without headings': __('Sans en-têtes'),
                                Heading: __('En-tête'),
                            },
                        },
                        blockTunes: {
                            delete: {
                                Delete: __('Delete'),
                                'Click to delete': __('Delete block?'),
                            },
                            moveUp: {
                                'Move up': __('Move up'),
                            },
                            moveDown: {
                                'Move down': __('Move down'),
                            },
                        },
                    },
                },
                inlineToolbar: [
                    'bold',
                    'italic',
                    'link',
                    'marker',
                    'inlineCode',
                    'underline',
                    'avataworkInlineAi',
                    'avataworkInlineComment',
                    'avataworkInlineCopy',
                ],
                tunes: ['avataworkBlockTune'],
                tools: {
                    avataworkBlockTune: {
                        class: AvataworkBlockTune,
                        config: {
                            onCommand: (command, context = {}) => this.runEditorCommand(command, context),
                        },
                    },
                    avataworkInlineAi: {
                        class: AvataworkInlineAiTool,
                        toolbox: { title: __('Ask AI') },
                        config: {
                            command: 'ask_ai',
                            icon: 'ti-sparkles',
                            label: __('Ask AI'),
                            onCommand: (command, context = {}) => this.runEditorCommand(command, context),
                        },
                    },
                    avataworkInlineComment: {
                        class: AvataworkInlineCommentTool,
                        toolbox: { title: __('Comment') },
                        config: {
                            command: 'comment',
                            icon: 'ti-message-plus',
                            label: __('Comment'),
                            onCommand: (command, context = {}) => this.runEditorCommand(command, context),
                        },
                    },
                    avataworkInlineCopy: {
                        class: AvataworkInlineCopyTool,
                        toolbox: { title: __('Copy') },
                        config: {
                            command: 'copy_selection',
                            icon: 'ti-copy',
                            label: __('Copy'),
                            onCommand: (command, context = {}) => this.runEditorCommand(command, context),
                        },
                    },
                    aiCommand: {
                        class: AvataworkAiCommandTool,
                        config: {
                            onCommand: (command, context = {}) => this.runEditorCommand(command, context),
                        },
                    },
                    header: {
                        class: Header,
                        inlineToolbar: true,
                        config: {
                            levels: [1, 2, 3],
                            defaultLevel: 2,
                        },
                    },
                    list: {
                        class: List,
                        inlineToolbar: true,
                        config: {
                            defaultStyle: 'unordered',
                        },
                    },
                    quote: {
                        class: Quote,
                        inlineToolbar: true,
                        config: {
                            quotePlaceholder: '',
                            captionPlaceholder: '',
                        },
                    },
                    code: CodeTool,
                    table: {
                        class: Table,
                        inlineToolbar: true,
                        config: {
                            rows: 2,
                            cols: 3,
                        },
                    },
                    marker: Marker,
                    underline: Underline,
                    inlineCode: InlineCode,
                },
                onChange: () => {
                    if (
                        this.isApplyingRemote
                        || this.isApplyingHistory
                        || this.isDecoratingComments
                        || this.aiDraftActive
                        || Date.now() < this.decoratingCommentsUntil
                    ) {
                        return;
                    }

                    this.refreshCharacterCountFromDom();
                    this.scheduleEditorHistoryCapture();
                    this.saveState = 'dirty';
                    this.scheduleSave();
                },
                onReady: () => {
                    this.bindToolboxCommandClicks();
                    this.editorHistory.reset(
                        sanitizeEditorData(this.document.editor?.value || blankEditorData())
                    );
                    this.lastSavedContent = this.document.content || '';
                    this.updateCharacterCount(
                        this.document.content
                        || editorDataToMarkdown(sanitizeEditorData(this.document.editor?.value || blankEditorData()))
                    );
                    this.renderCommentBubbles();
                },
            });
        },

        updateCharacterCount(content = '') {
            this.characterCount = String(content || '').length;
        },

        refreshCharacterCountFromDom() {
            const blocks = Array.from(this.$refs.holder?.querySelectorAll('.ce-block__content') || []);

            if (blocks.length === 0) {
                this.updateCharacterCount(this.document?.content || '');
                return;
            }

            const content = blocks
                .map(block => block.innerText || '')
                .join('\n\n')
                .trim();

            this.updateCharacterCount(content);
        },

        async currentEditorData() {
            clearCommentDomMarkers(this.$refs.holder);
            const editorValue = await this.editor.save();
            const compacted = sanitizeEditorData(compactListBlocks(editorValue));
            await this.renderCommentBubbles();
            return compacted;
        },

        blockIndexFromContext(data, context = {}) {
            const blocks = Array.isArray(data?.blocks) ? data.blocks : [];
            const blockId = context.block?.id || context.block?.holder?.dataset?.id || null;

            if (blockId) {
                const found = blocks.findIndex(block => block.id === blockId);
                if (found >= 0) {
                    return found;
                }
            }

            const current = this.editor?.blocks?.getCurrentBlockIndex?.() ?? -1;
            return current >= 0 ? current : 0;
        },

        blockMarkdown(block) {
            return editorDataToMarkdown({ blocks: block ? [block] : [] });
        },

        async runEditorCommand(command, context = {}) {
            if (!this.editor) return;
            await this.editor.isReady;

            if (command === 'comment') {
                await this.openCommentComposer(context);
                return;
            }

            if (command === 'ask_ai') {
                await this.openAiPopover('custom', context);
                return;
            }

            if (command === 'copy') {
                await this.copyMarkdown();
                return;
            }

            if (command === 'copy_selection') {
                await this.copySelection(context);
                return;
            }

            if (command === 'download') {
                await this.downloadMarkdown();
            }
        },

        selectionSnapshot(context = {}) {
            if (context.selectionSnapshot) {
                return {
                    ...context.selectionSnapshot,
                    range: context.selectionSnapshot.range?.cloneRange?.() || null,
                };
            }

            const holder = this.$refs.holder;
            const selection = window.getSelection();
            let range = context.range?.cloneRange?.() || null;

            if (
                !range
                && selection
                && selection.rangeCount > 0
                && !selection.isCollapsed
            ) {
                const candidate = selection.getRangeAt(0);
                const node = getSelectionNode(candidate.commonAncestorContainer);

                if (holder?.contains(node) || rangeIntersectsElement(candidate, holder)) {
                    range = candidate.cloneRange();
                }
            }

            if (!range || !rangeIntersectsElement(range, holder)) {
                return {
                    range: null,
                    text: '',
                    blockIndex: -1,
                    blockStart: -1,
                    blockEnd: -1,
                    isMultiBlock: false,
                    rect: null,
                };
            }

            const node = getSelectionNode(range.commonAncestorContainer);
            const blocks = Array.from(holder?.querySelectorAll('.ce-block') || []);
            const blockRange = context.blockRange
                || (selection && selection.rangeCount > 0 ? selectionBlockRange(holder, selection) : null)
                || selectionBlockRangeFromRange(holder, range);
            const blockElement = blockRange
                ? blocks[blockRange.start] || null
                : closestBlockElement(holder, node);
            const blockIndex = blockRange?.start ?? blocks.indexOf(blockElement);
            const rect = Array.from(range.getClientRects()).find(item => item.width > 0 || item.height > 0)
                || range.getBoundingClientRect?.()
                || null;

            return {
                range,
                text: range.toString(),
                blockIndex,
                blockStart: blockRange?.start ?? blockIndex,
                blockEnd: blockRange?.end ?? blockIndex,
                isMultiBlock: !!blockRange && blockRange.end > blockRange.start,
                rect,
            };
        },

        blockElementFromIndex(index = 0) {
            return this.$refs.holder?.querySelectorAll('.ce-block')?.[index] || null;
        },

        visibleRangeRect(range) {
            if (!range) {
                return null;
            }

            return Array.from(range.getClientRects?.() || []).find(rect => rect.width > 0 || rect.height > 0)
                || range.getBoundingClientRect?.()
                || null;
        },

        normalizeFloatingRect(rect) {
            if (!rect) {
                return null;
            }

            const left = Number(rect.left);
            const top = Number(rect.top);
            const width = Number(rect.width || 0);
            const height = Number(rect.height || 0);

            if (!Number.isFinite(left) || !Number.isFinite(top)) {
                return null;
            }

            return {
                left,
                top,
                right: Number.isFinite(Number(rect.right)) ? Number(rect.right) : left + width,
                bottom: Number.isFinite(Number(rect.bottom)) ? Number(rect.bottom) : top + height,
                width,
                height,
            };
        },

        pointFloatingRect(event) {
            const x = Number(event?.clientX);
            const y = Number(event?.clientY);

            if (!Number.isFinite(x) || !Number.isFinite(y)) {
                return null;
            }

            return {
                left: x,
                right: x,
                top: y,
                bottom: y,
                width: 0,
                height: 0,
            };
        },

        floatingPanelBounds() {
            const margin = 12;
            const editorRect = document.querySelector('.avata-editor-document-scroll')?.getBoundingClientRect?.()
                || document.querySelector('.avata-editor')?.getBoundingClientRect?.()
                || null;
            const chat = document.querySelector('.avata-editor-chat');
            const chatRect = chat?.getBoundingClientRect?.() || null;
            const chatVisible = chat
                && window.getComputedStyle(chat).display !== 'none'
                && chatRect?.width > 120
                && chatRect.left > 0
                && chatRect.left < window.innerWidth;

            let left = Math.max(margin, editorRect?.left ?? margin);
            let right = Math.min(window.innerWidth - margin, editorRect?.right ?? window.innerWidth - margin);
            let top = Math.max(margin, editorRect?.top ?? margin);
            let bottom = Math.min(window.innerHeight - margin, editorRect?.bottom ?? window.innerHeight - margin);

            if (chatVisible && chatRect.left > left) {
                right = Math.min(right, chatRect.left - margin);
            }

            if (right - left < 320) {
                left = margin;
                right = window.innerWidth - margin;
            }

            if (bottom - top < 240) {
                top = margin;
                bottom = window.innerHeight - margin;
            }

            return { left, right, top, bottom };
        },

        floatingPanelSize(selector, fallbackWidth = 432, fallbackHeight = 360) {
            const panel = selector ? document.querySelector(selector) : null;
            const rect = panel?.getBoundingClientRect?.() || null;

            return {
                width: rect?.width > 0 ? rect.width : fallbackWidth,
                height: rect?.height > 0 ? rect.height : fallbackHeight,
            };
        },

        placeFloatingPanel(anchorRect = null, options = {}) {
            const {
                width = 432,
                height = 360,
                gap = 10,
                preferred = 'below',
            } = options;
            const bounds = this.floatingPanelBounds();
            const panelWidth = Math.max(280, Math.min(width, bounds.right - bounds.left));
            const panelHeight = Math.max(180, Math.min(height, bounds.bottom - bounds.top));
            const fallback = {
                left: bounds.left,
                right: bounds.left,
                top: bounds.top,
                bottom: bounds.top,
                width: 0,
                height: 0,
            };
            const anchor = this.normalizeFloatingRect(anchorRect) || fallback;
            const clampLeft = value => Math.max(bounds.left, Math.min(value, bounds.right - panelWidth));
            const clampTop = value => Math.max(bounds.top, Math.min(value, bounds.bottom - panelHeight));

            if (preferred === 'right') {
                const sideTop = clampTop(anchor.top - 16);

                if (anchor.right + gap + panelWidth <= bounds.right) {
                    return {
                        top: Math.round(sideTop),
                        left: Math.round(anchor.right + gap),
                    };
                }

                if (anchor.left - gap - panelWidth >= bounds.left) {
                    return {
                        top: Math.round(sideTop),
                        left: Math.round(anchor.left - gap - panelWidth),
                    };
                }

                return {
                    top: Math.round(sideTop),
                    left: Math.round(clampLeft(anchor.right + gap)),
                };
            }

            const belowTop = anchor.bottom + gap;
            const aboveTop = anchor.top - gap - panelHeight;
            const hasRoomBelow = belowTop + panelHeight <= bounds.bottom;
            const hasRoomAbove = aboveTop >= bounds.top;
            const anchorCenter = anchor.left + ((anchor.width || 0) / 2);
            const left = preferred === 'center'
                ? clampLeft(anchorCenter - (panelWidth / 2))
                : clampLeft(anchor.left);
            const top = preferred === 'above'
                ? (hasRoomAbove || !hasRoomBelow ? clampTop(aboveTop) : clampTop(belowTop))
                : (hasRoomBelow || !hasRoomAbove ? clampTop(belowTop) : clampTop(aboveTop));

            return {
                top: Math.round(top),
                left: Math.round(left),
            };
        },

        resolveFloatingAnchorRect(anchor = {}) {
            if (anchor?.rect) {
                return this.normalizeFloatingRect(anchor.rect);
            }

            if (anchor?.event) {
                return this.pointFloatingRect(anchor.event);
            }

            if (anchor?.range) {
                return this.normalizeFloatingRect(this.visibleRangeRect(anchor.range));
            }

            if (anchor?.selector) {
                return this.normalizeFloatingRect(document.querySelector(anchor.selector)?.getBoundingClientRect?.());
            }

            const commentId = anchor?.commentId || this.activeCommentId || null;

            if (commentId) {
                const safeCommentId = window.CSS?.escape
                    ? CSS.escape(commentId)
                    : String(commentId).replace(/"/g, '\\"');
                const marker = this.$refs.holder?.querySelector?.(`.avata-editor-comment-marker[data-comment-id="${safeCommentId}"]`);
                const bubble = this.$refs.holder?.querySelector?.(`.avata-editor-comment-bubble[data-comment-id="${safeCommentId}"]`);
                const rect = marker?.getBoundingClientRect?.() || bubble?.getBoundingClientRect?.() || null;

                if (rect) {
                    return this.normalizeFloatingRect(rect);
                }
            }

            const index = Number.isFinite(Number(anchor?.blockIndex))
                ? Number(anchor.blockIndex)
                : Number.isFinite(Number(this.commentTarget?.block_index))
                    ? Number(this.commentTarget.block_index)
                    : -1;
            const blockElement = index >= 0 ? this.blockElementFromIndex(index) : null;

            if (blockElement) {
                return this.normalizeFloatingRect(blockElement.getBoundingClientRect());
            }

            return null;
        },

        clampAiPopoverPosition(top = 160, left = 24) {
            return this.placeFloatingPanel({
                top,
                bottom: top,
                left,
                right: left,
                width: 0,
                height: 0,
            }, {
                ...this.floatingPanelSize('.avata-editor-ai-popover', 432, this.aiDraftActive ? 260 : 420),
                preferred: 'below',
            });
        },

        positionAiPopover(context = {}) {
            const size = this.floatingPanelSize('.avata-editor-ai-popover', 432, this.aiDraftActive ? 260 : 420);

            if (this.aiDraftActive) {
                const draftRect = this.aiDraft.element.getBoundingClientRect();
                this.aiPopoverPosition = this.placeFloatingPanel(draftRect, {
                    ...size,
                    gap: 10,
                    preferred: 'below',
                });
                return;
            }

            const snapshot = context.selectionSnapshot || this.selectionSnapshot(context);
            const index = context.blockIndex ?? snapshot.blockIndex ?? this.editor?.blocks?.getCurrentBlockIndex?.() ?? 0;
            const blockElement = this.blockElementFromIndex(Math.max(0, index));
            const blockRect = blockElement?.getBoundingClientRect?.() || null;
            const rect = context.rect
                || this.pointFloatingRect(context.event)
                || (snapshot.rect && snapshot.rect.width !== 0
                ? snapshot.rect
                    : blockRect);

            if (!rect) {
                this.aiPopoverPosition = this.clampAiPopoverPosition();
                return;
            }

            this.aiPopoverPosition = this.placeFloatingPanel(rect, {
                ...size,
                gap: 10,
                preferred: 'below',
            });
        },

        positionCommentPanel(anchor = {}) {
            const nextAnchor = Object.keys(anchor || {}).length > 0
                ? anchor
                : this.commentPanelAnchor || {};
            const size = this.floatingPanelSize('.avata-editor-comment-card:not([style*="display: none"])', 512, 320);
            const rect = this.resolveFloatingAnchorRect(nextAnchor);

            if (Object.keys(anchor || {}).length > 0) {
                this.commentPanelAnchor = {
                    commentId: anchor.commentId,
                    blockIndex: anchor.blockIndex,
                };
            }

            this.commentPanelPosition = this.placeFloatingPanel(rect, {
                ...size,
                gap: 12,
                preferred: 'right',
            });
        },

        async openAiPopover(action = 'custom', context = {}) {
            if (!this.editor) return;

            await this.editor.isReady;
            this.discardAiDraft({ keepPopover: true, keepResult: false, silent: true });
            const snapshot = this.selectionSnapshot(context);
            const rangeMeta = !snapshot.isMultiBlock && snapshot.blockIndex >= 0
                ? selectedCommentRangeMeta(
                    commentTextRoot(this.blockElementFromIndex(snapshot.blockIndex)),
                    snapshot.range
                )
                : null;
            const data = await this.currentEditorData();

            if (rangeMeta && snapshot.blockIndex >= 0) {
                const root = commentTextRoot(this.blockElementFromIndex(snapshot.blockIndex));
                const { map } = commentTextMap(root);
                const restoredRange = rangeFromCommentMap(map, rangeMeta.start, rangeMeta.end);

                if (restoredRange) {
                    snapshot.range = restoredRange;
                    snapshot.rect = this.visibleRangeRect(restoredRange);
                }
            }
            let index = snapshot.blockIndex >= 0
                ? snapshot.blockIndex
                : this.blockIndexFromContext(data, context);

            index = Math.max(0, Math.min(index, Math.max(0, (data.blocks || []).length - 1)));
            const block = data.blocks?.[index] || null;

            this.aiTarget = {
                source: context.source || 'editor',
                action,
                blockIndex: index,
                blockId: block?.id || null,
                selection: snapshot.text || this.selectedText || '',
                range: snapshot.range,
                isMultiBlock: snapshot.isMultiBlock || false,
                blockStart: snapshot.blockStart ?? index,
                blockEnd: snapshot.blockEnd ?? index,
                blockMarkdown: this.blockMarkdown(block),
                documentMarkdown: editorDataToMarkdown(data),
            };
            this.aiAction = action;
            this.aiPrompt = '';
            this.aiResult = '';
            this.aiError = '';
            this.aiStatus = 'idle';
            this.aiTranslateMenuOpen = false;
            this.aiTranslateQuery = '';
            this.aiTranslateLanguage = null;
            this.commentComposerOpen = false;
            this.aiOpenedAt = Date.now();
            this.aiPopoverOpen = true;
            highlightAiSelection(snapshot.range);
            this.positionAiPopover({ ...context, selectionSnapshot: snapshot, blockIndex: index });

            this.$nextTick(() => {
                this.positionAiPopover({ ...context, selectionSnapshot: snapshot, blockIndex: index });
                this.$refs.aiPrompt?.focus?.();
            });
        },

        closeAiPopover() {
            this.stopInlineAi(false);
            this.discardAiDraft({ keepPopover: true, keepResult: false, silent: true });
            this.aiPopoverOpen = false;
            clearAiSelectionHighlight();
            this.aiPrompt = '';
            this.aiError = '';
            this.aiStatus = 'idle';
            this.aiTarget = null;
            this.aiTranslateMenuOpen = false;
            this.aiTranslateQuery = '';
            this.aiTranslateLanguage = null;
        },

        stopInlineAi(showToast = true) {
            if (!this.aiAbortController) return;

            this.aiAbortController.abort();
            this.aiAbortController = null;
            this.aiStatus = this.aiResult ? 'done' : 'idle';

            if (showToast) {
                toast.success(__('Generation stopped.'));
            }
        },

        aiDraftTarget() {
            const holder = this.$refs.holder;
            const target = this.aiTarget;
            const blockIndex = Math.max(0, Number(target?.blockIndex || 0));
            const blockElement = this.blockElementFromIndex(blockIndex);
            const range = target?.range?.cloneRange?.() || null;
            const selected = !!(target?.selection && range);
            const mode = this.aiAction === 'continue'
                ? 'continue'
                : (selected ? 'replace-selection' : 'replace-block');

            if (!holder || !blockElement || target?.isMultiBlock) {
                return null;
            }

            if (selected) {
                const startElement = getSelectionNode(range.startContainer);
                const endElement = getSelectionNode(range.endContainer);
                const startEditable = startElement?.closest?.('[contenteditable="true"]') || null;
                const endEditable = endElement?.closest?.('[contenteditable="true"]') || null;

                if (
                    !startEditable
                    || startEditable !== endEditable
                    || !holder.contains(startEditable)
                ) {
                    return null;
                }

                return {
                    blockElement,
                    blockIndex,
                    editable: startEditable,
                    mode,
                    range,
                };
            }

            const editable = blockElement.querySelector('[contenteditable="true"]');

            if (!editable || !holder.contains(editable)) {
                return null;
            }

            return {
                blockElement,
                blockIndex,
                editable,
                mode,
                range: null,
            };
        },

        renderAiDraft(markdown = '') {
            const content = editorAiDraftHtml(markdown);

            if (!content) {
                return false;
            }

            if (this.aiDraftActive) {
                this.aiDraft.element.innerHTML = content;
                this.aiDraft.markdown = markdown;
                this.positionAiPopover();
                return true;
            }

            const target = this.aiDraftTarget();

            if (!target) {
                return false;
            }

            const draft = document.createElement('span');
            draft.className = 'avata-editor-ai-draft';
            draft.dataset.editorAiDraft = 'true';
            draft.contentEditable = 'false';
            draft.innerHTML = content;

            const pendingSave = !!this.saveTimer || ['dirty', 'queued', 'retrying', 'offline', 'error'].includes(this.saveState);
            clearTimeout(this.saveTimer);
            this.saveTimer = null;

            const originalHtml = target.editable.innerHTML;

            try {
                if (target.mode === 'continue') {
                    const range = target.range || document.createRange();

                    if (!target.range) {
                        range.selectNodeContents(target.editable);
                        range.collapse(false);
                    } else {
                        range.collapse(false);
                    }

                    const needsSpace = target.editable.textContent
                        && !/\s$/.test(target.editable.textContent);

                    if (needsSpace) {
                        const spacer = document.createTextNode(' ');
                        range.insertNode(spacer);
                        range.setStartAfter(spacer);
                        range.collapse(true);
                    }

                    range.insertNode(draft);
                } else if (target.mode === 'replace-selection' && target.range) {
                    target.range.deleteContents();
                    target.range.insertNode(draft);
                } else {
                    target.editable.innerHTML = '';
                    target.editable.appendChild(draft);
                }
            } catch (error) {
                target.editable.innerHTML = originalHtml;
                console.error(error);
                return false;
            }

            this.aiDraft = {
                element: draft,
                targetElement: target.editable,
                originalHtml,
                blockIndex: target.blockIndex,
                mode: target.mode,
                markdown,
                pendingSave,
            };

            this.refreshCharacterCountFromDom();
            this.positionAiPopover();
            return true;
        },

        discardAiDraft({ keepPopover = false, keepResult = false, silent = false } = {}) {
            const draft = this.aiDraft;

            if (draft?.targetElement?.isConnected) {
                draft.targetElement.innerHTML = draft.originalHtml || '';
            }

            const pendingSave = !!draft?.pendingSave;
            this.aiDraft = null;

            if (!keepResult) {
                this.aiResult = '';
            }

            this.refreshCharacterCountFromDom();
            this.renderCommentBubbles();

            if (!keepPopover) {
                this.aiPopoverOpen = false;
                this.aiPrompt = '';
                this.aiError = '';
                this.aiStatus = 'idle';
            }

            if (pendingSave && !this.aiDraftActive) {
                this.scheduleSave();
            }

        },

        async acceptAiDraft() {
            if (!this.aiDraftActive) {
                await this.applyAiResult('replace');
                return;
            }

            const draft = this.aiDraft;
            unwrapElement(draft.element);
            this.aiDraft = null;
            this.aiPopoverOpen = false;
            clearAiSelectionHighlight();
            this.aiPrompt = '';
            this.aiError = '';
            this.aiStatus = 'idle';
            this.aiTarget = null;
            this.scheduleSave();
            this.refreshCharacterCountFromDom();
            this.renderCommentBubbles();
        },

        async insertAiDraftBelow() {
            const markdown = String(this.aiResult || this.aiDraft?.markdown || '').trim();
            const index = this.aiDraft?.blockIndex ?? this.aiTarget?.blockIndex ?? null;

            if (!markdown) return;

            this.discardAiDraft({ keepPopover: true, keepResult: true, silent: true });
            await this.insertMarkdownAt(index, markdown);
            this.closeAiPopover();
        },

        async retryAiDraft() {
            const action = this.aiAction || this.aiTarget?.action || 'custom';

            this.discardAiDraft({ keepPopover: true, keepResult: false, silent: true });
            await this.generateInlineAi(action);
        },

        runInlineAiAction(action) {
            if (!action || this.aiIsGenerating) {
                return;
            }

            if (action.id === 'translate') {
                this.aiTranslateMenuOpen = !this.aiTranslateMenuOpen;
                this.$nextTick(() => {
                    this.positionAiPopover();
                    this.focusTranslateSearch();
                    window.setTimeout(() => this.focusTranslateSearch(), 80);
                });
                return;
            }

            this.aiTranslateMenuOpen = false;
            this.generateInlineAi(action.id);
        },

        focusTranslateSearch() {
            const input = Array.from(document.querySelectorAll('.avata-editor-ai-language-search input'))
                .find(element => {
                    const menu = element.closest('.avata-editor-ai-language-menu');
                    return menu && window.getComputedStyle(menu).display !== 'none';
                });

            input?.focus?.();
        },

        translateLanguageLabel(language = null) {
            if (!language) {
                return '';
            }

            return language.native && language.native !== language.name
                ? `${language.name} (${language.native})`
                : language.name;
        },

        selectTranslateLanguage(language) {
            if (!language || this.aiIsGenerating) {
                return;
            }

            this.aiTranslateLanguage = language;
            this.aiTranslateMenuOpen = false;
            this.aiTranslateQuery = '';
            this.generateInlineAi('translate');
        },

        inlineAiInstruction(action = 'custom') {
            if (action === 'custom') {
                return this.aiPrompt.trim();
            }

            if (action === 'translate') {
                const language = this.aiTranslateLanguage?.name || '';
                const extra = this.aiPrompt.trim();
                const instruction = language
                    ? `Translate to ${language}.`
                    : '';

                return [instruction, extra].filter(Boolean).join('\n');
            }

            const label = EDITOR_AI_ACTIONS.find(item => item.id === action)?.label || action;
            const extra = this.aiPrompt.trim();
            return extra ? `${label}\n${extra}` : label;
        },

        async generateInlineAi(action = null) {
            if (!this.document?.id || !this.aiTarget || this.aiIsGenerating) return;

            const nextAction = action || this.aiAction || 'custom';
            const instruction = this.inlineAiInstruction(nextAction);

            if (nextAction === 'translate' && !this.aiTranslateLanguage) {
                this.aiTranslateMenuOpen = true;
                this.$nextTick(() => {
                    this.positionAiPopover();
                    this.focusTranslateSearch();
                    window.setTimeout(() => this.focusTranslateSearch(), 80);
                });
                return;
            }

            if (nextAction === 'custom' && !instruction) {
                this.$refs.aiPrompt?.focus?.();
                return;
            }

            this.aiAction = nextAction;
            this.aiTranslateMenuOpen = false;
            this.aiStatus = 'generating';
            this.aiError = '';
            this.aiResult = '';
            this.discardAiDraft({ keepPopover: true, keepResult: false, silent: true });
            this.aiAbortController = new AbortController();
            let rawResult = '';

            try {
                const response = await api.post(`/editor/documents/${this.document.id}/inline-ai`, {
                    action: nextAction,
                    instruction,
                    selection: this.aiTarget.selection || '',
                    block_markdown: this.aiTarget.blockMarkdown || '',
                    document_context: this.aiTarget.documentMarkdown || this.document.content || '',
                    model: this.model,
                }, {
                    signal: this.aiAbortController.signal,
                });

                const stream = response.body
                    .pipeThrough(new TextDecoderStream())
                    .pipeThrough(new EventSourceParserStream());
                const reader = stream.getReader();

                while (true) {
                    const { value, done } = await reader.read();

                    if (done) {
                        break;
                    }

                    const delta = inlineAiStreamDelta(value.event, value.data);
                    if (delta) {
                        rawResult += delta;
                        this.aiResult = normalizeInlineAiOutput(rawResult);
                        this.renderAiDraft(this.aiResult);
                    }

                    if (value.event === 'error') {
                        throw new Error(value.data || __('Generation failed.'));
                    }
                }

                this.aiResult = normalizeInlineAiOutput(rawResult);

                if (!this.aiResult.trim()) {
                    this.aiError = __('AI returned no usable text. Try selecting text or using a custom instruction.');
                    this.aiStatus = 'error';
                    return;
                }

                this.aiStatus = 'done';
                this.renderAiDraft(this.aiResult);
            } catch (error) {
                if (error?.name === 'AbortError') {
                    return;
                }

                console.error(error);
                this.aiError = error?.message || __('Generation failed.');
                this.aiStatus = 'error';
            } finally {
                this.aiAbortController = null;
            }
        },

        async insertMarkdownAt(index = null, markdown = '') {
            if (!this.editor || !markdown.trim()) return;

            await this.editor.isReady;
            const data = markdownToEditorData(markdown);
            const blocks = Array.isArray(data.blocks) ? data.blocks : [];
            const baseIndex = Number.isFinite(Number(index))
                ? Number(index)
                : this.editor.blocks.getCurrentBlockIndex();
            const safeIndex = Math.max(-1, Math.min(baseIndex, this.editor.blocks.getBlocksCount() - 1));

            blocks.forEach((block, offset) => {
                this.editor.blocks.insert(block.type, block.data || {}, {}, safeIndex + 1 + offset, true);
            });

            this.scheduleSave();
            this.refreshCharacterCountFromDom();
            this.renderCommentBubbles();
        },

        async replaceBlockWithMarkdown(index = 0, markdown = '') {
            if (!this.editor || !markdown.trim()) return;

            await this.editor.isReady;
            const data = markdownToEditorData(markdown);
            const blocks = Array.isArray(data.blocks) ? data.blocks : [];
            const count = this.editor.blocks.getBlocksCount();
            const safeIndex = Math.max(0, Math.min(Number(index) || 0, Math.max(0, count - 1)));

            if (count > 0) {
                this.editor.blocks.delete(safeIndex);
            }

            if (blocks.length === 0) {
                this.editor.blocks.insert('paragraph', { text: '' }, {}, safeIndex, true);
            } else {
                blocks.forEach((block, offset) => {
                    this.editor.blocks.insert(block.type, block.data || {}, {}, safeIndex + offset, offset === 0);
                });
            }

            this.scheduleSave();
            this.refreshCharacterCountFromDom();
            this.renderCommentBubbles();
        },

        async applyAiResult(mode = null) {
            const markdown = String(this.aiResult || '').trim();
            if (!markdown || !this.aiTarget) return;

            const action = this.aiAction || this.aiTarget.action || 'custom';
            const applyMode = mode || (action === 'continue' ? 'insert' : 'replace');

            if (this.aiDraftActive && applyMode === 'replace') {
                await this.acceptAiDraft();
                return;
            }

            if (this.aiDraftActive && applyMode === 'insert') {
                await this.insertAiDraftBelow();
                return;
            }

            if (applyMode === 'insert') {
                await this.insertMarkdownAt(this.aiTarget.blockIndex, markdown);
                toast.success(__('Inserted into document.'));
                this.closeAiPopover();
                return;
            }

            if (this.aiTarget.selection) {
                await this.replaceSelection(markdown, this.aiTarget);
            } else {
                await this.replaceBlockWithMarkdown(this.aiTarget.blockIndex, markdown);
                toast.success(__('Block replaced.'));
            }

            this.closeAiPopover();
        },

        async copyAiResult() {
            const result = String(this.aiResult || '');
            if (!result.trim()) return;

            await navigator.clipboard.writeText(result);
            toast.success(__('Copied to clipboard.'));
        },

        askAiInChat() {
            if (!this.aiTarget) return;

            const actionLabel = EDITOR_AI_ACTIONS.find(item => item.id === this.aiAction)?.label || __('Ask AI');
            const parts = [
                `${actionLabel}: ${this.inlineAiInstruction(this.aiAction || 'custom') || __('Review this document excerpt.')}`,
                this.aiTarget.selection ? `Selection:\n${this.aiTarget.selection}` : null,
                !this.aiTarget.selection && this.aiTarget.blockMarkdown ? `Block:\n${this.aiTarget.blockMarkdown}` : null,
                this.aiResult ? `Preview:\n${this.aiResult}` : null,
            ].filter(Boolean);

            window.dispatchEvent(new CustomEvent('editor-ask-chat', {
                detail: {
                    prompt: parts.join('\n\n'),
                    quote: this.aiTarget.selection || this.aiTarget.blockMarkdown || '',
                },
            }));

            this.closeAiPopover();
        },

        scheduleSave() {
            if (this.conflict) {
                this.saveState = 'conflict';
                return;
            }

            if (this.aiDraftActive) {
                this.saveState = 'dirty';
                return;
            }

            clearTimeout(this.saveTimer);
            this.saveState = 'dirty';
            this.saveTimer = setTimeout(() => this.save(), AUTOSAVE_DELAY);
        },

        async save() {
            if (!this.editor || !this.document?.id) return;

            if (this.aiDraftActive) {
                this.saveState = 'dirty';
                return;
            }

            if (this.conflict) {
                this.saveState = 'conflict';
                return;
            }

            if (this.isSaving) {
                this.saveAgain = true;
                return;
            }

            this.isSaving = true;
            this.saveState = 'saving';

            try {
                const payload = await this.buildSavePayload();

                if (!navigator.onLine) {
                    this.queueSave(payload, 0);
                    this.saveState = 'offline';
                    return;
                }

                const response = await api.patch(`/editor/documents/${this.document.id}`, payload);
                await this.applySaveResponse(response.data);
            } catch (error) {
                await this.handleSaveError(error);
            } finally {
                this.isSaving = false;

                if (this.saveAgain) {
                    this.saveAgain = false;
                    this.scheduleSave();
                }
            }
        },

        async buildSavePayload() {
            if (this.aiDraftActive) {
                throw new Error('Cannot save while an AI draft is pending.');
            }

            clearCommentDomMarkers(this.$refs.holder);
            const editorValue = await this.editor.save();
            const compacted = sanitizeEditorData(compactListBlocks(editorValue));
            const markdown = editorDataToMarkdown(compacted);
            this.updateCharacterCount(markdown);

            return {
                title: this.document.title || null,
                content: markdown,
                editor_value: compacted,
                base_editor_value: this.lastSavedEditorValue || this.document.editor?.value || blankEditorData(),
                editor_version: this.document.editor?.version || 0,
                tab_id: this.tabId,
            };
        },

        async applySaveResponse(document) {
            if (!document) {
                return;
            }

            const wasMerged = document.collaboration?.status === 'merged';

            if (wasMerged) {
                await this.applyRemoteDocument(document);
                toast.success(document.collaboration.message || __('Remote changes were merged with your edits.'));
            } else {
                this.document = document;
                this.lastSavedContent = document.content || '';
                this.lastSavedEditorValue = sanitizeEditorData(document.editor?.value || blankEditorData());
                this.updateCharacterCount(this.lastSavedContent);
                this.saveState = 'saved';
                this.renderCommentBubbles();
            }

            this.clearQueuedSave();
            this.retryAttempt = 0;
            this.broadcastDocumentSaved(document);
        },

        async handleSaveError(error) {
            if (error?.response?.status === 409) {
                const remoteDocument = error.response.data?.document || null;
                const conflicts = error.response.data?.conflicts || [];

                if (await this.tryRebaseAndSave(remoteDocument, conflicts)) {
                    return;
                }

                this.handleConflict(remoteDocument, conflicts);
                return;
            }

            if (isRetriableSaveError(error)) {
                const payload = await this.buildSavePayload();
                this.queueSave(payload, this.retryAttempt + 1);
                this.saveState = navigator.onLine ? 'queued' : 'offline';
                this.scheduleQueuedRetry();
                return;
            }

            console.error(error);
            this.saveState = 'error';
        },

        async tryRebaseAndSave(remoteDocument, conflicts = []) {
            if (!remoteDocument || (Array.isArray(conflicts) && conflicts.length > 0)) {
                return false;
            }

            const localTitle = this.document?.title || null;
            this.document = {
                ...remoteDocument,
                title: localTitle ?? remoteDocument.title,
            };
            this.lastSavedContent = remoteDocument.content || '';
            this.lastSavedEditorValue = sanitizeEditorData(remoteDocument.editor?.value || blankEditorData());

            try {
                const payload = await this.buildSavePayload();
                const response = await api.patch(`/editor/documents/${this.document.id}`, payload);
                await this.applySaveResponse(response.data);
                return true;
            } catch (retryError) {
                if (retryError?.response?.status === 409) {
                    this.handleConflict(
                        retryError.response.data?.document || remoteDocument,
                        retryError.response.data?.conflicts || []
                    );
                    return true;
                }

                throw retryError;
            }
        },

        queueSave(payload, attempt = 0) {
            if (!this.queueKey) return;

            const queued = {
                payload,
                attempt,
                queued_at: new Date().toISOString(),
                source_tab_id: this.tabId,
            };

            this.retryAttempt = attempt;
            localStorage.setItem(this.queueKey, JSON.stringify(queued));
        },

        readQueuedSave() {
            if (!this.queueKey) return null;

            try {
                return JSON.parse(localStorage.getItem(this.queueKey) || 'null');
            } catch (error) {
                localStorage.removeItem(this.queueKey);
                return null;
            }
        },

        isQueuedSaveStale(queued) {
            const queuedVersion = Number(queued?.payload?.editor_version);
            const currentVersion = Number(this.document?.editor?.version || 0);

            return Number.isFinite(queuedVersion)
                && Number.isFinite(currentVersion)
                && currentVersion > queuedVersion;
        },

        clearQueuedSave() {
            if (!this.queueKey) return;

            localStorage.removeItem(this.queueKey);
            clearTimeout(this.retryTimer);
            this.retryTimer = null;
        },

        scheduleQueuedRetry() {
            clearTimeout(this.retryTimer);

            if (!navigator.onLine || this.conflict) {
                return;
            }

            this.retryTimer = setTimeout(() => this.flushQueuedSave(), saveRetryDelay(this.retryAttempt));
        },

        async flushQueuedSave() {
            const queued = this.readQueuedSave();

            if (!queued || !this.document?.id || this.isSaving) {
                return;
            }

            if (this.isQueuedSaveStale(queued) && !queued.payload?.base_editor_value) {
                this.retryAttempt = 0;
                this.clearQueuedSave();
                this.saveState = 'saved';
                return;
            }

            if (!navigator.onLine) {
                this.saveState = 'offline';
                return;
            }

            this.isSaving = true;
            this.saveState = queued.attempt > 0 ? 'retrying' : 'queued';

            try {
                const response = await api.patch(`/editor/documents/${this.document.id}`, queued.payload);
                await this.applySaveResponse(response.data);
            } catch (error) {
                if (error?.response?.status === 409) {
                    const remoteDocument = error.response.data?.document || null;
                    const conflicts = error.response.data?.conflicts || [];

                    if (await this.tryRebaseAndSave(remoteDocument, conflicts)) {
                        return;
                    }

                    this.handleConflict(remoteDocument, conflicts);
                    return;
                }

                if (isRetriableSaveError(error)) {
                    this.queueSave(queued.payload, Number(queued.attempt || 0) + 1);
                    this.saveState = navigator.onLine ? 'queued' : 'offline';
                    this.scheduleQueuedRetry();
                    return;
                }

                console.error(error);
                this.saveState = 'error';
            } finally {
                this.isSaving = false;
            }
        },

        handleOnline() {
            this.isOnline = true;
            this.flushQueuedSave();
        },

        handleOffline() {
            this.isOnline = false;

            if (this.saveState !== 'saved') {
                this.saveState = 'offline';
            }
        },

        broadcastDocumentSaved(document) {
            if (!document?.id) return;

            const message = {
                type: 'saved',
                tabId: this.tabId,
                document,
                version: Number(document.editor?.version || 0),
                updatedAt: document.editor?.updated_at || null,
            };

            this.lastBroadcastVersion = message.version;
            localStorage.setItem(editorStorageKey(document.id, 'last-save'), JSON.stringify(message));
            this.documentChannel?.postMessage(message);
        },

        handleStorageEvent(event) {
            if (!this.document?.id) return;

            if (event.key === editorStorageKey(this.document.id, 'last-save') && event.newValue) {
                try {
                    this.handleDocumentBroadcast(JSON.parse(event.newValue));
                } catch (error) {
                    // Ignore malformed storage events.
                }
            }
        },

        handleDocumentBroadcast(message) {
            if (!message || message.type !== 'saved' || message.tabId === this.tabId) {
                return;
            }

            const remoteVersion = Number(message.version || 0);
            const currentVersion = Number(this.document?.editor?.version || 0);

            if (remoteVersion <= currentVersion || remoteVersion <= this.lastBroadcastVersion) {
                return;
            }

            if (['dirty', 'saving', 'queued', 'retrying', 'offline', 'error'].includes(this.saveState)) {
                this.handleConflict(message.document);
                return;
            }

            this.applyRemoteDocument(message.document);
        },

        async applyRemoteDocument(document) {
            if (!document) return;

            this.document = document;
            this.lastSavedContent = document.content || '';
            this.lastSavedEditorValue = sanitizeEditorData(document.editor?.value || blankEditorData());
            this.updateCharacterCount(this.lastSavedContent);
            this.lastBroadcastVersion = Number(document.editor?.version || 0);

            if (this.editor && document.editor?.value) {
                await this.editor.isReady;
                this.isApplyingRemote = true;

                try {
                    const value = sanitizeEditorData(document.editor.value);
                    await this.editor.render(value);
                    this.editorHistory.reset(value);
                } finally {
                    this.isApplyingRemote = false;
                }
            }

            this.saveState = 'saved';
            this.renderCommentBubbles();
        },

        handleConflict(remoteDocument, conflicts = []) {
            this.conflict = {
                document: remoteDocument,
                version: remoteDocument?.editor?.version || null,
                updated_at: remoteDocument?.editor?.updated_at || null,
                conflicts,
            };
            this.saveState = 'conflict';
            this.clearQueuedSave();
        },

        async reloadRemoteVersion() {
            if (!this.conflict?.document) return;

            const remoteDocument = this.conflict.document;
            this.conflict = null;
            await this.applyRemoteDocument(remoteDocument);
            toast.success(__('Latest version loaded.'));
        },

        keepLocalVersion() {
            if (!this.conflict?.document) return;

            const remoteVersion = this.conflict.document.editor?.version || this.document.editor?.version || 0;
            this.document.editor = {
                ...(this.document.editor || {}),
                version: remoteVersion,
            };
            this.conflict = null;
            this.saveAgain = false;
            this.scheduleSave();
        },

        async loadConversation() {
            if (!this.document?.id) return;

            this.conversationLoadFailed = false;

            try {
                const response = await api.post(
                    `/editor/documents/${this.document.id}/conversation`,
                    {},
                    { errorHandler: false }
                );
                this.conversation = response.data;
                this.contextEnabled = this.conversation?.meta?.editor_document_context_enabled !== false;
            } catch (error) {
                this.conversationLoadFailed = true;
                console.error(error);
            }
        },

        async loadReview() {
            if (!this.document?.id) return;

            try {
                const response = await api.get(`/editor/documents/${this.document.id}/review`);
                this.reviewState = {
                    comments: [],
                    suggestions: [],
                    ...(response.data.state || {}),
                };
                this.reviewVersion = response.data.version || 0;
                this.reviewLoaded = true;
                this.queueCommentBubbleRender();
            } catch (error) {
                console.error(error);
            }
        },

        queueCommentBubbleRender() {
            const render = () => this.renderCommentBubbles();

            render();

            window.requestAnimationFrame?.(() => render());
            window.setTimeout(() => render(), 250);
            window.setTimeout(() => render(), 1000);
            window.setTimeout(() => render(), 3000);

            if (document.readyState !== 'complete') {
                window.addEventListener('load', () => {
                    render();
                    window.setTimeout(() => render(), 250);
                }, { once: true });
            }
        },

        async saveReviewState() {
            if (!this.document?.id) return;

            try {
                const response = await api.patch(`/editor/documents/${this.document.id}/review`, {
                    state: this.reviewState,
                    version: this.reviewVersion || 0,
                });

                this.reviewState = {
                    comments: [],
                    suggestions: [],
                    ...(response.data.state || {}),
                };
                this.reviewVersion = response.data.version || 0;
                this.queueCommentBubbleRender();
                return true;
            } catch (error) {
                if (error?.response?.status === 409) {
                    this.reviewState = {
                        comments: [],
                        suggestions: [],
                        ...(error.response.data.state || {}),
                    };
                    this.reviewVersion = error.response.data.version || 0;
                    this.queueCommentBubbleRender();
                    toast.error(__('Comments were reloaded from another tab.'));
                    return false;
                }

                throw error;
            }
        },

        applyReviewResponse(data = {}) {
            this.reviewState = {
                comments: [],
                suggestions: Array.isArray(this.reviewState?.suggestions) ? this.reviewState.suggestions : [],
                ...(data.state || {}),
            };
            this.reviewVersion = data.version || this.reviewVersion || 0;
            this.reviewLoaded = true;
            this.queueCommentBubbleRender();
        },

        async toggleContext() {
            if (!this.document?.id || !this.conversation?.id) return;

            this.contextEnabled = !this.contextEnabled;
            try {
                const response = await api.patch(
                    `/editor/documents/${this.document.id}/conversation/${this.conversation.id}/context`,
                    { enabled: this.contextEnabled }
                );
                this.conversation = response.data;
            } catch (error) {
                this.contextEnabled = !this.contextEnabled;
            }
        },

        async toggleRevisions() {
            this.revisionsOpen = !this.revisionsOpen;

            if (this.revisionsOpen) {
                await this.loadRevisions();
            }
        },

        async loadRevisions() {
            if (!this.document?.id || this.revisionsLoading) return;

            this.revisionsLoading = true;
            try {
                const response = await api.get(`/editor/documents/${this.document.id}/revisions`);
                this.revisions = Array.isArray(response.data?.data) ? response.data.data : [];
            } catch (error) {
                console.error(error);
                toast.error(__('Could not load history.'));
            } finally {
                this.revisionsLoading = false;
            }
        },

        async restoreRevision(revision) {
            if (!revision?.id || !confirm(__('Restore this document version?'))) return;

            try {
                const response = await api.post(`/editor/documents/${this.document.id}/revisions/${revision.id}/restore`);
                this.revisionsOpen = false;
                await this.applyRemoteDocument(response.data);
                toast.success(__('Version restored.'));
            } catch (error) {
                console.error(error);
                toast.error(__('Could not restore version.'));
            }
        },

        captureSelection() {
            if (!this.$refs.holder) return;

            const snapshot = this.selectionSnapshot();

            if (!snapshot.range || !snapshot.text.trim()) {
                this.selectedText = '';
                this.cancelMultiBlockInlineToolbar();
                return;
            }

            this.selectedText = snapshot.text;

            if (snapshot.isMultiBlock) {
                this.queueMultiBlockInlineToolbar(snapshot);
            } else {
                this.cancelMultiBlockInlineToolbar();
            }
        },

        async openCommentComposer(context = {}) {
            if (!this.editor) return;

            const requestId = this.commentOpenRequestId + 1;
            this.commentOpenRequestId = requestId;

            await this.editor.isReady;
            const saved = await this.editor.save();

            if (requestId !== this.commentOpenRequestId) {
                return;
            }

            const selection = window.getSelection();
            const snapshot = this.selectionSnapshot(context);
            const blockRange = snapshot.blockStart >= 0
                ? { start: snapshot.blockStart, end: snapshot.blockEnd }
                : selectionBlockRange(this.$refs.holder);
            let index = blockRange?.start ?? this.editor.blocks.getCurrentBlockIndex();

            if (index < 0) {
                index = 0;
            }

            const block = saved.blocks?.[index] || null;
            const blockElement = this.$refs.holder.querySelectorAll('.ce-block')?.[index] || null;
            const selectionRange = snapshot.range
                || (selection && selection.rangeCount > 0 && !selection.isCollapsed
                    ? selection.getRangeAt(0)
                    : null);
            const isMultiBlock = snapshot.isMultiBlock || (blockRange && blockRange.end > blockRange.start);
            const excerpt = snapshot.text
                || this.selectedText
                || htmlToMarkdown(block?.data?.text || block?.data?.code || block?.data?.caption || '')
                || __('Block');

            this.commentTarget = {
                block_id: block?.id || `block-${index}`,
                block_index: index,
                excerpt: excerpt.slice(0, 240),
                range: selectionRange && !isMultiBlock
                    ? selectedCommentRangeMeta(commentTextRoot(blockElement), selectionRange)
                    : null,
            };
            this.commentDraft = '';
            this.activeCommentId = null;
            const anchor = {
                event: context.event,
                rect: context.rect || snapshot.rect,
                range: selectionRange || context.range || null,
                blockIndex: index,
            };
            this.commentPanelAnchor = {
                blockIndex: index,
            };
            this.commentComposerOpen = true;
            this.commentOpenedAt = Date.now();
            this.positionCommentPanel(anchor);
            this.$nextTick(() => {
                this.resizeVisibleCommentTextareas();
                this.positionCommentPanel(anchor);
            });
        },

        closeCommentComposer() {
            this.commentOpenRequestId += 1;
            this.commentComposerOpen = false;
            this.commentDraft = '';
            this.commentTarget = null;
            this.commentPanelAnchor = null;
        },

        closeActiveComment() {
            this.activeCommentId = null;
            this.commentPanelAnchor = null;
        },

        closeCommentPanels() {
            this.closeCommentComposer();
            this.closeActiveComment();
        },

        openActiveComment(commentId, anchor = {}) {
            const comment = this.comments.find(item => item.id === commentId) || null;

            if (!comment) {
                return;
            }

            this.activeCommentId = commentId;
            this.commentComposerOpen = false;
            this.commentOpenedAt = Date.now();
            this.commentPanelAnchor = {
                commentId,
                blockIndex: comment?.block_index,
            };
            this.positionCommentPanel({
                ...anchor,
                commentId,
                blockIndex: comment?.block_index,
            });
            this.$nextTick(() => {
                this.resizeVisibleCommentTextareas();
                this.positionCommentPanel({
                    ...anchor,
                    commentId,
                    blockIndex: comment?.block_index,
                });
            });
        },

        resizeCommentTextarea(event) {
            const textarea = event?.target;

            if (!textarea || textarea.tagName !== 'TEXTAREA') {
                return;
            }

            window.requestAnimationFrame(() => {
                textarea.style.height = 'auto';
                textarea.style.height = `${textarea.scrollHeight}px`;

                if (this.commentComposerOpen || this.activeComment) {
                    this.positionCommentPanel();
                }
            });
        },

        resizeVisibleCommentTextareas() {
            this.$nextTick(() => {
                this.$el?.querySelectorAll?.('.avata-editor-comment-input').forEach((textarea) => {
                    this.resizeCommentTextarea({ target: textarea });
                });
            });
        },

        submitCommentOnEnter(event, type = 'comment', comment = null) {
            const isEnter = event.key === 'Enter'
                || event.key === 'NumpadEnter'
                || event.code === 'Enter'
                || event.code === 'NumpadEnter';

            if (isEnter && event.shiftKey) {
                this.resizeCommentTextarea(event);
                return;
            }

            if (
                !isEnter
                || event.altKey
                || event.ctrlKey
                || event.metaKey
                || event.isComposing
            ) {
                return;
            }

            event.preventDefault();
            event.stopPropagation();

            this.$nextTick(() => {
                if (type === 'reply') {
                    this.addCommentReply(comment);
                    return;
                }

                this.addComment();
            });
        },

        async addComment() {
            if (!this.commentDraft.trim() || !this.commentTarget) return;

            const target = { ...this.commentTarget };
            const text = this.commentDraft.trim();
            this.closeCommentComposer();

            try {
                const response = await api.post(`/editor/documents/${this.document.id}/review/comments`, {
                    target,
                    text,
                });
                this.applyReviewResponse(response.data);
                const comment = response.data.comment;
                this.activeCommentId = comment?.id || null;
                this.commentPanelAnchor = {
                    commentId: comment?.id || null,
                    blockIndex: comment?.block_index ?? target.block_index,
                };
                toast.success(__('Comment added.'));
                this.$nextTick(() => this.positionCommentPanel({
                    commentId: comment?.id || null,
                    blockIndex: comment?.block_index ?? target.block_index,
                }));
            } catch (error) {
                console.error(error);
                toast.error(__('Could not add comment.'));
            }
        },

        async addCommentReply(comment) {
            const text = String(this.replyDrafts[comment.id] || '').trim();
            if (!text) return;

            this.replyDrafts[comment.id] = '';
            this.resizeVisibleCommentTextareas();
            try {
                const response = await api.post(
                    `/editor/documents/${this.document.id}/review/comments/${encodeURIComponent(comment.id)}/replies`,
                    { text }
                );
                this.applyReviewResponse(response.data);
                this.activeCommentId = comment.id;
            } catch (error) {
                this.replyDrafts[comment.id] = text;
                console.error(error);
                toast.error(__('Could not add reply.'));
            }
        },

        async resolveComment(comment) {
            if (!comment) return;

            try {
                const response = await api.patch(
                    `/editor/documents/${this.document.id}/review/comments/${encodeURIComponent(comment.id)}`,
                    { resolved: true }
                );
                this.applyReviewResponse(response.data);
                this.activeCommentId = null;
                this.commentPanelAnchor = null;
            } catch (error) {
                console.error(error);
                toast.error(__('Could not resolve comment.'));
            }
        },

        async renderCommentBubbles() {
            if (!this.editor || !this.$refs.holder || !this.reviewLoaded) return;
            if (this.aiDraftActive) return;

            await this.editor.isReady;
            this.isDecoratingComments = true;

            try {
                clearCommentDomMarkers(this.$refs.holder);
                const saved = await this.editor.save();
                const blocks = Array.from(this.$refs.holder.querySelectorAll('.ce-block'));
                this.$refs.holder.querySelectorAll('.avata-editor-comment-bubble').forEach(button => button.remove());
                const commentRanges = [];
                const renderedCommentIds = new Set();
                blocks.forEach(block => {
                    block.classList.remove('avata-editor-commented-block', 'avata-editor-commented-block-active');
                });

                blocks.forEach((blockElement, index) => {
                    const blockId = saved.blocks?.[index]?.id || `block-${index}`;
                    const matchedComments = this.unresolvedComments
                        .filter(comment => !renderedCommentIds.has(comment.id))
                        .map(comment => {
                            const range = findCommentRange(blockElement, comment);

                            return commentMatchesBlock(comment, blockId, index, range)
                                ? { comment, range }
                                : null;
                        })
                        .filter(Boolean);
                    const comments = matchedComments.map(({ comment }) => comment);

                    if (comments.length === 0) {
                        return;
                    }

                    const isActive = comments.some(comment => comment.id === this.activeCommentId);
                    const blockRanges = matchedComments.map(({ comment, range }) => {
                        renderedCommentIds.add(comment.id);

                        if (range) {
                            commentRanges.push({
                                range,
                                comment,
                                isActive: comment.id === this.activeCommentId,
                            });
                        }

                        return range;
                    }).filter(Boolean);

                    const button = document.createElement('button');
                    button.type = 'button';
                    button.className = `avata-editor-comment-bubble${isActive ? ' is-active' : ''}`;
                    button.style.top = `${commentButtonTop(blockElement, blockRanges)}px`;
                    button.dataset.commentId = comments[0].id;
                    button.setAttribute('aria-label', `${comments.length} comment${comments.length > 1 ? 's' : ''}`);
                    button.innerHTML = `<span class="ti ti-message-plus" aria-hidden="true"></span><span class="avata-editor-comment-count">${comments.length}</span>`;
                    button.addEventListener('click', (event) => {
                        event.preventDefault();
                        event.stopPropagation();
                        event.stopImmediatePropagation();
                        this.openActiveComment(comments[0].id, {
                            rect: button.getBoundingClientRect(),
                            event,
                            blockIndex: index,
                        });
                    });
                    blockElement.appendChild(button);
                });

                applyCommentHighlights(commentRanges);
                this.decoratingCommentsUntil = Date.now() + 2000;
                await this.renderCollaborationBubbles();
            } finally {
                this.isDecoratingComments = false;
            }
        },

        async renderCollaborationBubbles() {
            if (!this.editor || !this.$refs.holder || this.aiDraftActive) return;

            await this.editor.isReady;

            const blocks = Array.from(this.$refs.holder.querySelectorAll('.ce-block'));
            this.$refs.holder.querySelectorAll('.avata-editor-presence-badge').forEach(badge => badge.remove());

            if (this.remoteEditingSessions.length === 0 || blocks.length === 0) {
                return;
            }

            let data = null;
            try {
                data = sanitizeEditorData(compactListBlocks(await this.editor.save()));
            } catch (error) {
                return;
            }

            const sessionsByBlock = this.remoteEditingSessions.reduce((map, session) => {
                const id = session.focused_block_id;
                map[id] = map[id] || [];
                map[id].push(session);
                return map;
            }, {});

            blocks.forEach((blockElement, index) => {
                const blockId = data.blocks?.[index]?.id || `block-${index}`;
                const sessions = sessionsByBlock[blockId] || [];

                if (sessions.length === 0) {
                    return;
                }

                const primary = sessions[0];
                const badge = document.createElement('div');
                badge.className = 'avata-editor-presence-badge';
                badge.title = sessions.length === 1
                    ? `${this.collaboratorName(primary)} ${__('is editing this block')}`
                    : `${sessions.length} ${__('collaborators are editing this block')}`;
                badge.innerHTML = `
                    <span class="avata-editor-presence-dot">${this.collaboratorInitials(primary)}</span>
                    <span class="avata-editor-presence-label">${this.escapeHtml(this.collaboratorName(primary))}</span>
                `;
                blockElement.appendChild(badge);
            });
        },

        escapeHtml(value = '') {
            const node = document.createElement('div');
            node.textContent = String(value || '');
            return node.innerHTML;
        },

        async insertMarkdown(markdown) {
            if (!this.editor || !markdown.trim()) return;

            await this.editor.isReady;
            const data = markdownToEditorData(markdown);
            const blocks = Array.isArray(data.blocks) ? data.blocks : [];
            let index = selectionBlockRange(this.$refs.holder)?.end ?? this.editor.blocks.getCurrentBlockIndex();
            if (index < 0) {
                index = this.editor.blocks.getBlocksCount() - 1;
            }

            blocks.forEach((block, offset) => {
                this.editor.blocks.insert(block.type, block.data || {}, {}, index + 1 + offset, true);
            });

            this.scheduleSave();
            this.refreshCharacterCountFromDom();
            this.renderCommentBubbles();
            toast.success(__('Inserted into document.'));
        },

        async replaceSelection(markdown, target = null) {
            if (!this.editor || !markdown.trim()) return;

            await this.editor.isReady;
            const selection = window.getSelection();
            const targetRange = target?.range?.cloneRange?.() || null;
            const range = targetRange
                || (selection && selection.rangeCount > 0 && !selection.isCollapsed
                    ? selection.getRangeAt(0)
                    : null);
            const blockRange = target && target.blockStart >= 0
                ? {
                    start: Number(target.blockStart),
                    end: Number(target.blockEnd ?? target.blockStart),
                }
                : selectionBlockRange(this.$refs.holder, selection);
            const selectedBlocks = markdownToEditorData(markdown).blocks || [];

            if (range && !range.collapsed) {
                const node = getSelectionNode(range.commonAncestorContainer);

                if (this.$refs.holder.contains(node) && blockRange && blockRange.start === blockRange.end && selectedBlocks.length === 1) {
                    range.deleteContents();
                    range.insertNode(range.createContextualFragment(selectedInlineHtml(markdown)));
                    selection.removeAllRanges();
                    this.scheduleSave();
                    this.refreshCharacterCountFromDom();
                    this.renderCommentBubbles();
                    toast.success(__('Selection replaced.'));
                    return;
                }
            }

            if (blockRange && (target?.isMultiBlock || (selection && !selection.isCollapsed))) {
                for (let index = blockRange.end; index >= blockRange.start; index -= 1) {
                    this.editor.blocks.delete(index);
                }

                selectedBlocks.forEach((block, offset) => {
                    this.editor.blocks.insert(block.type, block.data || {}, {}, blockRange.start + offset, true);
                });

                selection?.removeAllRanges();
                this.scheduleSave();
                this.refreshCharacterCountFromDom();
                this.renderCommentBubbles();
                toast.success(__('Selection replaced.'));
                return;
            }

            const index = Number.isFinite(Number(target?.blockIndex))
                ? Number(target.blockIndex)
                : this.editor.blocks.getCurrentBlockIndex();
            if (index >= 0) {
                this.editor.blocks.delete(index);
            }

            const data = markdownToEditorData(markdown);
            (data.blocks || []).forEach((block, offset) => {
                this.editor.blocks.insert(block.type, block.data || {}, {}, Math.max(index, 0) + offset, true);
            });

            this.scheduleSave();
            this.refreshCharacterCountFromDom();
            this.renderCommentBubbles();
            toast.success(__('Selection replaced.'));
        },

        async copySelection(context = {}) {
            const snapshot = this.selectionSnapshot(context);
            const text = snapshot.text || this.selectedText || '';

            if (!text.trim()) {
                return;
            }

            await navigator.clipboard.writeText(text);
            toast.success(__('Copied to clipboard.'));
        },

        async copyMarkdown() {
            if (this.editor) {
                const data = await this.editor.save();
                this.document.content = editorDataToMarkdown(compactListBlocks(data));
                this.updateCharacterCount(this.document.content);
            }

            await navigator.clipboard.writeText(this.document.content || '');
            toast.success(__('Document copied to clipboard!'));
        },

        async downloadMarkdown() {
            if (this.editor) {
                const data = await this.editor.save();
                this.document.content = editorDataToMarkdown(compactListBlocks(data));
                this.updateCharacterCount(this.document.content);
            }

            const blob = new Blob([this.document.content || ''], { type: 'text/markdown;charset=utf-8' });
            const url = URL.createObjectURL(blob);
            const anchor = document.createElement('a');
            const name = String(this.document.title || 'document')
                .trim()
                .replace(/[^\p{L}\p{N}._-]+/gu, '-')
                .replace(/-+/g, '-')
                .replace(/^[-._]+|[-._]+$/g, '') || 'document';

            anchor.href = url;
            anchor.download = `${name}.md`;
            document.body.appendChild(anchor);
            anchor.click();
            anchor.remove();
            setTimeout(() => URL.revokeObjectURL(url), 250);
        },
    }));
}
