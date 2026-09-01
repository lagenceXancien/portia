import { getCsrfToken } from './helpers.js';
import { buildPublicPresentationJsonRequest } from './client-presentation-public-utils.js';

const state = {
  presentation: null,
  recipient: null,
  recipientToken: '',
  reviewTokens: {},
  password: '',
  reviewNotice: '',
  viewedBlocks: new Set(),
};

function readPayload() {
  const element = document.getElementById('client-presentation-public-data');
  if (!element) {
    return { presentation: null, recipient: null };
  }

  try {
    return JSON.parse(element.textContent || '{}');
  } catch {
    return { presentation: null, recipient: null };
  }
}

function takeInvitationFromFragment() {
  const fragment = window.location.hash.startsWith('#')
    ? window.location.hash.slice(1)
    : '';
  if (!fragment) {
    return { recipientToken: '', reviewTokens: {} };
  }

  const params = new URLSearchParams(fragment);
  const recipientToken = params.get('recipient') || '';
  const reviewTokens = {
    approved: params.get('review_approved') || '',
    changes_requested: params.get('review_changes_requested') || '',
  };
  if (!recipientToken && !reviewTokens.approved && !reviewTokens.changes_requested) {
    return { recipientToken: '', reviewTokens: {} };
  }

  // URL fragments are not sent to the server. Remove the capabilities from
  // browser history after capture and keep them in memory only.
  window.history.replaceState(null, '', `${window.location.pathname}${window.location.search}`);

  return { recipientToken, reviewTokens };
}

function escapeHtml(value) {
  const div = document.createElement('div');
  div.textContent = String(value || '');
  return div.innerHTML;
}

function inlineHtml(value) {
  return escapeHtml(value)
    .replace(/&lt;(\/?(?:b|strong|i|em|u|mark|code))&gt;/g, '<$1>')
    .replace(/&lt;br\s*\/?&gt;/g, '<br>');
}

function safeClass(value) {
  return String(value || 'asset').replace(/[^a-z0-9_-]/gi, '-').toLowerCase();
}

function assetIcon(type) {
  return {
    image: 'ti-photo',
    video: 'ti-video',
    audio: 'ti-music',
    document: 'ti-file-text',
    transcription: 'ti-file-description',
    conversation: 'ti-messages',
    task: 'ti-list-check',
    note: 'ti-note',
    artifact: 'ti-sparkles',
    code_document: 'ti-code',
    folder_context: 'ti-folders',
    memory: 'ti-brain',
    classification: 'ti-list-details',
    assistant: 'ti-robot',
    link: 'ti-link',
    file: 'ti-paperclip',
    file_unit: 'ti-paperclip',
    link_unit: 'ti-link',
    contact: 'ti-user',
    visual_studio: 'ti-vector',
    work_folder: 'ti-folders',
  }[type] || 'ti-package';
}

function assetTypeLabel(type) {
  return {
    image: 'Image',
    video: 'Video',
    audio: 'Audio',
    document: 'Document',
    transcription: 'Reunion',
    conversation: 'Conversation',
    task: 'Tache',
    note: 'Note',
    artifact: 'Production IA',
    code_document: 'Code',
    folder_context: 'Contexte du dossier',
    memory: 'Mémoire',
    classification: 'Classification',
    assistant: 'Assistant',
    link: 'Lien',
    file: 'Fichier',
    file_unit: 'Fichier',
    link_unit: 'Lien',
    contact: 'Contact',
    visual_studio: 'Canvas',
    work_folder: 'Dossier',
  }[type] || type || 'Asset';
}

function blockHtml(block) {
  const type = block?.type || '';
  const data = block?.data || {};
  const blockId = block?.id || data.block_id || '';

  let html = '';
  if (type === 'header') {
    const level = Math.min(3, Math.max(1, Number(data.level || 2)));
    const sizeClass = level === 1 ? 'text-3xl' : 'text-2xl';
    html = `<h${level} class="mt-8 ${sizeClass} font-bold">${inlineHtml(data.text)}</h${level}>`;
  } else if (type === 'quote') {
    html = `<blockquote class="my-6 border-s-4 border-line bg-intermediate p-4 text-content-dimmed">${inlineHtml(data.text)}</blockquote>`;
  } else if (type === 'list') {
    const items = Array.isArray(data.items) ? data.items : [];
    const tag = data.style === 'ordered' ? 'ol' : 'ul';
    html = `<${tag} class="my-4 ms-6 ${tag === 'ol' ? 'list-decimal' : 'list-disc'}">${items.map((item) => `<li>${inlineHtml(item?.content || item)}</li>`).join('')}</${tag}>`;
  } else if (type === 'avataworkAsset') {
    html = assetHtml(data);
  } else {
    html = `<p class="my-4 leading-relaxed text-content-dimmed">${inlineHtml(data.text || '')}</p>`;
  }

  return `<div data-view-block="${escapeHtml(blockId)}">${html}</div>`;
}

