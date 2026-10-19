import { readFile, writeFile } from "node:fs/promises";
import { fileURLToPath } from "node:url";

const root = fileURLToPath(new URL("../", import.meta.url));
const javascript = await readFile(new URL("../offline-build/app.js", import.meta.url), "utf8");
const stylesheet = await readFile(new URL("../offline-build/style.css", import.meta.url), "utf8");
const content = await Promise.all([
  readFile(new URL("../app/content.ts", import.meta.url), "utf8"),
  readFile(new URL("../app/content-extended.ts", import.meta.url), "utf8"),
]);
const guideCount = content
  .flatMap((source) => source.match(/^\s{4}slug:\s*"/gm) ?? [])
  .length;
const output = new URL("../Documentation-Avatawork.html", import.meta.url);

const html = `<!doctype html>
<html lang="fr" data-theme="light">
  <head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="description" content="Documentation complète d’Avatawork 4.1.1, consultable hors ligne.">
    <meta name="color-scheme" content="light dark">
    <meta name="avatawork-guide-count" content="${guideCount}">
    <title>Documentation Avatawork 4.1.1</title>
    <style>${stylesheet.replaceAll("</style", "<\\/style")}</style>
  </head>
  <body>
    <div id="documentation-root"></div>
    <script>${javascript.replaceAll("</script", "<\\/script")}</script>
  </body>
</html>
`;

await writeFile(output, html, "utf8");
console.log(`Documentation hors ligne générée : ${root}Documentation-Avatawork.html`);
