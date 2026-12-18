`use strict`;

import { __ } from './translate';

// Side-effect import: keeps the server-message catalog in the bundle so
// the extractor finds those strings. See server-messages.js.
import './server-messages';

export class Toast extends HTMLElement {
    constructor() {
        super();
        this.timer = 0;

        this.addEventListener('click', () => this.hide());
    }

    connectedCallback() {
        let data = sessionStorage.getItem('toast');

        if (data) {
            let { message, icon } = JSON.parse(data);
            this.show(message, icon);
            sessionStorage.removeItem('toast');
        }
    }

    /**
     * `action`, when given, is { label, run }: a button after the message, e.g. « Annuler » after a task ticked
     * (lot 3 of « Projets », 18/11). It runs once, then the message goes.
     */
    show(message, icon, action = null) {
        clearTimeout(this.timer);
        this.hide();

        this.innerHTML = '';

        if (icon) {
            // Design system V2: the state's colour on the icon only, on the anthracite toast.
            let tone = '';

            if (icon == 'success') {
                icon = 'ti ti-square-rounded-check-filled';
                tone = 'text-success';
            } else if (icon == 'error') {
                icon = 'ti ti-square-rounded-x-filled';
                tone = 'text-failure';
            }

            this.innerHTML = `<i class="text-[17px] ${tone} transition-[opacity,transform,color,background-color,border-color,box-shadow,visibility] delay-100 translate-y-2 rotate-45 opacity-0 group-data-open/toast:rotate-0 group-data-open/toast:translate-y-0 group-data-open/toast:opacity-100 ${icon}"></i>`
        }

        let el = document.createElement('div');

        // Callers pass an already-translated string; this only does anything
        // for messages that came from the server. See server-messages.js.
        el.innerHTML = __(message);

        this.appendChild(el);

        if (action?.label && typeof action.run === 'function') {
            const button = document.createElement('button');
            button.type = 'button';
            // In the toast's own colour, underlined (18/12): the accent red was hard to read on the anthracite.
            button.className = 'font-semibold whitespace-nowrap ms-2 underline underline-offset-2 hover:opacity-80';
            button.textContent = action.label;
            button.addEventListener('click', (event) => {
                event.stopPropagation();
                this.hide();
                action.run();
            }, { once: true });
            this.appendChild(button);
        }

        setTimeout(() =>
            this.dataset.open = true, 100)

        // A message that offers a way back stays long enough to be reached.
        this.timer = setTimeout(() => this.hide(), action ? 8000 : 5000);
    }

    hide() {
        delete this.dataset.open;
    }

    defer(message, icon = 'success') {
        sessionStorage.setItem('toast', JSON.stringify({ message, icon }));
    }

    success(message) {
        this.show(message, 'success');
    }

    error(message) {
        this.show(message, 'error');
    }
}

/** @type {Toast} */
let toast = document.querySelector('toast-message');
window.toast = toast;

export { toast };