function assetHtml(data) {
  const type = data.asset_type || 'asset';
  const mode = ['media', 'attachment'].includes(data.presentation_mode)
    ? data.presentation_mode
    : (['image', 'video', 'audio'].includes(type) ? 'media' : 'attachment');
  const url = data.preview_url || data.thumbnail_url || data.download_url || '';
  let media = '';

  if (mode === 'attachment') {
    const tag = url ? 'a' : 'div';
    const href = url ? ` href="${escapeHtml(url)}" target="_blank" rel="noreferrer"` : '';
    media = `<${tag}${href} class="avata-presentation-asset__attachment">
      <i class="ti ${assetIcon(type)}" aria-hidden="true"></i>
    </${tag}>`;
  } else if (type === 'video' && url) {
    media = `<video src="${escapeHtml(url)}" poster="${escapeHtml(data.thumbnail_url || '')}" controls class="avata-presentation-asset__video"></video>`;
  } else if (type === 'image' && url) {
    media = `<img src="${escapeHtml(url)}" alt="" class="avata-presentation-asset__image">`;
  } else if (type === 'audio' && url) {
    media = `
      <div class="avata-presentation-asset__audio">
        <div class="avata-presentation-asset__audio-head">
          <i class="ti ti-music" aria-hidden="true"></i>
          <span>Audio</span>
        </div>
        <div class="avata-presentation-asset__wave" aria-hidden="true">
          <span></span><span></span><span></span><span></span><span></span>
        </div>
        <audio src="${escapeHtml(url)}" controls></audio>
      </div>
    `;
  } else {
    const tag = url ? 'a' : 'div';
    const href = url ? ` href="${escapeHtml(url)}" target="_blank" rel="noreferrer"` : '';
    media = `<${tag}${href} class="avata-presentation-asset__placeholder">
      <i class="ti ${assetIcon(type)}" aria-hidden="true"></i>
    </${tag}>`;
  }

  return `
    <article class="avata-presentation-asset avata-presentation-asset--${safeClass(type)} avata-presentation-asset--${safeClass(mode)}" data-block-id="${escapeHtml(data.block_id)}" data-asset-id="${escapeHtml(data.asset_id)}" data-asset-type="${escapeHtml(type)}">
      <div class="avata-presentation-asset__inner">
        <div class="avata-presentation-asset__media">${media}</div>
        <div class="avata-presentation-asset__body">
          <div class="avata-presentation-asset__eyebrow">
            <i class="ti ${assetIcon(type)}" aria-hidden="true"></i>
            <span>${escapeHtml(assetTypeLabel(type))}</span>
          </div>
          <h2 class="avata-presentation-asset__title">${escapeHtml(data.title)}</h2>
          ${data.caption ? `<p class="avata-presentation-asset__caption">${escapeHtml(data.caption)}</p>` : ''}
          <button type="button" class="button button-sm button-outline mt-4" data-comment-block="${escapeHtml(data.block_id)}" data-comment-asset="${escapeHtml(data.asset_id)}" data-comment-type="${escapeHtml(type)}">
            <i class="ti ti-message-plus"></i>
            Commenter
          </button>
        </div>
      </div>
    </article>
  `;
}

function renderComments(comments = []) {
  if (!comments.length) {
    return '<p class="text-sm text-content-dimmed">Aucun commentaire pour le moment.</p>';
  }

  return comments.map((comment) => `
    <article class="rounded-lg border border-line-dimmed bg-main p-3">
      <div class="flex items-center justify-between gap-3">
        <strong>${escapeHtml(comment.author_name)}</strong>
        <span class="badge">${comment.block_id ? 'Bloc' : 'Global'}</span>
      </div>
      <p class="mt-2 whitespace-pre-line text-sm text-content-dimmed">${escapeHtml(comment.message)}</p>
    </article>
  `).join('');
}

