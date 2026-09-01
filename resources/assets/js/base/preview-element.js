'use strict';

import { __ } from './translate.js';
import { width } from './scrollbar.js';

/**
 * Options for {@link PreviewController.open}.
 *
 * @typedef {Object} PreviewOpenOptions
 * @property {string} src URL or object URL of the resource to preview.
 * @property {string} title Display name and suggested download filename.
 * @property {'image' | 'video'} type Renderer to use in the preview slot.
 * @property {number} [size] File size in bytes, shown below the title.
 * @property {File} [file] Original file for download, copy, and share without fetching `src`.
 * @property {boolean} [revokeOnClose] When true, `src` is revoked with `URL.revokeObjectURL` on close. Set for blob URLs created from a `File`.
 */

export class PreviewElement extends HTMLElement {
    constructor() {
        super();
        this.controller = null;
    }

    connectedCallback() {
        if (this.dataset.built) {
            return;
        }

        this.dataset.built = 'true';
        this.innerHTML = `
            <div class="backdrop">
                <button type="button" class="close" aria-label="${__('Close')}">
                    <i class="ti ti-x text-2xl"></i>
                </button>
                <div class="content">
                    <div class="media"></div>
                    <div class="meta">
                        <p class="title"></p>
                        <x-filesize class="size"></x-filesize>
                        <div class="actions">
                            <button type="button" data-action="download" title="${__('Download')}">
                                <i class="ti ti-download"></i>
                            </button>
                            <button type="button" data-action="copy" title="${__('Copy')}">
                                <i class="ti ti-copy"></i>
                            </button>
                            <button type="button" data-action="share" title="${__('Share')}">
                                <i class="ti ti-share-2"></i>
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        `;

        this.backdrop = this.querySelector('.backdrop');
        this.closeBtn = this.querySelector('.close');
        this.content = this.querySelector('.content');
        this.mediaSlot = this.querySelector('.media');
        this.titleEl = this.querySelector('.title');
        this.sizeEl = this.querySelector('.size');
        this.actionsEl = this.querySelector('.actions');
        this.downloadBtn = this.querySelector('[data-action="download"]');
        this.copyBtn = this.querySelector('[data-action="copy"]');
        this.shareBtn = this.querySelector('[data-action="share"]');

        this.backdrop.addEventListener('click', () => this.controller?.close());
        this.closeBtn.addEventListener('click', (e) => {
            e.stopPropagation();
            this.controller?.close();
        });
        this.content.addEventListener('click', (e) => e.stopPropagation());
        this.actionsEl.addEventListener('click', (e) => {
            const btn = e.target.closest('[data-action]');
            if (!btn || !this.controller) {
                return;
            }

            e.stopPropagation();

            switch (btn.dataset.action) {
                case 'download':
                    this.controller.download();
                    break;
                case 'copy':
                    this.controller.copy();
                    break;
                case 'share':
                    this.controller.share();
                    break;
            }
        });
    }

    render(state) {
        this.titleEl.textContent = state.title;

        if (state.size != null) {
            this.sizeEl.setAttribute('data-value', String(state.size));
            this.sizeEl.hidden = false;
        } else {
            this.sizeEl.removeAttribute('data-value');
            this.sizeEl.hidden = true;
        }

        this.mediaSlot.innerHTML = '';

        if (state.type === 'video') {
            const video = document.createElement('video');
            video.src = state.src;
            video.controls = true;
            video.playsInline = true;
            video.className = 'video';
            this.mediaSlot.appendChild(video);
        } else {
            const img = document.createElement('img');
            img.src = state.src;
            img.alt = state.title;
            img.className = 'img';
            this.mediaSlot.appendChild(img);
        }

        this.updateActions(PreviewController.getActionSupport(state));
    }

    /**
     * @param {{ download: boolean, copy: boolean, share: boolean }} support
     */
    updateActions(support) {
        this.downloadBtn.hidden = !support.download;
        this.copyBtn.hidden = !support.copy;
        this.shareBtn.hidden = !support.share;
        this.actionsEl.hidden = !(support.download || support.copy || support.share);
    }

    clear() {
        const video = this.mediaSlot?.querySelector('video');
        if (video) {
            video.pause();
        }

        if (this.mediaSlot) {
            this.mediaSlot.innerHTML = '';
        }

        if (this.titleEl) {
            this.titleEl.textContent = '';
        }

        if (this.sizeEl) {
            this.sizeEl.removeAttribute('data-value');
            this.sizeEl.hidden = true;
        }

        this.updateActions({ download: false, copy: false, share: false });
    }

