"use strict";

const { invoke } = window.__TAURI__.core;
const { listen } = window.__TAURI__.event;

const $ = (id) => document.getElementById(id);
let state = null;

function clock(ms) {
  const s = Math.max(0, Math.ceil(ms / 1000));
  return `${Math.floor(s / 60)}:${String(s % 60).padStart(2, "0")}`;
}

function isError(msg) {
  return /impossible|refusé|expiré|retiré/i.test(msg || "");
}

function render(s) {
  state = s;
  $("computer").textContent = s.computer_name;
  for (const v of document.querySelectorAll("[data-version]")) v.textContent = `Version ${s.version}`;
  for (const name of ["not_linked", "pairing", "linked"]) $(`screen-${name}`).hidden = s.screen !== name;

  if (s.screen === "linked") {
    $("status-dot").className = "dot " + (s.online ? "on" : "off");
    $("status").classList.toggle("offline", !s.online);
    $("status-text").textContent = s.online
      ? s.account_name ? `Relié au compte de ${s.account_name}` : "Relié à Portia"
      : "Hors ligne, nouvel essai…";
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
  }
  updateTimer();
}

function updateTimer() {
  if (state && state.screen === "pairing") {
    $("pair-sub").textContent = state.pairing
      ? `Ce code expire dans ${clock(state.pairing.expires_at_ms - Date.now())}.`
      : "Préparation du code…";
  }
}

function showServerError(e) {
  const help = $("server-help");
  help.textContent = String(e);
  help.classList.add("error");
  $("advanced").open = true;
}

function wire() {
  $("btn-open").addEventListener("click", () => invoke("open_portia"));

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
  setInterval(updateTimer, 1000);
}

start();