function reviewStatusLabel(status) {
  return {
    open: 'Ouvert',
    requested: 'Validation demandée',
    approved: 'Approuvée',
    changes_requested: 'Modifications demandées',
  }[status] || status || 'Ouvert';
}

function renderReviewPanel(presentation, recipient) {
  const status = presentation.review_status || 'open';
  const reviewTokens = state.reviewTokens;
  const approvedToken = reviewTokens.approved || '';
  const changesToken = reviewTokens.changes_requested || '';
  const canReview = Boolean(state.recipientToken && (approvedToken || changesToken));

  if (!canReview) {
    return `
      <section class="mt-12 rounded-2xl border border-line-dimmed bg-intermediate p-5" data-review-panel>
        <h2 class="text-xl font-medium">Validation client</h2>
        <p class="mt-1 text-sm text-content-dimmed">Statut actuel : ${escapeHtml(reviewStatusLabel(status))}</p>
        <p class="mt-3 text-sm text-content-dimmed">La consultation reste accessible avec ce lien. Pour approuver ou demander des modifications, utilisez l'invitation nominative et temporaire reçue par email.</p>
      </section>
    `;
  }

  const recipientIdentity = recipient?.name || recipient?.email;

  return `
    <section class="mt-12 rounded-2xl border border-line-dimmed bg-intermediate p-5" data-review-panel>
      <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
          <h2 class="text-xl font-medium">Validation client</h2>
          <p class="mt-1 text-sm text-content-dimmed">Statut actuel : ${escapeHtml(reviewStatusLabel(status))}</p>
        </div>
        ${state.reviewNotice ? `<span class="badge">${escapeHtml(state.reviewNotice)}</span>` : ''}
      </div>

      <form class="mt-4 grid gap-3" data-review-form>
        <input type="hidden" name="review_token" value="">
        <p class="text-sm text-content-dimmed">${recipientIdentity
          ? `Vous répondez en tant que <strong>${escapeHtml(recipientIdentity)}</strong>.`
          : 'Vous répondez via votre invitation nominative.'}</p>
        <textarea class="input hidden min-h-28" name="message" placeholder="Décrivez les modifications attendues" data-review-message></textarea>
        <p class="hidden text-sm text-failure" data-review-error></p>
        <div class="flex flex-col gap-2 sm:flex-row">
          ${approvedToken ? `<button type="button" class="button" data-review-submit="approved">
            <i class="ti ti-circle-check"></i>
            Approuver
          </button>` : ''}
          ${changesToken ? `<button type="button" class="button button-outline" data-review-submit="changes_requested">
            <i class="ti ti-edit"></i>
            Demander des modifications
          </button>` : ''}
        </div>
      </form>
    </section>
  `;
}

function renderLocked(root) {
  const presentation = state.presentation || {};
  const options = presentation.share_options || {};

  root.innerHTML = `
    <section class="mx-auto max-w-xl rounded-2xl border border-line-dimmed bg-intermediate p-6">
      <div class="text-sm font-semibold text-content-dimmed">${escapeHtml(options.branding_title || presentation.folder?.name || 'Présentation')}</div>
      <h1 class="mt-2 text-3xl font-bold">${escapeHtml(presentation.title)}</h1>
      ${options.branding_note ? `<p class="mt-3 text-content-dimmed">${escapeHtml(options.branding_note)}</p>` : ''}
      <form class="mt-6 grid gap-3" data-unlock-form>
        <label class="text-sm font-bold">Mot de passe</label>
        <input class="input" type="password" name="password" autocomplete="current-password" placeholder="Mot de passe reçu avec la présentation" required>
        <button type="submit" class="button w-full">
          <i class="ti ti-lock-open"></i>
          Ouvrir la présentation
        </button>
        <p class="hidden text-sm text-failure" data-unlock-error>Mot de passe incorrect.</p>
      </form>
    </section>
  `;

  root.querySelector('[data-unlock-form]')?.addEventListener('submit', async (event) => {
    event.preventDefault();
    const form = event.currentTarget;
    const password = String(new FormData(form).get('password') || '');
    const token = tokenFromUrl();
    const response = await fetch(
      `/api/public/presentations/${token}/unlock`,
      buildPublicPresentationJsonRequest({
        password,
        recipient_token: state.recipientToken,
      }, getCsrfToken())
    );

    if (!response.ok) {
      form.querySelector('[data-unlock-error]')?.classList.remove('hidden');
      return;
    }

    state.password = password;
    state.presentation = await response.json();
    renderUnlocked(root);
  });
}

