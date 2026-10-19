# Inventaire design — replatforming du front sur Portia V5

- **Dépôts comparés :** `Portia-v5-reference` (5.0.0, intact, fait autorité) et `Avatawork`, branche `refonte/v5-fusion` (2c44eaa0), le 2026-09-18.
- **Règle produit :**
  - le front entier est celui de V5 ;
  - quand un composant ou une interaction existe des deux côtés, V5 gagne à 100 % (markup, CSS, JS) ;
  - une invention Avatawork se reconstruit avec les primitives V5 ;
  - jamais deux implémentations de la même chose.
- **Méthode :**
  - `diff -rq` des deux arbres `resources/` ;
  - lecture des fichiers cités ;
  - comptages par `grep` sur `resources/views` et `resources/assets/js` ;
  - routes lues par réflexion des attributs `#[Route]`.
- **Chemins :** relatifs à la racine du dépôt. `AW` = Avatawork, `V5` = Portia 5.0.0.
- **Ce qui est vérifié :** les comportements décrits viennent de la lecture du code. Rien n'a été vérifié à l'écran.

**Vue d'ensemble.**
- **Fichiers :** AW contient tous les fichiers V5, sauf `admin/license*`.
- **Ajouts d'AW :**
  - 7 CSS (`chat-narrow`, `citation`, `markdown-links`, `select-enhanced`, `veille`, `visual-studio-shared`, `icons.*.generated`) ;
  - 5 000 lignes de CSS pour Visual Studio (`js/app/visual-studio.css`) ;
  - 54 entrées nouvelles dans `js/app` et `js/base`, dont `visual-studio.css` et le dossier `visual-studio/` (9 fichiers) ;
  - 26 routes d'écran.
- **Fichiers partagés modifiés :**
  - `button.css` (95 → 235 lignes), `input.css` (219 → 751), `modal.css` (87 → 529), `menu.css`, `components.css`, `editor.css` (60 → 1 526) ;
  - 79 templates, sections et snippets V5 (hors admin et installation), dont `imagine.twig` (1 451 lignes de diff), `chat.twig` (1 285), `video.twig` (1 099) et `cards/message.twig` (388).
- **Tokens :** `snippets/css-variables.twig` est **identique** des deux côtés. Les tokens V5 sont donc en place ; l'écart se situe au niveau des composants et des interactions.

**Les plus gros écarts :**
1. **Composer et sélecteur de modèle :** il y a 4 sélecteurs de modèle (V5, popover du chat AW, modale média AW, Visual Studio) et 3 copies du composer de chat (chat, `editor-composer`, `composer-host`). Aucune n'utilise `x-composer-input`, `modelPicker` ni `models-modal` de V5.
2. **`select-enhancer` :** il remplace globalement les 160 `<select>` (app, admin, auth), alors que V5 garde le select natif.
3. **Studios :** le composer est en colonne, les paramètres passent par `model-param-*` (19 types de champs), le fil des créations et les actions sont écrits inline. Tout cela double les briques V5 (chips `.menu`, modale `options`, `media-grid`, `generation-actions`, `tool-tabs`). La Musique n'a ni head bar, ni Details, ni Recents.
4. **Visual Studio :** React, 18 444 lignes de JSX et 5 018 lignes de CSS, avec sa propre chrome (menus, selects, confirmations, sélecteur de modèle).
5. **Dialogues :** 19 `window.confirm`, un `<dialog>` natif, un overlay maison, des suppressions sans confirmation, et des fermetures de modale qui n'utilisent jamais `modal-close.twig`.
6. **Coque :** le repli de la sidebar est différent, un rail d'historique parallèle aux Recents, un menu Studio positionné en JS, et les infobulles sont converties en tippy global.
7. **Modules sans head bar ni Details :** Missions, Veille, Dossiers, Coach, Éditeur et présentation ont chacun leur en-tête, leur coque et leurs retours inline.
8. **CSS chargées à la demande :** `editor.css` (dont la classe V5 `.editor`) et `chat-narrow.css` ne se chargent qu'avec certains modules.
9. **Classes indéfinies :** `button-primary`, `-secondary`, `-danger`, `alert*`, `badge-warning`, `-secondary`, `-sm`, `modal-close`.
10. **Arbitrage à rendre :** la règle de performance d'AW (pas de `transition-all`, 220 ms au plus, îlots, `view-transition`) contredit « V5 à 100 % » sur les transitions.

---

## 1. Système V5 (référence)

### 1.1 Tokens

| Token (Tailwind `@theme`, `resources/assets/css/theme.css`) | Valeur clair / sombre (`snippets/css-variables.twig`) | Rôle |
|---|---|---|
| `accent`, `accent-content` | `option.color_scheme.accent` (déf. 211 243 107 / 63 66 70) | couleur de marque, bouton accent |
| `main` | 255 255 255 / 38 40 43 | fond de page, cartes, menus |
| `content`, `content-dimmed`, `content-super-dimmed` | 63 66 70 · 172 174 175 · 207 208 208 / 245 246 246 · 172 · 144 | texte, texte secondaire, placeholder |
| `line`, `line-dimmed`, `line-super-dimmed` | 227 · 245 · 250 / 96 · 63 · 44 | bordures, fonds discrets, survol |
| `intermediate`, `intermediate-content(-dimmed)` | 245 246 246 / 25 26 28 | fond de l'aside, survol des `.menu-item`, badges |
| `button`, `button-content` | 63 66 70 sur blanc / inversé | bouton principal |
| `button-dimmed`, `button-dimmed-content` | 245 246 246 / 96 98 101 | bouton secondaire |
| `button-accent`, `button-accent-content` | = accent | CTA |
| `gradient-from`, `-to`, `-content` | 231 255 155 → 207 230 255 | dégradés |
| `info`, `success`, `failure`, `alert` | 0 166 251 · 48 200 98 · 254 81 87 · 254 212 73 | statuts (badges, toggles, toasts) |
| `scrim` | 20 23 28 / 0 0 0 | voile des modales |
| `font-primary`, `font-secondary` | Inter | UI |
| `font-editor`, `font-editor-heading` | Inter, Noto Serif | `.editor` (prose) |
| `shadow-menu` | 2 ombres | menus |
| `spacing-panel` / `-head` / `-canvas` | 360 px / 56 px / 720 px | volet droit, head bar, Canvas |
| `breakpoint-xs` | 375 px | — |
| variante `dark` | `[data-mode=dark]` (`index.css`) | mode sombre piloté par `base.twig` (`mode_preference`) |
| `container` | `mx-auto px-4 md:px-6 max-w-4xl` (`index.css`) | colonne de contenu |

**Écarts d'AW sur les tokens :**
- `theme.css` ajoute les alias `--color-border` et `--color-primary`, lus par `visual-studio.css` ;
- `veille.css` (`.watch-page`) redéfinit `--color-content-dimmed` et `--color-intermediate-content-dimmed` ;
- `base.twig` impose `theme-color #111827` ;
- icônes : `icons.generated.css` et `icons-fallback.generated.css` remplacent `icons.css` (sous-ensemble Tabler, `npm run assets:icons`).

### 1.2 Primitives CSS

| Primitive | Fichier V5 | Ce que c'est |
|---|---|---|
| Base | `css/base.css` | Scrollbars ; `label` / `.label` (semi-gras, astérisque auto si `+ [required]`) ; `label .help` ; échelle `h1`→`h4` ; `fieldset` ; `x-uuid` |
| `.button` | `css/button.css` | Bouton h-12, `rounded-xl`, `bg-button`, semi-gras, outline au survol et au focus |
| Variantes de bouton | `css/button.css` | `.button-accent`, `.button-dimmed`, `.button-failure`, `.button-outline` ; tailles `.button-sm` (h-9) et `.button-xs` (h-6) |
| États de bouton | `css/button.css` | `button[processing]` (opacité 50 et `.spinner` visible), `:disabled` |
| `.input` | `css/input.css` | Champ h-12, `rounded-xl`, `border-line` ; `select.input`, `textarea.input`, `.input-dimmed`, `.input-sm`, `.input-xs` |
| Autogrow | `css/input.css` | `.autogrow-textarea` ; `.autogrow-input` (titre éditable du head bar) |
| Radio pastille | `css/input.css` | `input[type=radio].radio-button + span` |
| Composer | `css/input.css` | `x-composer-input`, `.composer-input-editable`, `-empty`, `-overlay`, `-trailing`, `.composer-tag` (tags `@image1`) |
| `.box` | `css/components.css` | Carte : `p-4 border-line-dimmed rounded-2xl`. `[data-density=comfortable]` pour les sections de réglages, `.box-selected` pour la sélection, survol sur `a.box` et `button.box` |
| `.loading` | `css/components.css` | Squelette (`bg-line-dimmed animate-pulse`) |
| `.tabs` | `css/components.css` | Segmented control (`.tabs-sm`, `button.active`) |
| `ul.info` | `css/components.css` | Aide sous un champ |
| Scrollbars | `css/components.css` | `.scrollbar`, `.scrollbar-hairline` |
| Divers | `css/components.css` | `a.full` (lien étiré), `.gallery`, `.sortable-*`, `.tippy-content kbd` |
| `.menu` | `css/menu.css` | Dropdown absolu : `hidden` → `data-open:block`, `rounded-2xl`, `shadow-xl`. Positions `.menu-bl`, `-b`, `-tr`, `-tl` ; ligne `.menu-item` |
| `modal-element` + `.modal` | `css/modal.css` | Voile `::before` (`scrim/80` + blur). Bottom sheet mobile avec poignée (glisser pour fermer ou passer en plein écran `[data-fullscreen]`), carte centrée de 32,75 rem sur desktop. `.scroll-area` |
| `.badge` | `css/badge.css` | Pastille h-6 ; `-success`, `-alert`, `-failure`, `-info`, `-outline` ; `.tool-icon` animé |
| `x-avatar` / `.avatar` | `css/avatar.css` | Rond de 40 px ; `-lg`, `-sm`, `-xs`, `-outline`, `.contain`, `[data-status]` |
| Message | `css/message.css` | `.message x-markdown` (prose du chat), `.shimmer` (texte « en cours »), `.fade-in-word` |
| `.editor` | `css/editor.css` | Prose éditoriale (Noto Serif) pour Canvas, carte artefact, transcriber, voiceover |
| Éléments dédiés | `css/preview.css`, `code.css`, `dropzone.css`, `highlight.css` | Visionneuse `x-preview`, bloc `x-code`, overlay `x-dropzone`, coloration |
| Canvas | `css/canvas.css` | `aside#sidebar[data-resizable]`, `.sidebar-resizer`, `.canvas-highlight`, `.canvas-comment-popover`, `.canvas-sandbox` |
| Dashboard | `css/quick-access.css` | `#quick-access` (champ ⌘K du dashboard) |
| Toggle (convention, pas une classe) | `snippets/settings-toggle.twig` + ≈120 occurrences inline | `input.hidden.peer` + `span w-10 h-6 rounded-3xl bg-line peer-checked:bg-success` |
| Case à cocher (convention) | inline | `input.hidden.peer` + icônes `ti-square-rounded` / `ti-square-rounded-check-filled text-success` |
| Radio (convention) | inline | `.radio-button` ou icônes `ti-circle` |
| Toast | `layouts/base.twig` + `js/base/toast.js` | `<toast-message>` (`bg-content text-main`, bas centré, 5 s). API `toast.show/success/error/defer` |
| Transitions | partout | `transition-all` / `transition-colors`, durées jusqu'à 1 000 ms (quick-access) |

