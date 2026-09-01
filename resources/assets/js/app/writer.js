'use strict';

import Alpine from 'alpinejs';
import api from './api';
import { markdownToHtml } from './markdown';
import { toast } from '../base/toast';
import { copyTextToClipboard } from '../base/helpers';
import { __ } from '../base/translate';
import { EventSourceParserStream } from 'eventsource-parser/stream'
import populate from './populate';

function normalizeOutputTemplate(template = {}) {
    return {
        ...template,
        format: String(template?.format || '').toLowerCase(),
        is_default: Boolean(template?.is_default),
        title: String(template?.title || template?.file?.name || ''),
    };
}

function normalizeOutputTemplates(templates = []) {
    return Array.isArray(templates)
        ? templates.map((template) => normalizeOutputTemplate(template))
        : [];
}

function normalizeTableColumns(field) {
    return Array.isArray(field?.columns)
        ? field.columns.filter((column) => String(column?.name || '').trim() !== '')
        : [];
}

function emptyTableRow(field) {
    const row = {};

    normalizeTableColumns(field).forEach((column) => {
        row[column.name] = '';
    });

    return row;
}

function parsePotentialJsonRows(value) {
    if (typeof value !== 'string') {
        return value;
    }

    const trimmed = value.trim();
    if (!trimmed.startsWith('[')) {
        return value;
    }

    try {
        const decoded = JSON.parse(trimmed);
        return Array.isArray(decoded) ? decoded : value;
    } catch (error) {
        return value;
    }
}

function normalizeTableRows(field, value) {
    const rows = parsePotentialJsonRows(value);
    const columns = normalizeTableColumns(field);
    const normalized = Array.isArray(rows)
        ? rows
            .filter((row) => row && typeof row === 'object' && !Array.isArray(row))
            .map((row) => {
                const normalizedRow = emptyTableRow(field);

                columns.forEach((column) => {
                    normalizedRow[column.name] = String(row?.[column.name] ?? '').trim();
                });

                return normalizedRow;
            })
            .filter((row) => Object.values(row).some((cell) => String(cell).trim() !== ''))
        : [];

    return normalized.length > 0 ? normalized : [emptyTableRow(field)];
}

function normalizeTableRowsForPayload(field, value) {
    if (!Array.isArray(value)) {
        return [];
    }

    const columns = normalizeTableColumns(field);

    return value
        .filter((row) => row && typeof row === 'object' && !Array.isArray(row))
        .map((row) => {
            const normalizedRow = {};

            columns.forEach((column) => {
                normalizedRow[column.name] = String(row?.[column.name] ?? '').trim();
            });

            return normalizedRow;
        })
        .filter((row) => Object.values(row).some((cell) => String(cell).trim() !== ''));
}

function parseDownloadFilename(response) {
    const disposition = response.headers.get('Content-Disposition') || '';
    const utf8Match = disposition.match(/filename\*=UTF-8''([^;]+)/i);
    if (utf8Match?.[1]) {
        try {
            return decodeURIComponent(utf8Match[1]);
        } catch (error) {
            return utf8Match[1];
        }
    }

    const asciiMatch = disposition.match(/filename="([^"]+)"/i);
    if (asciiMatch?.[1]) {
        return asciiMatch[1];
    }

    return null;
}

function sanitizeFilename(value, fallback = 'export') {
    const normalized = String(value || '')
        .trim()
        .replace(/[^\p{L}\p{N}._-]+/gu, '-')
        .replace(/-+/g, '-')
        .replace(/^[-._]+|[-._]+$/g, '');

    return normalized || fallback;
}

