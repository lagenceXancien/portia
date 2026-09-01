'use strict';

import Alpine from 'alpinejs';
import api from './api';
import { getCategoryList } from './helpers';
import { toast } from '../base/toast';
import { __ } from '../base/translate';

const OUTPUT_TEMPLATE_EXTENSIONS = ['docx', 'xlsx', 'html', 'pptx'];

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

function normalizeQueuedOutputTemplate(item = {}) {
    return {
        ...item,
        title: String(item.title || '').trim(),
        format: String(item.format || '').toLowerCase(),
        is_default: Boolean(item.is_default),
    };
}

export function promptKitTemplateCreateView() {
    Alpine.data('promptkitTemplateCreate', (workspaceTemplatesEnabled = false) => ({
        isProcessing: false,
        creationStage: 'idle',
        isPromptAssistProcessing: false,
        workspaceTemplatesEnabled,
        categories: [],
        categoriesFetched: false,
        outputTemplates: [],
        outputTemplateIndex: 0,
        messages: {
            promptAssistEmptyIdea: __('Describe your idea first, then launch the AI assistant.'),
            promptAssistSuccess: __('The prompt is ready. Review it, then confirm to fill the field.'),
            promptAssistInvalid: __('The AI assistant returned an empty prompt. Try clarifying what you need.'),
            outputTemplatePartialError: __('The template was created, but some output templates could not be uploaded. Finish the setup from the edit page.'),
            creationSaving: __('Création du modèle PromptKit…'),
            creationUploading: __('Ajout des modèles de sortie…'),
            creationOpening: __('Modèle créé. Ouverture de PromptKit…'),
        },
        promptAssistIdea: '',
        promptAssistDraft: '',
        promptAssistSuggestedTitle: '',
        promptAssistSuggestedDescription: '',
        model: {
            title: '',
            description: '',
            template: '',
            category_id: '',
            color: '#000000',
            image: '',
            status: 1,
            scope: 'user',
            default_model: '',
        },

        init() {
            getCategoryList()
                .then((categories) => {
                    this.categories = categories || [];
                    this.categoriesFetched = true;
                })
                .catch(() => {
                    this.categories = [];
                    this.categoriesFetched = true;
                });
        },

        openPromptAssistModal() {
            if (!String(this.promptAssistIdea || '').trim()) {
                this.promptAssistIdea = String(this.model.template || '').trim();
            }

            window.modal.open('prompt-assist-modal');

            this.$nextTick(() => {
                if (this.$refs.promptAssistIdea) {
                    this.$refs.promptAssistIdea.focus();
                }
            });
        },

        closePromptAssistModal() {
            window.modal.close();
        },

        generatePromptAssistDraft() {
            if (this.isPromptAssistProcessing) {
                return;
            }

            const idea = String(this.promptAssistIdea || '').trim();
            if (idea.length < 5) {
                toast.error(this.messages.promptAssistEmptyIdea);
                return;
            }

            this.isPromptAssistProcessing = true;

            api.post('/promptkit/templates/compose-prompt', { idea })
                .then((response) => {
                    const prompt = cleanPromptAssistantOutput(
                        response?.data?.prompt || ''
                    );

                    if (!prompt) {
                        toast.error(this.messages.promptAssistInvalid);
                        return;
                    }

                    this.promptAssistDraft = prompt;
                    this.promptAssistSuggestedTitle = String(
                        response?.data?.suggested_title || ''
                    ).trim();
                    this.promptAssistSuggestedDescription = String(
                        response?.data?.suggested_description || ''
                    ).trim();

                    toast.success(this.messages.promptAssistSuccess);
                })
                .catch(() => {
                    this.$nextTick(() => {
                        if (document.body.dataset.modal !== 'prompt-assist-modal') {
                            window.modal.open('prompt-assist-modal');
                        }

                        this.$nextTick(() => {
                            if (this.$refs.promptAssistIdea) {
                                this.$refs.promptAssistIdea.focus();
                            }
                        });
                    });
                })
                .finally(() => {
                    this.isPromptAssistProcessing = false;
                });
        },

        applyPromptAssistDraft() {
            const draft = String(this.promptAssistDraft || '').trim();
            if (!draft) {
                toast.error(this.messages.promptAssistInvalid);
                return;
            }

            this.model.template = draft;

            if (!String(this.model.title || '').trim() && this.promptAssistSuggestedTitle) {
                this.model.title = this.promptAssistSuggestedTitle;
            }

            if (
                !String(this.model.description || '').trim()
                && this.promptAssistSuggestedDescription
            ) {
                this.model.description = this.promptAssistSuggestedDescription;
            }

            this.closePromptAssistModal();

            this.$nextTick(() => {
                const field = this.$refs.template;
                if (!field) {
                    return;
                }

                field.focus();
                const end = field.value.length;
                field.setSelectionRange(end, end);
            });
        },

        queueOutputTemplateFiles(files) {
            Array.from(files || []).forEach((file) => {
                const format = readOutputTemplateFormat(file.name);
                if (!OUTPUT_TEMPLATE_EXTENSIONS.includes(format)) {
                    toast.error(`${__('Unsupported output template format')}: ${format || file.name}`);
                    return;
                }

                const exists = this.outputTemplates.some((item) => (
                    item.file?.name === file.name
                    && Number(item.file?.size || 0) === Number(file.size || 0)
                ));

                if (exists) {
                    return;
                }

                this.outputTemplates.push(normalizeQueuedOutputTemplate({
                    id: `queued-${this.outputTemplateIndex++}`,
                    title: deriveOutputTemplateTitle(file.name),
                    format,
                    is_default: this.outputTemplates.length === 0,
                    file: {
                        name: file.name,
                        size: file.size,
                    },
                    blob: file,
                }));
            });
        },

        removeOutputTemplateDraft(id) {
            this.outputTemplates = this.outputTemplates.filter((item) => item.id !== id);

            if (this.outputTemplates.length > 0 && !this.outputTemplates.some((item) => item.is_default)) {
                this.outputTemplates[0].is_default = true;
            }
        },

        setDefaultOutputTemplate(id) {
            this.outputTemplates = this.outputTemplates.map((item) => ({
                ...item,
                is_default: item.id === id,
            }));
        },

        async uploadQueuedOutputTemplates(templateId) {
            const failures = [];

            for (const item of this.outputTemplates) {
                if (!item.blob) {
                    continue;
                }

                const data = new FormData();
                data.append('file', item.blob);
                data.append('title', item.title || deriveOutputTemplateTitle(item.file?.name || ''));
                data.append('is_default', item.is_default ? '1' : '0');

                try {
                    await api.post(`/promptkit/templates/${templateId}/output-templates`, data);
                } catch (error) {
                    failures.push(item.file?.name || item.title || item.id);
                }
            }

            return failures;
        },

        creationStatusLabel() {
            return {
                saving: this.messages.creationSaving,
                uploading: this.messages.creationUploading,
                opening: this.messages.creationOpening,
            }[this.creationStage] || '';
        },

        submit() {
            if (this.isProcessing) {
                return;
            }

            this.isProcessing = true;
            this.creationStage = 'saving';

            const data = {
                title: this.model.title,
                description: this.model.description || null,
                template: this.model.template,
                category: this.model.category_id || null,
                color: this.model.color || null,
                image: this.model.image || null,
                status: this.model.status ? 1 : 0,
                scope: this.model.scope || 'user',
                default_model: this.model.default_model || null,
            };

            api.post('/promptkit/templates', data)
                .then(async (response) => {
                    const templateId = response?.data?.id;
                    if (!templateId) {
                        this.creationStage = 'opening';
                        toast.defer(__('PromptKit template has been created successfully!'));
                        window.location = '/app/presets';
                        return;
                    }

                    if (this.outputTemplates.some((item) => item.blob)) {
                        this.creationStage = 'uploading';
                    }

                    const failures = await this.uploadQueuedOutputTemplates(templateId);
                    if (failures.length > 0) {
                        this.creationStage = 'opening';
                        toast.defer(this.messages.outputTemplatePartialError, 'error');
                        window.location = `/app/presets/${templateId}/edit`;
                        return;
                    }

                    this.creationStage = 'opening';
                    toast.defer(__('PromptKit template has been created successfully!'));
                    window.location = window.writerUrl(`/app/writer/${templateId}`);
                })
                .catch(() => {
                    this.isProcessing = false;
                    this.creationStage = 'idle';
                });
        },

        sanitizeColor(input) {
            const sanitizedInput = String(input || '')
                .replace(/[^0-9A-Fa-f]/g, '')
                .toUpperCase();

            if (/^([0-9A-Fa-f]{3}){1,2}$/.test(sanitizedInput)) {
                this.model.color = `#${sanitizedInput.padEnd(6, '0').slice(0, 6)}`;
                return;
            }

            this.model.color = '#000000';
        },
    }));
}
