# Fusion Portia 5.0.0 dans Avatawork

## Où et comment

- La branche `upstream/portia` contient Portia tel quel : 4.1.1, puis 5.0.0 par-dessus. Le thème `heyportia/default` y est rangé à l'emplacement `packages/avatawork/default`.
- La branche `refonte/v5-fusion`, dans le dossier `Documents/Avatawork-v5`, part de `codex/recette-fiabilite-modules` (e97cfef8).
- Un premier commit indique à git que 4.1.1 est déjà intégré. La fusion de 5.0.0 est ensuite en cours, sans commit.
- Pour une prochaine version d'Portia : ajouter un commit sur `upstream/portia`, puis lancer `git merge upstream/portia`.

## Décisions (Yves, 2026-09-17)

1. **Studio Musique gardé.** On conserve Composer, les compositions et Aimlapi. La migration V5 `Version20260824160835`, qui supprimait les compositions, est retirée.
2. **Writer V5 adopté** (un assistant qui ouvre une conversation). Les documents restent pourtant : Éditeur, livrables de l'Agent, Dossiers, Coach et transcriptions reposent sur `DocumentEntity`, soit une cinquantaine de fichiers. On garde donc `DocumentEntity` et `DocumentResource`, et on retire la migration `Version20260825113545`, qui transformait tous les documents en conversations.
3. **Coder supprimé**, comme dans V5. La migration qui transforme les code_document en document est conservée.
4. **Studios et chat d'Avatawork gardés**, enrichis des nouveautés V5 (Canvas, questions de clarification, cartes média, Recents, head bar, Details, Settings).
5. **Design : tokens et primitives de V5.** Le résultat doit donner l'impression d'Avatawork construit sur V5. Avatawork n'apporte que sa marque et ses fonctionnalités, et ses CSS de primitives sont réécrits avec celles de V5.

Autres choix :

- `migrations/update/Version50000.php` est retiré. Il effaçait du disque des fichiers qu'Avatawork garde, et Avatawork ne se met pas à jour par ZIP.
- `CompletionServiceInterface` (complétion en flux) est gardé, car la Veille, AgentWork, WorkFolder, PromptKit, l'Éditeur et les transcriptions l'utilisent. Les services fournisseurs devront implémenter à la fois cette interface et `TextCompletionServiceInterface` (V5).
- Les écrans de licence et `sections/pricing.twig` du thème restent supprimés.

## À reporter (fichiers supprimés par V5, contenu Avatawork à replacer)

- [ ] `templates/app/account/overview.twig` (e97cfef8) : connexions Composio, liaison Microsoft, export et effacement du compte. À intégrer dans les pages `settings/*` de V5.
- [ ] `account/overview.twig` utilisait `user|json_encode|raw` : vérifier le même point dans `settings/account.twig`.
- [ ] `data/presets.yml` : remplacer « Portia » par « Avatawork » dans `data/seeds`.
- [ ] `Custom/TitleGeneratorService` : réappliquer `helper->prepareChatCompletionsBody()` dans `Custom/CompletionService::complete()`.
- [ ] Passer de `generate_image` à `generate_media` (22 occurrences Avatawork).
- [x] Équivalents sqlite : inutiles. Une installation sqlite crée le schéma depuis les entités (`SchemeApi::createFreshSqliteSchema`), donc les nouvelles colonnes V5 y sont déjà.
- [ ] Mettre les plugins de `packages/` au format V5 et passer à `heyportia/default ^2.1`.

## Lot 1 — fait (2026-09-17)

- **Traductions :** les 31 catalogues `locale/*/messages.po` et les 30 `theme.po` sont fusionnés.
  - On part d'Avatawork, sans rien modifier de l'existant.
  - V5 ajoute ses nouvelles phrases : 814 à 818 par langue pour le core, 102 à 103 pour le thème.
  - V5 remplit aussi les cases vides : 13 en français, 618 dans chacune des 28 autres langues.
  - Aucune commande `app:locale:*` n'a été lancée. La fusion est faite par un script gettext/gettext qui vérifie qu'aucune traduction n'est perdue.
