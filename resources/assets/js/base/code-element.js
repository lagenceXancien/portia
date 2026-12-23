'use strict';

import '../../css/code.css';
import { highlightCode, normalizeHighlightLanguage } from './highlight.js';
import { __ } from './translate.js';

function openFullscreenCodeModal(lang, code, highlighted, label) {
    const existing = document.getElementById('duet-code-fullscreen');
    if (existing) existing.remove();

    const lines = code.split('\n').map((_, idx) => idx + 1).join('\n');
    const overlay = document.createElement('div');
    overlay.id = 'duet-code-fullscreen';
    overlay.className = 'duet-code-modal-backdrop';
    overlay.setAttribute('role', 'dialog');
    overlay.setAttribute('aria-modal', 'true');
    overlay.setAttribute('aria-label', label.toUpperCase());
    overlay.dataset.testid = 'duet-code-fullscreen';

    overlay.innerHTML = `
        <div class="duet-code-modal">
            <div class="duet-code-modal-head">
                <span class="duet-code-modal-lang"></span>
                <div class="duet-code-modal-actions">
                    <button type="button" class="duet-pane-btn" data-code-copy>
                        <i class="ti ti-copy" aria-hidden="true"></i>
                        <span>${__('Copy')}</span>
                    </button>
                    <button type="button" class="button button-sm h-7 rounded-lg text-[13px]" data-code-done>
                        ${__('Done')}
                    </button>
                </div>
            </div>
            <div class="duet-code-modal-body scrollbar-hairline">
                <pre class="duet-code-modal-pre"><pre class="gutter" aria-hidden="true">${lines}</pre><code class="language-${lang} hljs">${highlighted}</code></pre>
            </div>
        </div>
    `;
    overlay.querySelector('.duet-code-modal-lang').textContent = label;

    const close = () => {
        document.removeEventListener('keydown', onKey);
        overlay.remove();
    };
    const onKey = (e) => {
        if (e.key === 'Escape') close();
    };
    document.addEventListener('keydown', onKey);

    overlay.addEventListener('click', (e) => {
        if (e.target === overlay || e.target.closest('[data-code-done]')) {
            close();
        }
    });

    const copyBtn = overlay.querySelector('[data-code-copy]');
    copyBtn?.addEventListener('click', () => {
        navigator.clipboard?.writeText(code).then(() => {
            const icon = copyBtn.querySelector('i');
            if (icon) icon.className = 'ti ti-check';
            setTimeout(() => { if (icon) icon.className = 'ti ti-copy'; }, 1500);
        }).catch(() => {});
    });

    document.body.appendChild(overlay);
    overlay.querySelector('[data-code-done]')?.focus();
}

export class CodeElement extends HTMLElement {
    static get observedAttributes() {
        return ['language'];
    }

    /**
     * `bare` drops the header row and the frame, for hosts that provide their
     * own chrome — the Canvas panel puts copy and download in its head bar and
     * wants the listing to fill the pane.
     */
    get isBare() {
        return this.hasAttribute('bare');
    }

    /** `numbered` adds the gutter the Canvas source view shows. */
    get isNumbered() {
        return this.hasAttribute('numbered');
    }

    constructor() {
        super();
        this.code = '';
        this._highlighted = '';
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
        const language = this.language;

        if (code === this.code && language === this._renderedLanguage && this._rendered) {
            return;
        }

        this.code = code;
        this._renderedLanguage = language;
        this._rendered = true;
        this.render();
    }

    get language() {
        return this.getAttribute('language') || 'text';
    }

    async render() {
        const lang = normalizeHighlightLanguage(this.language);
        // HTML is highlighted by the « xml » grammar: the label keeps the language it was written in.
        const label = this.escapeAttr(this.language);
        const code = this.code;
        const highlighted = await highlightCode(code, lang);

        if (code !== this.code) {
            return;
        }
        this._highlighted = highlighted;

        const gutter = this.isNumbered
            ? `<pre class="gutter" aria-hidden="true">${this.lineNumbers()}</pre>`
            : '';

        const actions = this.isBare
            ? ''
            : `<div class="actions"><span class="lang">${label}</span><div class="action-buttons"><button type="button" class="expand" data-duet-code-expand aria-label="${this.escapeAttr(__('Fullscreen'))}" title="${this.escapeAttr(__('Fullscreen'))}"><i class="ti ti-arrows-maximize" aria-hidden="true"></i><span>${__('Fullscreen')}</span></button><x-copy class="copy" data-copy="${this.escapeAttr(this.code)}" title="${this.escapeAttr(__('Copy'))}"><i class="ti ti-copy" aria-hidden="true"></i><span>${__('Copy')}</span></x-copy></div></div>`;

        // Note: No indentation in template to avoid whitespace in <pre>
        this.innerHTML = `<pre>${actions}<div class="code-wrapper">${gutter}<code class="language-${lang} hljs">${highlighted}</code></div></pre>`;

        const expandBtn = this.querySelector('[data-duet-code-expand]');
        expandBtn?.addEventListener('click', () => {
            openFullscreenCodeModal(lang, this.code, this._highlighted, this.language);
        });
    }

    lineNumbers() {
        const count = this.code.split('\n').length;
        let out = '';

        for (let i = 1; i <= count; i++) {
            out += i + (i < count ? '\n' : '');
        }

        return out;
    }

    escapeAttr(str) {
        return String(str).replace(/"/g, '&quot;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/'/g, '&#39;');
    }
}
