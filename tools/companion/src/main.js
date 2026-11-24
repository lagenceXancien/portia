"use strict";

const { invoke } = window.__TAURI__.core;
const { listen } = window.__TAURI__.event;

const $ = (id) => document.getElementById(id);
let state = null;
let tick = null;

const KIND_LABEL = {
  list_folder: "Liste d’un dossier",
  read_file: "Lecture d’un fichier",
  write_file: "Écriture d’un fichier",
  run_command: "Commande",
};
const STATUS_LABEL = { done: "Fait", refused: "Refusé", failed: "Échec" };

function el(tag, attrs = {}, ...children) {
  const node = document.createElement(tag);
  for (const [k, v] of Object.entries(attrs)) {
    if (k === "class") node.className = v;
    else if (k === "text") node.textContent = v;
    else node.setAttribute(k, v);
  }
  for (const c of children) node.append(c);
  return node;
}

function folderIcon() {
  const wrap = el("span", { class: "folder-icon", "aria-hidden": "true" });
  wrap.innerHTML =
    '<svg viewBox="0 0 24 24"><path d="M3.5 7.5a2 2 0 0 1 2-2h4l2 2.2h7a2 2 0 0 1 2 2v7.8a2 2 0 0 1-2 2h-13a2 2 0 0 1-2-2z" stroke-linejoin="round"/></svg>';
  return wrap;
}

function clock(ms) {
  const s = Math.max(0, Math.ceil(ms / 1000));
  return `${Math.floor(s / 60)}:${String(s % 60).padStart(2, "0")}`;
}

function hhmm(iso) {
  const d = new Date(iso);
  if (isNaN(d)) return "";
  return d.toLocaleTimeString("fr-FR", { hour: "2-digit", minute: "2-digit" });
}

function isError(msg) {
  return /impossible|refusé|expiré|retiré|n'est pas|n’est pas/i.test(msg || "");
}

// ------------------------------------------------------------------ render

function render(s) {
  state = s;
  $("computer").textContent = s.computer_name;
  $("version").textContent = `Version ${s.version}`;
  for (const name of ["not_linked", "pairing", "linked"]) {
    $(`screen-${name}`).hidden = s.screen !== name;
  }
  if (s.screen === "not_linked") renderNotLinked(s);
  if (s.screen === "pairing") renderPairing(s);
  if (s.screen === "linked") renderLinked(s);
  renderApproval(s);
  if (s.screen !== "linked") $("confirm-unlink").hidden = true;
  updateTimers();
}

function renderNotLinked(s) {
  const notice = $("notice-not_linked");
  notice.hidden = !s.message;
  notice.textContent = s.message || "";
  notice.classList.toggle("error", isError(s.message));
  const input = $("server-url");
  if (document.activeElement !== input) input.value = s.server_url;
  if (s.server_url !== s.default_server) $("advanced").open = true;
  $("btn-link").disabled = false;
}

function renderPairing(s) {
  $("pair-code").textContent = s.pairing ? s.pairing.code : "····-····";
  $("btn-reopen").hidden = !s.pairing;
}

function renderLinked(s) {
  const online = s.online;
  $("status-dot").className = "dot " + (online ? "on" : "off");
  $("status").classList.toggle("offline", !online);
  $("status-text").textContent = online
    ? s.account_name ? `Relié au compte de ${s.account_name}` : "Relié à Portia"
    : "Hors ligne, nouvel essai…";

  const notice = $("notice-linked");
  notice.hidden = !s.message;
  notice.textContent = s.message || "";

  const list = $("folders");
  list.replaceChildren();
  for (const f of s.folders) {
    const remove = el("button", { class: "remove", text: "Retirer", "aria-label": `Retirer le dossier ${f.label}` });
    remove.addEventListener("click", () => invoke("remove_folder", { path: f.path }));
    const path = el("div", { class: "folder-path", title: f.path }, el("bdi", { text: f.path }));
    list.append(
      el("li", {}, folderIcon(), el("div", { class: "folder-text" }, el("div", { class: "folder-label", text: f.label }), path), remove)
    );
  }
  $("folders-empty").textContent = s.folders.length
    ? "Portia ne peut agir que dans ces dossiers et ce qu’ils contiennent."
    : "Portia ne peut agir que dans les dossiers que vous ajoutez ici. Pour l’instant, aucun n’est autorisé.";
  $("folder-count").textContent = s.folders.length ? String(s.folders.length) : "";

  const rules = $("rules");
  rules.replaceChildren();
  $("rules-empty").hidden = s.rules.length > 0;
  $("rule-count").textContent = s.rules.length ? String(s.rules.length) : "";
  for (const r of s.rules) {
    const remove = el("button", { class: "remove", text: "Retirer", "aria-label": `Retirer l’autorisation : ${r.label}` });
    remove.addEventListener("click", () => invoke("remove_rule", { kind: r.kind, key: r.key }));
    const detail = el("div", { class: "folder-path", title: r.detail, "data-expires": r.expires_at_ms || "" });
    detail.textContent = ruleDetail(r);
    rules.append(
      el("li", {}, el("div", { class: "folder-text" }, el("div", { class: "folder-label", text: r.label }), detail), remove)
    );
  }

  const act = $("activity");
  act.replaceChildren();
  $("activity-empty").hidden = s.activity.length > 0;
  for (const a of s.activity) act.append(activityRow(a));
}

