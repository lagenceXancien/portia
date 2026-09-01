'use strict';

import Alpine from 'alpinejs';
import api from './api';
import { toast } from '../base/toast';
import { __ } from '../base/translate';
import { getCategoryList } from './helpers';
import { filterPromptKitTemplates } from '../base/promptkit-template-picker';

const defaultSettings = () => ({
    language: '',
    tone: '',
    output_format: 'markdown',
    document_title_template: '',
});

const defaultGuidedPromptBuilder = () => ({
    objective: '',
    objective_other: '',
    result: '',
    audience: '',
    audience_other: '',
    reusable_parts: [],
    format: '',
    format_other: '',
    extra: '',
    existing_draft: '',
});

const DEFAULT_TEMPLATE_COLOR = '#111827';
const DEFAULT_TEMPLATE_ICON = 'sparkles';
const OUTPUT_TEMPLATE_EXTENSIONS = ['docx', 'xlsx', 'html', 'pptx'];
const PRESET_TEMPLATE_COLORS = [
    '#111827',
    '#1D4ED8',
    '#0F766E',
    '#7C3AED',
    '#BE123C',
    '#EA580C',
    '#65A30D',
    '#0891B2',
];

window.writerUrl = function writerUrl(path = '/app/writer') {
    const target = new URL(path, window.location.origin);

    return target.pathname + target.search;
};

function normalizeColor(color) {
    return /^#[0-9a-f]{6}$/i.test(color || '')
        ? color
        : DEFAULT_TEMPLATE_COLOR;
}

function normalizeIcon(icon) {
    const value = String(icon || '')
        .trim()
        .replace(/^ti\s+ti-/, '')
        .replace(/^ti-/, '')
        .replace(/^ti\s+/, '')
        .trim();

    return value || DEFAULT_TEMPLATE_ICON;
}

function normalizeDataset(dataset) {
    return Array.isArray(dataset) ? dataset : [];
}

function normalizeLanguageOptions(languageOptions) {
    if (Array.isArray(languageOptions)) {
        return languageOptions.map((language) => (
            typeof language === 'string'
                ? { value: language, label: language }
                : {
                    value: language?.value ?? '',
                    label: language?.label ?? language?.value ?? '',
                }
        )).filter((language) => language.value);
    }

    return Object.entries(languageOptions || {}).map(([value, label]) => ({
        value,
        label: label || value,
    }));
}

function normalizePlaceholderName(name) {
    return String(name || '')
        .trim()
        .replace(/^\{+|\}+$/g, '')
        .trim();
}

function humanizePlaceholderName(name) {
    const normalized = normalizePlaceholderName(name)
        .replace(/[_-]+/g, ' ')
        .replace(/([a-z0-9])([A-Z])/g, '$1 $2')
        .trim();

    if (!normalized) {
        return '';
    }

    return normalized.charAt(0).toUpperCase() + normalized.slice(1);
}

function parsePlaceholderFilters(raw) {
    const segments = String(raw || '')
        .split('|')
        .map((segment) => segment.trim())
        .filter(Boolean);

    if (!segments.length) {
        return null;
    }

    const name = normalizePlaceholderName(segments.shift());
    if (!name) {
        return null;
    }

    const filters = {};
    segments.forEach((segment) => {
        const [key, ...rest] = segment.split(':');
        if (!key) {
            return;
        }

        filters[key.trim()] = rest.length > 0
            ? rest.join(':').trim()
            : true;
    });

    return { name, filters };
}

function parseEnumOptions(options) {
    return String(options || '')
        .split(',')
        .map((option) => option.trim())
        .filter(Boolean)
        .map((option) => ({
            value: option,
            label: option,
        }));
}

function parseTableColumns(input) {
    return String(input || '')
        .split(';')
        .map((segment) => segment.trim())
        .filter(Boolean)
        .map((segment) => {
            const [name, label] = segment.split('=', 2).map((value) => value.trim());

            if (!name) {
                return null;
            }

            return {
                name,
                label: label || humanizePlaceholderName(name),
            };
        })
        .filter(Boolean);
}

function normalizeTableColumns(columns = []) {
    return (Array.isArray(columns) ? columns : [])
        .map((column) => {
            const name = normalizePlaceholderName(column?.name || '');
            if (!name) {
                return null;
            }

            return {
                name,
                label: String(column?.label || humanizePlaceholderName(name)).trim(),
            };
        })
        .filter(Boolean);
}

function buildEmptyTableRow(columns = []) {
    const row = {};

    normalizeTableColumns(columns).forEach((column) => {
        row[column.name] = '';
    });

    return row;
}

