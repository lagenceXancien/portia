import assert from "node:assert/strict";
import { readFile } from "node:fs/promises";
import test from "node:test";

const root = new URL("../", import.meta.url);

test("publishes the complete French Avatawork documentation corpus", async () => {
  const [content, extended] = await Promise.all([
    readFile(new URL("app/content.ts", root), "utf8"),
    readFile(new URL("app/content-extended.ts", root), "utf8"),
  ]);
  const corpus = `${content}\n${extended}`;

  assert.match(corpus, /Introduction à Avatawork/);
  assert.match(corpus, /Chat temporaire/i);
  assert.match(corpus, /Visual Studio/);
  assert.match(corpus, /usage.*facturation/i);
  assert.match(corpus, /Prérequis et installation/);
  assert.match(corpus, /Environnement local complet/);
  assert.match(corpus, /Développer un plugin/);
  assert.match(corpus, /Développer un thème et utiliser Twig/);
  assert.match(corpus, /Apache, Nginx, proxy et streaming/);
  assert.match(corpus, /Sécurité, confidentialité et données/);
  assert.match(corpus, /Clés BYOK de l’espace/);
  assert.match(corpus, /Paiements, webhooks et attribution/);
  assert.match(corpus, /Recherche, ingestion et connecteurs/);
  assert.match(corpus, /API REST/);
  const guideCount = (corpus.match(/\n\s*slug:\s*"/g) ?? []).length;
  assert.equal(guideCount, 49);
});

test("keeps the doctrine-inspired navigation and accessibility contracts", async () => {
  const [page, css, layout] = await Promise.all([
    readFile(new URL("app/page.tsx", root), "utf8"),
    readFile(new URL("app/globals.css", root), "utf8"),
    readFile(new URL("app/layout.tsx", root), "utf8"),
  ]);

  assert.match(page, /Ctrl/);
  assert.match(page, /Recherche/);
  assert.match(page, /localStorage/);
  assert.match(page, /aria-label/);
  assert.match(css, /prefers-reduced-motion/);
  assert.match(css, /@media print/);
  assert.match(css, /--text-primary:\s*#0a0a0a/i);
  assert.match(layout, /lang="fr"/);
  assert.match(layout, /Documentation Avatawork/);
});

test("computes the visible article count from the corpus", async () => {
  const page = await readFile(new URL("app/page.tsx", root), "utf8");

  assert.match(page, /\{guides\.length\} articles/);
  assert.doesNotMatch(page, /28 articles/);
});