    getVideo() {
        return this.mediaSlot?.querySelector('video') ?? null;
    }
}

export class PreviewController {
    constructor(el) {
        this.el = el;
        this.el.controller = this;
        this.state = null;

        document.body.addEventListener('keydown', (e) => {
            if (e.key === 'Escape' && this.state) {
                this.close();
            }
        });
    }

    /**
     * Build preview options from a local `File` (image or video).
     *
     * @param {File} file
     * @returns {PreviewOpenOptions | null} `null` when the file type is not supported.
     */
    static optionsFromFile(file) {
        if (!file.type.startsWith('image/') && !file.type.startsWith('video/')) {
            return null;
        }

        return {
            src: URL.createObjectURL(file),
            title: file.name,
            size: file.size,
            type: file.type.startsWith('video/') ? 'video' : 'image',
            file,
            revokeOnClose: true,
        };
    }

    /**
     * @param {string} src
     */
    static isBlobOrSameOrigin(src) {
        if (src.startsWith('blob:')) {
            return true;
        }

        try {
            return new URL(src, window.location.href).origin === window.location.origin;
        } catch {
            return false;
        }
    }

    /**
     * @param {string} src
     */
    static isRemoteUrl(src) {
        return src.startsWith('http://') || src.startsWith('https://');
    }

    static hasClipboardImageSupport() {
        if (!window.isSecureContext) {
            return false;
        }

        if (!navigator.clipboard?.write || !window.ClipboardItem) {
            return false;
        }

        if (typeof ClipboardItem.supports === 'function') {
            return ClipboardItem.supports('image/png');
        }

        return true;
    }

    /**
     * @param {string} src
     */
    static async canFetchSrc(src) {
        try {
            let response = await fetch(src, { mode: 'cors', method: 'HEAD' });

            if (!response.ok && (response.status === 405 || response.status === 501)) {
                response = await fetch(src, { mode: 'cors', method: 'GET' });
            }

            return response.ok;
        } catch {
            return false;
        }
    }

    /**
     * @param {PreviewOpenOptions} state
     * @returns {{ download: boolean, copy: boolean, share: boolean }}
     */
    static getActionSupport(state) {
        return {
            download: PreviewController.isDownloadSupported(state),
            copy: PreviewController.isCopySupported(state),
            share: PreviewController.isShareSupported(state),
        };
    }

    /**
     * @param {PreviewOpenOptions} state
     * @returns {Promise<{ download: boolean, copy: boolean, share: boolean }>}
     */
    static async resolveActionSupport(state) {
        const support = PreviewController.getActionSupport(state);

        const needsRemoteProbe = PreviewController.isRemoteUrl(state.src)
            && !state.file
            && !PreviewController.isBlobOrSameOrigin(state.src);

        if (!needsRemoteProbe) {
            return support;
        }

        const canFetch = await PreviewController.canFetchSrc(state.src);

        if (canFetch) {
            support.download = true;

            if (state.type === 'image' && PreviewController.hasClipboardImageSupport()) {
                support.copy = true;
            }
        }

        return support;
    }

    /**
     * @param {PreviewOpenOptions} state
     */
    static isDownloadSupported(state) {
        if (!state?.src) {
            return false;
        }

        return Boolean(
            state.file
            || PreviewController.isBlobOrSameOrigin(state.src)
        );
    }

    /**
     * @param {PreviewOpenOptions} state
     */
    static isCopySupported(state) {
        if (!PreviewController.hasClipboardImageSupport()) {
            return false;
        }

        if (state.type !== 'image') {
            return false;
        }

        return Boolean(
            state.file
            || PreviewController.isBlobOrSameOrigin(state.src)
        );
    }

    /**
     * @param {PreviewOpenOptions} state
     */
    static isShareSupported(state) {
        if (!navigator.share) {
            return false;
        }

        if (state.file) {
            return !navigator.canShare || navigator.canShare({ files: [state.file] });
        }

        if (PreviewController.isRemoteUrl(state.src)) {
            const payload = { url: state.src, title: state.title };

            return !navigator.canShare || navigator.canShare(payload);
        }

        return false;
    }