function isBlankTableRow(row = {}) {
    return !Object.values(row || {}).some((value) => String(value || '').trim() !== '');
}

function normalizeTableRows(value, columns = []) {
    let source = value;

    if (typeof source === 'string') {
        try {
            const decoded = JSON.parse(source);
            if (Array.isArray(decoded)) {
                source = decoded;
            }
        } catch (error) {
            source = [];
        }
    }

    if (!Array.isArray(source)) {
        return [];
    }

    const normalizedColumns = normalizeTableColumns(columns);

    return source
        .filter((row) => row && typeof row === 'object' && !Array.isArray(row))
        .map((row) => {
            if (normalizedColumns.length === 0) {
                return Object.entries(row).reduce((carry, [key, cell]) => {
                    if (!key) {
                        return carry;
                    }

                    carry[key] = String(cell ?? '').trim();
                    return carry;
                }, {});
            }

            return normalizedColumns.reduce((carry, column) => {
                carry[column.name] = String(row[column.name] ?? '').trim();
                return carry;
            }, {});
        });
}

function buildTableStateValue(field, value) {
    const rows = normalizeTableRows(
        typeof value === 'undefined' || value === null
            ? field.defaultValue
            : value,
        field.columns
    );

    return rows.length > 0
        ? rows
        : [buildEmptyTableRow(field.columns)];
}

function buildTablePayloadValue(field, value) {
    return normalizeTableRows(value, field.columns)
        .filter((row) => !isBlankTableRow(row));
}

function findFieldByName(fields, fieldName) {
    return (Array.isArray(fields) ? fields : []).find((field) => field.name === fieldName) || null;
}

function tableRowsFor(values, fields, fieldName) {
    const field = findFieldByName(fields, fieldName);
    if (!field || field.input !== 'table') {
        return [];
    }

    values[fieldName] = buildTableStateValue(field, values[fieldName]);

    return values[fieldName];
}

function addTableRowToState(values, fields, fieldName) {
    const field = findFieldByName(fields, fieldName);
    if (!field || field.input !== 'table') {
        return;
    }

    const rows = tableRowsFor(values, fields, fieldName);
    rows.push(buildEmptyTableRow(field.columns));
}

function removeTableRowFromState(values, fields, fieldName, rowIndex) {
    const field = findFieldByName(fields, fieldName);
    if (!field || field.input !== 'table') {
        return;
    }

    const rows = tableRowsFor(values, fields, fieldName);
    rows.splice(rowIndex, 1);

    if (rows.length === 0) {
        rows.push(buildEmptyTableRow(field.columns));
    }
}

function deriveOutputTemplateTitle(filename = '') {
    const value = String(filename || '').trim();
    if (!value.includes('.')) {
        return value;
    }

    return value.replace(/\.[^.]+$/, '');
}

function readOutputTemplateFormat(filename = '') {
    return String(filename.split('.').pop() || '').toLowerCase();
}

function normalizeOutputTemplate(template = {}) {
    return {
        ...template,
        title: String(template.title || '').trim(),
        format: String(template.format || template.file?.extension || '').toLowerCase(),
        is_default: Boolean(template.is_default),
        file: template.file || null,
    };
}

function normalizeOutputTemplates(items = []) {
    return (Array.isArray(items) ? items : []).map((item) => normalizeOutputTemplate(item));
}

function resolvePayloadValue(payload, field) {
    if (!payload || typeof payload !== 'object') {
        return field.defaultValue ?? '';
    }

    if (Object.prototype.hasOwnProperty.call(payload, field.name)) {
        return payload[field.name];
    }

    const fallbackEntry = Object.entries(payload).find(([key]) => (
        normalizePlaceholderName(key) === field.name
    ));

    return fallbackEntry ? fallbackEntry[1] : (field.defaultValue ?? '');
}

