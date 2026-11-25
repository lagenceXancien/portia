"use strict";

const { invoke } = window.__TAURI__.core;
const { listen } = window.__TAURI__.event;

const $ = (id) => document.getElementById(id);
const PAIRING_MS = 10 * 60 * 1000;
let state = null;

function clock(ms) {
  const s = Math.max(0, Math.ceil(ms / 1000));
  return s >= 60 ? `${Math.ceil(s / 60)} min` : `${s} s`;
}

function isError(msg) {
  return /impossible|refusé|expiré|retiré/i.test(msg || "");
}

function initials(name) {
  const parts = String(name || "").trim().split(/\s+/).filter(Boolean);
  return ((parts[0] || "?")[0] + (parts.length > 1 ? parts[parts.length - 1][0] : "")).toUpperCase();
}

/** The status in the head: lime when linked and online, grey otherwise. */
function head(s) {
  const linked = s.screen === "linked";
  $("state-dot").className = "dot" + (linked && s.online ? " on" : "");
  $("state-text").textContent = linked ? (s.online ? "Relié" : "Hors ligne")
    : s.screen === "pairing" ? "En attente" : "Pas relié";
}

function render(s) {
  state = s;
  head(s);
  $("version").textContent = `v${s.version}`;
  for (const name of ["not_linked", "pairing", "linked"]) $(`screen-${name}`).hidden = s.screen !== name;

  const linked = s.screen === "linked";
  $("btn-unlink").hidden = !linked;
  $("computer").textContent = linked ? "" : s.computer_name;
  $("computer").hidden = linked;

  if (linked) {
    $("who").hidden = !s.online;
    $("offline").hidden = s.online;
    $("btn-retry").hidden = s.online;
    $("who-initials").textContent = initials(s.account_name || "Portia");
    $("who-name").textContent = s.account_name || "Relié à Portia";
    $("who-sub").textContent = `Cet ordinateur · ${s.computer_name}`;
  } else {
    $("confirm-unlink").hidden = true;
  }

  if (s.screen === "not_linked") {
    const notice = $("notice");
    notice.hidden = !s.message;
    notice.textContent = s.message || "";
    notice.classList.toggle("error", isError(s.message));
    const input = $("server-url");
    if (document.activeElement !== input) input.value = s.server_url;
    if (s.server_url !== s.default_server) $("advanced").open = true;
    $("btn-link").disabled = false;
  }

  if (s.screen === "pairing") {
    $("pair-code").textContent = s.pairing ? s.pairing.code : "····-····";
    $("btn-reopen").hidden = !s.pairing;
    $("btn-copy").hidden = !s.pairing;
  }
  updateTimer();
}

function updateTimer() {
  if (!state || state.screen !== "pairing") return;
  if (!state.pairing) {
    $("pair-sub").textContent = "Préparation du code…";
    $("pair-bar").style.width = "100%";
    return;
  }
  const left = state.pairing.expires_at_ms - Date.now();
  $("pair-sub").textContent = `Expire dans ${clock(left)}`;
  $("pair-bar").style.width = `${Math.max(0, Math.min(100, (left / PAIRING_MS) * 100))}%`;
}

function showServerError(e) {
  const help = $("server-help");
  help.textContent = String(e);
  help.classList.add("error");
  $("advanced").open = true;
}

async function loadAutostart() {
  try {
    $("autostart").checked = await invoke("get_autostart");
  } catch {
    $("autostart-row").hidden = true;
  }
}

function wire() {
  $("btn-open").addEventListener("click", () => invoke("open_portia"));
  $("btn-retry").addEventListener("click", async () => {
    $("btn-retry").disabled = true;
    await invoke("retry_now").catch(() => {});
    $("btn-retry").disabled = false;
  });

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
  $("btn-copy").addEventListener("click", async () => {
    try {
      await navigator.clipboard.writeText(state.pairing.code);
      $("btn-copy").textContent = "Copié";
      setTimeout(() => ($("btn-copy").textContent = "Copier"), 1500);
    } catch {
      // The code stays selectable by hand.
    }
  });

  $("autostart").addEventListener("change", async (ev) => {
    try {
      ev.target.checked = await invoke("set_autostart", { on: ev.target.checked });
    } catch {
      ev.target.checked = !ev.target.checked;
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

  document.addEventListener("keydown", (ev) => {
    if (ev.key === "Escape") $("confirm-unlink").hidden = true;
  });
  // No browser context menu in a desktop app.
  document.addEventListener("contextmenu", (ev) => {
    if (!ev.target.closest("input")) ev.preventDefault();
  });
}

async function start() {
  wire();
  await listen("state", (ev) => render(ev.payload));
  render(await invoke("get_state"));
  loadAutostart();
  setInterval(updateTimer, 1000);
}

start();
