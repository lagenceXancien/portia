import { getCsrfToken } from './helpers.js';
import { __, loadLocaleCatalog } from './base/translate.js';
import { buildPublicPresentationJsonRequest } from './client-presentation-public-utils.js';
import { assetCardHtml, watchAssetMedia } from './app/asset-card.js';
// Loaded on demand: an entry's own CSS is not linked by the page, a dynamic import is.
import('../css/annotations.css');

const state = {
  presentation: null,
  recipient: null,
  recipientToken: '',
  reviewTokens: {},
  password: '',
  reviewNotice: '',
  viewedBlocks: new Set(),
  // The author's "See it as the client will": nothing is sent or counted.
  preview: false,
  // The render being annotated (e26): its card and the numbered points with their remarks.
  annotation: null,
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

// Stored text is HTML: an entity already written (« l&#039;offre ») is shown as its character, not escaped twice (22/11).
function inlineHtml(value) {
  return escapeHtml(value)
    .replace(/&amp;(#\d+|#x[0-9a-f]+|[a-z][a-z0-9]*);/gi, '&$1;')
    .replace(/&lt;(\/?(?:b|strong|i|em|u|mark|code))&gt;/g, '<$1>')
    .replace(/&lt;br\s*\/?&gt;/g, '<br>');
}

const plainText = (value) => String(value || '').replace(/<[^>]*>/g, '').trim();
const pictureAsset = (block) => block?.type === 'avataworkAsset' && ['image', 'video'].includes(block.data?.asset_type);

// Chantier 6 (mockup « Présentation V2 »): a level-2 heading opens a numbered chapter, listed in the contents.
function blockHtml(block, chapter = null) {
  const type = block?.type || '';
  const data = block?.data || {};
  const blockId = block?.id || data.block_id || '';

  // An empty line or heading (a template's hint not written in) is not shown.
  if (['paragraph', 'header'].includes(type) && !plainText(data.text)) {
    return '';
  }

  let html = '';
  if (type === 'header' && chapter) {
    html = `<h2 id="chapter-${chapter}" class="flex scroll-mt-24 items-center gap-3 pt-14 text-[28px] font-semibold leading-tight tracking-tight" data-chapter>
      <span class="inline-flex h-6 shrink-0 items-center rounded-full bg-accent px-2.5 text-xs font-semibold text-accent-content">${String(chapter).padStart(2, '0')}</span>
      <span>${inlineHtml(data.text)}</span>
    </h2>`;
  } else if (type === 'header') {
    const level = Math.min(3, Math.max(1, Number(data.level || 2)));
    html = `<h${level} class="mt-10 text-xl font-semibold">${inlineHtml(data.text)}</h${level}>`;
  } else if (type === 'quote') {
    // A proposal set apart: large, behind one lime line.
    html = `<blockquote class="my-10 border-s-[3px] border-accent ps-6 text-[22px] font-medium leading-snug text-content">${inlineHtml(data.text)}</blockquote>`;
  } else if (type === 'list') {
    const items = Array.isArray(data.items) ? data.items : [];
    const tag = data.style === 'ordered' ? 'ol' : 'ul';
    html = `<${tag} class="my-5 ms-6 space-y-1.5 text-[17px] leading-relaxed ${tag === 'ol' ? 'list-decimal' : 'list-disc'}">${items.map((item) => `<li>${inlineHtml(item?.content || item)}</li>`).join('')}</${tag}>`;
  } else if (type === 'avataworkAsset') {
    html = assetHtml(data);
  } else {
    html = `<p class="my-5 text-[17px] leading-[1.7] text-content-dimmed">${inlineHtml(data.text || '')}</p>`;
  }

  return `<div data-view-block="${escapeHtml(blockId)}">${html}</div>`;
}

/**
 * The body: level-2 headings numbered as chapters, and pictures that follow one another shown as a gallery,
 * the first one wide. Returns the chapters too, for the contents.
 */
function bodyHtml(blocks) {
  const chapters = [];
  const parts = [];
  for (let i = 0; i < blocks.length; i += 1) {
    const block = blocks[i];
    const chapterHeading = (candidate) => candidate?.type === 'header' && Number(candidate.data?.level || 2) <= 2 && plainText(candidate.data?.text);
    if (chapterHeading(block)) {
      // A template's chapter left empty (« Vidéos » with no video) is neither in the page nor in the contents.
      let next = i + 1;
      while (next < blocks.length && !chapterHeading(blocks[next]) && !blockHtml(blocks[next])) next += 1;
      if (next >= blocks.length || chapterHeading(blocks[next])) continue;
      chapters.push(plainText(block.data.text));
      parts.push(blockHtml(block, chapters.length));
      continue;
    }
    if (pictureAsset(block) && pictureAsset(blocks[i + 1])) {
      const group = [];
      while (pictureAsset(blocks[i])) {
        group.push(blocks[i]);
        i += 1;
      }
      i -= 1;
      parts.push(`<div class="my-10 grid gap-4 sm:grid-cols-2 [&>div:first-child]:sm:col-span-2 [&_.cp-asset]:my-0">${group.map((item) => blockHtml(item)).join('')}</div>`);
      continue;
    }
    parts.push(blockHtml(block));
  }

  return { html: parts.join(''), chapters };
}

function assetHtml(data) {
  // The documents' card; the comment and annotate buttons are this page's own.
  const target = `data-comment-block="${escapeHtml(data.block_id)}" data-comment-asset="${escapeHtml(data.asset_id)}" data-comment-type="${escapeHtml(data.asset_type || 'asset')}"`;
  const annotable = ['image', 'video'].includes(data.asset_type) && Boolean(data.preview_url || data.thumbnail_url || data.download_url);

  return `<div class="cp-asset my-8">${assetCardHtml(data, {
    footer: `<div class="flex flex-wrap gap-2">
      <button type="button" class="button button-sm button-outline" ${target}>
        <i class="ti ti-message-plus"></i>
        ${__('Comment on this')}
      </button>
      ${annotable ? `<button type="button" class="button button-sm button-outline" data-annotate ${target}>
        <i class="ti ti-pencil-pin"></i>
        ${__('Annotate')}
      </button>` : ''}
    </div>`,
  })}</div>`;
}

/** The numbered points over a render (e26), placed in percent of the picture. */
function pinsHtml(points) {
  return points.map((point, n) => `<span class="cp-annot-pin" style="left:${point.x * 100}%;top:${point.y * 100}%">${n + 1}</span>`).join('');
}

function renderComments(comments = []) {
  if (!comments.length) {
    return `<p class="text-sm text-content-dimmed">${__('No comments yet.')}</p>`;
  }

  return comments.map((comment) => `
    <article class="rounded-xl bg-main p-4 shadow-[0_0_0_1px_var(--color-line-dimmed)]">
      <div class="flex items-center justify-between gap-3">
        <strong>${escapeHtml(comment.author_name)}</strong>
        <span class="badge">${comment.annotations?.length
          ? escapeHtml(comment.annotations.length === 1
            ? __('1 point on the picture')
            : __(':count points on the picture').replace(':count', comment.annotations.length))
          : (comment.block_id ? __('Block') : 'Global')}</span>
      </div>
      <p class="mt-2 whitespace-pre-line text-sm text-content-dimmed">${escapeHtml(comment.message)}</p>
    </article>
  `).join('');
}

function reviewStatusLabel(status) {
  return {
    open: __('Open for comments'),
    requested: __('Approval requested'),
    approved: __('Approved'),
    changes_requested: __('Changes requested'),
  }[status] || status || __('Open for comments');
}

function renderReviewPanel(presentation, recipient) {
  const status = presentation.review_status || 'open';
  const reviewTokens = state.reviewTokens;
  const approvedToken = reviewTokens.approved || '';
  const changesToken = reviewTokens.changes_requested || '';
  const canReview = Boolean(state.recipientToken && (approvedToken || changesToken));

  // Once approved, the page says thank you (mockup « Présentation V2 · états »).
  if (status === 'approved') {
    return `
      <section class="mt-14 flex items-start gap-4 rounded-2xl bg-intermediate p-6" data-review-panel id="decision">
        <span class="grid size-11 shrink-0 place-items-center rounded-[13px] bg-accent text-accent-content"><i class="ti ti-check text-xl"></i></span>
        <div>
          <h2 class="text-xl font-semibold">${__('Thank you, it is approved')}</h2>
          <p class="mt-1 text-sm text-content-dimmed">${__('The team is told straight away. You can keep this page: it stays open.')}</p>
        </div>
      </section>
    `;
  }

  if (!canReview) {
    return `
      <section class="mt-14 rounded-2xl bg-intermediate p-6" data-review-panel>
        <h2 class="text-xl font-semibold">${__('Approval')}</h2>
        <p class="mt-1 text-sm text-content-dimmed">${escapeHtml(__('Current status: :status').replace(':status', () => reviewStatusLabel(status)))}</p>
        <p class="mt-3 text-sm text-content-dimmed">${__('You can keep viewing with this link. To approve or request changes, use the personal, time-limited invitation you received by email.')}</p>
      </section>
    `;
  }

  const recipientIdentity = recipient?.name || recipient?.email;

  return `
    <section class="mt-14 scroll-mt-24 rounded-2xl bg-intermediate p-6" data-review-panel id="decision">
      <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
          <h2 class="text-xl font-medium">${__('Approval')}</h2>
          <p class="mt-1 text-sm text-content-dimmed">${escapeHtml(__('Current status: :status').replace(':status', () => reviewStatusLabel(status)))}</p>
        </div>
        ${state.reviewNotice ? `<span class="badge">${escapeHtml(state.reviewNotice)}</span>` : ''}
      </div>

      <form class="mt-4 grid gap-3" data-review-form>
        <input type="hidden" name="review_token" value="">
        <p class="text-sm text-content-dimmed">${recipientIdentity
          ? __('You’re replying as <strong>:name</strong>.').replace(':name', () => escapeHtml(recipientIdentity))
          : __('You’re replying through your personal invitation.')}</p>
        <textarea class="input hidden min-h-28" name="message" placeholder="${escapeHtml(__('Describe the changes you need'))}" data-review-message></textarea>
        <p class="hidden text-sm text-failure" data-review-error></p>
        <div class="flex flex-col gap-2 sm:flex-row">
          ${approvedToken ? `<button type="button" class="button" data-review-submit="approved">
            <i class="ti ti-circle-check"></i>
            ${__('Approve')}
          </button>` : ''}
          ${changesToken ? `<button type="button" class="button button-outline" data-review-submit="changes_requested">
            <i class="ti ti-pencil"></i>
            ${__('Request changes')}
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
    <section class="mx-4 my-16 max-w-md rounded-2xl sm:mx-auto bg-main p-7 shadow-[0_0_0_1px_var(--color-line-dimmed),0_12px_32px_-12px_rgba(16,24,40,.18)]">
      <span class="grid size-11 place-items-center rounded-[13px] bg-intermediate text-content-dimmed"><i class="ti ti-lock text-xl"></i></span>
      <div class="mt-5 text-[11px] font-semibold uppercase tracking-wide text-content-dimmed">${escapeHtml(options.branding_title || presentation.folder?.name || __('Presentation'))}</div>
      <h1 class="mt-1 text-2xl font-semibold tracking-tight">${escapeHtml(presentation.title)}</h1>
      ${options.branding_note ? `<p class="mt-3 text-content-dimmed">${escapeHtml(options.branding_note)}</p>` : ''}
      <form class="mt-6 grid gap-3" data-unlock-form>
        <label class="text-sm font-bold">${__('Password')}</label>
        <input class="input" type="password" name="password" autocomplete="current-password" placeholder="${escapeHtml(__('Password you received with the presentation'))}" required>
        <button type="submit" class="button w-full">
          <i class="ti ti-lock-open"></i>
          ${__('Open presentation')}
        </button>
        <p class="hidden text-sm text-failure" data-unlock-error>${__('Incorrect password.')}</p>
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
  const content = Array.isArray(presentation.content?.blocks) ? presentation.content.blocks : [];
  // A presentation opens on its title heading: it is the page's title, not a second one.
  const lead = content[0]?.type === 'header' && Number(content[0].data?.level) === 1
    && String(content[0].data?.text || '').replace(/<[^>]*>/g, '').trim()
    ? content[0]
    : null;
  let blocks = lead ? content.slice(1) : content;
  // A picture right under the title is the cover, shown wide.
  const cover = pictureAsset(blocks[0]) ? blocks[0] : null;
  if (cover) {
    blocks = blocks.slice(1);
  }
  const body = bodyHtml(blocks);
  const brand = options.branding_title || presentation.folder?.name || __('Presentation');
  const creations = content.filter((block) => block?.type === 'avataworkAsset').length;
  const comments = (presentation.comments || []).length;
  const status = presentation.review_status || 'open';
  const canDecide = Boolean(state.recipientToken && (state.reviewTokens.approved || state.reviewTokens.changes_requested)) && status !== 'approved';
  const meta = [
    body.chapters.length === 1 ? __('1 chapter') : (body.chapters.length ? __(':count chapters').replace(':count', body.chapters.length) : ''),
    creations === 1 ? __('1 creation') : (creations ? __(':count creations').replace(':count', creations) : ''),
  ].filter(Boolean).join(' · ');

  // Chantier 6 (mockup « Présentation V2 »): a top bar with the reading line, the contents beside the text, an
  // opening, numbered chapters, and the decision always at hand.
  root.innerHTML = `
    <div class="sticky top-0 z-20 border-b border-line-dimmed bg-main/90 backdrop-blur">
      <div class="mx-auto flex h-14 max-w-6xl items-center gap-3 px-5 md:px-8">
        <span class="truncate text-sm font-semibold">${escapeHtml(brand)}</span>
        ${recipient?.name ? `<span class="hidden truncate text-xs text-content-dimmed sm:inline">· ${escapeHtml(__('Presented to :name').replace(':name', () => recipient.name))}</span>` : ''}
        <span class="ms-auto inline-flex h-[22px] shrink-0 items-center rounded-[7px] bg-intermediate px-2 text-[11.5px] font-semibold text-content-dimmed">${escapeHtml(reviewStatusLabel(status))}</span>
      </div>
      <div class="h-0.5"><div class="h-full w-0 bg-accent transition-[width] duration-150" data-reading-line></div></div>
    </div>

    <div class="mx-auto max-w-6xl px-5 pb-16 pt-12 md:px-8 lg:grid lg:grid-cols-[200px_minmax(0,1fr)] lg:gap-14">
      <nav class="hidden lg:block" aria-label="${escapeHtml(__('Table of contents'))}">
        <div class="sticky top-24 flex flex-col gap-1">
          ${body.chapters.length ? `<span class="mb-1 px-2.5 text-[11px] font-semibold uppercase tracking-wide text-content-dimmed">${__('Table of contents')}</span>
          ${body.chapters.map((title, n) => `<a href="#chapter-${n + 1}" class="flex items-center gap-2 rounded-[9px] px-2.5 py-1.5 text-[13px] text-content-dimmed hover:text-content data-[active]:bg-intermediate data-[active]:font-semibold data-[active]:text-content" data-contents-link="chapter-${n + 1}"><span class="text-[11px] tabular-nums opacity-70">${String(n + 1).padStart(2, '0')}</span><span class="truncate">${escapeHtml(title)}</span></a>`).join('')}` : ''}
          <a href="#feedback" class="mt-3 flex items-center gap-2 px-2.5 text-[13px] text-content-dimmed hover:text-content"><i class="ti ti-message"></i>${comments === 1 ? __('1 comment') : __(':count comments').replace(':count', comments)}</a>
        </div>
      </nav>

      <article class="min-w-0 max-w-3xl">
        <header>
          <div class="text-[11px] font-semibold uppercase tracking-wide text-content-dimmed">${escapeHtml(brand)}</div>
          <h1 class="mt-3 text-[34px] font-semibold leading-[1.1] tracking-tight md:text-[44px]">${lead ? inlineHtml(lead.data.text) : escapeHtml(presentation.title)}</h1>
          ${options.branding_note ? `<p class="mt-4 max-w-2xl text-lg leading-relaxed text-content-dimmed">${escapeHtml(options.branding_note)}</p>` : ''}
          ${meta ? `<p class="mt-4 text-sm text-content-dimmed">${escapeHtml(meta)}</p>` : ''}
        </header>

        ${cover ? `<div class="mt-10 [&_.cp-asset]:my-0">${blockHtml(cover)}</div>` : ''}

        <section class="client-presentation-body mt-6">
          ${body.html}
        </section>

        ${renderReviewPanel(presentation, recipient)}

    <section class="mt-8 scroll-mt-24 rounded-2xl bg-intermediate p-6" id="feedback">
      <h2 class="text-xl font-semibold">${__('Leave feedback')}</h2>
      <form class="mt-4 grid gap-3" data-feedback-form>
        <input type="hidden" name="recipient_token" value="${escapeHtml(state.recipientToken)}">
        <input type="hidden" name="block_id" value="">
        <input type="hidden" name="asset_id" value="">
        <input type="hidden" name="asset_type" value="">
        <input type="text" name="website" value="" autocomplete="off" tabindex="-1" class="hidden" aria-hidden="true">
        <div class="grid gap-3 sm:grid-cols-2">
          <input class="input" name="name" placeholder="${escapeHtml(__('Your name'))}" value="${escapeHtml(recipient?.name || '')}" required>
          <input class="input" name="email" type="email" placeholder="${escapeHtml(__('Your email'))}" value="${escapeHtml(recipient?.email || '')}" required>
        </div>
        <textarea class="input min-h-28" name="message" placeholder="${escapeHtml(__('Your comment'))}" required></textarea>
        <div data-captcha-slot></div>
        <button type="submit" class="button w-full sm:w-auto">${__('Send feedback')}</button>
      </form>
      <div class="mt-6 grid gap-3" data-comments>${renderComments(presentation.comments || [])}</div>
    </section>
      </article>
    </div>

    ${canDecide ? `<div class="sticky bottom-0 z-20 px-3 pb-3 sm:px-5 sm:pb-5" data-decision-bar>
      <div class="mx-auto flex max-w-3xl flex-wrap items-center gap-3 rounded-2xl bg-button px-4 py-3 text-button-content shadow-[0_12px_32px_-12px_rgba(16,24,40,.45)] sm:flex-nowrap sm:px-5">
        <span class="min-w-0 grow truncate text-sm"><strong>${__('Your decision')}</strong><span class="hidden opacity-70 lg:inline"> · ${__('one click, the team is told')}</span></span>
        ${state.reviewTokens.changes_requested ? `<button type="button" class="button button-sm shrink-0 bg-transparent text-button-content outline-1 outline-white/30" data-decision="changes_requested"><i class="ti ti-pencil"></i>${__('Request changes')}</button>` : ''}
        ${state.reviewTokens.approved ? `<button type="button" class="button button-sm button-accent shrink-0" data-decision="approved"><i class="ti ti-circle-check"></i>${__('Approve the presentation')}</button>` : ''}
      </div>
    </div>` : ''}
  `;

  bind(root);
  bindReading(root);
  watchAssetMedia(root);
  if (!state.preview) {
    trackSections(root);
  }
}

/**
 * The reading line under the top bar, the chapter being read in the contents, and the decision bar's buttons:
 * they act through the decision panel's own (the changes ask for a word there first).
 */
function bindReading(root) {
  const scroller = root.closest('[data-presentation-scroll]');
  const line = root.querySelector('[data-reading-line]');
  if (scroller && line) {
    const update = () => {
      const room = scroller.scrollHeight - scroller.clientHeight;
      line.style.width = `${room > 0 ? Math.min(100, (scroller.scrollTop / room) * 100) : 100}%`;
    };
    scroller.onscroll = update;
    update();
  }

  const links = [...root.querySelectorAll('[data-contents-link]')];
  if (links.length && 'IntersectionObserver' in window) {
    const observer = new IntersectionObserver((entries) => {
      entries.filter((entry) => entry.isIntersecting).forEach((entry) => {
        links.forEach((link) => link.toggleAttribute('data-active', link.dataset.contentsLink === entry.target.id));
      });
    }, { root: scroller, rootMargin: '0px 0px -70% 0px' });
    root.querySelectorAll('[data-chapter]').forEach((heading) => observer.observe(heading));
    links[0].setAttribute('data-active', '');
  }

  root.querySelectorAll('[data-decision]').forEach((button) => {
    button.addEventListener('click', () => {
      const panel = root.querySelector('[data-review-panel]');
      panel?.scrollIntoView({ behavior: 'smooth', block: 'center' });
      panel?.querySelector(`[data-review-submit="${button.dataset.decision}"]`)?.click();
    });
  });
}

function render() {
  const payload = readPayload();
  const invitation = takeInvitationFromFragment();
  state.presentation = payload.presentation;
  state.recipient = payload.recipient;
  state.preview = Boolean(payload.preview);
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

  const target = (button) => {
    blockInput.value = button.dataset.commentBlock || '';
    assetInput.value = button.dataset.commentAsset || '';
    typeInput.value = button.dataset.commentType || '';
  };

  root.querySelectorAll('[data-comment-block]:not([data-annotate])').forEach((button) => {
    button.addEventListener('click', () => {
      stopAnnotating();
      target(button);
      form.scrollIntoView({ behavior: 'smooth', block: 'center' });
      form.querySelector('[name="message"]')?.focus();
    });
  });

  root.querySelectorAll('[data-annotate]').forEach((button) => {
    button.addEventListener('click', () => startAnnotating(button, form, () => target(button)));
  });

  form?.addEventListener('submit', async (event) => {
    event.preventDefault();
    if (state.preview) {
      window.toast?.show?.(__('This is a preview: nothing is sent.'), 'ti-eye');
      return;
    }

    const token = tokenFromUrl();
    const payload = Object.fromEntries(new FormData(form).entries());
    payload.password = state.password;
    const points = state.annotation?.points.filter((point) => point.text.trim()) || [];
    if (points.length) {
      payload.annotations = points;
    }
    payload['captcha-token'] = window.captcha?.el?.value || payload['captcha-token'] || '';

    const response = await fetch(
      `/api/public/presentations/${token}/comments`,
      buildPublicPresentationJsonRequest(payload, getCsrfToken())
    );

    if (!response.ok) {
      let message = __('Couldn’t send your feedback right now.');
      try {
        const error = await response.json();
        message = error.message || message;
      } catch {}
      // V5 feedback is a toast; it renders HTML, so the server text is escaped.
      window.toast?.error(escapeHtml(message));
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
    stopAnnotating();
    const name = form.querySelector('[name="name"]')?.value || '';
    const email = form.querySelector('[name="email"]')?.value || '';
    form.reset();
    form.querySelector('[name="recipient_token"]').value = state.recipientToken;
    form.querySelector('[name="name"]').value = name;
    form.querySelector('[name="email"]').value = email;
    resetCaptcha();
  });
}

/**
 * Annotating a render (e26): each click on the picture places a numbered point (8 at most), a video
 * paused where it was clicked; the remarks are written under the card and sent as one comment with
 * the name and email of the feedback form.
 */
function startAnnotating(button, form, aim) {
  const card = button.closest('.avata-presentation-asset');
  const frame = card?.querySelector('.avata-presentation-asset__media');
  const media = frame?.querySelector('img, video');
  if (!media) {
    return;
  }
  if (state.annotation?.card === card) {
    state.annotation.layer.focus();
    return;
  }
  stopAnnotating();
  aim();
  if (media.tagName === 'VIDEO') {
    media.pause();
  }

  // The layer lies over the media, at its size, without moving it: a video moved in the page starts over.
  const box = media.parentElement;
  box.classList.add('cp-annot-host');
  const layer = document.createElement('div');
  layer.className = 'cp-annot-layer';
  layer.tabIndex = 0;
  layer.setAttribute('role', 'application');
  layer.setAttribute('aria-label', __('Click on the picture to place a point'));
  box.append(layer);
  const fit = () => Object.assign(layer.style, {
    left: `${media.offsetLeft}px`, top: `${media.offsetTop}px`, width: `${media.offsetWidth}px`, height: `${media.offsetHeight}px`,
  });
  fit();
  window.addEventListener('resize', fit);

  const panel = document.createElement('div');
  panel.className = 'mt-3 grid gap-3 rounded-xl border border-line-dimmed bg-intermediate p-4';
  card.after(panel);

  state.annotation = { card, box, media, layer, panel, fit, points: [] };
  const message = form.querySelector('[name="message"]');

  const draw = () => {
    const { points } = state.annotation;
    layer.innerHTML = pinsHtml(points);
    message.required = points.length === 0;
    panel.innerHTML = `
      <div class="flex flex-wrap items-center justify-between gap-2">
        <strong class="text-sm">${__('Annotate')}</strong>
        <span class="text-xs text-content-dimmed">${points.length >= 8
          ? __('8 points at most.')
          : __('Click on the picture to place a point, then say what to change there.')}</span>
      </div>
      ${points.map((point, n) => `
        <div class="flex items-center gap-2">
          <span class="cp-annot-pin cp-annot-pin--static">${n + 1}</span>
          <input class="input input-sm grow" data-annot-text="${n}" value="${escapeHtml(point.text)}" maxlength="500" placeholder="${escapeHtml(__('What to change here'))}">
          <button type="button" class="button button-xs button-outline" data-annot-remove="${n}" aria-label="${escapeHtml(__('Remove this point'))}"><i class="ti ti-x"></i></button>
        </div>`).join('')}
      <div class="flex flex-wrap gap-2">
        <button type="button" class="button button-sm" data-annot-send ${points.length ? '' : 'disabled'}>
          <i class="ti ti-send"></i>
          ${__('Send my remarks')}
        </button>
        <button type="button" class="button button-sm button-outline" data-annot-cancel>${__('Cancel')}</button>
      </div>`;
  };

  layer.addEventListener('click', (event) => {
    const { points } = state.annotation;
    if (points.length >= 8) {
      return;
    }
    readRemarks();
    // Measured on the layer the pins are drawn on, so a point lands where it was clicked.
    const rect = layer.getBoundingClientRect();
    points.push({
      x: Math.min(1, Math.max(0, (event.clientX - rect.left) / rect.width)),
      y: Math.min(1, Math.max(0, (event.clientY - rect.top) / rect.height)),
      t: media.tagName === 'VIDEO' ? Math.round(media.currentTime * 100) / 100 : null,
      text: '',
    });
    draw();
    // The page stays still while points are placed: the next click lands where the picture is seen.
    panel.querySelector(`[data-annot-text="${points.length - 1}"]`)?.focus({ preventScroll: true });
  });

  // The remarks are read from their fields, the only place they are written.
  const readRemarks = () => panel.querySelectorAll('[data-annot-text]').forEach((input) => {
    state.annotation.points[Number(input.dataset.annotText)].text = input.value;
  });

  panel.addEventListener('click', (event) => {
    const remove = event.target.closest('[data-annot-remove]');
    readRemarks();
    if (remove) {
      state.annotation.points.splice(Number(remove.dataset.annotRemove), 1);
      draw();
    } else if (event.target.closest('[data-annot-cancel]')) {
      stopAnnotating();
    } else if (event.target.closest('[data-annot-send]')) {
      const blank = panel.querySelector('[data-annot-text]:placeholder-shown');
      if (!state.annotation.points.some((point) => point.text.trim())) {
        window.toast?.error(escapeHtml(__('Say what to change at each point.')));
        blank?.focus();
        return;
      }
      // Name and email come from the feedback form: it asks for them if they are missing.
      if (!form.reportValidity()) {
        form.scrollIntoView({ behavior: 'smooth', block: 'center' });
        return;
      }
      form.requestSubmit();
    }
  });

  draw();
  card.scrollIntoView({ behavior: 'smooth', block: 'center' });
}

function stopAnnotating() {
  const annotation = state.annotation;
  if (!annotation) {
    return;
  }
  annotation.layer.remove();
  annotation.box.classList.remove('cp-annot-host');
  window.removeEventListener('resize', annotation.fit);
  annotation.panel.remove();
  document.querySelector('[data-feedback-form] [name="message"]')?.setAttribute('required', '');
  state.annotation = null;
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
        error.textContent = __('Invalid or expired approval invitation.');
        error.classList.remove('hidden');
        return;
      }

      form.querySelector('[name="review_token"]').value = reviewToken;

      if (status === 'changes_requested') {
        message.classList.remove('hidden');
        message.required = true;
        if (!message.value.trim()) {
          error.textContent = __('Describe the changes you’re requesting.');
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
      let message = __('Couldn’t save your decision right now.');
      try {
        const error = await response.json();
        message = error.message || message;
      } catch {}
      throw new Error(message);
    }

    state.presentation = await response.json();
    state.reviewNotice = status === 'approved'
      ? __('Approval sent')
      : __('Request sent');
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

// The page renders once the viewer's catalogue is in, like the app does.
loadLocaleCatalog().then(render);