function ruleDetail(r) {
  if (!r.expires_at_ms) return r.detail;
  const min = Math.max(1, Math.ceil((r.expires_at_ms - Date.now()) / 60000));
  return `Encore ${min} min · ${r.detail}`;
}

// Inline errors under a row, kept across re-renders for a few seconds.
const rowErrors = new Map();

function activityRow(a) {
  const status = a.undone ? "undone" : a.status;
  const li = el(
    "li",
    {},
    el("span", { class: "a-time", text: hhmm(a.time) }),
    el("span", { class: "a-kind", text: KIND_LABEL[a.kind] || "Action inconnue" }),
    el("span", { class: `chip ${status}`, text: a.undone ? "Annulé" : STATUS_LABEL[a.status] || a.status })
  );
  // The summary reads better than the raw command; the raw text stays in the tooltip.
  li.append(
    a.summary
      ? el("span", { class: "a-target a-summary", text: a.summary, title: a.target })
      : el("span", { class: "a-target", text: a.target, title: a.target })
  );
  if (a.status === "done" && a.note) li.append(el("span", { class: "a-note", text: a.note }));
  if (a.status !== "done" && a.detail) li.append(el("span", { class: "a-detail", text: a.detail }));

  if (a.status === "done" && a.path && a.action_id) {
    const tools = el("div", { class: "a-tools" });
    const tool = (label, fn, aria) => {
      const b = el("button", { text: label, "aria-label": aria });
      b.addEventListener("click", async () => {
        b.disabled = true;
        rowErrors.delete(a.action_id);
        try {
          await fn();
        } catch (e) {
          rowErrors.set(a.action_id, { text: String(e), until: Date.now() + 8000 });
          if (state) render(state);
        }
        b.disabled = false;
      });
      tools.append(b);
    };
    const name = a.path.split("\\").pop();
    if (!a.is_folder) tool("Ouvrir", () => invoke("open_item", { actionId: a.action_id, reveal: false }), `Ouvrir ${name}`);
    tool("Afficher", () => invoke("open_item", { actionId: a.action_id, reveal: true }), `Afficher ${name}`);
    if (a.undo && !a.undone) tool("Annuler", () => invoke("undo_action", { actionId: a.action_id }), `Annuler l’écriture de ${name}`);
    li.append(tools);
  }
  const err = rowErrors.get(a.action_id);
  if (err && err.until > Date.now()) li.append(el("span", { class: "a-error", text: err.text }));
  return li;
}

function renderApproval(s) {
  const a = s.approval;
  const layer = $("approval");
  if (!a) {
    layer.hidden = true;
    layer.dataset.id = "";
    return;
  }
  const fresh = layer.dataset.id !== a.id;
  layer.dataset.id = a.id;
  layer.hidden = false;
  $("ap-title").textContent = a.title;
  $("ap-summary").hidden = !a.summary;
  $("ap-summary").textContent = a.summary || "";
  const always = $("ap-always");
  always.hidden = !a.third;
  always.textContent = a.third || "";
  always.title = a.third_hint ? `${a.third} : ${a.third_hint}` : "";
  $("ap-conv-row").hidden = !a.conversation;
  $("ap-conv").textContent = a.conversation || "";
  $("ap-path-row").hidden = !a.path;
  $("ap-path").textContent = a.path || "";
  $("ap-cwd-row").hidden = !a.cwd;
  $("ap-cwd").textContent = a.cwd || "";
  $("ap-replaces").hidden = !a.replaces;
  if (a.kind === "write_file") {
    $("ap-raw-label").textContent = "Voir le contenu";
    $("ap-pre-label").textContent = a.preview_truncated ? "Début du contenu (4 premiers Ko)" : "";
    $("ap-pre").textContent = a.preview || "(fichier vide)";
  } else {
    $("ap-raw-label").textContent = "Voir la commande";
    $("ap-pre-label").textContent = "Commande PowerShell";
    $("ap-pre").textContent = a.command || "";
  }
  $("ap-pre-label").hidden = !$("ap-pre-label").textContent;
  if (fresh) {
    // Readable sentence first; the raw text is one click away, or shown when there is no sentence.
    $("ap-raw").open = !a.summary;
    // The window jumps to the front while the person may be typing elsewhere:
    // no button holds the focus, and both wake up after a short pause so a
    // stray Space or Enter cannot answer for them.
    $("ap-pre").scrollTop = 0;
    if (document.activeElement) document.activeElement.blur();
    setChoices(true);
    clearTimeout(renderApproval.arm);
    renderApproval.arm = setTimeout(() => setChoices(false), 1200);
  }
}