function parseTemplatePlaceholders(template, languageOptions, toneOptions) {
    const fields = [];
    const seen = new Set();
    const pattern = /{{\s*([^{}]+)\s*}}|\{\s*([^{}]+)\s*\}/g;
    const builtins = new Set(['language', 'tone', 'programming_language']);

    for (const match of String(template || '').matchAll(pattern)) {
        const parsed = parsePlaceholderFilters(match[1] || match[2] || '');
        if (!parsed || seen.has(parsed.name)) {
            continue;
        }

        seen.add(parsed.name);

        const field = {
            name: parsed.name,
            label: parsed.filters.label || humanizePlaceholderName(parsed.name),
            help: parsed.filters.info || '',
            required: !Object.prototype.hasOwnProperty.call(parsed.filters, 'optional'),
            placeholder: parsed.filters.placeholder || '',
            defaultValue: parsed.filters.value || '',
            input: 'text',
            options: [],
            columns: [],
            multiline: Object.prototype.hasOwnProperty.call(parsed.filters, 'multiline'),
        };

        if (builtins.has(parsed.name)) {
            if (parsed.name === 'language') {
                field.input = 'select';
                field.options = languageOptions.map((language) => ({
                    value: language.label,
                    label: language.label,
                }));
            } else if (parsed.name === 'tone') {
                field.input = 'select';
                field.options = toneOptions.map((tone) => ({
                    value: tone,
                    label: tone,
                }));
            } else {
                field.placeholder = field.placeholder || 'PHP';
            }
        } else if (parsed.filters.type === 'enum') {
            field.input = 'select';
            field.options = parseEnumOptions(parsed.filters.options);
        } else if (parsed.filters.type === 'table') {
            field.input = 'table';
            field.columns = parseTableColumns(parsed.filters.columns);
            field.defaultValue = [];
        } else if (field.multiline) {
            field.input = 'textarea';
        }

        fields.push(field);
    }

    return fields;
}

