'use strict';

import { markdownToHtml } from "../app/markdown";
import morphdom from 'morphdom';

export class MarkdownElement extends HTMLElement {
    static get observedAttributes() {
        return ['content', 'animate'];
    }

    constructor() {
        super();

        const initialContent = this.textContent?.trim() || '';
        this.textContent = '';

        // Create a container element
        this.container = document.createElement('div');
        this.appendChild(this.container);

        this.content = '';

        if (initialContent) {
            this.setContent(initialContent);
        }
    }

    setContent(content) {
        this.content = content;
        this.render();
    }

    connectedCallback() {
        this.render();
    }

    attributeChangedCallback(name, oldValue, newValue) {
        if (name == 'content') {
            this.setContent(newValue);
        }
    }

    render() {
        let content = markdownToHtml(this.content, this.hasAttribute('animate'));
        // Create a temporary element to hold the new HTML
        const temp = document.createElement('div');
        temp.innerHTML = content;

        // Morph the container to match the new content.
        //
        // Self-rendering custom elements (e.g. <x-code>) own their internal
        // DOM. morphdom must not diff their children, otherwise it would
        // replace the rendered (syntax-highlighted) markup with the raw text
        // node from the freshly parsed template and the element would never
        // re-render (connectedCallback only fires once). Instead, update them
        // through their own setContent() API and skip their subtree.
        morphdom(this.container, temp, {
            onBeforeElUpdated(fromEl, toEl) {
                if (fromEl.tagName === 'X-CODE') {
                    const newLang = toEl.getAttribute('language') || 'text';
                    const newCode = (toEl.textContent || '').trim();

                    if (fromEl.code !== newCode || fromEl.language !== newLang) {
                        fromEl.setAttribute('language', newLang);
                        fromEl.setContent(newCode);
                    }

                    // Preserve the element's self-rendered subtree.
                    return false;
                }

                return true;
            }
        });
    }
}