function updateTimers() {
  if (!state) return;
  const now = Date.now();
  // A conversation grant ran out: fetch the state again so it leaves the list.
  if (state.rules.some((r) => r.expires_at_ms && r.expires_at_ms < now)) invoke("get_state").then(render);
  if (state.screen === "pairing") {
    $("pair-sub").textContent = state.pairing
      ? `Ce code expire dans ${clock(state.pairing.expires_at_ms - now)}.`
      : "Préparation du code…";
  }
  if (state.approval) {
    $("ap-countdown").textContent = `Sans réponse, refus automatique dans ${clock(state.approval.deadline_ms - now)}.`;
  }
}

// ----------------------------------------------------------------- actions

function setChoices(disabled) {
  for (const id of ["ap-allow", "ap-refuse", "ap-always"]) $(id).disabled = disabled;
}

function answer(choice) {
  const a = state && state.approval;
  if (!a) return;
  setChoices(true);
  invoke("answer_approval", { id: a.id, choice });
}

function wire() {
  $("btn-link").addEventListener("click", async () => {
    $("btn-link").disabled = true;
    const input = $("server-url");
    if (input.value.trim() !== state.server_url) {
      try {
        await invoke("set_server_url", { url: input.value });
      } catch (e) {
        showServerError(e);
        $("btn-link").disabled = false;
        return;
      }
    }
    invoke("start_pairing");
  });

  $("server-form").addEventListener("submit", async (ev) => {
    ev.preventDefault();
    try {
      await invoke("set_server_url", { url: $("server-url").value });
      const help = $("server-help");
      help.classList.remove("error");
      help.textContent = "Adresse enregistrée.";
    } catch (e) {
      showServerError(e);
    }
  });

  $("btn-cancel").addEventListener("click", () => invoke("cancel_pairing"));
  $("btn-reopen").addEventListener("click", () => invoke("reopen_verify"));

  $("btn-add").addEventListener("click", async () => {
    const err = $("folder-error");
    err.hidden = true;
    try {
      await invoke("add_folder");
    } catch (e) {
      err.textContent = String(e);
      err.hidden = false;
    }
  });

  $("btn-unlink").addEventListener("click", () => {
    $("confirm-unlink").hidden = false;
    $("unlink-no").focus();
  });
  $("unlink-no").addEventListener("click", () => ($("confirm-unlink").hidden = true));
  $("unlink-yes").addEventListener("click", async () => {
    $("unlink-yes").disabled = true;
    await invoke("unlink");
    $("unlink-yes").disabled = false;
    $("confirm-unlink").hidden = true;
  });

  $("ap-allow").addEventListener("click", () => answer("allow"));
  $("ap-refuse").addEventListener("click", () => answer("refuse"));
  $("ap-always").addEventListener("click", () => answer("always"));

  document.addEventListener("keydown", (ev) => {
    if (ev.key === "Escape" && !$("confirm-unlink").hidden) $("confirm-unlink").hidden = true;
  });
  // No browser context menu in a desktop app.
  document.addEventListener("contextmenu", (ev) => {
    if (!ev.target.closest("input, pre, dd")) ev.preventDefault();
  });
}

function showServerError(e) {
  const help = $("server-help");
  help.textContent = String(e);
  help.classList.add("error");
  $("advanced").open = true;
}

async function start() {
  wire();
  await listen("state", (ev) => render(ev.payload));
  render(await invoke("get_state"));
  tick = setInterval(updateTimers, 1000);
}

start();