- **`package.json` :** on garde editorjs et on ajoute lexical et thinking-orbs. `package-lock.json` est régénéré avec `npm install --package-lock-only`.
- **`vite.config.mjs` :** la configuration Avatawork est gardée, avec lexical ajouté dans `optimizeDeps`.
- **`composer.json` / `composer.lock` :** ceux d'Avatawork. Le thème V5 arrive directement dans le fork `packages/avatawork/default`.
- **`bin/console` :** version V5, avec le même code de sortie.
- **`config/commands.php` :** commandes Avatawork plus `app:import:seeds`, `app:locale:translate` et `app:locale:build`. `app:import:presets` pointe désormais sur `ImportSeedsCommand`, car V5 a supprimé `ImportPresetsCommand`.
- **`docs/openapi.json` :** on garde `/ai/compositions` et on retire `/ai/completions/{id}` et `/ai/completions/code`. `docs/admin-openapi.json` : on garde l'inventaire des routes Avatawork.
- **À vérifier plus tard :**
  - `ExtractLocaleMessagesCommand` a été mis à jour par V5. Ne pas le lancer avant d'avoir vérifié qu'il préserve les traductions (voir la mémoire « app:locale:extract détruit des traductions »).
  - `scripts/static-analysis-baseline.json` cite encore `ImportPresetsCommand`.

## Lot 2 — moteur, fait (2026-09-17)

81 fichiers `src/` et `config/` résolus par 5 agents en parallèle, puis raccordés.

- **Registre des modèles :**
  - V5 ajoute 25 modèles et en retire 5 ; aucun prix Avatawork n'est modifié.
  - Le type `composition` est remis dans `schema.json`, car V5 l'avait retiré.
  - `fal-ai/flux-pro` est gardé, cité dans un test.
- **Complétion :** les 6 `CompletionService` implémentent `CompletionServiceInterface` (Avatawork, en flux) et `TextCompletionServiceInterface` (V5, `complete()`). Les TitleGeneratorService sont remplacés par le `Titler` global de V5.
- **Modèle utilitaire :** V5 a supprimé `PlanConfig::$titler` et `WriterConfig::$model`. La Veille (analyse et éditorial), RemovalTargetPhraser, les transcriptions, OutputTemplateFieldFiller, PromptKit et WorkSystemBlueprintGenerator lisent désormais `option.features.titler.model` (réglages → Utilitaires), avec `gpt-4.1-mini` par défaut.
- **Presets :**
  - Le `model` de V5 est mappé sur la colonne Avatawork `default_model`, et la migration `Version20260901044820` est retirée.
  - `Version20260902085017` ne crée plus `preset.settings`, qui existe déjà (`Version31000`).
  - `PresetAccessControl` réunit les deux jeux de règles ; la vérification de plan de V5 s'appelle `denyUnlessPlanGrants`.
- **Bibliothèque :** `document` et `composition` sont remis dans la table de correspondance des types, dans `ItemType` et dans les filtres (la fusion automatique les avait retirés). Rétablis depuis HEAD : `GenerateCompositionCommand`, `CompositionServiceInterface`, `CompositionDetails`, `CompositionResource`, `ComposerConfig`, `snippets/icons/composer.twig`.
- **Coder :** références retirées dans `WorkFolderLinkResolver` et `ClientPresentationAssetFormatter`.
- **État `UNREAD` (V5) :** les contrôles `=== COMPLETED` passent à `isSuccess()` / `isTerminal()` dans les webhooks et synchroniseurs fal/Luma, dans GenerationFeedbackContextFactory et dans la source des documents du Coach. Sans cela, il y avait un risque de double traitement et de double facturation.
- **`generate_image` → `generate_media` :**
  - `CapabilityRegistry` passe à la nouvelle clé.
  - `PlanConfig` et `Preferences` relisent l'ancienne clé.
  - `migrations/update/Version50000Avatawork.php` recopie l'option `features.tools.generate_image` vers `generate_media`, car V5 ne fournit aucune migration pour cela.
