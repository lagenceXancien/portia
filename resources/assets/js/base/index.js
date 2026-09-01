`use strict`;

import { width } from './scrollbar.js';

// Import custom HTML elements
import helper from '../redirect.js';
import { Modal, ModalController } from './modal.js';
import { Toast } from './toast.js';
import { ModeSwitcher } from './mode-switcher.js';
import { Uuid } from './uuid.js';
import { CopyElement } from './copy-element.js';
import { TimeElement } from './time-element.js';
import { MoneyElement } from './money-element.js';
import { CreditElement } from './credit-element.js';
import { FormElement } from './form-element.js';
import { BlurHash } from './blurhash.js';
import { FilesizeElement } from './filesize-element.js';
import { DropzoneElement } from './dropzone-element.js';
import { AvatarElement } from './avatar-element.js';
import { DatePickerElement } from './datepicker-element.js';
import sc from './sidebar.js';
import { pins } from './pin.js';
import { HumanHash, humanhash } from './humanhash.js';
import { IpService } from '../ip.js';
import { PreviewElement, PreviewController } from './preview-element.js';
import { getCsrfToken } from '../helpers.js';

// Remove credentials left by releases that exposed JWTs to JavaScript.
localStorage.removeItem('jwt');
const currentUrl = new URL(window.location.href);
if (currentUrl.searchParams.has('jwt')) {
    currentUrl.searchParams.delete('jwt');
    window.history.replaceState({}, '', currentUrl);
}

window.avataworkLogout = async (redirect = '/') => {
    const csrf = getCsrfToken();
    const response = await fetch(
        `/logout?redirect=${encodeURIComponent(redirect)}`,
        {
            method: 'POST',
            credentials: 'same-origin',
            redirect: 'follow',
            headers: csrf
                ? { 'X-CSRF-Token': decodeURIComponent(csrf) }
                : {},
        }
    );

    window.location.assign(response.redirected ? response.url : '/');
};

document.addEventListener('click', (event) => {
    const link = event.target.closest?.('a[href="logout"], a[href="/logout"]');
    if (!link) {
        return;
    }

    event.preventDefault();
    window.avataworkLogout(link.dataset.redirect || '/');
});

const lazyDefinitions = [
    {
        selector: 'x-wave',
        define: () => import('./wave.js').then(({ WaveElement }) => {
            defineCustomElement('x-wave', WaveElement);
        }),
    },
    {
        selector: 'x-chart',
        define: () => import('./chart.js').then(({ ChartElement }) => {
            defineCustomElement('x-chart', ChartElement);
        }),
    },
    {
        selector: 'x-markdown',
        define: () => import('./markdown-element.js').then(({ MarkdownElement }) => {
            defineCustomElement('x-markdown', MarkdownElement);
        }),
    },
    {
        selector: 'x-code, x-markdown',
        define: () => import('./code-element.js').then(({ CodeElement }) => {
            defineCustomElement('x-code', CodeElement);
        }),
    },
    {
        selector: 'x-phone-input',
        define: () => import('./phone-input-element.js').then(({ PhoneInputElement }) => {
            defineCustomElement('x-phone-input', PhoneInputElement);
        }),
    },
    {
        selector: 'select:not([multiple]):not([data-select-native])',
        define: () => import('./select-enhancer.js').then(({ initEnhancedSelects }) => {
            initEnhancedSelects();
        }),
    },
];

const lazyDefinitionPromises = new Map();

function defineCustomElement(name, element, options) {
    if (!customElements.get(name)) {
        customElements.define(name, element, options);
    }
}

function rootHasSelector(root, selector) {
    return Boolean(
        root?.querySelector?.(selector)
        || (root instanceof Element && root.matches(selector))
    );
}

function rootHasSelectorDeep(root, selector) {
    if (rootHasSelector(root, selector)) {
        return true;
    }

    let found = false;
    walkTemplateContents(root, (content) => {
        found = found || rootHasSelectorDeep(content, selector);
    });

    return found;
}

function documentHasSelector(selector) {
    return rootHasSelectorDeep(document, selector);
}

function ensureLazyDefinition(definition) {
    if (!lazyDefinitionPromises.has(definition)) {
        lazyDefinitionPromises.set(definition, definition.define());
    }

    return lazyDefinitionPromises.get(definition);
}

function ensureLazyDefinitionsForRoot(root) {
    return Promise.all(
        lazyDefinitions
            .filter((definition) => rootHasSelectorDeep(root, definition.selector))
            .map(ensureLazyDefinition)
    );
}

function ensureInitialLazyDefinitions() {
    return Promise.all(
        lazyDefinitions
            .filter((definition) => documentHasSelector(definition.selector))
            .map(ensureLazyDefinition)
    );
}

function walkTemplateContents(root, callback) {
    root.querySelectorAll?.('template').forEach((template) => {
        callback(template.content);
        walkTemplateContents(template.content, callback);
    });
}

function observeLazyDefinitions() {
    if (!document.body) {
        return;
    }

    const observer = new MutationObserver((mutations) => {
        mutations.forEach((mutation) => {
            mutation.addedNodes.forEach((node) => {
                if (!(node instanceof Element)) {
                    return;
                }

                ensureLazyDefinitionsForRoot(node).catch((error) => {
                    console.error('Unable to load lazy base component.', error);
                });
            });
        });
    });

    observer.observe(document.body, { childList: true, subtree: true });
}

// Define lightweight custom elements synchronously.
defineCustomElement('mode-switcher', ModeSwitcher);
defineCustomElement('toast-message', Toast);
defineCustomElement('modal-element', Modal);
defineCustomElement('x-uuid', Uuid)
defineCustomElement('x-copy', CopyElement);
defineCustomElement('x-time', TimeElement);
defineCustomElement('x-money', MoneyElement);
defineCustomElement('x-credit', CreditElement);
defineCustomElement('x-form', FormElement);
defineCustomElement('x-blurhash', BlurHash, { extends: 'canvas' });
defineCustomElement('x-filesize', FilesizeElement);
defineCustomElement('x-dropzone', DropzoneElement);
defineCustomElement('x-avatar', AvatarElement);
defineCustomElement('x-datepicker', DatePickerElement);
defineCustomElement('x-humanhash', HumanHash);
defineCustomElement('x-preview', PreviewElement);

window.avataworkBaseReady = ensureInitialLazyDefinitions().catch((error) => {
    console.error('Unable to load lazy base components.', error);
});
observeLazyDefinitions();

// Define singletons for custom elements
window.modal = new ModalController();

let previewElement = document.querySelector('x-preview');
if (!previewElement) {
    previewElement = document.createElement('x-preview');
    document.body.appendChild(previewElement);
}

window.preview = new PreviewController(previewElement);
window.sidebar = sc;
sc.bindShellToggles();
window.pins = pins
window.humanhash = humanhash;
window.ips = IpService;

// Set scrollbar width
document.body.style.setProperty(`--scrollbar-width`, `0px`);

if (document.body.scrollHeight > document.body.clientHeight) {
    document.body.style.setProperty(`--scrollbar-width`, `${width}px`);
}

helper.checkRedirectPath();
