import { p__ } from './translate';

/**
 * A question asked in a V5 window instead of the browser's own box (finishing pass, 10/11).
 * Resolves true on the confirm button, false on Cancel, Escape or a click outside.
 */
export function confirmWindow({ heading, message, confirm, danger = true }) {
    return new Promise((resolve) => {
        const modal = document.createElement('modal-element');
        modal.className = 'open';
        modal.innerHTML = `
            <div class="flex flex-col gap-6 modal" role="alertdialog" aria-modal="true">
                <div class="flex gap-3.5 items-start">${danger ? '<span class="grid place-items-center rounded-tile size-10 shrink-0 bg-failure/10 text-failure" aria-hidden="true"><i class="text-xl ti ti-trash"></i></span>' : ''}<div class="flex flex-col gap-2 min-w-0">
                    <h2 class="text-xl"></h2>
                    <p class="font-bold text-content-dimmed"></p>
                </div></div>
                <div class="flex flex-wrap-reverse gap-2 items-center">
                    <button type="button" class="grow button button-outline" data-answer="no"></button>
                    <button type="button" class="grow button ${danger ? 'button-failure' : ''}" data-answer="yes"></button>
                </div>
            </div>`;
        modal.querySelector('h2').textContent = heading;
        modal.querySelector('p').textContent = message;
        modal.querySelector('[data-answer="no"]').textContent = p__('button', 'Cancel');
        modal.querySelector('[data-answer="yes"]').textContent = confirm;

        const answer = (value) => {
            window.removeEventListener('keydown', onKey, true);
            modal.remove();
            resolve(value);
        };
        const onKey = (event) => {
            if (event.key !== 'Escape') return;
            event.stopPropagation();
            answer(false);
        };
        modal.addEventListener('click', (event) => {
            const button = event.target.closest('[data-answer]');
            if (button) answer(button.dataset.answer === 'yes');
            else if (event.target === modal) answer(false);
        });
        window.addEventListener('keydown', onKey, true);
        document.body.append(modal);
        modal.querySelector('[data-answer="yes"]').focus();
    });
}
