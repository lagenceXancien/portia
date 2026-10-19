# Refonte du front sur Portia V5

## La règle (Yves, 2026-09-18)

- **Backend et fonctionnalités :** Avatawork + Portia.
- **Front :** 100 % Portia V5. Cela couvre les tokens, les primitives, les composants et les interactions, y compris pour tout ce qu'Avatawork a inventé (Agent, Veille, Automatismes, Dossiers, Visual Studio, Studios, Coach, PromptKit, Éditeur, Explorer, Sources, accès…).
- **Composant partagé :** la version Portia revient telle quelle, balisage, CSS et comportement compris.
- **Invention Avatawork :** on prend l'équivalent Portia s'il existe, sinon on la reconstruit avec les primitives et les motifs V5.
- **Jamais deux implémentations** d'un même composant ou d'une même interaction.
- **Question de contrôle :** « si j'étais le designer d'Portia, cette UI serait comment ? »

Arbitrages qui découlent de la règle :

- **Animations :** celles de V5 gagnent (`transition-all`, durées V5). La règle de perf Avatawork (220 ms) est abandonnée, mais on garde ce qui ne se voit pas : le respect de `prefers-reduced-motion` et du mode économie de données, et le bfcache.
- **Navigation :** classique, comme en V5. Les transitions de vue et la bascule de Studio sans rechargement disparaissent. Les îlots Alpine chargés à la demande restent, parce qu'ils ne changent pas le rendu.

Références :

- Inventaire complet : [inventaire-design.md](inventaire-design.md).
- Référence locale Portia V5 d'origine : `Documents/Portia-v5-reference`, servie sur 127.0.0.1:8095.
- Avatawork sur une copie de la base : `DB_NAME=avatawork_compare`, servi sur 127.0.0.1:8096.
- Captures côte à côte : `node scripts/compare-v5-screens.mjs [filtre]`, écrites dans `Documents/comparaison-v5/<écran>/`.

## Vagues

1. **Coque et primitives.**
   - Barre latérale et bouton de repli V5.
   - Navigation (menu Studio en sections V5, rail vers Recents), menus mobiles.
   - Suppression du script global d'infobulles, de `anchored.js` et de `select-enhancer` (retour au `select.input` natif).
   - Boutons icône, cases, radios, classes non définies, chargements.
   - Confirmations : `delete-modal` et `modal-element` partout, `modal-close.twig`.
   - Menus `.menu[data-open]`, onglets `.tabs`, toasts à la place des messages inline, aide sous forme `ul.info`.
2. **Chat.** Tout ce qui existe en V5 revient en V5 :
   - composer `x-composer-input` unique (chat, éditeur, widget flottant, hôte de Veille) ;
   - `modelPicker` + `models-modal`, modales Options et assistants, pièces jointes, actions de message, réflexion ;
   - menu d'effort, incognito, citation, libellés d'outils via `config.tools`.

   Les ajouts Avatawork (dossier, citations, brainstorm, agent, Composio, panneau de travail) sont reconstruits avec les primitives V5.
3. **Studios.**
   - Image et Vidéo sur les gabarits V5 : composer en bas, `tool-tabs`, `media-grid`, `generation-actions`, `models`, chips de paramètres.
   - Les extras Avatawork (styles, cinéma, Animer en vidéo, références, masque, lien vers un dossier) sont reconstruits en V5.
   - Musique sur le gabarit Imagine.
   - Paramètres de modèle : une seule implémentation.
   - Explorer devient l'onglet Communauté.
   - Visual Studio : primitives V5 et sélecteur de modèle V5.
4. **Modules Avatawork.** Missions/Automatismes, Veille, Dossiers, Coach, PromptKit, Éditeur, Sources/Microsoft, panneau d'accès en modale V5, présentation client, pages d'admin Avatawork. Chacun reçoit la head bar, le panneau Details et les primitives V5.

Chaque vague se termine par :

- les captures côte à côte des écrans touchés ;
- les suites de tests (PHPUnit, Vitest, lint Twig) et le build ;
- un commit.