function renderUnlocked(root) {
  const presentation = state.presentation;
  const recipient = state.recipient;
  const options = presentation.share_options || {};
  const blocks = Array.isArray(presentation.content?.blocks) ? presentation.content.blocks : [];

  root.innerHTML = `
    <header class="mb-10 border-b border-line-dimmed pb-6">
      <div class="text-sm font-semibold text-content-dimmed">${escapeHtml(options.branding_title || presentation.folder?.name || 'Présentation')}</div>
      <h1 class="mt-2 text-4xl font-bold">${escapeHtml(presentation.title)}</h1>
      ${options.branding_note ? `<p class="mt-3 max-w-2xl text-content-dimmed">${escapeHtml(options.branding_note)}</p>` : ''}
    </header>

    <section class="client-presentation-body">
      ${blocks.map(blockHtml).join('')}
    </section>

    ${renderReviewPanel(presentation, recipient)}

    <section class="mt-12 rounded-2xl border border-line-dimmed bg-intermediate p-5">
      <h2 class="text-xl font-bold">Laisser un retour</h2>
      <form class="mt-4 grid gap-3" data-feedback-form>
        <input type="hidden" name="recipient_token" value="${escapeHtml(state.recipientToken)}">
        <input type="hidden" name="block_id" value="">
        <input type="hidden" name="asset_id" value="">
        <input type="hidden" name="asset_type" value="">
        <input type="text" name="website" value="" autocomplete="off" tabindex="-1" class="hidden" aria-hidden="true">
        <div class="grid gap-3 sm:grid-cols-2">
          <input class="input" name="name" placeholder="Votre nom" value="${escapeHtml(recipient?.name || '')}" required>
          <input class="input" name="email" type="email" placeholder="Votre email" value="${escapeHtml(recipient?.email || '')}" required>
        </div>
        <textarea class="input min-h-28" name="message" placeholder="Votre commentaire" required></textarea>
        <div data-captcha-slot></div>
        <button type="submit" class="button w-full sm:w-auto">Envoyer le retour</button>
      </form>
      <div class="mt-6 grid gap-3" data-comments>${renderComments(presentation.comments || [])}</div>
    </section>
  `;

  bind(root);
  trackSections(root);
}

function render() {
  const payload = readPayload();
  const invitation = takeInvitationFromFragment();
  state.presentation = payload.presentation;
  state.recipient = payload.recipient;
  state.recipientToken = invitation.recipientToken || payload.recipient?.token || '';
  state.reviewTokens = invitation.reviewTokens;
  const root = document.getElementById('client-presentation-public-root');

  if (!root || !state.presentation) {
    return;
  }

  state.presentation.requires_password ? renderLocked(root) : renderUnlocked(root);
}

function bind(root) {
  const form = root.querySelector('[data-feedback-form]');
  const blockInput = form?.querySelector('[name="block_id"]');
  const assetInput = form?.querySelector('[name="asset_id"]');
  const typeInput = form?.querySelector('[name="asset_type"]');
  moveCaptchaIntoForm(form);
  bindReview(root);

  root.querySelectorAll('[data-comment-block]').forEach((button) => {
    button.addEventListener('click', () => {
      blockInput.value = button.dataset.commentBlock || '';
      assetInput.value = button.dataset.commentAsset || '';
      typeInput.value = button.dataset.commentType || '';
      form.scrollIntoView({ behavior: 'smooth', block: 'center' });
      form.querySelector('[name="message"]')?.focus();
    });
  });

  form?.addEventListener('submit', async (event) => {
    event.preventDefault();
    const token = tokenFromUrl();
    const payload = Object.fromEntries(new FormData(form).entries());
    payload.password = state.password;
    payload['captcha-token'] = window.captcha?.el?.value || payload['captcha-token'] || '';

    const response = await fetch(
      `/api/public/presentations/${token}/comments`,
      buildPublicPresentationJsonRequest(payload, getCsrfToken())
    );

    if (!response.ok) {
      let message = 'Impossible d’envoyer le retour pour le moment.';
      try {
        const error = await response.json();
        message = error.message || message;
      } catch {}
      alert(message);
      return;
    }

    const comment = await response.json();
    if (comment.ok && !comment.id) {
      form.reset();
      resetCaptcha();
      return;
    }

    const list = root.querySelector('[data-comments]');
    list.insertAdjacentHTML('afterbegin', renderComments([comment]));
    const name = form.querySelector('[name="name"]')?.value || '';
    const email = form.querySelector('[name="email"]')?.value || '';
    form.reset();
    form.querySelector('[name="recipient_token"]').value = state.recipientToken;
    form.querySelector('[name="name"]').value = name;
    form.querySelector('[name="email"]').value = email;
    resetCaptcha();
  });
}

