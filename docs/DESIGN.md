# Design d'Avatawork / Portia (Primitives & Expérience Claude-like)

Source de vérité du design de la plateforme (vitrine publique, application `/app/*` et back-office `/admin/*`). Les valeurs vivent dans `resources/views/snippets/css-variables.twig`, `resources/assets/css/*.css` et `packages/avatawork/default/assets/avatawork-public.9f5409d8.css`.

## Principes

1. **Vrai blanc en clair, tokens sombres de Claude en sombre.**
   - **Mode Clair** : surfaces neutres d'origine d'Avatawork (`#ffffff` contenu/cartes, `rgb(245, 246, 246)` sidebar/fond, `rgb(63, 66, 70)` encre & CTA — **zéro teinte crème**).
   - **Mode Sombre** : tokens sombres chaleureux de Claude (`#1f1e1d` fond/sidebar, `#262624` surface/cartes, `#30302e` zones secondaires, `#faf9f5` encre principale, `#c2c0b6` texte secondaire, `#9c9a92` discret).
   - Commutation instantanée sans flash via `html.theme-switching`.
2. **Système typographique de Claude.**
   - **Interface & corps** : **Inter** avec `font-optical-sizing: auto` et variantes UI `cv02`, `cv03`, `cv04`, `cv11`.
   - **Voix éditoriale (`h1`, accueil Chat `.heading-editorial`, aperçus d'artefacts)** : **Source Serif 4** (repli `Noto Serif`), graisse calme `400`–`500`, `tracking -0.015em`.
   - **Titres `h1` mesurés** : `22 px` (`1.375rem`) sur les écrans utilitaires, jamais surdimensionnés ; graisse plafonnée à `600` (`font-semibold`) sur `h2`, `h3`, cartes et participants (jamais `700`).
3. **Respiration & sobriété des boutons.**
   - Pas de longues descriptions redondantes sous les titres de pages (`Bibliothèque`, `Processus`, `Assistants`, `Routines`).
   - **Un seul CTA primaire ou groupe-bouton** par page (`+ Créer ▾`, `Ajouter ▾`, `Copier ▾`) ; actions secondaires regroupées dans `⋯`.
   - **CTA neutres & accent unique** : boutons primaires gris anthracite neutre (`rgb(63, 66, 70)` clair / `#faf9f5` sombre), et **Rouge Avatawork (`#ca061a` / `#f43f52`)** comme seul accent éditorial/actif.
4. **Ombres discrètes (échelle Claude / DemoBox).**
   - `--shadow-field` (`1 px` + `3 %`), `--shadow-float` (`3 %` + `7 %`) uniquement pour ce qui flotte (menus, compositeur). Rien d'autre ne porte d'ombre lourde.
5. **Famille de cartes unifiée (`.aw-card`, grammaire `/artifacts`).**
   - Un seul langage de carte (`rounded-2xl`, `border-line-dimmed`, `hover:border-line`, aperçu `16:10` `.aw-card-cover` à trame discrète, tuile d'icône monochrome `.aw-card-icon-tile`, pastille `.aw-card-pill`, menu `⋯` révélé au survol) décliné sur **Projets**, **Bibliothèque** (fin des badges arc-en-ciel), **Artefacts** (grille visuelle + bascule Liste), **Processus / SOP** (grille cartes + bascule Liste) et **Assistants**.
6. **Projets / Dossiers de travail (`claude.ai/project/...`).**
   - Zone de saisie directe intégrée en tête de projet (`snippets/project/quick-compose.twig`) pour démarrer une discussion ou lancer une création directement depuis le dossier.

## Primitives UI vérifiées automatiquement (`npm run qa:ui-primitives`)

1. **Barres de défilement (`resources/assets/css/base.css`)** : zéro flèche navigateur (`*::-webkit-scrollbar-button { display: none }`), pouce pilule flottant (`background-clip: content-box`, `border-radius: 9999px`), dégagement des coins arrondis, et zéro surcharge inline `[&::-webkit-scrollbar...]` ou `[scrollbar-*]`.
2. **Infobulles (`x-tooltip` / Tippy)** : zéro `title = date.toUTCString()` sur `<x-time>` (Tippy localisé FR chargé à la demande) et migration des `title=` d'`<x-avatar>` vers `data-title`.
3. **Menus & regroupement d'actions (`.menu`, `.menu-label`, `.menu-item`, `.menu-item-desc`)** : animation `150 ms`, fermeture via `Escape`, actions regroupées.
4. **Navigation de réglages** : sous-menu latéral + filtre instantané sur `/admin/settings` et bande d'onglets `.no-scrollbar` propre sur mobile.
5. **Bannières opérationnelles** : alertes de solde fournisseur (ElevenLabs, etc.) confinées au seul `/admin` en note sobre et fermable.