### 1.3 Coque et sections

| Élément | Fichier(s) V5 | Ce que c'est |
|---|---|---|
| Layouts | `layouts/base.twig`, `main.twig`, `minimal.twig` | `base` : html, `data-mode`, toast, `x-preview`, `window.state`. `main` : aside, nav mobile, `#content` avec `{% block head %}`, `container max-w-4xl`, volet droit `aside#sidebar` (`{% block sidebar %}`), switcher d'espace, modale de crédits |
| Aside gauche | `sections/aside.twig` | w-64 `bg-intermediate` : logo, `new-button`, navigation, Upgrade, `account-menu`. **Poignée de repli** : barre verticale `w-1.5 h-12` au bord, bascule `html[data-collapsed]` + `localStorage.collapsed`, tooltip Open/Close |
| Nav mobile | `sections/mobile-nav.twig` | Barre du haut ; `@click` inline sur `html.dataset.mobileMenu` (`nav` / `account`) |
| Navigation | `snippets/navigation.twig` + `js/base/nav-section.js` (`navSection`) | Groupes repliables mémorisés, `nav_mode` `primary` ou `settings`, cadenas de plan |
| Nouveau | `snippets/new-button.twig` | Bouton « Nouveau » contextuel (`new_button` défini par le template) |
| Recents | `snippets/recents.twig` + `js/app/recents.js`, `recents-store.js`, `item-actions.js` | Historique de l'outil dans l'aside ; menu de ligne (lu / non lu, partager, renommer, supprimer, nouvel onglet) ; statuts |
| Compte | `snippets/account-menu.twig` | Menu compte et espace fusionné (`.menu` data-open) |
| Espaces | `snippets/workspace/switcher.twig` | Modale de changement d'espace |
| Crédits | `snippets/usage-credits.twig` | Modale d'achat de crédits (`usageCredits`) |
| Apparence | `snippets/theme-picker.twig` | Système / clair / sombre |
| Bandeaux et en-têtes | `sections/topbar.twig`, `header.twig`, `footer.twig` | Bandeau démo, en-tête public, pied de page |
| Réglages et compte | `sections/settings/head.twig`, `sections/account/*` | Carte identité des réglages |
| Dashboard | `sections/dashboard/{quick-access,tools,billing,usage}.twig` | Blocs du dashboard |
| Vide | `sections/empty.twig` | État vide (icône, titre, message, reset) |
| Suppression | `sections/delete-modal.twig` | **Seule** confirmation destructive de V5 : `modal.open('delete-modal')`, 44 inclusions |
| Réglages (liste) | `templates/app/settings/index.twig` | Grille de cartes `a.box` (`x-avatar` + h3 + description), nav `nav_mode='settings'` |
| Liste de bibliothèque | `templates/app/library/*.twig` + `js/app/list.js` (`list`, `lc`, `masonry`) | En-tête (fil d'Ariane + h1), `filters.twig`, `group/list data-state=initial/empty`, lignes `li.box` en grille de 12 colonnes, squelettes `.loading`, menu `ti-dots-vertical` → `.menu`, `delete-modal` |
| Filtres | `snippets/filters.twig` (`lc`) | Recherche repliable, tri, filtres en `.menu`, total |

### 1.4 Outils : head bar, volets, composer, médias

| Élément | Fichier(s) V5 | Ce que c'est |
|---|---|---|
| Head bar | `snippets/head.twig` + `head/{chat,imagine,video,transcriber,voiceover,voice-isolator}.twig` ; `js/app/item-head.js` | Bande de 48 px : titre renommable (`.autogrow-input`), Partager, menu « … » (Details, renommer, lu / non lu, nouvel onglet, supprimer) |
| Details | `snippets/details.twig` + `details/{chat,imagine,video,…,generation-params,prompt,stats}.twig` ; `js/app/insights.js` | Volet droit (`data-pane="details"`) : Insights en tuiles (macro `stats.tile`), prompt, paramètres, chip d'audience |
| Volet droit | `js/base/sidebar.js` (`window.sidebar.open/close/toggle(key)`, événement `sidebar-change`) | Un seul hôte, plusieurs volets (`data-pane`), état en `localStorage` |
| Canvas | `snippets/canvas.twig`, `canvas-comment-box.twig`, `cards/artifact.twig` ; `js/app/canvas.js` (store `canvas`) | Volet large redimensionnable, commentaires sur sélection |
| Composer | dans `templates/app/{chat,imagine,video}.twig` | Boîte `rounded-3xl border-line p-4`, `x-composer-input`, rangée de boutons `size-8 rounded-xl`, bandeaux au-dessus (`rounded-t-3xl bg-line-dimmed`) |
| Outils de prompt | `js/app/prompt-tools.js` | Enhance / Surprise me |
| Sélecteur de modèle | `snippets/models-modal.twig` + `js/app/model-picker.js` (`modelPicker`), `last-used.js`, `base/pin.js` | Grille 2 colonnes, recherche, épingle, fiche. Bouton composer « nom du modèle + `ti-caret-up-down-filled` » |
| Paramètres | inline dans `imagine.twig` / `video.twig` | Chips `.menu.menu-tl` par paramètre (Auto + options, coche `text-success`) ; le reste dans la modale `options` |
| Capacités | `snippets/supercharged.twig`, `capabilities-list.twig` ; `js/app/supercharged.js` | Modale des outils de l'assistant |
| Onglets d'outil | `snippets/tool-tabs.twig`, `tool-tab-panes.twig`, `template-shelf.twig`, `cards/template.twig`, `cards/stack.twig`, `load-more.twig` ; `js/app/templates.js` | Templates / Communauté / Bibliothèque ; étagère au-dessus du composer |
| Grille média | `snippets/media-grid.twig` (`masonry`), `cards/media.twig` (`js/app/media-card.js`), `generation-actions.twig` | Masonry, carte de génération dans le chat, rangée d'actions |
| Cartes | `snippets/cards/{message,questions,voices,assistant,preset,order,voice}.twig`, `voice-row.twig`, `audio.twig` | Message (actions copier / régénérer / éditer / changer de modèle), questions de clarification (`questions.js`), choix de voix (`voice-picker.js`) |
| Audience | `snippets/audience.twig` (`audience`) | Chip privé / communauté + modale |
| Sources | `snippets/add-source-modals.twig` (`source`) | Modales d'ajout de sources |
| Wizard | `snippets/wizard/builtins.twig` + `js/app/preset-wizard.js` | Une question par écran |
| Petits éléments | `snippets/modal-close.twig`, `spinner.twig`, `typing.twig`, `initializing.twig`, `captcha.twig`, `sso.twig`, `settings-toggle.twig` | Fermeture de modale (rond de 32 px), spinner SVG, points de frappe, etc. |

### 1.5 Custom elements, singletons, Alpine (`js/base/index.js`, `js/app/index.js`)

- **Éléments :**
  - `mode-switcher`, `toast-message`, `modal-element` ;
  - `x-uuid`, `x-copy`, `x-time`, `x-money`, `x-credit`, `x-form` (formulaire AJAX) ;
  - `canvas[is=x-blurhash]`, `canvas[is=x-orb]` ;
  - `x-wave`, `x-chart`, `x-markdown`, `x-code`, `x-sandbox`, `x-filesize` ;
  - `x-dropzone`, `x-composer-input` (Lexical) ;
  - `x-avatar`, `x-datepicker` (+ `Alpine.data('datepicker')`), `x-phone-input`, `x-humanhash`, `x-preview`.
- **Singletons :**
  - `window.modal` (`open(name)` / `close()`, Échap ferme) ;
  - `window.preview`, `window.sidebar`, `window.pins`, `window.toast`, `window.api`.
- **Alpine :**
  - plugins : `mask`, `sort`, `@ryangjchandler/alpine-tooltip` (`x-tooltip`, sans flèche) ;
  - stores : `user`, `workspace`, `recents`, `canvas` ;
  - composants : `list`, `lc`, `masonry`, `navSection`, `recents`, `itemHead`, `canvas`, `artifactCard`, `canvasCommentBox`, `mediaCard`, `questions`, `voicePicker`, `presetWizard`, `chat`, `imagine`, `video`, `transcriber`, `voiceover`, `voiceIsolator`, `classifier`, `models`, `assistant(s)`, `source`, `supercharged`, `workspace`, `account`, `billing`, `plans`, `usageCredits`, `checkout`, `affiliates`, `dashboard`, `quickAccess`, `audience`.
- **Interactions de base :**
  - un dropdown = `.menu` + `$refs.x.toggleAttribute('data-open')` + `@click.outside` (48 occurrences) ;
  - une confirmation = `delete-modal` ;
  - un retour = `toast` ;
  - une infobulle = `x-tooltip` (317 occurrences, 12 `title` natifs) ;
  - un chargement = `.loading` / `spinner.twig` / `.shimmer`.

---

## 2. Doublons Avatawork → équivalent V5

Action : **remplacer** (adopter le V5 existant), **reconstruire en V5** (garder la fonction, refaire avec des primitives V5), **supprimer** (code mort ou sans objet).

### 2.1 Coque, base JS, primitives

| Élément AW | Où (usage) | Équivalent V5 | Action |
|---|---|---|---|
| **Repli de la sidebar** : bouton `data-collapse-sidebar-toggle` (`ti-layout-sidebar`) dans l'en-tête de l'aside, bouton flottant `.sidebar-reopen-toggle` (`input.css`), `#content lg:group-data-collapsed/html:ps-12`, `sidebar.js` `toggleCollapsed()` / `notifyLayoutChanged()` / `bindShellToggles()`. **La poignée V5 est retirée** | `sections/aside.twig:26-35,66-74`, `layouts/main.twig:40`, `js/base/sidebar.js:109-179`, `css/input.css` | Poignée `w-1.5 h-12` au bord de l'aside + `@click` inline + tooltip (`V5 sections/aside.twig:44-48`) | remplacer |
| Menu mobile via `data-mobile-menu-toggle`, délégué dans `sidebar.js` | `sections/mobile-nav.twig` (×2), `templates/app/missions.twig:41` | `@click` inline sur `html.dataset.mobileMenu` (même effet) | remplacer |
| **Menu « Studio »** dans la nav : `x-data` propre, positionnement JS, `.menu-fixed`, `x-show`, cadenas de plan, libellés en dur | `snippets/navigation.twig:7-169`, `css/menu.css` (`.menu-fixed`) | Entrées de `navigation.twig` dans une section `navSection` (+ cadenas `lock` V5) ou `.menu` `data-open` | reconstruire en V5 |
| **Rail d'historique** `{% block rail %}` (conversations épinglées, lancements) | `layouts/main.twig:13`, `sections/aside.twig:40-44`, `mobile-nav.twig:30-34`, `chat.twig:184-206`, `missions.twig` | Recents (`snippets/recents.twig` + store `recents`), sans épingle en V5 | reconstruire en V5 (entrées dans Recents) |
| **`select-enhancer`** : **chaque** `<select>` non multiple (app, admin, auth) est remplacé par un menu custom (recherche dès 9 options, polling 250 ms, Échap, repositionnement au scroll) | `js/base/select-enhancer.js` (824 l), `css/select-enhanced.css` (238 l), chargé par `js/base/index.js` (`lazyDefinitions`). 160 `<select>` dans 65 templates | `select.input` natif | supprimer |
| **Infobulles** : tout attribut `title` est converti en `data-tooltip` + `tippy.delegate` global, masqué si une modale est ouverte | `js/app/index.js` `initializeReactTitleTooltips()` ; 42 `title=` dans les templates | `x-tooltip` seulement ; `title` natif sinon | supprimer (passer les titres utiles en `x-tooltip`) |
| `anchored.js` (directive `x-anchored`, popovers en `position: fixed`) | `snippets/chat/floating-widget.twig`, `chat/model-picker-popover.twig` | `.menu` + variantes de position | supprimer (avec les popovers concernés) |
| `.button-ghost` | 50 occurrences, 8 fichiers : `access/share-panel`, `chat/{brainstorm-trigger,floating-widget,message-work-actions,side-panel}`, `veille`, `work-folder(s)` | Boutons icône V5 `size-8 rounded-xl text-content-dimmed hover:bg-line-dimmed`, `.button-outline` / `.button-dimmed` | remplacer |
| `.icon-only` (+ `-sm`, `-xs`) | 39 occurrences, 9 fichiers (share-panel, brainstorm, floating-widget, connections, assistant, promptkit ×2, veille, work-folder) | Bouton icône carré inline V5 ; `modal-close.twig` pour fermer | remplacer |
| `input[type=checkbox].checkbox` | 7 fichiers : `missions.twig`, `missions/settings`, `assistant-agent-mode`, `chat/message-requests`, `chat/message-work-actions`, `account/agent-delegations`, `admin/agent-capabilities` | `input.hidden.peer` + icônes `ti-square-rounded(-check-filled)` | remplacer |
| `input[type=radio].radio-option` | `snippets/chat/message-requests.twig` | `.radio-button` / `cards/questions.twig` | remplacer |
| `.range-control` / `.range-input` (slider) | `snippets/model-param-field.twig`, `veille.twig`, Visual Studio | Aucun slider en V5 : options discrètes (chips `.menu`, pastilles `.radio-button`) | reconstruire en V5 |
| `.color-control` | `model-param-field.twig`, Visual Studio | Pastille ronde + `input[type=color]` agrandi (`V5 admin/preset.twig:160`) | reconstruire en V5 |
| `.reasoning-effort-*` (curseur « rapide ↔ intelligent ») | `snippets/chat/reasoning-control.twig` (chat, editor-composer), `menu.css`, `input.css`, `chat-utils.js:52-93` | Menu d'effort inline `menu menu-tl` (Off + liste cochée, icône `ti-brain`, `V5 chat.twig:846-897`). AW ne laisse pas choisir l'effort pour un modèle `intrinsic` qui en propose | remplacer |
| Time picker (`snippets/time-picker.twig` + `coach/time-picker.twig` + `js/base/time-picker.js`) | Veille, Coach, missions | Pas de sélecteur d'heure en V5 : `x-datepicker` pour les dates, `select.input` sinon | reconstruire en V5 (`select.input` heures / minutes ou `input` time) |
| `.work-folder-date-control` (datepicker invisible sur un bouton) | `work-folder(s).twig` | `x-datepicker` | remplacer |
| `sections/page-header.twig` | **0 inclusion** | En-tête de liste V5 (fil d'Ariane + h1) | supprimer |
| `snippets/rail-history.twig`, `custom-credits.twig`, `sections/dashboard/editor.twig`, `sections/dashboard/Promptkit-media.twig` | **0 inclusion** | `recents.twig`, `usage-credits.twig` | supprimer |
| `context-menu-trigger.twig` (bouton `ti-dots-vertical`) | 19 inclusions | Même markup, inline en V5 | garder (c'est du V5 factorisé) |
| `secret-field.twig` | 24 écrans admin | Champ mot de passe V5 avec bascule afficher / masquer | remplacer (ou garder comme factorisation, si le markup est aligné) |
| `field-help.twig` + boutons d'info inline dans `assistant.twig` (×4) | `veille.twig`, `assistant.twig` | `ul.info` sous le champ | remplacer |
| Classes **définies nulle part** : `button-primary`, `button-secondary`, `button-danger`, `alert(-success/-danger/-info)`, `badge-warning` | `workspace/microsoft.twig` (18), `sources.twig` (13), `workspace/knowledge.twig` (6), `admin/settings/{pinecone,microsoft}` (3+3), `settings/memories` (2), `admin/workspace` (2), `microsoft-setup`, `veille`, `admin/workspaces`. V5 en a déjà 2 (`admin/order`, `workspace/overview`) | `.button`, `.button-dimmed`, `.button-failure`, `.badge-alert`, encadré `box` | remplacer |
| Fonds de squelette ad hoc (`animate-pulse rounded bg-line`, `ti-loader-2 animate-spin`) | 47 `animate-spin` (V5 : 8), dont `visual-studio.jsx` 13, `coach/interactions` 6, `veille` 5, `library/transcriptions` 4 | `.loading`, `spinner.twig`, `.shimmer` | remplacer |
| **Transitions** : `transition-all` interdit, durées plafonnées à 220 ms (règle de perf AW, test motion-navigation) | `button.css`, `toast.js`, `quick-access.twig`, `navigation.twig`, etc. | `transition-all`, 500 à 1 000 ms (quick-access) | **arbitrage** : la règle « V5 à 100 % » contredit la règle de perf AW |
| Chargement en îlots Alpine (`alpine-islands.js`, `aria-busy`, `data-alpine-island`), custom elements chargés à la demande, `view-transition`, préchargement `data-prefetch`, bascule de Studio sans rechargement (`base/navigation.js`) | `js/app/index.js`, `js/base/index.js`, `css/utilities.css` | Tout est chargé d'un bloc, navigation classique | garder comme infrastructure invisible, mais vérifier qu'elle ne change pas le rendu (`.editor` : voir la note sous ce tableau) |

**Note sur `.editor` (constaté dans les imports, pas à l'écran) :**
- **Le problème :** AW a retiré `editor.css` de `index.css`. Seul `js/app/editor.js` l'importe. Or la classe V5 `.editor` (prose Noto Serif) sert dans `snippets/canvas.twig:190` et `cards/artifact.twig:124` sur la page Chat.
- **Conséquence probable :** les documents Canvas perdent leur typographie V5 tant que l'Éditeur n'a pas été chargé.
- **Même cas :** les actions de message (`.avata-editor-chat-action`) prennent leur taille dans `chat-narrow.css`, qui ne se charge qu'avec `brainstorm.js` / `editor.js`.

### 2.2 Dialogues, confirmations, menus

| Élément AW | Où | Équivalent V5 | Action |
|---|---|---|---|
| `window.confirm()` | 19 appels :<br>- `veille.js:684`, `coach.js:490`, `work-folder.js:1039`, `editor.js:3834`, `assistant.js:129`, `workspace.js:100`, `sharepoint-sources.js:108`<br>- `admin/workspace.js` ×2<br>- `workspace/microsoft.twig` ×7 (orphelin), `workspace/knowledge.twig` ×2 (orphelin)<br>- `admin/blog/post.twig` (`onsubmit`) | `sections/delete-modal.twig` + `modal.open()` | remplacer |
| `<dialog>` natif (`backdrop:bg-black/60`) | `templates/app/account/connections.twig:26` | `modal-element` + `.modal` + `modal-close.twig` | remplacer |
| Overlay maison `div fixed inset-0 bg-black/50 role=dialog` + piège à focus JS | `templates/app/veille.twig:391`, `veille.js:530-541` | `modal-element` | remplacer |
| Encadré `role=alertdialog` inline | `workspace/knowledge.twig` (orphelin) | `delete-modal` | supprimer avec le fichier |
| Modale de suppression du chat `chat-delete-modal` + copie dans `chat/editor-modals.twig:95-128` | `chat.twig:536-577` | `sections/delete-modal.twig` | remplacer |
| Modale de suppression PromptKit `delete-template-modal` (écrite à la main) | `promptkit-template.twig` | `delete-modal.twig` | remplacer |
| Menus en `x-show` + booléen (au lieu de `data-open`) | `chat/floating-widget.twig`, `chat/reasoning-control.twig`, `editor.twig`, `admin/settings/features/coach.twig`. `canvas.twig`, `cards/artifact.twig` et `cards/media.twig` ont le même motif, mais il vient de V5 | `.menu` + `toggleAttribute('data-open')` + `@click.outside` | remplacer (les 4 fichiers AW) |
| Pseudo-onglets en boutons (`aria-pressed`, `button-dimmed` / `button-outline`) | `admin/settings/missions.twig`, `chat/side-panel.twig` (`tab_cls`), coach (jours) | `.tabs` | remplacer |
| Retours inline `p[role=status]` / `div[role=alert]` au lieu de toasts | Missions, Veille, admin missions | `toast.success/error` ; encadré `box` pour une erreur persistante | remplacer |
| `alert()` | `js/client-presentation-public.js:421` (page publique) | toast | remplacer |

### 2.3 Chat et assistant

| Élément AW | Où (usage) | Équivalent V5 | Action |
|---|---|---|---|
| **Sélecteur de modèle popover par paliers** (Instant, Standard, Pro, Expert ; badge Premium ; ni recherche ni épingle) | `chat/model-picker-popover.twig` (chat, editor-composer) ; `chat.js` 2324-2700 ne reprend pas `modelPicker`. AW fait donc tourner **deux sélecteurs** (le wizard utilise celui de V5) | `models-modal.twig` + `modelPicker` (`V5 chat.js:184`, `chat.twig:410`) | remplacer |
| Grille de modèles dans le chat (onglets par catégorie), inaccessible car ouverte par un bouton `hidden` | `chat.twig:435-534`, `chat/editor-modals.twig:1-93` | `models-modal.twig` | supprimer |
| Choix du modèle dans la modale Options | `chat/options-model-picker.twig` (×2) | Bouton résumé → `models` (`V5 chat.twig:458-472`) | remplacer |
| Mémorisation du dernier modèle à chaque sélection | `chat.js:2611 selectModel` | `rememberModel()` à l'envoi seulement ; ordre `?model` → recommandation → dernier → défaut | remplacer |
| Saisie en `<textarea>` autogrow | `chat.twig:1061`, `chat/editor-composer.twig:121` | `x-composer-input` (Lexical) | remplacer |
| Boîte du composer : barre d'outils au-dessus, cadre en dégradé au focus, boutons `size-10 rounded-[0.875rem]`, trombone, `ti-lock` | `chat.twig:946-1165`, `chat/composer-frame-class.twig` (×3), copie complète `chat/editor-composer.twig` (217 l) | Boîte unique `rounded-3xl`, tous les contrôles en bas, `size-8 rounded-xl`, `ti-plus`, `ti-lock-up` | remplacer (un seul composer partagé) |
| Pièces jointes : compteur → modale | `chat/attachment-stack.twig` (×2), `chat.twig:787-858`, copie dans `editor-modals.twig:343-410` | Pile qui s'ouvre sur place (`attachmentsExpanded`) | remplacer |
| Actions de message (+5 : éditeur, mémoire de dossier, utiliser, insérer, remplacer ; icônes sans `text-xl`) | `cards/message.twig:939-1015`, `chat-narrow.css:47-80` | `V5 cards/message.twig:890-925` | reconstruire en V5 |
| Réflexion affichée en entier, sans sections ni « voir plus » ; icône d'outil figée `ti-tool` | `cards/message.twig:593-602`, `chat/activity-rail.twig` (×2) | `V5 message.twig:570-600`, icônes par outil via `config.tools` | remplacer |
| Libellés d'outils : 4 sources, `config.tools` vide | `chat.twig:60-111`, `tool-labels.js`, `chat.js:540-563`, `editor.js:1200-1226` | `config.tools` `{icon, label, processing_label, display_param}` (`V5 chat.twig:69-184`) | reconstruire en V5 |
| Conversations épinglées dans le rail | `chat.twig:184-206`, `toggleConversationPin` | Recents | reconstruire en V5 |
| Accueil vide (icône de chat forcée, blocs Composio et dossier) | `chat.twig:239-300` | `V5 chat.twig:261-309` (avatar de l'assistant) | remplacer, puis ajouter les extras en primitives V5 |
| En-tête au-dessus du fil (chip d'audience, badges, coût) : partage accessible par 3 chemins, coût affiché 2 fois | `chat.twig:304-338` | Head bar + Details (`details/chat.twig`) | supprimer (badges → zone titre du head bar) |
| Bouton « Panneau » + `togglePanel()` | `head/chat.twig:19-28` | `togglePane(key)` dans le menu « … » (`head.twig`) | reconstruire en V5 |
| Incognito : la fermeture **supprime** la conversation ; second bouton dans le composer | `chat.twig:151-182, 978-984` | `head/chat.twig` (bouton unique, désactive seulement) | remplacer |
| « Nouveau chat » dans le composer | `chat.twig:974-976` | `new-button.twig` | supprimer |
| Modales Options et assistants (copiées 2 fois, `ti-pin` pour les 2 états, fermeture maison) | `chat.twig:579-714`, `editor-modals.twig:130-261` | `V5 chat.twig:425-554` + `modal-close.twig` | remplacer |
| Barre de citation `fixed` à 2 actions | `chat/selection-bar.twig` (×2) | Bouton `x-ref="quote"` absolu (`V5 chat.twig:403-406`) | reconstruire en V5 |
| Carte de question d'agent (sans clavier ni pagination) | `chat/message-requests.twig` | `cards/questions.twig` + `questions.js` | remplacer |
| Alerte « aucun modèle » | `chat/unavailable-model.twig` (×2) | Bouton cadenas à la place d'Envoyer | supprimer |
| Icônes remplacées (`ti-brain`→`ti-bulb`, `ti-pinned-filled`→`ti-pin`, `ti-test-pipe`→`ti-flask`, `ti-progress-bolt`→`ti-bolt`, `ti-lock-up`→`ti-lock`) ; nom et icône de fournisseur retirés | `models.twig`, `models.js:126`, `cards/{assistant,preset}.twig` | Icônes V5 (présentes dans la police livrée) | remplacer |
| Mémoires : bouton « Nouvelle mémoire » (`button-primary` indéfini), jauge de quota, modale d'édition | `settings/memories.twig` (330 l de diff), `memories.js` | Page V5 `settings/memories.twig` | reconstruire en V5 (bouton `.button`, modale V5) |

### 2.4 Studios, Dossiers, Éditeur, Sources, accès

| Élément AW | Où (usage) | Équivalent V5 | Action |
|---|---|---|---|
| **Sélecteur de modèle média** (`name="models"` : recherche, 3 filtres en select, « À la une », groupes par marque, chips, épingles) | `snippets/media-model-picker-modal.twig` + `media-model-picker-row.twig` (image, vidéo) ; `.model-picker-*` et `.media-model-picker-*` dans `modal.css` (une partie est morte : `-layout`, `-sidebar`, `-tab*`) | Modale `models` inline de `V5 imagine.twig:214` / `video.twig` (grille de `.box`) + `models-modal.twig` | remplacer |
| Sélecteur de modèle de Visual Studio (React) | `VisualStudioModelPickerModal` dans `app/visual-studio.jsx` | Idem | remplacer (au 4ᵉ sélecteur près : V5, chat AW, média AW, Visual Studio) |
| Pastilles de paramètres `.param-pill*` (boutons, steppers, `param-pill-select`) | `snippets/model-param-inline.twig` (image, vidéo), `studio-cinema.twig`, `composer.twig`, `media-model-picker-modal`, `visual-studio.jsx` ; `button.css` | Chips `quickParamsList` : `.menu.menu-tl`, Auto + options, coche (`V5 imagine.twig:577-630`) | remplacer |
| **Champs de paramètres** : 19 types (select, segmenté, slider, stepper, couleur, liste de couleurs, chips, ratio, taille, seed, toggle, JSON, LoRA, timeline, voix…) | `snippets/model-param-field.twig` (458 l.) + `app/model-params.js` (1 939 l.) ; réécrits en React dans Visual Studio (`ModelParamField`, `RangeControl`, `ModelParamColor`…) | Boucle `paramsList` de la modale `options` : boutons `px-3 py-1 rounded-lg` par option, `input` (`V5 imagine.twig:310-400`) | reconstruire en V5 (types V5 d'abord, extensions en primitives V5), **une seule** implémentation Twig/Alpine |
| Fil des créations (une ligne par génération, `.creation-tile` / `-chip` / `-action`) | `snippets/studio-creations.twig` (image, vidéo ×2), `app/studio-feed.js` (291 l.) ; `components.css` | `media-grid.twig` + `masonry()` (onglet Bibliothèque / Communauté), vue d'un item + `generation-actions.twig` | remplacer |
| Rangée d'actions sous un résultat, écrite inline (libellés qui s'ouvrent au survol) | `imagine.twig`, `video.twig` ; `generation-actions.twig` n'est **plus inclus nulle part** | `snippets/generation-actions.twig` | remplacer |
| Rangée de boutons `button-xs` (Créations, Templates, Communauté, Bibliothèque, recherche, Nouveau) à la place de `tool-tabs` | `imagine.twig`, `video.twig` | `snippets/tool-tabs.twig` dans le head bar | remplacer |
| Composer du Studio en colonne gauche collante (`form.studio-composer`, rail de réglages) | `imagine.twig`, `video.twig`, `composer.twig` ; `.studio-composer*`, `[data-studio-page] main`, `main:has([data-mask-editor])` dans `components.css` | Composer V5 collé en bas de la colonne (`sticky bottom-0`), étagère de templates au-dessus | remplacer |
| Commutateur Image / Vidéo / Musique : `nav.tabs` de liens, restylée en utilitaires | `snippets/studio-media-switch.twig` (3 studios) | `.tabs` (boutons) ou entrées de nav | remplacer |
| Musique : `<textarea>`, pas de head bar, de Details ni de Recents, modèle choisi dans Options, modale de suppression ancienne (cercle pointillé) | `templates/app/composer.twig`, `app/composer.js` | Gabarit V5 d'Imagine (head bar, Details, Recents, `x-composer-input`, `models`, `delete-modal`) | reconstruire en V5 |
| Références (vignettes glissables, `.reference-tile-action`) | `snippets/model-references.twig` (image, vidéo) | Pile de fichiers joints du composer V5 (`+`, vignettes `w-28 h-36`, retrait au survol) | reconstruire en V5 |
| Modale « Bibliothèque ou ordinateur » (`.reference-source-choice`) | `snippets/reference-source-modal.twig` | `modal-element` + `.box` cliquables (`button.box`) | reconstruire en V5 |
| Explorer (masonry `columns-*`, filtres recopiés à la main, état vide maison, lecture de `/library/*?scope=community`) | `templates/app/explore.twig`, `app/explore.js` | Onglet Communauté : `tool-tab-panes` → `media-grid.twig`, API `/community/{images,videos}` (présente dans AW) | remplacer |
| « Lier à un dossier » : **2 implémentations** du même flux | `app/list.js:177-470` (9 pages de bibliothèque) et `app/library-work-folder-link.js` (studios) ; modale `snippets/library/work-folder-link-modal.twig` | — (invention) | reconstruire en V5, une seule fois |
| Partage : `share(item)` de V5 **détourné** vers le panneau d'accès AW ; `audience.twig` masque sa modale V5 par défaut | `app/item-actions.js:188-194`, `snippets/audience.twig`, `snippets/access/*`, `app/access.js` ; panneau global dans `layouts/main.twig:123` + 2ᵉ instance dans `work-folder.twig:47` | `audience.twig` (privé / communauté) + `audience-modal` | reconstruire en V5 (le panneau d'accès est plus riche : rôles, membres, transfert. Le refaire en modale V5 ; une seule instance) |
| Chip de portée `scope-trigger.twig` / `scope-badge.twig` | `audience.twig`, `assistant.twig`, PromptKit, `share-panel` | Chip d'audience V5 (dans Details) | remplacer par le chip V5 étendu |
| Fermetures de modales maison (`ti-x` inline, `button-ghost icon-only`, `button.modal-close` indéfini) | toutes les modales AW (Dossiers ×11, studios, Éditeur, accès, présentation) | `snippets/modal-close.twig` | remplacer |
| `modal-element { z-index: 1000; isolation: isolate }` | `css/modal.css:18-19` | `z-50` + `has-[modal-element.open]:z-50` sur les hôtes | supprimer (vérifier les empilements) |
| Documents : bibliothèque `library/documents.twig` et Musique `library/compositions.twig` **sans route** (liens morts vers la 404) | `LibraryView` suit la liste V5 ; liens dans `editor.twig:11,140`, `library/index.twig:26,161`, `coach.js:1808` | Pages de bibliothèque V5 | rétablir la route (fonctionnel, hors design) |
| Éditeur : popover d'historique `.avata-editor-history-popover` (pas `.menu`) | `editor.twig`, `editor.css` | `.menu` | remplacer |
| Éditeur : chat latéral `editor-composer.twig` + `editor-modals.twig` (6 modales copiées du chat) | `editor.twig`, `chat/floating-widget.twig`, `chat/composer-host.twig` (Veille) | Composer et modales V5 du chat | remplacer (un composer partagé) |
| Classes indéfinies : `badge-secondary`, `badge-sm` (Dossiers), `button-secondary` ×13 (Sources), `modal-close` et `avata-client-presentation` (présentation), `is-generating` (Éditeur) | cf. colonne de gauche | `.badge-outline`, `.button-dimmed`, `modal-close.twig` | remplacer |
| CSS morte : `.workflow-tabs`, `.workflow-tab-button` | `button.css` | — | supprimer |
| `{% block toolbar %}` surchargé mais absent du layout | `chat.twig:234`, `imagine.twig:58`, `video.twig:56`, `composer.twig:66` | — | supprimer |

---

## 3. Inventions Avatawork sans équivalent V5

Pour chaque écran : les fichiers, ce qui s'écarte de V5 aujourd'hui, puis le motif V5 sur lequel le reconstruire.

### 3.1 Agent / Missions (et Automatismes)

| Écran / pièce | Fichiers | Aujourd'hui | Reconstruire sur |
|---|---|---|---|
| Automatismes, lancements (`/app/missions`) | `templates/app/missions.twig`, `snippets/missions/settings.twig`, `chat/activity-rail.twig`, `chat/composer-frame-class.twig` ; `app/missions.js`, `mission-preparation.js`, `agent-operations.js` | Rail `{% block rail %}` avec recherche et « Charger plus » ; `<header>` maison ; réglages en `<section x-show>` inline ; approbations en `article` inline ; `.checkbox` ; retours `role=status/alert` ; état vide maison ; composer propre (textarea) | Page d'outil V5 : Recents pour l'historique, `head.twig` (titre + « … »), fil `.message` + `x-markdown`, **composer du chat V5**, réglages dans la modale `options` ou dans un volet `details`, approbations en carte `.box` + boutons V5 (comme `cards/questions.twig`), toasts, `sections/empty.twig` |
| Déclencheurs, cadence, mandats | `snippets/missions/settings.twig` | Formulaire `select.input`, `datetime-local`, `.checkbox` de consentement, `article.box` par déclencheur | Réglages V5 : `section.box[data-density=comfortable]`, `settings-toggle.twig`, `x-datepicker`, liste de lignes `.box` + `.menu` |
| Onglet « Automatismes » du volet de travail du chat | `snippets/chat/side-panel.twig` (onglets `tab_cls`), `chat.js:3094-3150` | Pseudo-onglets en boutons ; lignes `article.box` + `badge` + `button-xs button-outline` | Volet V5 (`data-pane="work"`, `togglePane`) + `.tabs.tabs-sm` + lignes `.box` |
| Mode agent de l'assistant | `snippets/assistant-agent-mode.twig` dans `assistant.twig:297` ; `agent-modes.js` | `section.box` + toggle V5 inline + `.checkbox` + cartes `.radio-button` | Déjà proche de V5 : `.checkbox` → cases V5 ; toggle via `settings-toggle.twig` |
| Mode agent dans le composer (permissions qui changent au clic, Plan) | `chat.twig:1090-1112`, `agent-modes.js` | Boutons maison | Menu d'effort V5 (`menu menu-tl`, libellé + aide + coche) |
| Suivi d'agent dans les messages (commande et sortie, demandes, actions de travail) | `cards/message.twig:65,618`, `chat/message-requests.twig`, `chat/message-work-actions.twig` ; `agent-thread.js` (778 l.), `agent-message.js` | Carte de question maison, `.radio-option`, `.checkbox`, `button-ghost` | `cards/questions.twig` pour les questions ; carte `.box` + boutons V5 pour les approbations ; ligne d'activité V5 pour les statuts |
| Délégations d'agent | `snippets/account/agent-delegations.twig` (dans `/app/account/connections`) ; `agent-delegations.js` | `.box`, `.checkbox`, `x-datepicker`, révocation sans confirmation | Lignes de réglages V5 + `delete-modal` pour révoquer |
| Revues de confidentialité | `snippets/missions/privacy-reviews.twig` (dans `workspace/overview.twig:120`) | `section.box`, `details` | Déjà en primitives V5 |
| Admin : opérations d'agent (`/admin/settings/missions`) | `templates/admin/settings/missions.twig` ; `admin/missions.js`, `mission-forms.js` | Pseudo-onglets `aria-pressed` ; retours `p.box border-error/30` (token `error` inexistant en V5) ; cases à cocher brutes | `.tabs` ; lignes de liste admin V5 (`.box` + `badge` + `x-time`) ; toasts |
| Admin : capacités d'agent | `snippets/admin/agent-capabilities.twig` (519 l.) dans `admin/settings/models.twig:99` | Wizard 3 étapes, `details` ; `.admin-agent-setup`, `.admin-disclosure-*` | Sections `box` V5 + cases V5 ; wizard « une étape par écran » comme `preset-wizard` |

### 3.2 Veille (`/app/veille`)

| Pièce | Fichiers | Aujourd'hui | Reconstruire sur |
|---|---|---|---|
| Liste et indicateurs | `templates/app/veille.twig` (412 l.), `app/veille.js` (1 112 l.), `veille.css` (316 l., ≈35 classes `watch-*`, dont la surcharge de tokens), `watch-labels.js` | En-tête maison ; 4 tuiles KPI ; recherche avec icône absolue ; `select.input` ; squelettes `.loading` ; état vide pointillé ; cartes `article.watch-card` | En-tête de liste V5 + `filters.twig` ; tuiles `stats.tile` (Details) ; lignes ou cartes `.box` avec badges V5 ; `sections/empty.twig` ; `load-more.twig` |
| Détail d'une veille | même template | Bouton retour `icon-only` ; `.tabs.tabs-sm` (4 onglets) ; `<table>` des passages ; `badge-warning` indéfini ; `watch-prose`, `watch-callout`, `watch-evidence`… | `head.twig` (titre, partager, « … ») + volet `details` pour les paramètres ; `.tabs` ; prose `.editor` / `x-markdown` ; lignes `.box` |
| Création (assistant en 3 étapes) | overlay `veille.twig:391`, piège à focus `veille.js:530-541` | Overlay maison `bg-black/50` ; `.tabs[role=radiogroup]` ; `range-control` ; toggles `sr-only.peer` + icônes ; `time-picker.twig` ; `field-help.twig` | `modal-element` + `.modal` + `modal-close.twig` ; étapes à la façon de `preset-wizard` ; `.radio-button` pour les choix discrets ; `ul.info` pour l'aide |
| Question à la veille (composer) | `snippets/chat/composer-host.twig` → `editor-composer.twig` + `editor-modals.twig` ; `chat-handoff.js` | 3ᵉ copie du composer | Composer V5 partagé |
| Citations `[S1]` | `citation.css` (`watch-cite*`), `citations.js` (383 l.), `markdown-element.js` `setSources()` | Chip + carte au survol maison | Si on les garde : chip `.badge` + carte `.menu` / `.box` ; la liste de sources V5 (`message.twig:660`) reste la référence |
| Archivage | `veille.js:684` | `window.confirm` | `delete-modal.twig` |

### 3.3 Dossiers de travail

| Pièce | Fichiers | Aujourd'hui | Reconstruire sur |
|---|---|---|---|
| Liste (`/app/work-folders`) | `templates/app/work-folders.twig` (619 l.), `app/work-folder.js` (3 669 l.) ; `components.css` (`.work-folders-*`) | 3 colonnes : rail de vues en `button-ghost` ; `<main>` imbriqué dans `<main>` ; inspecteur `aside` ; cartes `article.box` ; état vide maison ; création en wizard 3 étapes ; purge par `confirm()` ; corbeille sans confirmation | Liste de bibliothèque V5 (en-tête, `filters.twig`, lignes `.box` en grille de 12, `.menu` de ligne, `sections/empty.twig`) ; filtres de vue en `.tabs` ou `filters` ; inspecteur → volet `details` ; création → modale V5 (étapes façon `preset-wizard`) ; `delete-modal` |
| Détail (`/app/work-folders/{id}`) | `templates/app/work-folder.twig` (1 511 l.) | Fil d'Ariane, badges, panneau d'accès (2ᵉ instance), `.tabs.tabs-sm` (tâches, canvas, mémoire, liens, veilles), rail `position: fixed` au-delà de 80 rem, **10 modales** (profil, tâche, sous-projet, personne, élément, vue, import web, lien, catégorie, personnes), `x-datepicker` enveloppé, suppressions sans confirmation | `head.twig` (titre renommable, Partager V5, « … ») ; `details` pour le profil et les personnes ; `.tabs` pour les sections ; lignes `.box` + `.menu` ; modales `.modal` + `modal-close.twig` ; `delete-modal` |
| Lier à un dossier | `snippets/library/work-folder-link-modal.twig` ; `list.js:177-470` et `library-work-folder-link.js` | 2 implémentations | Une seule entrée dans le menu « … » (`item-actions.js`) + une modale V5 |
| Mémoire de dossier depuis le chat | `chat/save-memory-output-modal.twig` | Fermeture maison | `.modal` + `modal-close.twig` |

### 3.4 Visual Studio (« Canva »)

| Pièce | Fichiers | Aujourd'hui | Reconstruire sur |
|---|---|---|---|
| Studio (`/app/visual-studio`) | `templates/app/visual-studio.twig` (montage) ; **React + @xyflow/react** : `app/visual-studio.jsx` (18 444 l.), `app/visual-studio/*` (9 fichiers), `app/visual-studio.css` (5 018 l., ≈364 classes `avs-*`, redéfinit `.range-control`, `.select-enhanced-*`) | Système parallèle : sélecteur de modèle, champs de paramètres, menus (`AdnMenu`), select (`AvataSelect`), confirmation (`useConfirmation`, `.avs-confirm-*`), overlays `.avs-template-modal`, 13 `animate-spin`, raccourcis clavier | Garder le canevas de nœuds (sans équivalent V5). Toute la chrome passe aux primitives V5 : `head.twig`, volet `details` (inspecteur), `modal-element` / `.modal`, `.menu`, `select.input`, `delete-modal`, `models-modal`, champs d'options V5. **Point d'architecture :** React ne peut pas inclure des snippets Twig ; il faut soit des composants React qui produisent le markup V5 exact, soit sortir la chrome du composant React vers Alpine |
| Vue partagée publique (`/visual-studio/shared/{id}/{token}`) | `templates/visual-studio-shared.twig`, `js/visual-studio-shared.jsx`, `visual-studio-shared.css` (`.avs-shared-*`) | Page React en lecture seule | `layouts/minimal.twig` + primitives V5 autour du canevas |

### 3.5 Studios Image, Vidéo, Musique : ce qui n'existe pas en V5

| Pièce | Fichiers | Reconstruire sur |
|---|---|---|
| Styles de Studio (tuiles, modale avec onglets et recherche) | `studio-styles.twig`, `style-tile.twig`, `studio-styles-modal.twig`, `studio-styles.js` | Tuile = `cards/template.twig` ; modale = `.modal` + `.tabs` + grille ; étagère façon `template-shelf.twig` |
| Mode Cinéma (vidéo) | `studio-cinema.twig`, `studio-cinema-modal.twig`, `studio-cinema.js` | Chips de paramètres V5 + modale `options` |
| Éditeur de masque au pinceau | `imagine.twig` (`data-mask-editor`) | Volet large façon Canvas (`data-resizable`) ou `.modal` plein écran ; boutons V5 |
| Bibliothèque de références | `media-library-picker-modal.twig` | `.modal` + `media-grid.twig` (sélection) |
| Retour sur une génération | `generation-feedback-modal.twig`, `generation-feedback.js` | `.modal` + `modal-close.twig` + `select.input` / `textarea.input` |
| File des tâches de génération | `generation-jobs.js` | `media-card.js` (un seul poller) + états `item-state.js` |
| Bascule entre Studios sans rechargement | `base/navigation.js`, `layouts/main.twig` (`studio_shell_key`) | Hors design ; à arbitrer (V5 recharge la page) |
| Musique entière | `composer.twig`, `composer.js`, `library/compositions.twig` | Gabarit Imagine V5 complet (cf. 2.4) + lecteur `audio.twig` / `x-wave` |

### 3.6 Coach (`/app/coach`)

| Pièce | Fichiers | Aujourd'hui | Reconstruire sur |
|---|---|---|---|
| App Coach (aujourd'hui, réglages, séance, débrief, journal, onboarding) | `templates/app/coach.twig` (682 l.), `app/coach.js` (1 903 l.), `snippets/coach/time-picker.twig` ; `{% block fonts %}` (Noto Serif) | Grille 2 colonnes ; `aside` de `article.box` ; écrans en `x-show` ; squelette `animate-pulse bg-line` ; stepper en `.tabs` ; barre de progression maison ; suppression par `confirm()` | Recents pour la liste des programmes ; `head.twig` ; écrans = états d'une page d'outil ; stepper = `preset-wizard` ; `.loading` ; `delete-modal` ; Noto Serif déjà fourni par `font-editor-heading` |
| 9 types d'interaction | `snippets/coach/interactions.twig` | Options `box` / `box-selected`, `ti-loader-2 animate-spin` ×6, `button-failure` pendant l'enregistrement | `cards/questions.twig` (choix simple ou multiple, texte libre) ; `.box-selected` ; `spinner.twig` ; `x-wave` pour l'audio |
| Carte du dashboard | `sections/dashboard/progression.twig` | `section.box` comfortable | Déjà en V5 (blocs `sections/dashboard/*`) |

### 3.7 PromptKit et Writer

| Écran | Fichiers | Aujourd'hui | Reconstruire sur |
|---|---|---|---|
| Liste (`/app/presets`) | `presets.twig` (V5 modifié) + `promptkit.js` | Motif de liste V5 | Déjà V5 |
| Édition (`/app/presets/{id}/edit`), création (`/app/presets/new`) | `promptkit-template.twig`, `promptkit-template-create.twig`, `snippets/promptkit/settings.twig`, `fields/writer-fields.twig` ; `promptkit.js`, `promptkit-template-create.js` | `x-form` + `section.box` ×5, aides `x-tooltip` ×7, `ul.info` ; modale de suppression maison ; `prompt-assist-modal` ; `icon-only` | Formulaire admin V5 de preset (`admin/preset.twig`) côté app ; `delete-modal` ; aides en `ul.info` |
| Guide (`/app/presets/prompting-guide`) | `promptkit-template-guide.twig` | `x-markdown` dans `section.box` | `.editor` / `.message` ; déjà V5 |
| Bibliothèque Writer (`/app/writer/library`) | `writer-library.twig`, `preset-library.js` | Cartes maison (`x-avatar` + h3), panneau d'info `box p-6` | `cards/preset.twig` + étagère / grille V5 ; `/app/writer` = `preset-wizard.twig` V5 |

### 3.8 Éditeur (`/app/editor/{id}`)

| Pièce | Fichiers | Aujourd'hui | Reconstruire sur |
|---|---|---|---|
| Éditeur de document | `templates/app/editor.twig` (644 l.), `app/editor.js` (4 375 l.), `editor-history.js`, `editor-inline-ai.js` ; `editor.css` (1 463 l. ajoutées : coque, barre du haut, historique, habillage Editor.js, commentaires, IA inline, tables, assets de présentation) | Editor.js ; titre en `textarea` ; `audience.twig` ×2 ; popover d'historique maison ; `.menu w-56` ; popover IA inline ; commentaires ; chat latéral (`editor-composer` + `editor-modals`) ; restauration par `confirm()` ; ni head bar ni Details | `head.twig` (titre renommable, Partager, « … » avec historique et export) ; volet `details` (infos, versions) ; volet Canvas / chat V5 pour l'IA ; commentaires = `canvas-comment-box.twig` ; prose `.editor` ; `.menu` pour l'IA inline ; `delete-modal` pour restaurer |
| Prototype abandonné | `sections/dashboard/editor.twig` (271 l., couleurs `gray-*` et `purple-600` en dur, 0 inclusion) | — | supprimer |

### 3.9 Sources, connaissances, Microsoft 365

| Pièce | Fichiers | Aujourd'hui | Reconstruire sur |
|---|---|---|---|
| SharePoint dans `/app/sources` | `sources.twig` (+3 sections), `sharepoint-sources.js` (338 l., globales `window`) | `section.box` comfortable ; navigateur de dossiers ; lignes `bg-intermediate` ; encadrés `border-warning/40` (token `warning` inexistant en V5) ; `button-secondary` indéfini ; `confirm()` | Modales `add-source-modals.twig` V5 (ajouter une modale SharePoint) ; lignes de liste V5 ; `delete-modal` |
| Carte connaissances de l'espace (AX BRAIN) | `workspace/overview.twig` (`section#microsoft-365`), `workspace-knowledge.js` | `section.box`, squelettes `animate-pulse`, étapes en cartes | Sections `box` de `workspace/overview.twig` V5 ; `.loading` |
| Configuration Microsoft (`/app/workspace/microsoft`) | `workspace/microsoft-setup.twig` (x-data en `<script>` inline) | `style="display:none"` ×4, `button-secondary` | Page de réglages V5 (`section.box` comfortable, `x-form`) |
| Orphelins | `workspace/microsoft.twig` (682 l.), `workspace/knowledge.twig` | `confirm()` ×9, classes `alert*` / `button-danger` indéfinies | supprimer |
| Connexions (`/app/account/connections`) | `account/connections.twig`, `composio-logo.twig`, `composio-mode.twig` | `<dialog>` natif, liste `li.box`, recherche inline | Page de réglages V5 (`nav_mode='settings'`), lignes `.box`, `modal-element` pour déconnecter |
| Mémoires | `settings/memories.twig`, `memories.js` | Cf. 2.3 | Page V5 + modale V5 |

### 3.10 Accès et partage

| Pièce | Fichiers | Reconstruire sur |
|---|---|---|
| Panneau d'accès (portée, rôles, membres, publication, communauté, transfert) | `snippets/access/share-panel.twig` (219 l.), `scope-trigger.twig`, `scope-badge.twig`, `app/access.js` (354 l.) ; ouvert par `share(item)` (V5 modifié), `openResourceAccessPanel()` depuis 6 fichiers | Une modale V5 unique (`.modal`, `modal-close.twig`, `select.input`, toggles `settings-toggle`, lignes membres `x-avatar` + `.menu`) ; chip V5 d'audience dans Details comme point d'entrée ; une seule instance |

### 3.11 Chat : ajouts propres à AW

| Pièce | Fichiers | Reconstruire sur |
|---|---|---|
| Volet de travail (Livrables, Sources, Automatismes) | `chat/side-panel.twig` (balise `</details>` orpheline, l. 72-83), `chat.js:3069-3170` | Volet V5 `data-pane="work"` + `.tabs` |
| Contexte de dossier | `chat.twig:716-781,1075-1086` | Modale façon liste d'assistants (`.box` + `modal-close`) ; bouton composer V5 |
| Statut AX BRAIN (2 endroits), conversation en lecture seule, bannière de reprise | `chat.twig:1172-1184,927-930,1014-1019` | Bandeau V5 au-dessus du composer (`rounded-t-3xl border-b-0 bg-line-dimmed`) |
| Invitation Composio | `chat.twig:269-289` | `button button-sm button-outline` |
| Brainstorm flottant et discussion latérale | `chat/floating-widget.twig`, `brainstorm-trigger.twig`, `brainstorm.js` (469 l.), `chat-narrow.css` | Composer V5 partagé ; panneau = volet V5 ou `.modal` ; menus `.menu` |
| Arrêt de génération | `chat.js:3367 stopAllGenerations()` | Bouton V5 `size-8 rounded-xl` à la place d'Envoyer |

### 3.12 Présentation client, blog, admin

| Pièce | Fichiers | Reconstruire sur |
|---|---|---|
| Présentation client (`/app/presentations/{id}`) | `client-presentation.twig` (419 l.), `client-presentation.js` (1 548 l., Editor.js, `innerHTML`) ; classes `avata-editor-*` d'`editor.css`, **non importé** par ce module | Même gabarit que l'Éditeur reconstruit (head bar, Details, `.menu`) |
| Page publique (`/p/{token}`) | `client-presentation-public.twig`, `client-presentation-public.js` (578 l., HTML en chaînes) ; `.avata-presentation-asset*` dans `editor.css`, non chargé ici ; `alert()` | `layouts/minimal.twig` + `.box`, `.button`, `.input` ; toast |
| Blog public (`/blog/*`) | `templates/blog/*.twig` (`minimal.twig`) | Sections publiques V5 (`sections/header.twig`, `footer.twig`) ; 85 à 97 % d'utilitaires Tailwind à ramener aux primitives |
| Admin propre à AW | `admin/blog/*` (`confirm` inline), `admin/feedback.twig`, `admin/settings/{composio,web-research,microsoft,missions,pinecone}.twig`, `admin/settings/features/{brainstorm,coach,composer,visual-studio}.twig` ; JS `admin/{generation-feedback,missions,mission-forms,model-configuration,model-reasoning}.js` | Pages de réglages admin V5 (`section.box` comfortable, `x-form`, `settings-toggle`) ; listes admin V5 |
| Orphelin | `admin/assistant-dataset.twig` (aucune route), `admin/settings/aimlapi.twig`, `admin/settings/vector-databases/index.twig` | supprimer |

---

## 4. Interactions qui diffèrent sur des composants partagés

| Interaction | V5 | AW | Cible |
|---|---|---|---|
| Repli de la sidebar gauche | Poignée au bord, `@click` inline, `html[data-collapsed]` + `localStorage.collapsed`, aside à `-ms-64` (`sections/aside.twig:44-48`, `layouts/base.twig`) | Bouton icône dans l'en-tête et bouton flottant de réouverture ; `sidebar.js toggleCollapsed()` émet `resize` et `avatawork:sidebar-layout-changed` à rAF et +220 ms ; `#content` décalé de 3 rem (`aside.twig`, `main.twig:40`, `sidebar.js:109-179`) | V5 |
| Menu mobile | `@click` inline (`mobile-nav.twig:15,19`) | Délégation `data-mobile-menu-toggle` (`sidebar.js`) ; même attribut `data-mobile-menu` | V5 |
| Volet droit | `window.sidebar.open/close/toggle(key)` | Idem + `notifyLayoutChanged()` ; volet `work` du chat ouvert par `togglePanel()` (`head/chat.twig`) | V5 (`togglePane`) |
| Ouverture et fermeture des modales | `modal.open(name)` ferme les autres ; Échap ; clic sur le voile → rebond `[clicked]` ; glisser sur mobile (`base/modal.js`) | Même `modal.js` (+ `connectedCallback`, sélection vidée à la fermeture), mais aussi `<dialog>` natif, overlay Veille avec piège à focus, `confirm()` natif, modales React de Visual Studio | V5 uniquement |
| Confirmation destructive | `delete-modal.twig` | + `window.confirm` (19), modales maison (chat, PromptKit, Visual Studio `confirmation-dialog.jsx`) | V5 |
| Dropdown | `.menu` + `toggleAttribute('data-open')` + `@click.outside` ; pas d'Échap | Même motif (62) + menus `x-show` (7 fichiers) + `.menu-fixed` à positionnement JS (Studio) + `x-anchored` + menus de `select-enhancer` (Échap, flèches) + menus React | V5 |
| Select | Natif `select.input` | Remplacé globalement par `select-enhancer` (trigger, liste, recherche) | V5 |
| Infobulles | `x-tooltip` (tippy via alpine-tooltip), `title` natif ailleurs | `x-tooltip` + conversion de tous les `title` en tippy délégué, masqués sous une modale | V5 |
| Toasts | `window.toast.show/success/error/defer` | Même API (454 appels) ; transition sans `all` ; retours inline `role=status` dans Missions et Veille | V5 |
| Raccourcis clavier | Échap : modales, Recents, head bar (renommer) ; ⌘K : dashboard ; ⌘/Ctrl+Entrée : preset wizard | + Échap global sur la nav Studio, le sélecteur de modèle (tout Échap de la page), l'effort, imagine / video (`capture`), Veille, Dossiers, Missions, editor-composer ; ⌘/Ctrl+Entrée dans Missions ; raccourcis Éditeur (`editor.js`) et Visual Studio | V5 + raccourcis propres aux inventions |
| Envoi du composer | `x-composer-input` gère Entrée, Maj+Entrée et l'IME | `enter()` sur la textarea, garde IME `isComposing` / 229 | V5 |
| Arrêt de génération | Absent (spinner sur Envoyer) | `stopAllGenerations()`, bouton carré « Arrêter » | invention à garder, en bouton V5 `size-8 rounded-xl` |
| Régénérer et éditer | `regenerate(message)`, formulaire d'édition | Désactivés pendant une génération, repli sur un autre modèle avec toast, « Réessayer » sur une réponse vide | V5 + garde-fous d'AW |
| Copier un message | `message.content` + toast | Parties texte jointes + repli `execCommand` | V5 |
| Changer de modèle | Modale `models`, mémorisé à l'envoi | Popover, mémorisé tout de suite, modèle hors forfait → `/app/billing` | V5 |
| Pièces jointes | Pile qui s'ouvre sur place ; fichiers non supportés ignorés sans message | Modale ; toast par fichier refusé ; plafond 25 Mo par fichier et 50 Mo au total | V5 + messages d'erreur d'AW |
| Survol et focus | `hover:outline outline-offset-2` sur `.button`, `transition-all` | Idem, mais `transition-colors` et durées ≤ 220 ms | **arbitrage** (voir 2.1) |
| Navigation | Rechargement complet | Préchargement à l'intention (`data-prefetch`), `@view-transition` à 140 ms, bascule Image, Vidéo et Musique sans rechargement (`base/navigation.js`) | à arbitrer (sans effet visuel V5) |
| Chargement de page | Tout Alpine au démarrage | Îlots `data-alpine-island=pending` + `aria-busy`, squelettes `[data-work-folder-skeleton]` | garder, en squelettes `.loading` |
| Sélection de texte | Bouton citation (`x-ref="quote"`) | Barre fixe à 2 actions, `selection.js` (texte visible seulement) | V5 (+ `selection.js` si besoin) |
| Suppression (Coach, Veille, Dossiers) | Modale | `window.confirm` | V5 |
| Suppression sans aucune confirmation | — | Tâches et ressources d'un dossier (`work-folder.js:2654,3157`, `api.delete` direct), corbeille des dossiers, dépublication dans Explorer, révocation d'une délégation | `delete-modal` (ou toast avec annulation, à arbitrer) |
| Partager | Head bar ou Details → `audience-modal` (privé / communauté) | `item-actions.js:188-194` redirigé vers `openResourceAccessPanel()` → événement `resource-access-open` → panneau global (`main.twig:123`) ; la modale V5 d'`audience.twig` n'est plus rendue par défaut | V5, étendu (cf. 3.10) |
| Fermer une modale | `modal-close.twig` (rond de 32 px) | `ti-x` inline, `button-ghost icon-only`, `button.modal-close` indéfini | V5 |
| Paramètres de génération | Chips `.menu` (Auto + options) ; modale `options` | Pastilles `.param-pill` et steppers −/+ ; 19 types de champs, sliders | V5 |
| Changer de Studio | Lien → rechargement | Échange de l'îlot sans rechargement, `view-transition` 100 à 140 ms | à arbitrer |
| Ouvrir un média | `x-preview` (visionneuse V5) | Idem, plus `MediaPreviewModal` dans Visual Studio | V5 |
| Visual Studio | — | Échap géré à 5 endroits de `visual-studio.jsx` ; `useConfirmation` ; menus et listbox en portail React | primitives V5 (cf. 3.4) |

---

## 5. Écrans : route → template Avatawork → modèle V5

Statut du template : **=** identique à V5 · **Δ** modifié · **AW** Avatawork seul.

Préfixe `T/` = `resources/views/templates/`. Handlers dans `src/Presentation/RequestHandlers/`.

### 5.1 Écrans présents en V5

| Route | Template AW | Statut | Modèle V5 | Écart principal (cf. sections 2 à 4) |
|---|---|---|---|---|
| `/app` | `T/app/dashboard.twig` + `sections/dashboard/*` | Δ | idem | + `progression.twig` (Coach) ; quick-access : bloc Dossiers à la place des liens d'outils ; transitions raccourcies |
| `/app/chat/{id?}` | `T/app/chat.twig` | Δ (1 285 l.) | idem | Composer, sélecteur de modèle, effort, pièces jointes, modales, rail, volet de travail (2.3, 3.11) |
| `/app/imagine/{id?}` | `T/app/imagine.twig` | Δ (1 451 l.) | idem | Composer en colonne, sélecteur de modèle, paramètres, fil des créations, onglets (2.4) |
| `/app/video/{id?}` | `T/app/video.twig` | Δ (1 099 l.) | idem | Idem Image + Cinéma |
| `/app/transcriber/{id?}` | `T/app/transcriber.twig` | Δ (313 l.) | idem | + actions AW (éditeur, dossiers, mémoire, enregistrement), 2 modales maison (`flex flex-col gap-6 modal`), `head/transcriber.twig` modifié |
| `/app/voiceover/{id?}`, `/voices` | `T/app/voiceover.twig`, `voices.twig` | Δ (≤ 10 l.) | idem | quasi V5 |
| `/app/voice-isolator/{id?}` | `T/app/voice-isolator.twig` | Δ (8 l.) | idem | quasi V5 |
| `/app/classifier/{id?}` | `T/app/classifier.twig` | Δ (6 l.) | idem | quasi V5 |
| `/app/writer/{id?}` | `T/app/preset-wizard.twig` | = | idem | — |
| `/app/assistants`, `/app/assistants/{new,id}` | `T/app/assistants.twig`, `assistant.twig` | Δ (20 / 323 l.) | idem | + mode agent, chip de portée, aides en tooltip au lieu de `ul.info` |
| `/app/presets` | `T/app/presets.twig` | Δ | idem | liste PromptKit + « Créer » |
| `/app/models` | `T/app/models.twig` | Δ | idem | icônes et fournisseur retirés |
| `/app/library` + 8 sous-pages | `T/app/library/*.twig` | Δ | idem | + « Lier à un dossier », `context-menu-trigger`, épingles (conversations), cartes Documents et Musique |
| `/app/sources` | `T/app/sources.twig` | Δ (166 l.) | idem | + SharePoint, partage, `button-secondary` indéfini |
| `/app/workspace`, invitations | `T/app/workspace/overview.twig` | Δ (110 l.) | idem | + AX BRAIN / Microsoft 365, espace personnel, revues de confidentialité |
| `/app/settings`, `/capabilities` | `T/app/settings/{index,capabilities}.twig` | = | idem | — |
| `/app/settings/{general,account,email,password,api-keys}` | `T/app/settings/*.twig` | Δ (≤ 4 l.) | idem | quasi V5 |
| `/app/settings/security` | `T/app/settings/security.twig` | Δ (134 l.) | idem | + export et effacement du compte |
| `/app/settings/memories` | `T/app/settings/memories.twig` | Δ (330 l.) | idem | + édition, quota, `button-primary` indéfini |
| `/app/billing`, `/orders`, `/checkout/{id}` | `T/app/billing/*.twig` | Δ (≤ 14 l.) | idem | quasi V5 |
| `/app/billing/plans`, `/orders/{id}`, `/receipt` | `T/app/billing/*.twig` | = | idem | — |
| `/app/affiliates`, `/app/payouts`, `/app/api-docs`, `/app/logs/usage` | `T/app/*.twig` | = | idem | — |
| `/app/account/verification` | `T/app/account/verification.twig` | Δ | idem | — |
| `/login`, `/signup`, `/recovery/{id}/{token}` | `T/auth/*.twig` | Δ (≤ 20 l.) | idem | marque ; route `recovery/{id}` sans jeton en plus |
| `/recovery` | `T/auth/recovery.twig` | = | idem | — |
| `/auth/{provider}` | redirection seule (`T/auth/callback.twig` orphelin) | — | `T/auth/callback.twig` | V5 affiche une page ; AW redirige |
| `/install` | `T/install/index.twig` | Δ | idem | pas d'étape licence ; marque AW |
| `/policies/*`, 404 | `T/policy.twig`, `T/404.twig` | = | idem | — |

### 5.2 Écrans propres à Avatawork

| Route | Template AW | Motif V5 cible |
|---|---|---|
| `/app/missions` | `T/app/missions.twig` | Page d'outil chat : Recents + head bar + fil + composer V5 + Details (3.1) |
| `/app/veille` | `T/app/veille.twig` | Liste de bibliothèque + `filters` ; détail en head bar + Details ; création en `.modal` (3.2) |
| `/app/work-folders` | `T/app/work-folders.twig` | Liste de bibliothèque (lignes `.box`, `.menu`, `empty`) + Details (3.3) |
| `/app/work-folders/{id}` | `T/app/work-folder.twig` | Head bar + `.tabs` + Details + modales V5 (3.3) |
| `/app/visual-studio` | `T/app/visual-studio.twig` (React) | Coque d'outil V5 (head bar, Details) autour du canevas (3.4) |
| `/visual-studio/shared/{id}/{token}` | `T/visual-studio-shared.twig` | `layouts/minimal.twig` + primitives |
| `/app/composer/{id?}` | `T/app/composer.twig` | Gabarit Imagine V5 (3.5) |
| `/app/explore` | `T/app/explore.twig` | Onglet Communauté (`tool-tab-panes` → `media-grid`), à supprimer comme page |
| `/app/editor/{id?}` | `T/app/editor.twig` | Head bar + Details + Canvas / chat V5 (3.8) |
| `/app/coach` | `T/app/coach.twig` | Page d'outil + Recents + `questions` + wizard (3.6) |
| `/app/presets/new`, `/app/presets/{id}/edit`, `/app/presets/prompting-guide` | `T/app/promptkit-template{-create,-guide,}.twig` | Formulaire de preset V5 + `delete-modal` (3.7) |
| `/app/writer/library` | `T/app/writer-library.twig` | Grille `cards/preset` + étagère (3.7) |
| `/app/presentations/{id}` | `T/app/client-presentation.twig` | Même gabarit que l'Éditeur (3.12) |
| `/p/{token}` | `T/client-presentation-public.twig` | `minimal.twig` + primitives (3.12) |
| `/app/account/connections` | `T/app/account/connections.twig` | Page de réglages V5 (`nav_mode='settings'`) (3.9) |
| `/app/workspace/microsoft` | `T/app/workspace/microsoft-setup.twig` | Page de réglages V5 (3.9) |
| `/app/billing/packs` | `T/app/billing/packs.twig` | Déjà sur le motif de liste V5 |
| `/blog`, `/blog/archive`, `/blog/{slug}`, `/blog/subscribe` | `T/blog/*.twig` | Sections publiques V5 |
| `/demo-request`, `/use-cases` | `@theme/templates/*.twig` (thème `packages/avatawork/default`) | Thème public V5 |

### 5.3 Templates morts ou inaccessibles

| Template | Raison |
|---|---|
| `T/app/library/documents.twig`, `T/app/library/compositions.twig` | Plus de route (`LibraryView` suit la liste V5) ; liens morts dans `editor.twig:11,140`, `library/index.twig:26,161`, `coach.js:1808` |
| `T/app/workspace/knowledge.twig`, `T/app/workspace/microsoft.twig` | Redirection / autre template rendu |
| `T/auth/callback.twig` | Le handler AW redirige |
| `T/admin/assistant-dataset.twig`, `T/admin/settings/aimlapi.twig`, `T/admin/settings/vector-databases/index.twig` | Aucune route |
| `sections/page-header.twig`, `sections/dashboard/editor.twig`, `sections/dashboard/Promptkit-media.twig`, `snippets/rail-history.twig`, `snippets/custom-credits.twig` | 0 inclusion |
| `src/Presentation/RequestHandlers/App/DocView.php` | Fichier vide |

### 5.4 Admin

- **Écrans admin propres à AW :** `/admin/feedback`, `/admin/blog/*`, `/admin/settings/{composio,web-research,microsoft,missions,pinecone}`, `/admin/settings/features/{brainstorm,coach,composer,visual-studio}`, plus les plugins `avatawork/loops` et `paystack`.
- **Écrans admin modifiés par rapport à V5 :** une trentaine de pages de réglages, les listes et fiches (plans, presets, assistants, users, workspaces, catégories, coupons, commandes, abonnements, voix), `status` et `update`.
- **Seul écran V5 absent d'AW :** `/admin/license`.