function cleanPromptAssistantOutput(content) {
    let value = String(content || '').trim();

    if (!value) {
        return '';
    }

    const fenced = value.match(/```(?:[\w-]+)?\s*([\s\S]*?)```/);
    if (fenced) {
        value = String(fenced[1] || '').trim();
    }

    const prefixes = [
        'Voici votre prompt :',
        'Voici le prompt :',
        'Prompt :',
        'Prompt template:',
        'Here is your prompt:',
        'Here is the prompt:',
    ];

    for (const prefix of prefixes) {
        if (value.toLowerCase().startsWith(prefix.toLowerCase())) {
            value = value.slice(prefix.length).trim();
            break;
        }
    }

    value = value
        .replace(/^\s*#{1,6}\s*/gm, '')
        .replace(/^\s*[-*+]\s+/gm, '')
        .replace(/^\s*\d+\.\s+/gm, '')
        .replace(/\*\*/g, '')
        .replace(/__/g, '')
        .replace(/`/g, '');

    return value.trim();
}

function buildFieldPayloadState(fields, payload = {}) {
    const extras = { ...(payload || {}) };
    const values = {};

    fields.forEach((field) => {
        const value = resolvePayloadValue(payload, field);
        values[field.name] = field.input === 'table'
            ? buildTableStateValue(field, value)
            : (value ?? '');
        delete extras[field.name];

        Object.keys(extras).forEach((key) => {
            if (normalizePlaceholderName(key) === field.name) {
                delete extras[key];
            }
        });
    });

    return { values, extras };
}

function buildFieldPayload(fields, values = {}, extras = {}) {
    const payload = { ...(extras || {}) };

    fields.forEach((field) => {
        const value = values[field.name];
        const normalizedValue = field.input === 'table'
            ? buildTablePayloadValue(field, value)
            : (typeof value === 'string' ? value.trim() : value);

        if (
            (field.input !== 'table' && normalizedValue === '')
            || (field.input === 'table' && normalizedValue.length === 0)
            || normalizedValue === null
            || typeof normalizedValue === 'undefined'
        ) {
            return;
        }

        payload[field.name] = normalizedValue;
    });

    return payload;
}

function normalizeSettings(settings = {}) {
    return {
        ...defaultSettings(),
        ...(settings || {}),
    };
}

export function promptKitView() {
    Alpine.data('promptkitTemplates', () => ({
        groups: {
            system: [],
            mine: [],
            workspace: [],
        },
        params: {},
        total: 0,
        all: 0,
        isLoading: false,
        isFiltered: false,
        state: 'initial',
        currentResource: null,
        isDeleting: false,

        init() {
            this.fetchTemplates();

            let timer = null;
            window.addEventListener('lc.filtered', (event) => {
                clearTimeout(timer);
                timer = setTimeout(() => {
                    this.params = event.detail || {};
                    this.fetchTemplates();
                }, 200);
            });
        },

        async fetchTemplates() {
            this.isLoading = true;
            this.state = 'initial';
            this.isFiltered = !!(this.params.query || this.params.category);

            const params = {};
            if (this.params.query) {
                params.query = this.params.query;
            }

            if (this.params.category) {
                params.category = this.params.category;
            }

            if (this.params.sort) {
                params.sort = this.params.sort;
            }

            try {
                const response = await api.get('/promptkit/templates', params);
                const payload = await response.json();

                this.groups = {
                    system: this.normalizeTemplates(payload.system, false),
                    mine: this.normalizeTemplates(payload.mine, true),
                    workspace: this.normalizeTemplates(payload.workspace),
                };

                this.total = this.groups.system.length
                    + this.groups.mine.length
                    + this.groups.workspace.length;
                this.all = this.total;
                this.state = this.total > 0 ? 'loaded' : 'empty';
            } catch (error) {
                this.groups = { system: [], mine: [], workspace: [] };
                this.total = 0;
                this.all = 0;
                this.state = 'error';
            } finally {
                this.isLoading = false;
            }
        },

        canManage(template) {
            if (template?.can_manage !== undefined) {
                return Boolean(template.can_manage);
            }

            if (!template || template.scope === 'system') {
                return false;
            }

            if (template.user?.id === this.$store.user?.id) {
                return true;
            }

            return template.scope === 'workspace'
                && template.workspace?.id === this.$store.workspace?.id
                && this.$store.workspace?.owner?.id === this.$store.user?.id;
        },

        normalizeTemplates(items, canManage = null) {
            return (Array.isArray(items) ? items : [])
                .filter((template) => this.isDisplayableTemplate(template))
                .map((template) => ({
                    ...template,
                    ...(canManage === null ? {} : { can_manage: canManage }),
                }));
        },

        isDisplayableTemplate(template) {
            if (!template || !template.id) {
                return false;
            }

            return String(template.title || '').trim() !== '';
        },

        templates() {
            const items = [
                ...this.groups.system,
                ...this.groups.mine,
                ...this.groups.workspace,
            ];

            if (!this.params.sort) {
                return items;
            }

            const [field, dir = 'asc'] = this.params.sort.split(':');
            if (field !== 'title') {
                return items;
            }

            return items.sort((first, second) => {
                const left = (first.title || '').toLocaleLowerCase();
                const right = (second.title || '').toLocaleLowerCase();

                return dir === 'desc'
                    ? right.localeCompare(left)
                    : left.localeCompare(right);
            });
        },

        scopeLabel(template) {
            if (template.scope === 'workspace') {
                return __('Workspace');
            }

            if (template.scope === 'user') {
                return __('Private');
            }

            return __('System');
        },

        async removeTemplate() {
            if (!this.currentResource || this.isDeleting) {
                return;
            }

            this.isDeleting = true;

            try {
                await api.delete(`/promptkit/templates/${this.currentResource.id}`);

                ['mine', 'workspace', 'system'].forEach((group) => {
                    this.groups[group] = this.groups[group].filter(
                        (item) => item.id !== this.currentResource.id
                    );
                });

                this.total = this.groups.system.length
                    + this.groups.mine.length
                    + this.groups.workspace.length;
                this.all = this.total;
                this.state = this.total > 0 ? 'loaded' : 'empty';

                toast.success(__('Le modèle PromptKit a été supprimé avec succès.'));
                this.currentResource = null;
                window.modal.close();
            } finally {
                this.isDeleting = false;
            }
        },
    }));

    Alpine.data(
        'promptkitTemplate',
        (
            initialTemplate = null,
            availableModels = [],
            workspaceTemplatesEnabled = false,
            unavailableRecommendedModel = null,
            defaultLanguage = '',
            languageOptions = [],
            toneOptions = [],
            uiMessages = {},
            guidedAssistOptions = {},
        ) => ({
            currentTemplate: initialTemplate,
            availableModels,
            workspaceTemplatesEnabled,
            unavailableRecommendedModel,
            defaultLanguage,
            languageOptions: normalizeLanguageOptions(languageOptions),
            toneOptions,
            guidedAssistOptions,
            presetColors: PRESET_TEMPLATE_COLORS,
            categories: [],
            categoriesFetched: false,
            isProcessing: false,
            isPromptAssistProcessing: false,
            hasPromptAssistDraft: false,
            guidedAssistOpen: false,
            isDeleting: false,
            isOutputTemplateUploading: false,
            currentOutputTemplateActionId: null,
            messages: {
                promptAssistEmptyIdea: __('Describe the idea first, then click the AI button.'),
                promptAssistSuccess: 'Votre modèle PromptKit est prêt. Relisez-le et ajustez les variables si nécessaire.',
                promptAssistInvalid: __('The AI helper returned an empty prompt. Try describing the idea more clearly.'),
                promptAssistIdleTitle: 'Besoin d’aide pour rédiger l’invite ?',
                promptAssistIdleBody: __('Describe your idea in one or two concrete sentences. Mention the result you want, who it is for, and what should stay reusable.'),
                promptAssistReadyTitle: 'Vous pouvez demander à l’assistant de structurer cela.',
                promptAssistReadyBody: __('Click the AI button to turn this rough idea into a reusable PromptKit prompt with clean variables.'),
                promptAssistProcessingTitle: 'L’assistant prépare l’invite.',
                promptAssistProcessingBody: 'Il transforme votre idée en modèle PromptKit texte, facile à modifier.',
                promptAssistDoneTitle: 'Le brouillon est prêt.',
                promptAssistDoneBody: 'Relisez la formulation, gardez uniquement les variables utiles, puis enregistrez le modèle PromptKit.',
                guidedAssistEmpty: __('Describe the result you want or add some useful context first.'),
                ...(uiMessages || {}),
            },
            resources: [],
            resourceIndex: 0,
            currentResource: null,
            form: {
                title: '',
                description: '',
                template: '',
                status: 1,
                scope: 'user',
                category: '',
                color: '#111827',
                image: DEFAULT_TEMPLATE_ICON,
                default_model: '',
                settings: defaultSettings(),
            },
            guidedAssist: defaultGuidedPromptBuilder(),

            init() {
                if (this.currentTemplate) {
                    this.currentTemplate.dataset = normalizeDataset(this.currentTemplate.dataset);
                    this.currentTemplate.output_templates = normalizeOutputTemplates(
                        this.currentTemplate.output_templates
                    );
                }

                this.loadCategories();

                if (this.currentTemplate) {
                    this.syncForm();
                } else if (this.defaultLanguage) {
                    this.form.settings.language = this.defaultLanguage;
                }

            },

            openGuidedAssist() {
                this.guidedAssistOpen = true;

                if (
                    !String(this.guidedAssist.existing_draft || '').trim()
                    && String(this.form.template || '').trim()
                ) {
                    this.guidedAssist.existing_draft = String(this.form.template || '').trim();
                }
            },

            closeGuidedAssist() {
                this.guidedAssistOpen = false;
            },

            resetGuidedAssist() {
                const existingDraft = String(this.form.template || '').trim();
                this.guidedAssist = {
                    ...defaultGuidedPromptBuilder(),
                    existing_draft: existingDraft,
                };
            },

            syncForm() {
                this.form = {
                    title: this.currentTemplate.title || '',
                    description: this.currentTemplate.description || '',
                    template: this.currentTemplate.template || '',
                    status: Number(this.currentTemplate.status ?? 1),
                    scope: this.currentTemplate.scope || 'user',
                    category: this.currentTemplate.category?.id || '',
                    color: normalizeColor(this.currentTemplate.color),
                    image: normalizeIcon(this.currentTemplate.image),
                    default_model: this.currentTemplate.default_model || '',
                    settings: normalizeSettings(this.currentTemplate.settings),
                };

                if (
                    this.form.default_model
                    && !this.availableModels.includes(this.form.default_model)
                ) {
                    this.unavailableRecommendedModel = this.form.default_model;
                    this.form.default_model = '';
                }
            },

            outputTemplates() {
                return normalizeOutputTemplates(this.currentTemplate?.output_templates);
            },

            async refreshOutputTemplates() {
                if (!this.currentTemplate?.id) {
                    return;
                }

                const response = await api.get(
                    `/promptkit/templates/${this.currentTemplate.id}/output-templates`
                );

                this.currentTemplate.output_templates = normalizeOutputTemplates(
                    response.data?.data
                );
            },

            resolveGuidedValue(key) {
                const value = String(this.guidedAssist?.[key] || '').trim();
                if (value !== 'other') {
                    return value;
                }

                return String(this.guidedAssist?.[`${key}_other`] || '').trim();
            },

            optionLabel(group, value) {
                const options = Array.isArray(this.guidedAssistOptions?.[group])
                    ? this.guidedAssistOptions[group]
                    : [];

                return options.find((option) => option.value === value)?.label || value;
            },

            toggleGuidedReusablePart(value) {
                const current = Array.isArray(this.guidedAssist.reusable_parts)
                    ? [...this.guidedAssist.reusable_parts]
                    : [];

                const exists = current.includes(value);
                this.guidedAssist.reusable_parts = exists
                    ? current.filter((item) => item !== value)
                    : [...current, value];
            },

            guidedAssistHasInput() {
                return Boolean(
                    this.resolveGuidedValue('objective')
                    || String(this.guidedAssist.result || '').trim()
                    || this.resolveGuidedValue('audience')
                    || this.guidedAssist.reusable_parts.length
                    || this.resolveGuidedValue('format')
                    || String(this.guidedAssist.extra || '').trim()
                    || String(this.guidedAssist.existing_draft || '').trim()
                );
            },

            buildGuidedAssistPayload() {
                const objective = this.resolveGuidedValue('objective');
                const result = String(this.guidedAssist.result || '').trim();
                const audience = this.resolveGuidedValue('audience');
                const format = this.resolveGuidedValue('format');
                const extra = String(this.guidedAssist.extra || '').trim();
                const existingDraft = String(this.guidedAssist.existing_draft || '').trim();
                const reusableParts = (Array.isArray(this.guidedAssist.reusable_parts)
                    ? this.guidedAssist.reusable_parts
                    : []
                )
                    .map((value) => this.optionLabel('reusableParts', value))
                    .filter(Boolean);

                const guidedContext = {};

                if (objective) {
                    guidedContext.objective = this.optionLabel('objectives', objective);
                }

                if (result) {
                    guidedContext.result = result;
                }

                if (audience) {
                    guidedContext.audience = this.optionLabel('audiences', audience);
                }

                if (reusableParts.length) {
                    guidedContext.reusable_parts = reusableParts;
                }

                if (format) {
                    guidedContext.format = this.optionLabel('formats', format);
                }

                if (extra) {
                    guidedContext.extra = extra;
                }

                if (existingDraft) {
                    guidedContext.existing_draft = existingDraft;
                }

                const lines = [
                    'Create a reusable PromptKit template draft.',
                ];

                if (guidedContext.objective) {
                    lines.push(`PromptKit template type: ${guidedContext.objective}`);
                }

                if (guidedContext.result) {
                    lines.push(`Desired result: ${guidedContext.result}`);
                }

                if (guidedContext.audience) {
                    lines.push(`Audience: ${guidedContext.audience}`);
                }

                if (guidedContext.reusable_parts?.length) {
                    lines.push(`Reusable parts: ${guidedContext.reusable_parts.join(', ')}`);
                }

                if (guidedContext.format) {
                    lines.push(`Preferred format: ${guidedContext.format}`);
                }

                if (guidedContext.extra) {
                    lines.push(`Additional context: ${guidedContext.extra}`);
                }

                if (guidedContext.existing_draft) {
                    lines.push(`Existing draft to improve: ${guidedContext.existing_draft}`);
                }

                return {
                    idea: lines.join('\n'),
                    guided_context: guidedContext,
                };
            },

            async loadCategories() {
                try {
                    this.categories = await getCategoryList() || [];
                } catch (error) {
                    this.categories = [];
                } finally {
                    this.categoriesFetched = true;
                }
            },

            buildPayload() {
                return {
                    title: this.form.title,
                    description: this.form.description || null,
                    template: this.form.template,
                    status: this.form.status ? 1 : 0,
                    scope: this.form.scope,
                    category: this.form.category || null,
                    color: normalizeColor(this.form.color),
                    image: normalizeIcon(this.form.image),
                    default_model: this.form.default_model || null,
                    settings: {
                        ...normalizeSettings(this.form.settings),
                    },
                };
            },

            selectColor(color) {
                this.form.color = normalizeColor(color);
            },

            validateColor() {
                this.form.color = normalizeColor(this.form.color);
            },

            async assistPrompt(payload = null, options = {}) {
                if (this.isPromptAssistProcessing) {
                    return;
                }

                const requestPayload = payload || {
                    idea: String(this.form.template || '').trim(),
                };

                if (String(requestPayload.idea || '').trim().length < 5) {
                    toast.error(this.messages.promptAssistEmptyIdea);
                    return;
                }

                this.isPromptAssistProcessing = true;

                try {
                    const response = await api.post(
                        '/promptkit/templates/compose-prompt',
                        requestPayload
                    );

                    const prompt = cleanPromptAssistantOutput(
                        response?.data?.prompt || ''
                    );

                    if (!prompt) {
                        toast.error(this.messages.promptAssistInvalid);
                        return;
                    }

                    this.form.template = prompt;
                    const suggestedTitle = String(response?.data?.suggested_title || '').trim();
                    const suggestedDescription = String(response?.data?.suggested_description || '').trim();

                    if (!String(this.form.title || '').trim() && suggestedTitle) {
                        this.form.title = suggestedTitle;
                    }

                    if (!String(this.form.description || '').trim() && suggestedDescription) {
                        this.form.description = suggestedDescription;
                    }

                    this.hasPromptAssistDraft = true;
                    if (options.closeGuide) {
                        this.guidedAssistOpen = false;
                    }
                    toast.success(this.messages.promptAssistSuccess);

                    this.$nextTick(() => {
                        const field = this.$refs.template;
                        if (!field) {
                            return;
                        }

                        field.focus();
                        const end = field.value.length;
                        field.setSelectionRange(end, end);
                    });
                } catch (error) {
                    // The API helper already displays a toast on failure.
                } finally {
                    this.isPromptAssistProcessing = false;
                }
            },

            async assistPromptFromGuide() {
                if (!this.guidedAssistHasInput()) {
                    toast.error(this.messages.guidedAssistEmpty);
                    return;
                }

                const format = this.resolveGuidedValue('format');
                if (format === 'plain_text') {
                    this.form.settings.output_format = 'text';
                } else if (format === 'markdown') {
                    this.form.settings.output_format = 'markdown';
                }

                return this.assistPrompt(
                    this.buildGuidedAssistPayload(),
                    { closeGuide: true }
                );
            },

            async submit() {
                if (this.isProcessing) {
                    return;
                }

                this.isProcessing = true;
                const previousTemplate = this.currentTemplate
                    ? {
                        ...this.currentTemplate,
                        dataset: normalizeDataset(this.currentTemplate.dataset),
                        output_templates: normalizeOutputTemplates(this.currentTemplate.output_templates),
                    }
                    : null;

                try {
                    if (this.currentTemplate) {
                        const response = await api.patch(
                            `/promptkit/templates/${this.currentTemplate.id}`,
                            this.buildPayload()
                        );
                        this.currentTemplate = {
                            ...(response.data || {}),
                            dataset: normalizeDataset(
                                response.data?.dataset ?? previousTemplate?.dataset
                            ),
                            output_templates: normalizeOutputTemplates(
                                response.data?.output_templates
                                    ?? previousTemplate?.output_templates
                            ),
                        };
                        this.syncForm();
                        toast.success(__('Le modèle PromptKit a été mis à jour avec succès.'));
                    } else {
                        const response = await api.post(
                            '/promptkit/templates',
                            this.buildPayload()
                        );
                        this.currentTemplate = {
                            ...(response.data || {}),
                            dataset: normalizeDataset(response.data?.dataset),
                            output_templates: normalizeOutputTemplates(response.data?.output_templates),
                        };
                        this.syncForm();

                        const url = new URL(window.location.href);
                        url.pathname = `/app/presets/${this.currentTemplate.id}/edit`;
                        url.search = '';
                        window.history.pushState({}, '', url);

                        toast.success(__('Le modèle PromptKit a été créé avec succès.'));
                    }

                    if (this.resources.length > 0) {
                        this.processNextPendingResource();
                    }
                } catch (error) {
                    // The API helper already displays a toast on failure.
                } finally {
                    this.isProcessing = false;
                }
            },

            pushFiles(files) {
                for (let i = 0; i < files.length; i++) {
                    const file = files[i];
                    if (
                        !this.resources.some(
                            (resource) => resource.type === 'file' && resource.name === file.name
                        )
                    ) {
                        this.resources.push({
                            type: 'file',
                            blob: file,
                            name: file.name,
                            extension: file.name.split('.').pop(),
                            size: file.size,
                            status: 'pending',
                            error: null,
                            id: this.resourceIndex++,
                        });
                    }
                }

                this.processNextPendingResource();
            },

            processNextPendingResource() {
                if (!this.currentTemplate) {
                    return;
                }

                const pendingFile = this.resources.find(
                    (resource) => resource.type === 'file' && resource.status === 'pending'
                );
                const uploadingFile = this.resources.some(
                    (resource) => resource.type === 'file' && resource.status === 'uploading'
                );

                if (pendingFile && !uploadingFile) {
                    this.uploadResource(pendingFile);
                    return;
                }

                if (!pendingFile && !uploadingFile) {
                    const pendingPage = this.resources.find(
                        (resource) => resource.type === 'page' && resource.status === 'pending'
                    );
                    const uploadingPage = this.resources.some(
                        (resource) => resource.type === 'page' && resource.status === 'uploading'
                    );

                    if (pendingPage && !uploadingPage) {
                        this.uploadResource(pendingPage);
                    }
                }
            },

            async uploadResource(resource) {
                resource.status = 'uploading';

                try {
                    let response;
                    if (resource.type === 'file') {
                        const data = new FormData();
                        data.append('file', resource.blob);
                        response = await api.post(
                            `/promptkit/templates/${this.currentTemplate.id}/files`,
                            data
                        );
                    } else {
                        response = await api.post(
                            `/promptkit/templates/${this.currentTemplate.id}/pages`,
                            { url: resource.url }
                        );
                    }

                    this.currentTemplate.dataset = this.currentTemplate.dataset || [];
                    this.currentTemplate.dataset.push(response.data);
                    this.currentTemplate.dataset = normalizeDataset(this.currentTemplate.dataset);
                    this.removeQueuedResource(resource);
                } catch (error) {
                    resource.status = 'error';
                    resource.error = error.message;
                } finally {
                    this.processNextPendingResource();
                }
            },

            removeQueuedResource(resource) {
                this.resources = this.resources.filter((item) => item !== resource);
            },

            async uploadOutputTemplateFiles(files) {
                if (!this.currentTemplate?.id || this.isOutputTemplateUploading) {
                    return;
                }

                const items = Array.from(files || []);
                if (items.length === 0) {
                    return;
                }

                this.isOutputTemplateUploading = true;
                const failures = [];
                let outputTemplates = this.outputTemplates();

                try {
                    for (const file of items) {
                        const format = readOutputTemplateFormat(file.name);
                        if (!OUTPUT_TEMPLATE_EXTENSIONS.includes(format)) {
                            failures.push(file.name);
                            continue;
                        }

                        const data = new FormData();
                        data.append('file', file);
                        data.append('title', deriveOutputTemplateTitle(file.name));
                        data.append('is_default', outputTemplates.length === 0 ? '1' : '0');

                        try {
                            await api.post(
                                `/promptkit/templates/${this.currentTemplate.id}/output-templates`,
                                data
                            );

                            if (outputTemplates.length === 0) {
                                outputTemplates = [{ id: '__default__' }];
                            }
                        } catch (error) {
                            failures.push(file.name);
                        }
                    }

                    await this.refreshOutputTemplates();

                    if (failures.length > 0) {
                        toast.error(
                            __('Unable to upload: :files')
                                .replace(':files', failures.join(', '))
                        );
                    } else {
                        toast.success(__('PromptKit output templates have been added successfully.'));
                    }
                } finally {
                    this.isOutputTemplateUploading = false;
                }
            },

            async setPersistedOutputTemplateDefault(template) {
                if (!this.currentTemplate?.id || !template?.id || this.currentOutputTemplateActionId) {
                    return;
                }

                this.currentOutputTemplateActionId = template.id;

                try {
                    await api.put(
                        `/promptkit/templates/${this.currentTemplate.id}/output-templates/${template.id}/default`
                    );
                    await this.refreshOutputTemplates();
                    toast.success(__('Le modèle de sortie PromptKit par défaut a été mis à jour avec succès.'));
                } finally {
                    this.currentOutputTemplateActionId = null;
                }
            },

            async removePersistedOutputTemplate(template) {
                if (!this.currentTemplate?.id || !template?.id || this.currentOutputTemplateActionId) {
                    return;
                }

                this.currentOutputTemplateActionId = template.id;

                try {
                    await api.delete(
                        `/promptkit/templates/${this.currentTemplate.id}/output-templates/${template.id}`
                    );
                    await this.refreshOutputTemplates();
                    toast.success(__('PromptKit output template has been deleted successfully.'));
                } finally {
                    this.currentOutputTemplateActionId = null;
                }
            },

            addPage(url) {
                if (!url) {
                    return;
                }

                if (!this.resources.some((resource) => resource.type === 'page' && resource.url === url)) {
                    this.resources.push({
                        type: 'page',
                        url,
                        status: 'pending',
                        error: null,
                        id: this.resourceIndex++,
                    });
                }

                this.$refs.url.value = '';
                window.modal.close();
                this.processNextPendingResource();
            },

            async deleteResource() {
                if (!this.currentResource) {
                    return;
                }

                this.isDeleting = true;

                try {
                    await api.delete(
                        `/promptkit/templates/${this.currentTemplate.id}/data-units/${this.currentResource.id}`
                    );

                    this.currentTemplate.dataset = (this.currentTemplate.dataset || []).filter(
                        (unit) => unit.id !== this.currentResource.id
                    );

                    toast.success(__('Knowledge source has been deleted successfully.'));
                    this.currentResource = null;
                    window.modal.close();
                } catch (error) {
                    // The API helper already displays a toast on failure.
                } finally {
                    this.isDeleting = false;
                }
            },

            async removeTemplate() {
                if (!this.currentTemplate || this.isDeleting) {
                    return;
                }

                this.isDeleting = true;

                try {
                    await api.delete(`/promptkit/templates/${this.currentTemplate.id}`);
                    toast.defer(__('Le modèle PromptKit a été supprimé avec succès.'));
                    window.location.href = '/app/presets';
                } catch (error) {
                    // The API helper already displays a toast on failure.
                } finally {
                    this.isDeleting = false;
                }
            },

        })
    );

}
