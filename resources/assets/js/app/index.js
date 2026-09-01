`use strict`;

import Alpine from 'alpinejs';
import Tooltip from '@ryangjchandler/alpine-tooltip';
import { delegate } from 'tippy.js';
import 'tippy.js/dist/tippy.css';
import { initState } from './state.js';
import mask from '@alpinejs/mask';
import sort from '@alpinejs/sort';
import api from './api.js';
import { navSectionView } from '../base/nav-section.js';

window.api = api;

initState();
navSectionView();

const alpineComponentLoaders = [
    {
        names: ['dashboard', 'quickAccess'],
        load: () => import('./dashboard.js').then(({ dashboardView }) => dashboardView()),
    },
    {
        names: ['lc', 'list', 'masonry'],
        load: () => import('./list.js').then(({ listView }) => listView()),
    },
    {
        names: ['writer'],
        load: () => import('./writer.js').then(({ writerView }) => writerView()),
    },
    {
        names: ['writerPresetLibrary'],
        load: () => import('./preset-library.js').then(({ writerPresetLibraryView }) => writerPresetLibraryView()),
    },
    {
        names: ['coder'],
        load: () => import('./coder.js').then(({ coderView }) => coderView()),
    },
    {
        names: ['imagine'],
        load: () => import('./imagine.js').then(({ imagineView }) => imagineView()),
    },
    {
        names: ['transcriber'],
        load: () => import('./transcriber.js').then(({ transcriberView }) => transcriberView()),
    },
    {
        names: ['billing', 'plans', 'packs', 'customCredits', 'usageCredits'],
        load: () => import('./billing.js').then(({ billingView }) => billingView()),
    },
    {
        names: ['account'],
        load: () => import('./account.js').then(({ accountView }) => accountView()),
    },
    {
        names: ['voiceover', 'clone', 'voice', 'audience'],
        load: () => import('./voiceover.js').then(({ voiceover }) => voiceover()),
    },
    {
        names: ['workspace'],
        load: () => import('./workspace.js').then(({ workspace }) => workspace()),
    },
    {
        names: ['cardForm', 'stripe', 'checkout'],
        load: () => import('./checkout.js').then(({ checkoutView }) => checkoutView()),
    },
    {
        names: ['chat'],
        load: () => import('./chat.js').then(({ chat }) => chat()),
    },
    {
        names: ['voiceIsolator'],
        load: () => import('./voice-isolator.js').then(({ voiceIsolator }) => voiceIsolator()),
    },
    {
        names: ['classifier'],
        load: () => import('./classifier.js').then(({ classifier }) => classifier()),
    },
    {
        names: ['affiliates'],
        load: () => import('./affiliates.js').then(({ affiliatesView }) => affiliatesView()),
    },
    {
        names: ['composer'],
        load: () => import('./composer.js').then(({ composerView }) => composerView()),
    },
    {
        names: ['video'],
        load: () => import('./video.js').then(({ videoView }) => videoView()),
    },
    {
        names: ['visualStudio'],
        load: () => import('./visual-studio.jsx').then(({ visualStudioView }) => visualStudioView()),
    },
    {
        names: ['models'],
        load: () => import('./models.js').then(({ modelsView }) => modelsView()),
    },
    {
        names: ['assistant', 'assistants'],
        load: () => import('./assistant.js').then(({ assistantView }) => assistantView()),
    },
    {
        names: ['source'],
        load: () => import('./source.js').then(({ source }) => source()),
    },
    {
        names: ['supercharged'],
        load: () => import('./supercharged.js').then(({ superchargedView }) => superchargedView()),
    },
    {
        names: ['promptkitTemplates', 'promptkitTemplate'],
        load: () => import('./promptkit.js').then(({ promptKitView }) => promptKitView()),
    },
    {
        names: ['promptkitTemplateCreate'],
        load: () => import('./promptkit-template-create.js').then(({ promptKitTemplateCreateView }) => promptKitTemplateCreateView()),
    },
    {
        names: ['editorView'],
        load: () => import('./editor.js').then(({ editorView }) => editorView()),
    },
    {
        names: ['workFolders', 'workFolderDetail'],
        load: () => import('./work-folder.js').then(({ workFolderView }) => workFolderView()),
    },
    {
        names: ['clientPresentationView'],
        load: () => import('./client-presentation.js').then(({ clientPresentationView }) => clientPresentationView()),
    },
    {
        names: ['coachApp'],
        load: () => import('./coach.js').then(({ coachView }) => coachView()),
    },
];