    /**
     * Open the preview overlay.
     *
     * @param {File | PreviewOpenOptions} input A `File` (image or video) or a {@link PreviewOpenOptions} object.
     */
    open(input) {
        this.close();

        const opts = input instanceof File
            ? PreviewController.optionsFromFile(input)
            : input;

        if (!opts?.src || !opts?.title || !opts?.type) {
            return;
        }

        if (opts.type !== 'image' && opts.type !== 'video') {
            return;
        }

        this.state = { ...opts };

        this.el.render(this.state);
        this.probeActionSupport(opts);

        if (document.body.scrollHeight > document.body.clientHeight) {
            document.body.style.setProperty('--scrollbar-width', `${width}px`);
        }

        document.body.setAttribute('data-modal', '');
        this.el.classList.add('open');

        this.el.closeBtn?.focus();
    }

    /**
     * @param {PreviewOpenOptions} opts
     */
    async probeActionSupport(opts) {
        const support = await PreviewController.resolveActionSupport(opts);

        if (this.state?.src === opts.src && this.state?.title === opts.title) {
            this.el.updateActions(support);
        }
    }

    close() {
        if (!this.state) {
            return;
        }

        this.el.getVideo()?.pause();

        if (this.state.revokeOnClose && this.state.src?.startsWith('blob:')) {
            URL.revokeObjectURL(this.state.src);
        }

        this.state = null;
        this.el.clear();
        document.body.removeAttribute('data-modal');
        this.el.classList.remove('open');

        if (document.activeElement) {
            document.activeElement.blur();
        }
    }

    async getBlob() {
        if (this.state.file) {
            return this.state.file;
        }

        const response = await fetch(this.state.src, { mode: 'cors' });

        if (!response.ok) {
            throw new Error('Failed to fetch resource');
        }

        return response.blob();
    }

    download() {
        if (!this.state) {
            return;
        }

        if (
            this.state.file
            || PreviewController.isBlobOrSameOrigin(this.state.src)
        ) {
            const a = document.createElement('a');
            a.href = this.state.src;
            a.download = this.state.title;
            a.click();
            return;
        }

        this.downloadRemote();
    }

    async downloadRemote() {
        try {
            const blob = await this.getBlob();
            const url = URL.createObjectURL(blob);
            const a = document.createElement('a');
            a.href = url;
            a.download = this.state.title;
            a.click();
            URL.revokeObjectURL(url);
        } catch {
            window.open(this.state.src, '_blank', 'noopener,noreferrer');
        }
    }

    async copyImageToClipboard(blob) {
        if (blob.type === 'image/png') {
            await navigator.clipboard.write([
                new ClipboardItem({ 'image/png': blob }),
            ]);
            return;
        }

        const bitmap = await createImageBitmap(blob);
        const canvas = document.createElement('canvas');
        canvas.width = bitmap.width;
        canvas.height = bitmap.height;
        canvas.getContext('2d').drawImage(bitmap, 0, 0);
        bitmap.close();

        const pngBlob = await new Promise((resolve) => {
            canvas.toBlob(resolve, 'image/png');
        });

        if (!pngBlob) {
            throw new Error('Failed to convert image');
        }

        await navigator.clipboard.write([
            new ClipboardItem({ 'image/png': pngBlob }),
        ]);
    }

    async copy() {
        if (!this.state) {
            return;
        }

        try {
            const blob = await this.getBlob();
            await this.copyImageToClipboard(blob);
            window.toast.show('Copied to clipboard', 'ti ti-copy');
        } catch {
            window.toast.error('Copy is not supported in this browser');
        }
    }

    async share() {
        if (!this.state) {
            return;
        }

        if (!navigator.share) {
            window.toast.error('Share is not supported in this browser');
            return;
        }

        try {
            if (this.state.file) {
                const payload = { files: [this.state.file], title: this.state.title };

                if (!navigator.canShare || navigator.canShare(payload)) {
                    await navigator.share(payload);
                    return;
                }
            }

            if (PreviewController.isRemoteUrl(this.state.src)) {
                const payload = { url: this.state.src, title: this.state.title };

                if (!navigator.canShare || navigator.canShare(payload)) {
                    await navigator.share(payload);
                    return;
                }
            }

            const blob = await this.getBlob();
            const file = new File([blob], this.state.title, { type: blob.type });
            const payload = { files: [file], title: this.state.title };

            if (!navigator.canShare || navigator.canShare(payload)) {
                await navigator.share(payload);
            }
        } catch (e) {
            if (e?.name === 'AbortError') {
                return;
            }

            window.toast.error('Share is not supported in this browser');
        }
    }
}