export function writerView() {
    Alpine.data('writer', (preset = null, doc = null, selectedSource = null, placeholders = []) => ({
        required: [],
        isProcessing: false,
        isOpeningEditor: false,
        showForm: true,
        isDeleting: false,
        isOutputTemplateExporting: false,
        isLoadingOutputTemplates: false,

        docs: [],
        index: 0,
        preset,
        currentSource: selectedSource,
        placeholders: Array.isArray(placeholders) ? placeholders : [],
        tableFields: {},
        outputTemplates: [],
        currentOutputTemplateId: null,
        currentExportDocument: null,

        init() {
            this.resetTableFields();

            if (doc) {
                this.showForm = false;
                this.docs.push(doc);
                this.applyDocumentParams(doc.params || {});
            }

            if (this.preset?.id) {
                this.loadOutputTemplates();
            }

            window.addEventListener('toggle-source-selection', (event) => {
                this.toggleSourceSelection(event.detail);
            });

            window.addEventListener('sources-loaded', (event) => {
                const sources = event.detail || [];
                sources.forEach((source) => {
                    source.selected = this.currentSource?.id === source.id;
                });
            });

            this.$watch('index', (index) => {
                const activeDoc = this.docs[index];
                if (!activeDoc) {
                    return;
                }

                if (activeDoc.id) {
                    this.select(activeDoc);
                }

                if (activeDoc.params) {
                    this.applyDocumentParams(activeDoc.params);
                }
            });
        },

        tablePlaceholders() {
            return this.placeholders.filter((placeholder) => (
                placeholder?.type?.value === 'table'
                || placeholder?.type === 'table'
                || placeholder?.input === 'table'
            ));
        },

        nonBuiltinPlaceholders() {
            return Array.isArray(this.placeholders)
                ? this.placeholders.filter((field) => !['language', 'tone'].includes(String(field?.type || '')))
                : [];
        },

        fieldDefaultValue(field) {
            return String(field?.value ?? '');
        },

        tableField(name) {
            return this.tablePlaceholders().find((field) => field?.name === name) || null;
        },

        resetTableFields(params = {}) {
            const next = {};

            this.tablePlaceholders().forEach((field) => {
                next[field.name] = normalizeTableRows(
                    field,
                    params?.[field.name] ?? field?.default_value ?? []
                );
            });

            this.tableFields = next;
        },

        tableRows(name) {
            if (!Array.isArray(this.tableFields[name])) {
                const field = this.tableField(name);
                this.tableFields[name] = normalizeTableRows(field, []);
            }

            return this.tableFields[name];
        },

        addTableRow(name) {
            const field = this.tableField(name);
            if (!field) {
                return;
            }

            this.tableRows(name).push(emptyTableRow(field));
        },

        removeTableRow(name, index) {
            const field = this.tableField(name);
            if (!field) {
                return;
            }

            const rows = this.tableRows(name);
            rows.splice(index, 1);

            if (rows.length === 0) {
                rows.push(emptyTableRow(field));
            }
        },

        applyDocumentParams(params = {}) {
            if (!this.$refs.form) {
                this.resetTableFields(params);
                return;
            }

            this.$refs.form.reset();

            const scalarParams = {};
            Object.entries(params || {}).forEach(([key, value]) => {
                if (this.tableField(key)) {
                    return;
                }

                scalarParams[key] = value;
            });

            populate(this.$refs.form, scalarParams);
            this.resetTableFields(params);
        },

        collectParams() {
            const params = {};
            new FormData(this.$refs.form).forEach((value, key) => {
                params[key] = value;
            });

            this.tablePlaceholders().forEach((field) => {
                const rows = normalizeTableRowsForPayload(field, this.tableFields[field.name]);
                if (rows.length > 0) {
                    params[field.name] = rows;
                } else {
                    delete params[field.name];
                }
            });

            return params;
        },

        async submit(params = null) {
            if (this.isProcessing) {
                return;
            }

            this.docs.push({});
            this.index = this.docs.length - 1;

            const newIndex = this.docs.length - 1;

            this.isProcessing = true;
            this.showForm = false;

            const payload = params
                ? JSON.parse(JSON.stringify(params))
                : this.collectParams();

            if (this.currentSource?.id) {
                payload.source_id = this.currentSource.id;
            } else {
                delete payload.source_id;
            }

            try {
                const response = await api.post(`/ai/completions/${this.preset ? this.preset.id : ''}`, payload);

                const stream = response.body
                    .pipeThrough(new TextDecoderStream())
                    .pipeThrough(new EventSourceParserStream());

                const reader = stream.getReader();

                while (true) {
                    const { value, done } = await reader.read();
                    if (done) {
                        this.isProcessing = false;
                        break;
                    }

                    if (value.event === 'text-delta' || value.event === 'token') {
                        const payload = JSON.parse(value.data);
                        this.docs[newIndex].content = (this.docs[newIndex].content || '') + (payload.delta ?? payload.data ?? '');
                        continue;
                    }

                    if (value.event === 'document') {
                        this.docs[newIndex] = JSON.parse(value.data);
                        this.applyDocumentParams(this.docs[newIndex].params || {});
                        this.select(this.docs[newIndex]);
                        continue;
                    }

                    if (value.event === 'error') {
                        this.isProcessing = false;
                        this.showForm = true;

                        this.docs.splice(newIndex, 1);
                        this.index = this.docs.length > 1 ? this.docs.length - 1 : 0;

                        toast.error(value.data);
                        break;
                    }
                }
            } catch (error) {
                this.isProcessing = false;
                this.showForm = true;
                this.docs.pop();
                this.index = this.docs.length > 1 ? this.docs.length - 1 : 0;
            }
        },

        format(content) {
            return markdownToHtml(content);
        },

        async copyDocumentContents(doc) {
            const copied = await copyTextToClipboard(doc.content);
            if (copied) {
                toast.success(__('Document copied to clipboard!'));
            }
        },

        async openDocumentInEditor(doc) {
            if (this.isOpeningEditor || !doc?.id || !String(doc.content || '').trim()) {
                return;
            }

            this.isOpeningEditor = true;

            try {
                const response = await api.post('/editor/documents', {
                    title: doc.title || null,
                    content: doc.content,
                    model: doc.model || null,
                }, { errorHandler: false });
                const editorDocumentId = response?.data?.id;

                if (!editorDocumentId) {
                    throw new Error('Editor document creation returned no id.');
                }

                window.location.href = `/app/editor/${editorDocumentId}`;
            } catch (error) {
                this.isOpeningEditor = false;
                toast.error(__('Le document n’a pas pu être ouvert dans l’éditeur. Réessayez.'));
            }
        },

        download(doc, format) {
            if (format === 'markdown') {
                var mimeType = 'text/markdown';
                var ext = 'md';
                var content = doc.content;
            } else if (format === 'html') {
                var mimeType = 'text/html';
                var ext = 'html';
                var content = `<html><head><meta charset="utf-8" /><title>${doc.title}</title></head><body>${this.format(doc.content)}</body></html>`;
            } else if (format === 'word') {
                var mimeType = 'application/vnd.ms-word';
                var ext = 'doc';
                var content = `<html xmlns:o="urn:schemas-microsoft-com:office:office" xmlns:w="urn:schemas-microsoft-com:office:word" xmlns="http://www.w3.org/TR/REC-html40"><head><meta charset="utf-8" /><title>${doc.title}</title></head><body>${this.format(doc.content)}</body></html>`;
            } else {
                var mimeType = 'text/plain';
                var ext = 'txt';
                var content = doc.content;
            }

            this.downloadFromUrl(
                `data:${mimeType};charset=utf-8,${encodeURIComponent(content)}`,
                doc.title,
                ext
            );
        },

        downloadFromUrl(url, filename, ext) {
            const anchor = document.createElement('a');
            anchor.href = url;
            anchor.download = `${sanitizeFilename(filename, 'export')}.${ext}`;

            document.body.appendChild(anchor);
            anchor.click();
            document.body.removeChild(anchor);
        },

        downloadBlob(blob, filename) {
            const url = URL.createObjectURL(blob);
            const anchor = document.createElement('a');
            anchor.href = url;
            anchor.download = filename;

            document.body.appendChild(anchor);
            anchor.click();
            document.body.removeChild(anchor);

            setTimeout(() => URL.revokeObjectURL(url), 250);
        },

        async loadOutputTemplates() {
            if (!this.preset?.id) {
                this.outputTemplates = [];
                this.currentOutputTemplateId = null;
                return;
            }

            this.isLoadingOutputTemplates = true;

            try {
                const response = await api.get(`/promptkit/templates/${this.preset.id}/output-templates`);
                this.outputTemplates = normalizeOutputTemplates(response.data?.data || []);
                this.currentOutputTemplateId = this.outputTemplates.find((template) => template.is_default)?.id
                    || this.outputTemplates[0]?.id
                    || null;
            } catch (error) {
                this.outputTemplates = [];
                this.currentOutputTemplateId = null;
            } finally {
                this.isLoadingOutputTemplates = false;
            }
        },

        openOutputTemplateExport(doc) {
            if (!doc?.id || this.outputTemplates.length === 0) {
                return;
            }

            this.currentExportDocument = doc;
            this.currentOutputTemplateId = this.currentOutputTemplateId
                || this.outputTemplates.find((template) => template.is_default)?.id
                || this.outputTemplates[0]?.id
                || null;

            if (this.outputTemplates.length === 1) {
                this.exportWithOutputTemplate(doc, this.currentOutputTemplateId);
                return;
            }

            window.modal.open('output-template-export-modal');
        },

        async confirmOutputTemplateExport() {
            if (!this.currentExportDocument || !this.currentOutputTemplateId) {
                return;
            }

            await this.exportWithOutputTemplate(
                this.currentExportDocument,
                this.currentOutputTemplateId
            );
        },

        async exportWithOutputTemplate(doc, outputTemplateId) {
            if (!doc?.id || !outputTemplateId || this.isOutputTemplateExporting) {
                return;
            }

            this.isOutputTemplateExporting = true;

            try {
                const response = await api.post(
                    `/library/documents/${doc.id}/output-template-export`,
                    { output_template_id: outputTemplateId }
                );
                const blob = await response.blob();
                const selectedTemplate = this.outputTemplates.find((template) => template.id === outputTemplateId);
                const fallbackExtension = selectedTemplate?.format || 'bin';
                const fallbackName = `${sanitizeFilename(doc.title, 'export')}.${fallbackExtension}`;
                const filename = parseDownloadFilename(response) || fallbackName;

                this.downloadBlob(blob, filename);
                window.modal.close();
            } catch (error) {
                // The API helper already displays a toast on failure.
            } finally {
                this.isOutputTemplateExporting = false;
            }
        },

        saveDocument(doc) {
            api.post(`/library/documents/${doc.id}`, doc);
        },

        deleteDocument(doc) {
            this.isDeleting = true;
            api.delete(`/library/documents/${doc.id}`)
                .then(() => {
                    toast.success(__('Document deleted successfully!'));
                    this.docs = this.docs.filter((candidate) => candidate.id !== doc.id);
                    this.index = this.docs.length > 1 ? this.docs.length - 1 : 0;

                    if (this.docs.length === 0) {
                        this.showForm = true;
                    }
                })
                .finally(() => {
                    this.isDeleting = false;
                    window.modal.close();
                });
        },

        select(doc) {
            const url = new URL(window.location.href);
            url.pathname = '/app/writer/' + (doc.id ?? '');
            window.history.pushState({}, '', url);
        },

        openSourcePicker() {
            if (!this.preset) {
                return;
            }

            window.dispatchEvent(new CustomEvent('sync-selected-source', {
                detail: { selectedId: this.currentSource?.id || null },
            }));
            window.modal.open('select-source-modal');
        },

        async clearSource() {
            const previousSource = this.currentSource;
            this.currentSource = null;

            if (!this.preset?.id) {
                return;
            }

            try {
                await api.put(`/presets/${this.preset.id}/default-source`, {
                    source_id: null,
                });
                window.dispatchEvent(new CustomEvent('sync-selected-source', {
                    detail: { selectedId: null },
                }));
            } catch (error) {
                this.currentSource = previousSource;
            }
        },

        async toggleSourceSelection(source) {
            if (!this.preset?.id || !source?.id) {
                return;
            }

            const nextSource = this.currentSource?.id === source.id
                ? null
                : source;

            try {
                const response = await api.put(`/presets/${this.preset.id}/default-source`, {
                    source_id: nextSource?.id || null,
                });

                this.currentSource = response.data.source || null;
                window.dispatchEvent(new CustomEvent('sync-selected-source', {
                    detail: { selectedId: this.currentSource?.id || null },
                }));
                window.modal.close();
            } catch (error) {
                // The API helper already surfaced the error to the user.
            }
        },

        sourceIcon(source) {
            return source?.object === 'file_unit'
                ? 'ti-file-description'
                : 'ti-link';
        },

        sourceMeta(source) {
            if (!source) {
                return '';
            }

            if (source.object === 'file_unit') {
                const extension = String(source.file?.extension || '').toUpperCase();
                const parts = [extension];

                if (source.author?.name) {
                    parts.push(source.author.name);
                }

                return parts.filter(Boolean).join(' · ');
            }

            return source.url || '';
        },
    }));
}