- **Sécurité :** `ChatFeatureGate` d'Avatawork est gardé à la place de `ToolAccessControl` de V5 sur `ConversationApi` et `MessageApi`. V5 laisse passer un espace sans abonnement.
- **`AccountView` :** redirige vers `/app/settings/*` (V5). `/app/account/connections` reste (Composio, Microsoft) et une entrée « Connections » est ajoutée au menu.

### À traiter (lots 3, 4 et 5)

- [ ] **Tests à mettre à jour** (constructeurs positionnels) :
  - handlers : GenerateMessage, ImageSurvivesTitleFailure, GenerateSpeechAuthorization, TranscriptionHandler, LibrarySourceAuthorization, OptionalTitleGenerator (`titlerModel()` a disparu) ;
  - fournisseurs : AnthropicToolTurnReplay, AnthropicUsageAcrossRounds, AssistantInstructionsInjection, MemoryInjection, OpenAiTerminalEvents, OpenRouterFusion, ToolFailureTolerance, ToolRoundLimit, WorkspaceKnowledgeToolRounds, GenerateImageTool, et peut-être FalAiPayloadBuilder.
- [ ] Vérifier que le container injecte bien `QuestionAnswerResolver` dans GenerateMessageCommandHandler. Sans lui, les questions de clarification ne peuvent pas reprendre.
- [ ] Vérifier que `GenerateImage` n'affiche pas deux fois l'image (carte média V5 plus fichier joint Avatawork).
- [ ] Vérifier que les images d'entrée ne sont pas stockées deux fois (`InputMediaStore` V5 plus upload des services Luma, fal et xAi).
- [ ] `DocumentEntity::getFiles()` et `CompositionEntity::getFiles()` doivent inclure les fichiers d'entrée du parent.
- [ ] **JS :** `item.state !== 3` dans imagine.js (923) et video.js (1157, 1835) doit aussi accepter l'état 6 (UNREAD).
- [ ] **Templates :**
  - `generate_image` reste dans chat.twig, editor.twig, message.twig, supercharged.twig, admin/plan.twig et plan-snapshot.twig ;
  - `preset-wizard.twig` doit recevoir `selected_source` et `can_edit_preset` ;
  - des liens `/app/writer/{id}` restent dans editor.twig, library/documents.twig, promptkit-template.twig et writer-library.twig ;
  - `WriterPresetLibraryRequestHandler` rend encore `writer.twig`, supprimé ;
  - `index.js` importe encore coder.js et writer.js ;
  - `library/index.twig` utilise encore `icons/coder.twig`.
- [ ] Pages admin Composio, coach, brainstorm et visual-studio à intégrer dans les réglages V5. Libellés « Connections » à traduire.
- [ ] Plugin AX BRAIN : `getSystemInstructions(?MessageEntity)` a été modifié, il faut incrémenter la version et le réinstaller.
- [ ] Doublon à nettoyer : `ModelDirectory` (V5) et `ChatModelDirectory` (Avatawork).
- [x] Vérifier la lecture du fil communauté quand `AccessPolicyMode` est ENFORCE. `LibraryItemAccessControl` accorde la seule lecture d'un élément listé (communauté activée, PUBLIC, non supprimé) ; test `CommunityFeedEnforceReadTest`. Le panneau d'accès publie et retire (images et vidéos).

## Tests après le lot 2 — fait

- **Suite PHPUnit Unit :** 120 échecs nouveaux au départ, contre 2 sur Avatawork avant la fusion.
  - Tests du moteur : 24 classes remises au nouveau câblage (`PersonalizationBuilder`, `Titler`, `InputMediaStore`, `getOwner()`). `GenerateDocumentCommandHandlerTest` est supprimé, car le Writer a été retiré. Les tests xAi attendent désormais `UNREAD`, et les protections anti-rejeu comme la sortie des médias ont été revérifiées.
  - Contrats : 5 handlers V5 exposaient le message d'une exception, c'est corrigé. Le contenu de démarrage V5 (seeds, .po, TargetLocator) passe à la marque Avatawork. L'OpenAPI est synchronisée (+9 routes V5). Le test des placeholders français compare maintenant chaque forme plurielle.
