# Design QA — Dashboard scrollbar alignment

- Source visual truth: `C:/Users/YVESSI~1/AppData/Local/Temp/codex-clipboard-e5fcee7e-9220-42be-bde7-ce5b8fb5badb.png`
- Implementation screenshot: `C:/Users/YvesSIENI/Documents/Avatawork/var/qa/layout-scrollbar-after.png`
- Viewport: 1919 × 887 CSS px
- Source pixels: 1919 × 887
- Implementation pixels: 1919 × 887
- Device scale factor: browser-reported 1.25; both captures compared at identical pixel dimensions, without resampling
- State: authenticated Avatawork dashboard, dark mode, right utility sidebar closed

## Full-view comparison

The source capture places the dashboard scroll track around x=1435, leaving roughly 484 px of unused layout space on the right. The corrected implementation places the scroll track at the viewport edge, x=1919. Runtime measurements show `#content` from x=256 to x=1919 and the closed `#sidebar` using `margin-inline-end: -384px`.

## Focused comparison

A separate crop was not needed: the defect concerns a full-height, high-contrast scrollbar whose horizontal position is unambiguous in both complete captures. Typography, colors, assets, copy, component spacing, and content were not intentionally changed.

## Findings and iteration history

- Earlier P1: the CSS bundle came from a branch whose sidebar token was `lg:-me-96`, while the restored template uses `-me-96`. The closed 24rem sidebar therefore remained in flex layout and shortened the scrolling content region.
- Fix: rebuilt the Vite assets from the current `origin/main`-based worktree and cleared/warmed the application cache.
- Post-fix evidence: the loaded stylesheet is `assets/style-BJx1fVii.css`; it contains both `-me-96` and `group-data-sidebar/html:me-0`. At 1919 × 887, `#content.right` is 1919 and the scrollbar is visually flush with the right edge.
- Residual P0/P1/P2 findings: none for the reported layout defect.

## Required fidelity surfaces

- Fonts and typography: unchanged.
- Spacing and layout rhythm: corrected; the scroll container now uses the full area to the right of the 256 px primary navigation.
- Colors and visual tokens: unchanged.
- Image quality and asset fidelity: unchanged; Avatawork brand assets remain intact.
- Copy and content: unchanged.

## Browser checks

- Dashboard rendered in the authenticated Chrome session.
- The scroll container was measured at the original screenshot viewport.
- The page remained vertically scrollable (`scrollHeight` 1594, `clientHeight` 887).
- No application-origin console error was introduced. The only captured messages were pre-existing Chrome extension listener errors from the prior Microsoft page.

## Final result

final result: passed

---

# Design QA — Microsoft navigation icon

- Source visual truth: `C:/Users/YVESSI~1/AppData/Local/Temp/codex-clipboard-5a66758c-50d3-410e-a0a4-ae3eca421713.png`
- Implementation screenshot: `C:/Users/YvesSIENI/Documents/Avatawork/var/qa/microsoft-navigation-icon.jpg`
- State: authenticated Avatawork workspace, dark mode, Microsoft item active

## Focused comparison

- Resolved P1: the active Microsoft entry reserved the icon slot but rendered no glyph because its requested Tabler asset was absent from the generated icon bundle.
- Fix: the navigation now uses the available Tabler `brand-windows` glyph, while SharePoint actions use the closest available `brand-office` glyph.
- Post-fix evidence: the Microsoft icon renders at 18 × 18 px in the existing 24 px navigation icon container, aligned with Accueil and Bibliothèque.
- Residual P0/P1/P2 findings: none for the navigation item.

## Final result

final result: passed

---

# Design QA — Microsoft onboarding cards on separate rows

- Source visual truth: `C:/Users/YVESSI~1/AppData/Local/Temp/codex-clipboard-66c0aeb2-0e74-477f-a2c1-54f290732332.png`
- Validated route: `http://avatawork.localhost/app/workspace/microsoft`
- Desktop viewport: 1536 × 695 CSS px
- State: authenticated workspace, dark mode, no tenant connected

## Focused comparison

- Resolved P1: “Connecter une entreprise” and “Prochaine action” no longer share one horizontal grid row; each now occupies the full content width on its own line.
- The onboarding form uses the full row for its tenant ID field and security guidance.
- The second row keeps its heading and dynamic guidance above a balanced action row containing the three guarantees and the configuration button.
- Existing Avatawork `box`, avatar, icon, badge, input and `button-sm` primitives are preserved.
- Residual P0/P1/P2 findings: none.

## Browser checks

