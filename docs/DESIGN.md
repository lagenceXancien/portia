# Design d'Avatawork / Portia (Primitives Claude-like)

Source de vérité du design de la plateforme (vitrine publique, application `/app/*` et back-office `/admin/*`). Les valeurs vivent dans `resources/views/snippets/css-variables.twig`, `resources/assets/css/*.css` et `packages/avatawork/default/assets/avatawork-public.9f5409d8.css`.

## Principes

1. **Palette neutre d'origine Avatawork conservée.** Les surfaces conservent le gris froid / blanc d'origine d'Avatawork (`rgb(245, 246, 246)` / `rgb(255, 255, 255)` en clair, `rgb(25, 26, 28)` / `rgb(38, 40, 43)` en sombre, et `#f6f7f9` / `#ffffff` sur la vitrine), sans tonalité crème. Le texte secondaire (`rgb(107, 110, 114)`) reste lisible au contraste AA.
2. **Des surfaces posées, pas d'ombres gratuites.** Fond neutre (`--ground` / `--color-intermediate`), contenu et cartes sur `--surface` (`--color-main`), filets discrets (`--hairline`, `--stroke`, `--separator`). L'ombre (`--shadow-float`) est réservée uniquement aux éléments flottants (menus, popovers, modales, barre de saisie).
3. **CTA neutres & accent unique.**
   - Les actions primaires (`.button`, `.button-accent`) partagent **un seul style gris anthracite neutre d'origine** (`rgb(63, 66, 70)` en clair, `rgb(245, 246, 246)` en sombre) sur toute la plateforme (fin des boutons vert citron concurrents).
   - L'accent éditorial et actif unique est le **Rouge Avatawork (`--color-accent: #ca061a`, `#f43f52` en sombre)**, partagé de la vitrine jusqu'à l'application.
4. **Le survol remplit, il ne colore pas.** Un élément survolé prend un remplissage neutre (`--fill-1` / `--color-intermediate`).
5. **Doux et rapide.** Transitions de `150 ms`, `300 ms` pour les panneaux latéraux et la zone de saisie.

## Primitives UI vérifiées automatiquement (`npm run qa:ui-primitives`)

1. **Barres de défilement (`resources/assets/css/base.css`)** : zéro flèche navigateur (`*::-webkit-scrollbar-button { display: none }`), pouce pilule flottant (`background-clip: content-box`, `border-radius: 9999px`), dégagement des coins arrondis, et zéro surcharge inline `[&::-webkit-scrollbar...]` ou `[scrollbar-*]`.
2. **Infobulles (`x-tooltip` / Tippy)** : zéro `title = date.toUTCString()` sur `<x-time>` (Tippy localisé FR chargé à la demande) et migration des `title=` d'`<x-avatar>` vers `data-title`.
3. **Menus & regroupement d'actions (`.menu`, `.menu-label`, `.menu-item`, `.menu-item-desc`)** : animation douce `150 ms`, regroupement des créations concurrentes dans un déclencheur unique `Ajouter ▾` + bouton `⋯` dédié sur les projets.
4. **Navigation de réglages** : sous-menu latéral + filtre instantané sur `/admin/settings` et bande d'onglets `.no-scrollbar` propre sur mobile.
5. **Bannières opérationnelles** : alertes de solde fournisseur (ElevenLabs, etc.) confinées au seul `/admin` en note sobre et fermable.
