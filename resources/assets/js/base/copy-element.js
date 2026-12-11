'use strict';

import { copyTextToClipboard, inIframe } from "./helpers";
import { toast } from "./toast";
import { __, loadLocaleCatalog } from './translate';

export class CopyElement extends HTMLElement {
    constructor() {
        super();
    }

    connectedCallback() {
        if (inIframe()) {
            return;
        }

        if (!this.hasAttribute('title')) {
            this.setAttribute('title', __("Click to copy"))
            // Defined before the catalogue is loaded: translate once it is there.
            loadLocaleCatalog().then(() => this.setAttribute('title', __("Click to copy")));
        }

        this.classList.add(
            'cursor-pointer',
        );

        let copymsg = this.dataset.msg || 'Copied to clipboard';

        this.addEventListener('click', async () => {
            let data = this.dataset.copy || this.innerText;

            const copied = await copyTextToClipboard(data);
            if (copied) {
                toast.show(copymsg, 'ti ti-copy');
            }
        });
    }
}