- Both boxes measured at the same full content width.
- No text collision remains in the second row after the final nested flex/grid adjustment.
- Production Vite build passed; the existing four CSS `::highlight` optimizer warnings remain unrelated.

## Final result

final result: passed

---

# Design QA — Microsoft workspace cockpit redesign

- Source visual truth: `C:/Users/YvesSIENI/Documents/Avatawork/var/qa/microsoft-workspace-before.png`
- Implementation screenshot: `C:/Users/YvesSIENI/Documents/Avatawork/var/qa/microsoft-workspace-redesign-desktop.png`
- Desktop viewport: 1536 × 643 CSS px; device scale factor 1.25
- Responsive viewport: 390 × 844 CSS px
- State: authenticated workspace, no Microsoft tenant connected, Avatawork shell preserved

## Full-view comparison

- Resolved P1: the unlabeled six empty badges are now a complete six-step journey with current-step emphasis and short outcomes.
- Resolved P1: the redundant “validation guidée” and “intégration assistée” boxes are consolidated into a primary onboarding task and a contextual next-action panel.
- Resolved P1: the tenant field now owns the available width, uses compact technical typography, and explains why the immutable tenant ID is required.
- Resolved P2: the former one-line empty state is replaced by an actionable connection inventory explaining the governed objects that will appear.
- The shell, Inter typography, native colors, borders, radii, icons, avatars, badges, inputs and button primitives remain Avatawork-owned.

## Focused comparison and iteration history

- Earlier P1: the page did not express progression or the relationship between tenant onboarding and SharePoint governance. Fix: introduced a six-step progress panel and dynamic next-action copy.
- Earlier P1: connected-state controls formed one undifferentiated technical stack. Fix: grouped identity, group roles, Sites.Selected grants, diagnostics, sites, libraries, bindings, imports and writes into nested native panels.
- Earlier P2: the tenant label and helper were distributed horizontally at mobile width. Fix: separated the native label and helper into a vertical text block.
- Post-fix evidence: desktop onboarding uses 536 px / 288 px grid tracks; buttons use `button-sm`; mobile document width equals viewport width with no overflowing element.
- Residual P0/P1/P2 findings: none.

## Required fidelity surfaces

- Fonts and typography: existing Inter stack and Avatawork heading/body scales retained; technical tenant value uses existing monospace utility.
- Spacing and layout rhythm: `max-w-5xl`, `box`, responsive grids, native gaps and density tokens only.
- Colors and visual tokens: existing main, intermediate, line, success, warning and content tokens only; no new palette.
- Image quality and assets: no raster imagery required; all icons come from the installed Tabler primitive set.
- Copy and content: French, action-oriented and architecture-accurate; all pre-existing Microsoft operations remain available in the connected state.

## Browser checks

- Authenticated Chrome rendered `/app/workspace/microsoft` successfully.
- Empty state and “Ajouter un locataire” focus interaction tested.
- Desktop and 390 × 844 mobile states visually inspected.
- Mobile: `scrollWidth` equals `clientWidth` (390 px); no overflowing component detected.
- Production Vite build passed; four pre-existing CSS `::highlight` optimizer warnings remain.

## Final result

final result: passed

---

# Design QA — Microsoft Entra application rows

- Source visual truth: `C:/Users/YVESSI~1/AppData/Local/Temp/codex-clipboard-2ce00397-ba59-469e-87ec-a6a79b393e15.png`
- Validated route: `http://avatawork.localhost/admin/settings/microsoft`
- Desktop viewport: 1536 × 695 CSS px
- Responsive viewport: 390 × 844 CSS px
- State: authenticated Avatawork administration, dark mode

## Focused comparison

- Resolved P1: the three applications no longer share one compressed three-column row. Each application occupies its own full-width row.
- Resolved P1: download actions now use the existing Avatawork `button-sm` primitive at 36 px high instead of the default 48 px button.
- Resolved P2: both actions have identical width, height, alignment and spacing; their icon/text content is centered by the button primitive.
- The desktop row is divided into three stable zones: identity and permissions, downloads, then Client ID.
- The layout collapses to one column at 390 px without horizontal overflow.
- Residual P0/P1/P2 findings: none for the requested component.

## Runtime checks

- Desktop cards: 718.4 px wide, 186 px high, with computed columns of 198.4 / 176 / 272 px.
- Desktop buttons: 176 × 36 px, 14 px text, centered alignment.
- Mobile cards: 292.8 px wide, no horizontal overflow; buttons remain 36 px high.
- Twig parsing and production asset build passed.

## Final result

final result: passed

---

# Design QA — Redirect URL typography correction