- `package.json` passe en version 5.0.0 (contrat VERSION).

## Lot 3 — primitives et tokens V5, fait

- **Primitives V5 :** `theme.css`, `.button`, `.input`, `.menu`, `.badge`, `.tabs`, `.modal` (voile sur `::before`, bottom sheet déplaçable, plein écran), scrollbars et toasts.
- **Classes Avatawork gardées,** alignées sur les rayons et tokens V5 : `.checkbox`, `.studio-composer*`, select-enhanced, veille, citation, editor, visual-studio-shared, rails des dossiers, et les contrôles de réflexion, de plage et de couleur.
- **Changements visibles :**
  - fin du forçage de toutes les graisses à 500 (le semi-gras et le gras de V5 reviennent) ;
  - modales V5 plus aérées ;
  - selects avec une bordure ;
  - focus des champs selon V5 ;
  - police Noto Serif et Inter 300 rechargées.
- **Comportements JS de base fusionnés :** modal.js (V5 drag + fermeture d'Avatawork), sidebar.js (volets V5 + repli et menus mobiles d'Avatawork), markdown-element (assainissement d'Avatawork + repaint V5 sur `animate`), translate.js (fonctions V5 + chargeur lazy d'Avatawork).
- **`delete-modal.twig` :** version V5, avec `details` échappé (faille XSS de V5 corrigée).
- **Règle de performance gardée :** pas de `transition-all`, et pas de durée au-delà de 220 ms (test motion-navigation). Les `transition-all` de V5 sont remplacés par des transitions explicites.

## Lot 4 — écrans, fait

- **Coque :**
  - structure V5 (Recents, nouveau bouton, menu compte/espace fusionné, volets à droite) ;
  - entrées Avatawork gardées : Coach, Veille, Visual Studio, menu Studio avec verrous de plan, rail des conversations épinglées ;
  - bouton de repli de la barre latérale et bouton de réouverture gardés.
- **Réglages :**
  - Connexions (Composio et méthodes de connexion Microsoft) : `/app/account/connections`, entrée dans Réglages → Compte ;
  - export des données et effacement du compte : `/app/settings/security` ;
  - le retour SSO `/app/account?error=sso|linked=` redirige vers les connexions en gardant la query.
- **Installation :** assistant V5 avec la marque Avatawork, étape du contenu de démarrage, sans étape de licence.
- **Admin :**
  - formule : `generate_media`, Canvas, questions de clarification ; Musique, styles Studio, AX BRAIN et Composio gardés ;
  - formulaire de preset V5, avec les types PromptKit et style ;
  - navigation des réglages qui réunit les pages V5 (langues, seeds, communauté, utilitaires) et les pages Avatawork ;
  - `plan.js` : `composer: {}` restauré dans les valeurs par défaut.
- **Bibliothèque :** carte Artefacts (Canvas) ajoutée ; Documents et Musique gardés ; liens des documents vers `/app/editor/{id}`.
- **Chat :**
  - chat Avatawork complet, plus Canvas, cartes de questions, cartes média, envoi de fichiers seuls, head bar et Details, Recents ;
  - le panneau de travail Avatawork (livrables, sources, automatisations) devient le volet « work » ;
  - le partage V5 ouvre le panneau d'accès d'Avatawork.
- **Studios :**
  - Studio Image, Studio Vidéo et Studio Musique d'Avatawork, plus : étagère de templates V5, onglet Communauté, Enhance et Surprise me (le composer V5 remplace les ~50 prompts d'exemple codés en dur), tags `@image1`, head bar et Details, « Réviser » qui recharge les références ;
  - l'état 6 (non lu) compte comme terminé.
