"use strict";

const root = document.documentElement;
const themeStorageKey = "avatawork-theme";
const darkPreference = window.matchMedia("(prefers-color-scheme: dark)");

function storedTheme() {
  try {
    const value = window.localStorage.getItem(themeStorageKey);
    return value === "light" || value === "dark" ? value : null;
  } catch {
    return null;
  }
}

function setTheme(theme, persist) {
  const safeTheme = theme === "dark" ? "dark" : "light";
  root.dataset.theme = safeTheme;

  if (persist) {
    try {
      window.localStorage.setItem(themeStorageKey, safeTheme);
    } catch {
      // The visual preference remains active even when storage is unavailable.
    }
  }

  document.querySelectorAll("[data-theme-toggle]").forEach((button) => {
    const isDark = safeTheme === "dark";
    button.setAttribute("aria-pressed", isDark ? "true" : "false");
    button.setAttribute(
      "aria-label",
      isDark ? button.dataset.labelLight : button.dataset.labelDark
    );
  });
}

setTheme(storedTheme() || (darkPreference.matches ? "dark" : "light"), false);

function cookieValue(name) {
  if (!name) {
    return null;
  }

  const prefix = `${name}=`;
  const item = document.cookie
    .split(";")
    .map((part) => part.trim())
    .find((part) => part.startsWith(prefix));

  if (!item) {
    return null;
  }

  const encoded = item.slice(prefix.length);
  try {
    return decodeURIComponent(encoded);
  } catch {
    return null;
  }
}

function announce(message) {
  const status = document.querySelector("[data-global-status]");
  if (status) {
    status.textContent = message;
  }
}

function csrfCookieName() {
  return document
    .querySelector('meta[name="avatawork-csrf-cookie"]')
    ?.getAttribute("content");
}

async function submitLogout(form) {
  const button = form.querySelector('button[type="submit"]');
  const token = cookieValue(csrfCookieName());
  const errorMessage = form.dataset.errorMessage || "";

  if (!token) {
    announce(errorMessage);
    return;
  }

  if (button) {
    button.disabled = true;
  }

  try {
    const response = await window.fetch(form.action, {
      method: "POST",
      credentials: "same-origin",
      redirect: "follow",
      headers: {
        Accept: "text/html",
        "X-CSRF-Token": token,
      },
    });

    if (!response.ok) {
      throw new Error("logout-rejected");
    }

    const destination = new URL(response.redirected ? response.url : "/", window.location.origin);
    window.location.assign(
      destination.origin === window.location.origin ? destination.href : "/"
    );
  } catch {
    if (button) {
      button.disabled = false;
    }
    announce(errorMessage);
  }
}

document.addEventListener("DOMContentLoaded", () => {
  setTheme(root.dataset.theme, false);

  document.querySelectorAll("[data-theme-toggle]").forEach((button) => {
    button.addEventListener("click", () => {
      setTheme(root.dataset.theme === "dark" ? "light" : "dark", true);
    });
  });

  document.querySelectorAll("[data-logout-form]").forEach((form) => {
    form.addEventListener("submit", (event) => {
      event.preventDefault();
      submitLogout(form);
    });
  });

  document.addEventListener("click", (event) => {
    document.querySelectorAll("details.aw-popover[open]").forEach((details) => {
      if (!details.contains(event.target)) {
        details.removeAttribute("open");
      }
    });
  });

  document.addEventListener("keydown", (event) => {
    if (event.key !== "Escape") {
      return;
    }

    document.querySelectorAll("details.aw-popover[open]").forEach((details) => {
      details.removeAttribute("open");
      details.querySelector("summary")?.focus();
    });
  });
});

darkPreference.addEventListener?.("change", (event) => {
  if (!storedTheme()) {
    setTheme(event.matches ? "dark" : "light", false);
  }
});