function getAlpineComponentName(expression) {
    expression = String(expression || '').trim();

    if (!expression || expression.startsWith('{') || expression.startsWith('[')) {
        return null;
    }

    return expression.match(/^([A-Za-z_$][\w$]*)\b/)?.[1] || null;
}

function collectAlpineComponentNames() {
    const names = new Set();
    const collect = (element) => {
        const name = getAlpineComponentName(element.getAttribute('x-data'));

        if (name) {
            names.add(name);
        }
    };

    document.querySelectorAll('[x-data]').forEach(collect);
    walkTemplateContents(document, (content) => {
        content.querySelectorAll?.('[x-data]').forEach(collect);
    });

    return names;
}

function walkTemplateContents(root, callback) {
    root.querySelectorAll?.('template').forEach((template) => {
        callback(template.content);
        walkTemplateContents(template.content, callback);
    });
}

async function loadActiveAlpineComponents() {
    const names = collectAlpineComponentNames();
    const loaders = alpineComponentLoaders
        .filter(({ names: componentNames }) => componentNames.some((name) => names.has(name)))
        .map(({ load }) => load());

    await Promise.all(loaders);
}

function initializeReactTitleTooltips() {
    const titleSelector = '[title]:not([data-native-tooltip="true"])';

    const hasAlpineTooltip = (element) => {
        if (!element?.getAttributeNames) {
            return false;
        }

        return element.getAttributeNames().some((name) => name === 'x-tooltip' || name.startsWith('x-tooltip.'));
    };

    const mirrorAriaLabel = (element, content) => {
        if (!content || element.hasAttribute('aria-label')) {
            return;
        }

        if (
            element.matches('button, a, [role="button"], [role="tab"], [role="menuitem"]')
            || !element.textContent?.trim()
        ) {
            element.setAttribute('aria-label', content);
        }
    };

    const convertNativeTooltip = (element) => {
        if (!element || element.nodeType !== Node.ELEMENT_NODE || !element.hasAttribute('title')) {
            return;
        }

        const content = String(element.getAttribute('title') || '').trim();
        const alreadyHasCustomTooltip = hasAlpineTooltip(element) || element.hasAttribute('data-tippy-content');

        if (content && !alreadyHasCustomTooltip) {
            element.dataset.tooltip = content;
        }

        mirrorAriaLabel(element, content);
        element.removeAttribute('title');
    };

    const convertTree = (root) => {
        if (!root || root.nodeType !== Node.ELEMENT_NODE) {
            return;
        }

        if (root.matches?.(titleSelector)) {
            convertNativeTooltip(root);
        }

        root.querySelectorAll?.(titleSelector).forEach(convertNativeTooltip);
    };

    delegate(document.body, {
        target: '[data-tooltip]:not([data-native-tooltip="true"])',
        content(reference) {
            return reference.getAttribute('data-tooltip') || '';
        },
        onShow(instance) {
            const content = instance.reference.getAttribute('data-tooltip');

            if (!content) {
                return false;
            }

            instance.setContent(content);
            return true;
        },
        arrow: false,
        placement: 'top',
        delay: [200, 0],
        appendTo: () => document.body,
    });

    convertTree(document.body);

    const observer = new MutationObserver((mutations) => {
        mutations.forEach((mutation) => {
            if (mutation.type === 'attributes') {
                convertNativeTooltip(mutation.target);
                return;
            }

            mutation.addedNodes.forEach(convertTree);
        });
    });

    observer.observe(document.body, {
        childList: true,
        subtree: true,
        attributes: true,
        attributeFilter: ['title'],
    });
}

async function bootstrap() {
    await (window.avataworkBaseReady || Promise.resolve());
    await loadActiveAlpineComponents();

    Alpine.plugin(mask);
    Alpine.plugin(sort);
    Alpine.plugin(Tooltip.defaultProps({ arrow: false }));
    Alpine.start();

    // Unify all title attributes with Avatawork tooltip style
    initializeReactTitleTooltips();

    window.Alpine = Alpine;
}

bootstrap().catch((error) => {
    console.error('Unable to bootstrap app scripts.', error);
});