- Source visual truth: `C:/Users/YVESSI~1/AppData/Local/Temp/codex-clipboard-ef4bff14-d5f0-4f66-8acd-41fd78706435.png`
- Implementation screenshot: `C:/Users/YvesSIENI/Documents/Avatawork/var/qa/microsoft-redirect-urls-compact.png`
- Source pixels: 1168 × 368 (focused crop captured with the desktop display scaling)
- Implementation pixels: 1536 × 643; focused component rendered at 848 CSS px wide
- State: authenticated Avatawork administration, dark mode, redirect URL section visible

## Focused comparison

- Earlier P1: both technical URLs used the default input typography. The delegated callback exceeded the useful width of its card and the SSO URL was clipped at the right edge.
- Fix: both `x-copy` primitives now use the existing Avatawork/Tailwind typography utilities `text-xs`, `font-normal` and `tracking-tight` without changing the cards or copy interaction.
- Post-fix evidence: both complete values are visible on one line. Runtime measurement reports a 12 px computed font size and `scrollWidth <= clientWidth` for both fields (328 px / 328 px).
- Residual P0/P1/P2 findings: none for this component.

## Required fidelity surfaces

- Fonts and typography: corrected to compact 12 px technical text; headings and labels unchanged.
- Spacing and layout rhythm: unchanged.
- Colors and visual tokens: unchanged Avatawork tokens.
- Image quality and assets: not applicable; the component contains no raster assets.
- Copy and content: both redirect URLs are complete and unchanged.

## Final result

final result: passed

---

# Design QA — Microsoft Entra & SharePoint settings redesign

- Source visual truth: `C:/Users/YVESSI~1/AppData/Local/Temp/codex-clipboard-6a36d698-1059-4bc9-9876-c57ece7c192f.png`
- Implementation screenshot: `C:/Users/YvesSIENI/Documents/Avatawork/var/qa/microsoft-settings-redesign-desktop.png`
- Comparison viewport: 1920 × 2232 CSS px, matching the source capture dimensions
- State: authenticated Avatawork administration, dark mode, Microsoft configuration incomplete (4/6 local checks ready)

## Full-view comparison

The redesign preserves the Avatawork administration shell and its native `box`, `avatar`, `badge`, `button`, `input`, typography, spacing and color primitives. The content width increases from the default `max-w-4xl` to the existing Tailwind `max-w-5xl` token so the three application cards remain legible without changing the navigation shell.

The original unstructured sequence of three cramped IDs followed by six unrelated download buttons is replaced by a guided flow. Each Entra application now owns its purpose, permissions, manifest, public certificate and Client ID in one card. Redirect URLs and the local save action are distinct steps.

## Focused comparison and iteration history

- Resolved P1: Client ID labels and fields were compressed horizontally inside the three-column layout. Labels now occupy their own row and fields use the complete card width.
- Resolved P1: redirect URL copy fields inherited the horizontal label layout and collided with their labels. Each URL now has a dedicated full-width copy field.
- Resolved P2: the former six-button download area did not communicate which certificate belonged to which manifest. Files are now paired per application.
- Resolved P2: the page mixed English and French guidance. The Microsoft setup journey is now consistently expressed in French.
- Resolved P2: the title avatar could render as an empty brand glyph. It now uses the native avatar primitive with a deterministic “M”.
- Residual P0/P1/P2 findings: none.

## Required fidelity surfaces

- Fonts and typography: unchanged Avatawork font stack and heading scale.
- Spacing and layout rhythm: Avatawork `box` density, gap and radius primitives only; no parallel component system or page-specific stylesheet.
- Colors: existing `bg-intermediate`, `text-content-dimmed`, `text-success`, `text-warning` and border tokens only.
- Icons and assets: existing Tabler icon primitives; no generated or external visual assets.
- Copy and content: all original setup values and actions are preserved; architecture roles are made explicit (`OIDC`, `Sites.Selected`, delegated write, service read-only).
- Responsive behavior: verified at 1920 × 2232 and 390 × 844. The three application cards stack on mobile and no horizontal page overflow was observed.

## Browser checks

- Authenticated Chrome session rendered `/admin/settings/microsoft` successfully.
- Desktop content measurements: viewport 1920 × 2232; `#content` client width equals scroll width (1656 px), so there is no horizontal overflow.
- Mobile header, progress path, readiness panel and application cards were visually inspected at 390 × 844.
- All three manifest links, all three certificate links, all three required Client ID fields, both redirect URLs and both final actions are present in the accessible DOM.
- Browser console errors after the final reload: none.

## Final result

final result: passed