function bindReview(root) {
  const form = root.querySelector('[data-review-form]');
  const error = form?.querySelector('[data-review-error]');
  const message = form?.querySelector('[data-review-message]');
  if (!form || !error || !message) {
    return;
  }

  form.querySelectorAll('[data-review-submit]').forEach((button) => {
    button.addEventListener('click', async () => {
      const status = button.dataset.reviewSubmit || '';
      const reviewToken = state.reviewTokens[status] || '';
      error.classList.add('hidden');
      error.textContent = '';

      if (!reviewToken) {
        error.textContent = 'Invitation de validation invalide ou expirée.';
        error.classList.remove('hidden');
        return;
      }

      form.querySelector('[name="review_token"]').value = reviewToken;

      if (status === 'changes_requested') {
        message.classList.remove('hidden');
        message.required = true;
        if (!message.value.trim()) {
          error.textContent = 'Décrivez les modifications demandées.';
          error.classList.remove('hidden');
          message.focus();
          return;
        }
      } else {
        message.required = false;
      }

      if (!form.reportValidity()) {
        return;
      }

      await submitReview(root, form, status, button);
    });
  });
}

async function submitReview(root, form, status, button) {
  button.disabled = true;
  const token = tokenFromUrl();
  const payload = Object.fromEntries(new FormData(form).entries());
  payload.status = status;
  payload.password = state.password;

  try {
    const response = await fetch(
      `/api/public/presentations/${token}/review`,
      buildPublicPresentationJsonRequest(payload, getCsrfToken())
    );

    if (!response.ok) {
      let message = 'Impossible d’enregistrer la validation pour le moment.';
      try {
        const error = await response.json();
        message = error.message || message;
      } catch {}
      throw new Error(message);
    }

    state.presentation = await response.json();
    state.reviewNotice = status === 'approved'
      ? 'Approbation envoyée'
      : 'Demande envoyée';
    state.reviewTokens = {};
    renderUnlocked(root);
  } catch (error) {
    const errorNode = form.querySelector('[data-review-error]');
    errorNode.textContent = error.message;
    errorNode.classList.remove('hidden');
  } finally {
    button.disabled = false;
  }
}

function moveCaptchaIntoForm(form) {
  const slot = form?.querySelector('[data-captcha-slot]');
  const source = document.getElementById('client-presentation-captcha-source');
  if (!slot || !source || !source.firstElementChild) {
    return;
  }

  const captcha = source.firstElementChild;
  captcha.classList.remove('hidden');
  slot.appendChild(captcha);
  source.remove();
}

function resetCaptcha() {
  try {
    window.captcha?.reset?.();
  } catch {}
}

function trackSections(root) {
  if (!('IntersectionObserver' in window)) {
    return;
  }

  const observer = new IntersectionObserver((entries) => {
    const visible = entries
      .filter((entry) => entry.isIntersecting)
      .map((entry) => entry.target.dataset.viewBlock)
      .filter((id) => id && !state.viewedBlocks.has(id));

    if (!visible.length) {
      return;
    }

    visible.forEach((id) => state.viewedBlocks.add(id));
    fetch(
      `/api/public/presentations/${tokenFromUrl()}/events`,
      buildPublicPresentationJsonRequest({
        password: state.password,
        block_ids: visible,
        recipient_token: state.recipientToken,
      }, getCsrfToken())
    ).catch(() => {});
  }, { threshold: 0.65 });

  root.querySelectorAll('[data-view-block]').forEach((node) => observer.observe(node));
}

function tokenFromUrl() {
  return window.location.pathname.split('/').filter(Boolean).pop();
}

render();
