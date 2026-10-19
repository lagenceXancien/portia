"use client";

import { useEffect, useMemo, useRef, useState } from "react";
import type { Block, Guide } from "./content";
import { groupMeta, guides } from "./content";

const GROUP_STORAGE_KEY = "avatawork-docs-collapsed-groups";
const THEME_STORAGE_KEY = "avatawork-docs-theme";

function readLocalPreference(key: string) {
  try {
    return window.localStorage.getItem(key);
  } catch {
    return null;
  }
}

function writeLocalPreference(key: string, value: string) {
  try {
    window.localStorage.setItem(key, value);
  } catch {
    // Preferences remain optional when file:// storage is restricted.
  }
}

async function copyToClipboard(value: string) {
  if (navigator.clipboard?.writeText) {
    try {
      await navigator.clipboard.writeText(value);
      return;
    } catch {
      // file:// pages do not always expose the async Clipboard API.
    }
  }

  const textarea = document.createElement("textarea");
  textarea.value = value;
  textarea.setAttribute("readonly", "");
  textarea.style.position = "fixed";
  textarea.style.opacity = "0";
  document.body.appendChild(textarea);
  textarea.select();
  document.execCommand("copy");
  textarea.remove();
}

function slugFromHash() {
  if (typeof window === "undefined") return "introduction";
  return window.location.hash.replace(/^#\/?/, "") || "introduction";
}

function searchableText(guide: Guide) {
  return [guide.title, guide.lead, ...guide.keywords, JSON.stringify(guide.sections)]
    .join(" ")
    .normalize("NFD")
    .replace(/[\u0300-\u036f]/g, "")
    .toLowerCase();
}

function BlockView({ block }: { block: Block }) {
  const [copied, setCopied] = useState(false);

  if (block.type === "paragraph") {
    return <p>{block.text}</p>;
  }

  if (block.type === "list") {
    const List = block.ordered ? "ol" : "ul";
    return (
      <List className={block.ordered ? "ordered-list" : undefined}>
        {block.items.map((item) => <li key={item}>{item}</li>)}
      </List>
    );
  }

  if (block.type === "cards") {
    return (
      <div className="card-grid">
        {block.items.map((item) => (
          <div className={`card card-${item.accent || "neutral"}`} key={item.title}>
            <div className="card-title">{item.title}</div>
            <div className="card-description">{item.text}</div>
          </div>
        ))}
      </div>
    );
  }

  if (block.type === "callout") {
    const symbols = { info: "i", success: "✓", warning: "!", danger: "×", neutral: "→" };
    return (
      <aside className={`callout callout-${block.kind}`}>
        <span className="callout-symbol" aria-hidden="true">{symbols[block.kind]}</span>
        <div>
          <div className="callout-title">{block.title}</div>
          <div className="callout-text">{block.text}</div>
        </div>
      </aside>
    );
  }

  if (block.type === "steps") {
    return (
      <ol className="steps-list">
        {block.items.map((item, index) => (
          <li key={item.title}>
            <span className="step-number">{String(index + 1).padStart(2, "0")}</span>
            <div>
              <div className="step-title">{item.title}</div>
              <div className="step-text">{item.text}</div>
            </div>
          </li>
        ))}
      </ol>
    );
  }

  if (block.type === "table") {
    return (
      <div className="table-box" role="region" aria-label="Tableau de référence" tabIndex={0}>
        <table>
          <thead><tr>{block.headers.map((header) => <th key={header}>{header}</th>)}</tr></thead>
          <tbody>
            {block.rows.map((row, rowIndex) => (
              <tr key={`${row[0]}-${rowIndex}`}>
                {row.map((cell, cellIndex) => <td className={cellIndex === 0 ? "table-primary" : undefined} key={`${cell}-${cellIndex}`}>{cell}</td>)}
              </tr>
            ))}
          </tbody>
        </table>
      </div>
    );
  }

  if (block.type === "code") {
    async function copyCode() {
      await copyToClipboard(block.code);
      setCopied(true);
      window.setTimeout(() => setCopied(false), 1400);
    }

    return (
      <div className="code-block">
        <div className="code-head">
          <span>{block.label || "Exemple"}</span>
          <button type="button" onClick={copyCode}>{copied ? "Copié" : "Copier"}</button>
        </div>
        <pre><code>{block.code}</code></pre>
      </div>
    );
  }

  if (block.type === "stats") {
    return (
      <div className="stat-grid">
        {block.items.map((item) => (
          <div className="stat" key={item.label}>
            <div className="stat-label">{item.label}</div>
            <div className="stat-value">{item.value}</div>
            <div className="stat-detail">{item.detail}</div>
          </div>
        ))}
      </div>
    );
  }

  return (
    <div className="tag-list">
      {block.items.map((item) => <span className="tag" key={item}>{item}</span>)}
    </div>
  );
}

export default function DocumentationSite() {
  const [activeSlug, setActiveSlug] = useState("introduction");
  const [query, setQuery] = useState("");
  const [theme, setTheme] = useState<"light" | "dark">("light");
  const [mobileOpen, setMobileOpen] = useState(false);
  const [collapsed, setCollapsed] = useState<string[]>([]);
  const searchRef = useRef<HTMLInputElement>(null);

  useEffect(() => {
    const frame = window.requestAnimationFrame(() => {
      const initial = slugFromHash();
      if (guides.some((guide) => guide.slug === initial)) setActiveSlug(initial);

      const storedTheme = readLocalPreference(THEME_STORAGE_KEY);
      const preferredDark = window.matchMedia("(prefers-color-scheme: dark)").matches;
      setTheme(storedTheme === "dark" || (!storedTheme && preferredDark) ? "dark" : "light");

      try {
        const storedGroups = JSON.parse(readLocalPreference(GROUP_STORAGE_KEY) || "[]");
        if (Array.isArray(storedGroups)) setCollapsed(storedGroups);
      } catch {
        setCollapsed([]);
      }
    });

    return () => window.cancelAnimationFrame(frame);
  }, []);

  useEffect(() => {
    document.documentElement.dataset.theme = theme;
    writeLocalPreference(THEME_STORAGE_KEY, theme);
  }, [theme]);

  useEffect(() => {
    function handleShortcut(event: KeyboardEvent) {
      if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === "k") {
        event.preventDefault();
        searchRef.current?.focus();
      }
      if (event.key === "Escape") {
        setQuery("");
        setMobileOpen(false);
      }
    }
    window.addEventListener("keydown", handleShortcut);
    return () => window.removeEventListener("keydown", handleShortcut);
  }, []);

  const activeGuide = guides.find((guide) => guide.slug === activeSlug) || guides[0];
  const activeIndex = guides.indexOf(activeGuide);
  const activeGroup = groupMeta.find((group) => group.id === activeGuide.group);

  const results = useMemo(() => {
    const normalized = query.trim().normalize("NFD").replace(/[\u0300-\u036f]/g, "").toLowerCase();
    if (!normalized) return [];
    return guides.filter((guide) => searchableText(guide).includes(normalized)).slice(0, 7);
  }, [query]);

  function chooseGuide(slug: string) {
    setActiveSlug(slug);
    setQuery("");
    setMobileOpen(false);
    try {
      window.history.replaceState(null, "", `#${slug}`);
    } catch {
      window.location.hash = slug;
    }
    window.scrollTo({ top: 0, behavior: "smooth" });
  }

  function toggleGroup(group: string) {
    setCollapsed((current) => {
      const next = current.includes(group) ? current.filter((item) => item !== group) : [...current, group];
      writeLocalPreference(GROUP_STORAGE_KEY, JSON.stringify(next));
      return next;
    });
  }

  const previous = guides[activeIndex - 1];
  const next = guides[activeIndex + 1];

  return (
    <div className="site-root">
      <header className="topbar">
        <button className="mobile-menu-button" type="button" onClick={() => setMobileOpen((open) => !open)} aria-label="Ouvrir le menu" aria-expanded={mobileOpen}>☰</button>
        <button className="brand" type="button" onClick={() => chooseGuide("introduction")} aria-label="Accueil de la documentation">
          <span className="brand-mark">AW</span>
          <span className="brand-copy">Documentation <em>· Avatawork</em><span className="version">v4.1.1</span></span>
        </button>

        <div className="topbar-actions">
          <div className="search-wrap">
            <span className="search-icon" aria-hidden="true">⌕</span>
            <input ref={searchRef} value={query} onChange={(event) => setQuery(event.target.value)} type="search" placeholder="Rechercher dans la documentation…" aria-label="Rechercher dans la documentation" />
            <kbd>Ctrl K</kbd>
            {query && (
              <div className="search-results" role="listbox">
                {results.length ? results.map((guide) => (
                  <button type="button" className="search-result" onClick={() => chooseGuide(guide.slug)} key={guide.slug}>
                    <span className="search-result-title">{guide.title}</span>
                    <span>{guide.lead}</span>
                  </button>
                )) : <div className="search-empty">Aucun guide ne correspond à cette recherche.</div>}
              </div>
            )}
          </div>
          <button className="icon-button" type="button" onClick={() => setTheme(theme === "light" ? "dark" : "light")} aria-label={theme === "light" ? "Activer le mode sombre" : "Activer le mode clair"}>{theme === "light" ? "☾" : "☀"}</button>
          <button className="icon-button print-button" type="button" onClick={() => window.print()} aria-label="Imprimer ce guide">⎙</button>
        </div>
      </header>

      <div className="shell">
        <button className={`sidebar-overlay ${mobileOpen ? "open" : ""}`} type="button" aria-label="Fermer le menu" onClick={() => setMobileOpen(false)} />
        <aside className={`sidebar ${mobileOpen ? "open" : ""}`} aria-label="Navigation de la documentation">
          <div className="sidebar-intro">
            <span className="status-dot" />
            <div><strong>Guide complet</strong><span>{guides.length} articles · français</span></div>
          </div>
          {groupMeta.map((group) => {
            const groupGuides = guides.filter((guide) => guide.group === group.id);
            const isCollapsed = collapsed.includes(group.id);
            return (
              <div className="nav-section" key={group.id}>
                <button className="nav-section-title" type="button" onClick={() => toggleGroup(group.id)} aria-expanded={!isCollapsed}>
                  <span>{group.label}</span><span className="nav-collapse">{isCollapsed ? "+" : "−"}</span>
                </button>
                {!isCollapsed && groupGuides.map((guide) => (
                  <button type="button" className={`nav-item ${activeGuide.slug === guide.slug ? "active" : ""}`} onClick={() => chooseGuide(guide.slug)} key={guide.slug}>
                    <span className="nav-marker" aria-hidden="true" />
                    <span>{guide.title}</span>
                    <span className="nav-number">{guide.number}</span>
                  </button>
                ))}
              </div>
            );
          })}
          <div className="sidebar-footer">
            <span>Dernière mise à jour</span>
            <strong>22 juillet 2026</strong>
          </div>
        </aside>

        <main className="main-content" id="contenu">
          <article className="guide" key={activeGuide.slug}>
            <header className="guide-header">
              <div className="guide-eyebrow"><span />{activeGroup?.label} · Guide {activeGuide.number}</div>
              <h1>{activeGuide.title}</h1>
              <p className="guide-lead">{activeGuide.lead}</p>
              <div className="guide-meta">
                <span>{activeGuide.readingTime} de lecture</span>
                <span>Version 4.1.1</span>
                <span>Français</span>
              </div>
            </header>

            <nav className="on-this-page" aria-label="Sur cette page">
              <span>Sur cette page</span>
              {activeGuide.sections.map((section, index) => (
                <a key={section.title} href={`#${activeGuide.slug}-section-${index + 1}`}>{section.title}</a>
              ))}
            </nav>

            {activeGuide.sections.map((section, sectionIndex) => (
              <section className="content-section" id={`${activeGuide.slug}-section-${sectionIndex + 1}`} key={section.title}>
                <h2><span className="section-index">{String(sectionIndex + 1).padStart(2, "0")}</span>{section.title}</h2>
                <div className="section-blocks">
                  {section.blocks.map((block, blockIndex) => <BlockView block={block} key={`${block.type}-${blockIndex}`} />)}
                </div>
              </section>
            ))}

            <footer className="guide-footer">
              <div className="adaptation-note">
                <span className="adaptation-mark">AW</span>
                <div>
                  <strong>Documentation Avatawork 4.1.1</strong>
                  <p>La référence française pour utiliser, administrer, installer et étendre Avatawork. Son contenu est vérifié contre le produit, ses contrats et ses guides techniques.</p>
                </div>
              </div>
              <div className="pager">
                {previous ? <button type="button" onClick={() => chooseGuide(previous.slug)}><span>← Guide précédent</span><strong>{previous.title}</strong></button> : <span />}
                {next ? <button className="next" type="button" onClick={() => chooseGuide(next.slug)}><span>Guide suivant →</span><strong>{next.title}</strong></button> : <span />}
              </div>
            </footer>
          </article>
        </main>
      </div>
    </div>
  );
}