- **Transcriber :** structure V5 ; actions Avatawork gardées (documents dans l'éditeur, dossiers, mémoire). Voiceover, isolateur de voix et classifier passent en version V5.
- **Registre :** libellés des images clés ajoutés aux 11 nouvelles cartes vidéo V5.
- **Assets régénérés :** `npm run assets:locales` (31 catalogues) et `npm run assets:icons` (406 icônes). `npx vite build` passe.

### Encore ouvert

- [x] **Accès :** le panneau d'accès publie dans le fil communauté et le retire ; la puce affiche « Communauté ». En mode ENFORCE, seule la lecture d'un élément publié est ouverte.
- [x] **Traductions françaises :** 110 entrées pour les écrans V5 et 121 pour l'éditeur, Visual Studio, les Dossiers et les listes. `build-locales.php` extrait aussi `p__`/`n__`, et translate.js les lit.
- [x] **Icônes :** vocabulaire V5 (décision d'Yves du 2026-09-18) : carrés arrondis et menu vertical, appliqué par `scripts/align-icons-v5.php` (390 lignes). Les lignes qui viennent telles quelles de V5 ne sont pas touchées.
- [x] **`editor.css` :** primitives V5 (menus, bordures, rayons) et couches documentées, avec les toasts à 140, sous les modales. Les citations ne s'affichent plus comme deux boîtes vides.
- [ ] **Transcription :** vérifier que la politique d'upload accepte les types audio/vidéo pour la transcription dans le chat.
- [ ] **`admin/settings/aimlapi.twig` :** ni route ni lien (déjà le cas avant la fusion).
- [ ] **Extensions :** `extra/extensions` est vide dans le worktree, il faut lancer composer install pour installer le thème et les plugins (PreviewRequestHandlerTest).

## Lot 5 — recette, fait (2026-09-18)

- **Suites automatiques :**
  - PHPUnit Unit : 2 947 tests, dont 1 échec qui existait déjà.
  - Vitest : 671 tests, tous passent.
  - Lint Twig : 368 templates, aucune erreur.
  - `npx vite build` passe.
- **Parcours e2e (`npm run test:e2e:release-authenticated`) :** 10 parcours passent. Les 2 échecs (mode agent d'un assistant et mission) échouent aussi sur Avatawork avant la fusion ; ce ne sont pas des régressions.
- **Captures :** `tests/e2e/fusion-v5-screens.spec.ts` couvre 13 écrans, sans aucune erreur console. Il tourne sur un banc ouvert avec `AVATAWORK_E2E_SHOWCASE=1` (studios, outils et compte admin ouverts). Deux défauts trouvés et corrigés :
  - JSON échappé deux fois dans les `xdata` des pages de réglages V5 ;
  - navigation coupée par le rail sur le chat.
- **Répétition des migrations,** faite sur une copie de la base locale (`<DB_NAME>_v5_rehearsal`) :
  - 5 migrations V5 appliquées ;
  - bibliothèque identique avant et après (224 conversations, 69 documents, 6 images, 3 vidéos, 3 mémoires) ;
  - `preset` gagne `preview_file_id` et `hover_file_id`, sans doublon ;
  - `Version50000Avatawork` recopie `generate_image` vers `generate_media`.
- **Schéma :** l'écart entre le mapping ORM et la base est identique avant et après la fusion (435 écarts, tous préexistants : tables Avatawork gérées en SQL). La fusion n'en ajoute aucun.
- **Environnement local du worktree :** le `.env` du worktree pointe sur la copie de répétition. `var/security` et `extra/extensions` ont été copiés depuis le dépôt principal (ils ne sont pas versionnés).

## Avant la mise en production

1. Faire la même répétition sur une copie de la base de **production**, surtout pour vérifier les compositions de la Musique, absentes de la base locale.
2. Relire les points encore ouverts plus haut : accès communauté, traductions françaises des nouvelles chaînes V5, icônes, `editor.css`.
3. Pousser la branche `refonte/v5-fusion` et ouvrir une PR vers `main`. La branche `upstream/portia` doit être poussée aussi, pour les prochaines versions.
