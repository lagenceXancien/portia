'use strict';

import hljs from 'highlight.js';

export class CodeElement extends HTMLElement {
    static get observedAttributes() {
        return ['language'];
    }

    constructor() {
        super();
        this.code = '';
    }

    connectedCallback() {
        // Get initial content from text content
        this.code = this.textContent.trim();
        this.textContent = '';
        if (this.code) {
            this.render();
        }
    }

    setContent(code) {
        this.code = code;
        this.render();
    }

    get language() {
        return this.getAttribute('language') || 'text';
    }

    render() {
        const lang = this.language;

        // Highlight the code
        let highlighted;
        if (lang && hljs.getLanguage(lang)) {
            try {
                highlighted = hljs.highlight(this.code, { language: lang }).value;
            } catch (err) {
                highlighted = hljs.highlightAuto(this.code).value;
            }
        } else {
            highlighted = hljs.highlightAuto(this.code).value;
        }

        // Note: No indentation in template to avoid whitespace in <pre>
        this.innerHTML = `<pre><div class="actions"><span class="lang">${lang}</span><x-copy class="copy" data-copy="${this.escapeAttr(this.code)}"><i class="ti ti-copy"></i></x-copy></div><div class="code-wrapper"><code class="language-${lang} hljs">${highlighted}</code></div></pre>`;
    }

    escapeAttr(str) {
        return str.replace(/"/g, '&quot;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/'/g, '&#39;');
    }
}
