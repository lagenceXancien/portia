'use strict';

import { __ } from "./translate";
import { decodeBlurHash } from 'fast-blurhash';

export class AvatarElement extends HTMLElement {
    static observedAttributes = [
        'data-title',
        'title',
        'data-src',
        'src',
        'data-mask',
        'mask',
        'data-icon',
        'icon',
        'data-length',
        'length',
        'data-hash',
        'hash',
    ];

    constructor() {
        super();
        this.failedSrc = null;
    }

    connectedCallback() {
        this.render();
    }

    attributeChangedCallback(name, oldValue, newValue) {
        this.render();
    }

    render() {
        let title = this.normalizeOptionalValue(this.getAttribute('title') || this.dataset.title);
        let icon = this.normalizeOptionalValue(this.getAttribute('icon') || this.dataset.icon);
        let src = this.normalizeOptionalValue(this.getAttribute('src') || this.dataset.src);
        let mask = this.normalizeOptionalValue(this.getAttribute('mask') || this.dataset.mask);
        let length = this.getAttribute('length') || this.dataset.length || 2;
        let hash = this.getAttribute('hash') || this.dataset.hash;
        let initials = null;

        if (title) {
            initials = title
                .split(/\s+/)
                .filter(word => word.length > 0)
                .map(word => word[0])
                .join('')
                .slice(0, length)
                .toUpperCase();
        }

        this.innerHTML = '';

        if (src && src !== this.failedSrc) {
            let el = document.createElement('img');
            el.alt = title || '';
            el.addEventListener('error', () => {
                if (this.contains(el)) {
                    this.failedSrc = src;
                    this.render();
                }
            }, { once: true });
            el.src = src;

            if (el) {
                this.appendChild(el);
            }
        } else if (icon) {
            if (icon.startsWith('<svg')) {
                this.innerHTML += icon;
            } else {
                let iconDom = document.createElement('i');
                iconDom.classList.add('ti');
                iconDom.classList.add('ti-' + icon);
                this.appendChild(iconDom);
            }
        } else if (initials) {
            let initialsDom = document.createElement('span');
            initialsDom.textContent = initials;
            this.appendChild(initialsDom);
        } else if (this.hasAttribute('icon')) {
            let initialsDom = document.createElement('i');
            initialsDom.classList.add('ti');
            initialsDom.classList.add('ti-line-dotted');
            this.appendChild(initialsDom);
        }

        if (hash) {
            // Draw the blurhash on a plain canvas. The previous customized built-in
            // (`createElement('canvas', { is: 'x-blurhash' })`) throws NotSupportedError
            // in some engines and crashed the surrounding render.
            const size = 56;
            const blurhashDom = document.createElement('canvas');
            blurhashDom.width = size;
            blurhashDom.height = size;

            try {
                const pixels = decodeBlurHash(hash, size, size);
                const ctx = blurhashDom.getContext('2d');
                const imageData = ctx.createImageData(size, size);
                imageData.data.set(pixels);
                ctx.putImageData(imageData, 0, 0);
            } catch (error) {
                // Invalid blurhash — keep the blank canvas rather than breaking the avatar.
            }

            this.appendChild(blurhashDom);
        }

        if (mask) {
            let el = document.createElement('div');
            el.classList.add('mask');
            el.style.mask = 'url(' + mask + ')';

            this.appendChild(el);
        }
    }

    normalizeOptionalValue(value) {
        if (typeof value !== 'string') {
            return value || null;
        }

        const normalized = value.trim();
        if (!normalized || ['undefined', 'null', 'false'].includes(normalized.toLowerCase())) {
            return null;
        }

        return normalized;
    }

}
