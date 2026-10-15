import assert from "node:assert/strict";
import { readFile } from "node:fs/promises";
import test from "node:test";

const offline = new URL("../Documentation-Avatawork.html", import.meta.url);

test("produces a self-contained documentation file", async () => {
  const html = await readFile(offline, "utf8");

  assert.match(html, /^<!doctype html>/i);
  assert.match(html, /Documentation Avatawork 4\.1\.1/);
  assert.match(html, /name="avatawork-guide-count" content="49"/);
  assert.match(html, /Environnement local complet/);
  assert.match(html, /Développer un plugin/);
  assert.match(html, /Paiements, webhooks et attribution/);
  assert.match(html, /<style>[\s\S]+<\/style>/);
  assert.match(html, /<script>[\s\S]+<\/script>/);
  assert.doesNotMatch(html, /<script[^>]+\ssrc=/i);
  assert.doesNotMatch(html, /<link[^>]+rel=["']stylesheet["']/i);
  assert.doesNotMatch(html, /type=["']module["']/i);
});
