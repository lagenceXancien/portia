#### Portia · Brouillons

# Backlog de la recette du 11/11

Ce document transforme le retour de recette du 11/11 en un ticket prêt à développer. Il est écrit pour quelqu'un qui découvre la plateforme. Il dit ce qui ne va pas et pourquoi (la cause trouvée dans le code). Il donne aussi les fichiers à ouvrir, ce qu'il faut changer et comment vérifier que c'est fini.

Analyse du code de `sana` au 11/11 · 1 ticket

## Avant de commencer

Portia est une application web PHP (gabarits Twig) avec un front en JavaScript (Alpine.js, et React pour le Studio visuel), construit avec Vite. Aujourd'hui, presque tout ce que l'utilisateur tape ou joint dans un Studio ne vit que dans la mémoire de la page. Un rechargement efface tout.

| Ce que vous cherchez | Où c'est |
|---|---|
| Studio Image (logique) | `resources/assets/js/app/imagine.js` |
| Studio Vidéo (logique) | `resources/assets/js/app/video.js` |
| Studio Musique (logique) | `resources/assets/js/app/composer.js` |
| Chat | `resources/assets/js/app/chat.js`, `resources/views/snippets/chat/composer.twig` |
| Code commun aux Studios (réglages, restauration d'une génération) | `resources/assets/js/app/model-params.js` |
| Mémoire « dernier modèle utilisé » | `resources/assets/js/app/last-used.js` |
| Stockage de fichiers dans le navigateur (exemples existants) | `resources/assets/js/app/chat-handoff.js`, `recording-backup.js` |
| Déconnexion | `resources/assets/js/base/index.js` (`window.avataworkLogout`), `src/Presentation/RequestHandlers/LogoutRequestHandler.php` |
| Identité de la session côté front | `resources/views/layouts/base.twig` (`window.state.user`, `window.state.workspace`) |

#### Règles de la maison

- Une correction = une branche partie de `origin/main`, puis une PR. Rien n'est poussé, fusionné ou installé sur la recette sans accord.
- Les textes de l'interface s'écrivent en anglais dans le code (`__('Draft restored')`) et se traduisent en français à la main dans `locale/fr-FR/LC_MESSAGES/messages.po`, puis `npm run assets:locales`. Ne jamais lancer `app:locale:extract` : cette commande efface des traductions.
- L'interface reprend les composants existants de la plateforme (bandeaux, notifications, boutons).
- Après une modification JavaScript : `npm run build`. Tests : `npx vitest run` (front), `vendor/bin/phpunit` un fichier à la fois (serveur), `npm run test:e2e` (bout en bout).
- Un test appelle le vrai code (pas une copie de la fonction dans le test) et doit échouer si on retire la fonctionnalité.

## Vue d'ensemble

Un seul ticket, découpé en lots livrables l'un après l'autre. Le lot 2 (Image et Vidéo) répond directement au retour et passe en premier après le socle. Les estimations sont en jours de développement, tests compris, pour quelqu'un qui découvre le code.

| Ticket | Sujet | Retour | Priorité | Estimation | Dépend de |
|---|---|---|---|---|---|
| D1 | Garder le prompt, les réglages et les références après un rechargement, et rappeler les prompts envoyés avec ↑ ↓ | 11/11 | Haute | 11 à 14 j (6 lots) | A1 (PR 2, références « Non envoyée ») |

Où tester : Studio Image (`/app/imagine`), Studio Vidéo (`/app/video`), Studio Musique (`/app/composer`), Chat (`/app/chat`) et son mode Studio, Studios intégrés à l'éditeur de documents (`/app/editor/{id}`) et à la timeline (`/app/missions/{m}/timelines/{t}`), puis Rédaction (`/app/writer/{preset}`), Voix off (`/app/voiceover`), Missions (`/app/missions`), Veille (`/app/veille`), Coach (`/app/coach`), Assistants (`/app/assistants/new`) et Préréglages (`/app/presets/new`).

#### Lot D · Priorité haute

## Ne plus perdre le travail en cours

*D1 · Priorité haute · Retour du 11/11 · 11 à 14 jours*

### Garder le prompt, les réglages et les références après un rechargement

**Issue GitHub :** [#265](https://github.com/lagenceXancien/portia/issues/265). Branches : `feat/drafts-studios` (lot 1) et `feat/drafts-chat-and-apps` (lot 2), qui porteront `Closes #265` (le lot 1 `Refs #265`).

#### Décisions prises le 11/11

1. **Fichiers de l'ordinateur** : une copie des octets dans IndexedDB (Blob ou File), jamais une data URI ni du base64, et jamais un « lien local » (le navigateur ne donne pas le chemin sur le disque). Appeler `navigator.storage.persist()`. Limites (MDN) : Chrome et Edge jusqu'à 60 % du disque par origine ; Firefox, au mieux le plus petit de 10 % du disque et 10 Gio par groupe, ou 50 % si le stockage est persistant ; Safari (macOS 14, iOS 17 et plus) environ 60 %, les versions plus anciennes 1 Gio puis une demande. Sous pression, le navigateur efface les origines non persistantes les moins récemment utilisées. Safari supprime les données écrites par script d'un site sans interaction de l'utilisateur pendant 7 jours. Les références de la Bibliothèque sont gardées par identifiant. En secours, si la copie échoue : « Mettre dans la Bibliothèque ».
2. **Après une génération ou un envoi accepté**, le brouillon est effacé. **Aucun historique de prompts n'est stocké.** ↑ et ↓ parcourent, comme dans un terminal, les prompts **déjà envoyés**, lus dans les données que l'app charge déjà : dans le Chat, les messages de l'utilisateur de la conversation chargée, avec la page précédente quand on dépasse ceux qui sont chargés ; dans les Studios Image, Vidéo et Musique, les générations passées de l'utilisateur dans ce Studio, depuis la liste que l'app charge déjà, page par page de la même façon. ↓ redescend. La dernière position est toujours le prompt en cours, pas encore envoyé. ↑ n'agit que si le curseur est sur la première ligne du champ, ↓ que s'il est sur la dernière.
3. **Conservation** : 7 jours sans utilisation, puis suppression. **Un seul brouillon par app, par espace de travail et par utilisateur.** Le Chat a un brouillon pour toute l'app, pas un par conversation. Un Studio intégré compte comme son app hôte : un brouillon pour l'éditeur de documents, un pour la timeline.
4. **Demander avant de restaurer** : à l'ouverture, une fenêtre de la plateforme (pas une boîte du navigateur) : « Vous avez un travail en cours. Voulez-vous continuer ? », boutons « Continuer » et « Nouveau ». « Nouveau » supprime le brouillon.

#### Constat

Les mots du retour : « Je choisis des références, j'écris un prompt, je recharge la page par erreur ou quelque chose recharge, et tout est perdu, je dois reprendre. Il faudrait corriger tout cela et tout garder, même si les références sont lourdes. Selon qu'elles viennent de la Bibliothèque ou de l'ordinateur, on peut trouver un moyen de garder un lien et pas la référence elle-même, et sauvegarder le prompt aussi. Il faudrait le sauvegarder avec une clé liée à l'application, par exemple /imagine, /video, /chat… »

Ce qui est perdu aujourd'hui, application par application :

- **Studio Image** : le prompt et le prompt négatif, les fichiers de l'ordinateur (`images[]` et chaque zone `media{}`, masque compris), les images prises dans la Bibliothèque (`libraryReferences`), l'image source du mode « Modifier » (`sourceImage`), les réglages (`params`), le masque peint, le gabarit, le style, les séries. Le modèle revient, mais c'est le dernier modèle **utilisé pour générer**, pas celui affiché : il n'est mémorisé qu'à l'envoi. Le prompt transmis depuis un autre Studio est lu puis effacé : un deuxième rechargement le perd. Sur `/app/imagine/{id}`, l'aperçu revient, mais la boîte est vide.
- **Studio Vidéo** : la même chose, avec en plus les images clés (`frameItems`) et l'ordre choisi, la vidéo source, le son source et les réglages cinéma. L'image passée depuis le Studio Image (`?image=`) est retirée de l'URL au premier chargement : au rechargement suivant, elle ne revient pas.
- **Studio Musique** : le prompt, le prompt négatif, tous les réglages (instrumental, durée, paroles…) et l'onglet Musique / Effets sonores / Tout. Pas de référence en jeu ici.
- **Chat** : le message en cours, les fichiers de l'ordinateur, les éléments de la Bibliothèque joints, le niveau de raisonnement, l'agent choisi, le dossier de travail choisi dans le sélecteur, et le mode Studio avec tout le contenu de son îlot Image ou Vidéo. Sur un nouveau chat, rien ne survit avant le premier envoi, car l'URL reste `/app/chat`.
- **Studios intégrés à l'éditeur et à la timeline** : le document et la timeline sont bien gardés, mais la boîte Studio ouverte (prompt, références, réglages) est perdue et le Studio se referme.
- **Autres pages** : les réponses de la Rédaction et l'étape en cours (retour à l'étape 1), le texte de la Voix off, les prompts des Missions et de la Veille, les réponses du Coach, les formulaires Assistant et Préréglage non enregistrés.

#### Cause trouvée

Tous ces champs sont des données Alpine simples, en mémoire seulement. Aucun Studio n'écrit de brouillon, et aucun n'a de garde avant de quitter la page. Ce qui survit aujourd'hui passe par quatre chemins seulement :

- `last-used.js` garde dans localStorage le dernier modèle et le dernier outil (`last_used_imagine.model`, `last_used_video.workflow`…). C'est du texte seulement, écrit à l'envoi (et, pour l'outil, à l'ouverture du mode « Modifier »), et la clé ne dépend ni de l'utilisateur ni de l'espace de travail.
- L'URL garde l'élément ouvert (`/app/imagine/{id}`, `/app/chat/{id}`) : le serveur renvoie l'aperçu, pas le formulaire.
- `studio-handoff.js` passe le prompt d'un Studio à l'autre dans sessionStorage, mais une seule fois.
- Dans le chat, la file d'attente d'une conversation existante est gardée dans localStorage (`chat-queue:<conversationId>`) et revient en pause. Le message en cours, lui, n'est pas gardé.

Ce qui existe déjà et sert de base :

- **Les références de la Bibliothèque partent déjà sous forme d'identifiants**, pas de fichiers : `source_image_ids[]` en Image, `frame_library_item_ids[]` en Vidéo, `library_item_ids[]` dans le chat. Garder un « lien » plutôt que la référence est donc naturel pour elles.
- **Pour un fichier de l'ordinateur, le navigateur ne donne jamais son chemin sur le disque.** Garder un lien veut donc dire garder une copie. `chat-handoff.js` range déjà des objets File tels quels dans IndexedDB, et `recording-backup.js` y garde des enregistrements lourds avec reprise après un plantage. IndexedDB peut donc garder des références lourdes.
- **`restoreGeneration()` et `putBackInputFile()` (`model-params.js`) savent déjà remettre** un prompt, des réglages, des fichiers et des sources de la Bibliothèque dans les bonnes zones, à partir d'identifiants et de positions. C'est le code du « Remixer » : le brouillon peut le réutiliser.
- L'éditeur de documents a déjà le schéma voulu pour son contenu : file d'attente dans localStorage sur `pagehide`, identifiant d'onglet, synchronisation entre onglets par `BroadcastChannel`.
- `uploadImageToLibrary()` (`model-params.js`) transforme un fichier de l'ordinateur en élément de la Bibliothèque, donc en identifiant.
- **Les prompts envoyés sont déjà sur la page** dans le Chat, les trois Studios, la Voix off et les Missions. Les flèches ↑ ↓ peuvent donc les lire sans rien stocker :
  - Studios : la liste Récents charge les 25 dernières créations de l'app dès l'ouverture, chacune avec son `params.prompt`, puis la page suivante à la demande.
  - Chat : la conversation ouverte est chargée en entier, messages compris, sans pagination.
  - Rédaction et Coach : les réponses passées ne sont pas chargées sur leur page.
- **La fenêtre de confirmation existe** : `confirmWindow()` (`base/confirm.js`). Il lui manque un libellé configurable pour le bouton refus.
- **Aucune flèche n'agit aujourd'hui sur un champ de prompt** : `<x-composer-input>` (Lexical) ne gère que Entrée, et ↑ ↓ déplacent seulement le curseur.

#### Fichiers

Brouillon :

- `resources/assets/js/app/imagine.js` : les champs en mémoire vers la ligne 133, `init()` vers 175, `findModel()` vers 257 et `findInitialWorkflow()` vers 294, `rememberModel()` vers 416, choix dans la Bibliothèque (`confirmReferenceLibrary()`) vers 910, envoi (`submit()`) vers 1078, `actionNew()` vers 1600
- `resources/assets/js/app/video.js` : les champs en mémoire vers la ligne 88, `init()` vers 136 (dont `?image=` vers 206), `findModel()` vers 215, `rememberModel()` vers 371, choix dans la Bibliothèque (`confirmReferenceLibrary()`) vers 990, envoi (`submit()`) vers 1263, `actionNew()` vers 1685
- `resources/assets/js/app/model-params.js` : `remixParams()` vers la ligne 1153, `REMIX_SOURCES` vers 1169, `restoreGeneration()` vers 1272, `putBackInputFile()` vers 1332, `uploadImageToLibrary()` vers 970
- `resources/assets/js/app/composer.js` : champs vers la ligne 65, `findModel()` vers 135, `applyModel()` vers 153, `defaultWorkflow()` vers 238 (appelé dans `init()` vers 98), envoi `{...params, prompt}` vers 320
- `resources/assets/js/app/chat.js` : `files` et `libraryAttachments` vers la ligne 564 (`libraryAttachments` vient de `library-attachments.js`), `studioMode` vers 572, `prompt` vers 630, file d'attente (`restoreQueue()`, `saveQueue()`) vers 770, envoi (`submit()`) vers 4000
- `resources/assets/js/app/model-picker.js` : ordre de `findModel()` vers la ligne 698, `rememberModel()` vers 838
- `resources/assets/js/app/editor.js` : `docStudio` vers la ligne 903, `openDocumentStudio()` vers 2077, `pagehide` vers 935, file d'enregistrement vers 3403
- `resources/assets/js/app/timeline-editor.js` : état du Studio vers la ligne 1593, `prepareIsland()` vers 1621
- `resources/assets/js/app/last-used.js`, `chat-handoff.js`, `recording-backup.js`, `studio-handoff.js` : les mécanismes existants à imiter
- `resources/assets/js/base/index.js` : `window.avataworkLogout`, ligne 36
- `resources/views/layouts/base.twig` : `window.state.user` et `window.state.workspace`, vers la ligne 146
- `src/Presentation/RequestHandlers/LogoutRequestHandler.php` : la déconnexion côté serveur
- Autres pages (lot 5) : `preset-wizard.js` (25), `voiceover.js` (17), `missions.js` (92), `veille.js` (302), `coach.js` (286), `assistant.js` (22), `promptkit.js` et `promptkit-template-create.js`

Fenêtre « Continuer / Nouveau » :

- `resources/assets/js/base/confirm.js` : `confirmWindow({ heading, message, confirm, danger })`, lignes 7 à 45. Elle crée un `<modal-element class="open">` et renvoie une promesse. Le bouton refus est fixé à `p__('button', 'Cancel')` ligne 25. Échap et le clic dehors renvoient `false`, comme le bouton refus. Déjà utilisée dans `work-folder.js` (6, 489).
- `resources/assets/js/base/modal.js` (143, 187-190) et `base/index.js` (280) : l'autre voie, une `<modal-element name="…">` déclarée dans le Twig et ouverte par `window.modal.open(name)`, comme `editor-restore-revision-modal` (`editor.js:4097`).

Navigation ↑ ↓ dans les prompts envoyés :

- `resources/assets/js/base/composer-input-element.js` : l'élément `<x-composer-input>` (ligne 114), qui n'enregistre que `KEY_ENTER_COMMAND` (466-486). C'est là qu'il faut ajouter ↑ ↓ et la détection « curseur sur la première / la dernière ligne visuelle ».
- `resources/views/snippets/chat/composer.twig` (146-152, menu des mentions `mentionMatches()` ligne 152) et `resources/views/snippets/media-composer.twig` (33-41) : les champs de prompt, qui ne déclarent que `@keydown.enter`. `media-composer.twig` est inclus par `imagine.twig`, `video.twig`, `composer.twig`, `editor.twig`, `timeline/panel-film.twig` et `chat/composer.twig`.
- `resources/views/snippets/voiceover-composer.twig` (38) : un `<textarea>` simple, curseur lu par `selectionStart` / `selectionEnd`.
- Studios : `resources/assets/js/app/recents.js` (62-66, `fetchPinned()` puis `fetch()` à l'init) et `recents-store.js` (`GET /library/{type}?limit=25&starting_after=<dernier id>` ligne 40 et 129-180, fin de liste `loaded = true` ligne 170, épinglés à part ligne 95). Type de la page : `api_type` dans `imagine.twig:18` (`images`), `video.twig:18` (`videos`), `composer.twig:65` (`compositions`). Tri du plus récent au plus ancien (`src/Ai/Application/Commands/ListLibraryItemsCommand.php:19`), filtré par utilisateur, espace de travail et mode privé (`src/Presentation/RequestHandlers/Api/Library/ListItemsRequestHandler.php:57-69`), 250 au plus par page (`src/Shared/Domain/ValueObjects/MaxResults.php:11-12`).
- Où est le prompt : `src/Presentation/Resources/Api/ImageResource.php` (42-45) et `VideoResource.php` (42) via `GenerationParamsResource.php` (valeur de plus de 8 192 octets retirée, lignes 34 et 59) et `GenerationPresetResource.php` (gabarit verrouillé : `prompt` et `negative_prompt` retirés, 47-58). Musique : `CompositionResource.php:32` (paramètres bruts). Voix off : `SpeechResource.php` (36, 40), liste Récents déclarée dans `voiceover.twig:15-19`.
- Chat : `resources/assets/js/app/chat.js` : `openConversation()` (1888-1916, `GET /library/conversations/{id}`, servi par `ReadItemRequestHandler.php:47` et 97), amorce de préréglage (part `type: 'preset'`, 1432-1434), `select()` qui remplit `this.map` (3114-3133), `generateTree()` qui construit la branche visible `this.tree` (3164-3215). Côté serveur : `src/Presentation/RequestHandlers/App/ChatView.php:195`, `src/Presentation/Resources/Api/ConversationResource.php` (62-68), injection dans `resources/views/templates/app/chat.twig:66`, `MessageResource.php` (108-130), `src/Ai/Domain/Entities/ConversationEntity.php` (collection sans `OrderBy` lignes 28-29, `getMessages($start, $limit)` 60-64 jamais limitée).
- Missions : `resources/assets/js/app/missions.js` (167, 214) : `GET /missions?without_chat=1&offset=&q=` (50 par page, `next_offset`, `item.prompt`) et `GET /missions/{id}/history?before=` (50 par page, `next_cursor`, lignes `role: 'instruction'` et `from_person: true`), servis par `src/Presentation/RequestHandlers/Api/Missions/MissionsRequestHandler.php` (199-209, 231-249) et `MissionStore.php:268`.
- Gestionnaires de flèches existants, hors du champ de prompt, à ne pas casser : molettes Cinéma (`chat/composer.twig:404`, `546`, `studio-options-fields.twig:392`, `timeline/macros.twig:11`), ← → des créations (`templates.js:136-137`, `300-307`), timeline (`timeline-editor.js:735`, `753-754`), menus (`item-actions.js:180-190`, `library-media-actions.js:90`, `select-enhancer.js:590-595`), raccourcis globaux (`base/shortcuts.js:123`, `215`).

#### Ce qu'il faut faire

1. **Un module unique `draft-store.js`, avec un brouillon par app.** Il range les brouillons dans IndexedDB (base `avatawork-drafts`, avec un magasin `drafts` pour le JSON et un magasin `blobs` pour les fichiers). Il offre `load(key)`, `save(key, json, blobs)`, `clear(key)` et `clearAll()`, avec un try/catch partout, comme `last-used.js` et `recording-backup.js`. Si IndexedDB est indisponible, le JSON seul va dans localStorage.
   - Clé : `portia:draft:<workspaceId>:<userId>:<appKey>`, avec les identifiants de `window.state`. Une seule clé par app, par espace de travail et par utilisateur.
   - `appKey` : `/app/imagine`, `/app/video`, `/app/composer`, `/app/chat`, `/app/editor`, `/app/timeline`, `/app/writer`, `/app/voiceover`, `/app/missions`, `/app/veille`, `/app/coach`, `/app/assistants`, `/app/presets`. Il ne dépend jamais d'un identifiant dans l'URL : `/app/imagine/<uuid>` utilise `/app/imagine`, et toutes les conversations utilisent `/app/chat`.
   - Un Studio intégré utilise la clé de son hôte : l'îlot de l'éditeur écrit dans `/app/editor`, celui de la timeline dans `/app/timeline`, le mode Studio du Chat dans `/app/chat`. Le brouillon note d'où il vient (`origin` : conversation, document et bloc, mission et timeline, préréglage), pour savoir où remettre le contenu.
2. **Ce qui est gardé.** Une enveloppe commune `{v:1, appKey, origin, savedAt, tabId, model, workflow, prompt, negativePrompt, params, templateId, styleId, cinema, refs:[…]}`. Chaque référence vaut `{zone, position, kind:'library'|'local', id?, fileId?, target?, blobKey?, name, mime, size}`, sur le modèle de `input_files[].meta.slot/position`.
   - Studio Image : prompt, prompt négatif, réglages, `sourceImage`, `libraryReferences` par zone, `images[]`, `media{}`, masque peint (en PNG, sans l'historique), gabarit, style, et le modèle affiché même sans génération. Dans `model-params.js`, écrire `serializeComposer()` et `restoreComposer()`, partagés avec la Vidéo, en réutilisant `restoreGeneration()` et `putBackInputFile()`.
   - Studio Vidéo : la même chose, avec `frameItems` (ordre et source), `sourceVideo`, `sourceAudio` et réglages cinéma.
   - Musique : prompt, prompt négatif, réglages et onglet.
   - Chat : `prompt`, `libraryAttachments`, `files`, `reasoning`, `selectedAgentId`, `agentMode`, `workFolderId`, `studioMode` et le contenu de l'îlot. La file d'attente garde son comportement actuel : elle revient en pause.
   - Formulaires (lot 5) : Rédaction (`values`, `index`, `isReviewing`), Voix off (texte, voix), Missions et Veille (`prompt`, `message`, `followUpDraft`, `routineForm`), Coach (`answer`, `roleplayDraft`, champs de l'onboarding), formulaires Assistant et Préréglage non enregistrés.
   - Ordre du modèle au chargement : `?model=` > brouillon (après « Continuer ») > dernier utilisé > défaut. Le prompt transmis depuis un autre Studio (`studio.handoff`) et l'image `?image=` entrent dans le brouillon dès leur lecture.
   - Écriture : le JSON environ 500 ms après la dernière modification, et tout de suite sur `pagehide` et sur `visibilitychange` (page masquée). Un garde `beforeunload` ne sert que pendant l'écriture d'un fichier lourd. Un brouillon vide (aucun prompt, aucune référence, aucun réglage changé) n'est pas écrit.
3. **Références de la Bibliothèque : par identifiant.** Seulement `id`, `fileId` et `target`, jamais l'URL, qui peut être signée ou expirer. À la restauration, chaque référence est rechargée par identifiant, avec les mêmes appels que `REMIX_SOURCES`, pour que le serveur contrôle les droits. Sur une réponse 404 ou 403, elle est retirée et un message le dit : « 1 référence n'est plus disponible et a été retirée. » Les autres restent. Si le modèle restauré accepte moins de références, on garde le comportement « Non envoyée » de la PR 2 (A1).
4. **Fichiers de l'ordinateur : une copie en Blob.**
   - À l'ajout du fichier, ses octets sont copiés une seule fois dans le magasin `blobs`, en Blob ou File tel quel. Jamais de data URI ni de base64. Le JSON ne contient que sa `blobKey`.
   - Appeler `navigator.storage.persist()` au premier fichier gardé, pour que le navigateur ne l'efface pas en manque de place.
   - Limites des navigateurs (MDN) : Chrome et Edge jusqu'à 60 % du disque par origine ; Firefox, sans persistance, au mieux le plus petit de 10 % du disque et 10 Gio par groupe, ou 50 % du disque si le stockage est persistant ; Safari (macOS 14, iOS 17 et plus) environ 60 %, les versions plus anciennes 1 Gio puis une demande à l'utilisateur. Sous pression, le navigateur efface d'abord les origines non persistantes les moins récemment utilisées. Safari supprime les données écrites par script d'un site sans interaction de l'utilisateur pendant 7 jours.
   - Si la copie échoue (`QuotaExceededError`, fichier plus gros que `navigator.storage.estimate()` moins une marge, navigation privée du navigateur) : afficher sous la vignette « Ce fichier ne sera pas gardé si vous rechargez » avec l'action « Mettre dans la Bibliothèque » (`uploadImageToLibrary()`). Le fichier devient alors une référence par identifiant.
5. **Fenêtre « Continuer / Nouveau » à l'ouverture.**
   - Si un brouillon non vide existe pour l'app, la page s'affiche vide puis ouvre une fenêtre de la plateforme : titre « Vous avez un travail en cours. », message « Voulez-vous continuer ? », boutons « Continuer » et « Nouveau ». Jamais de `confirm()` du navigateur.
   - Réutiliser `confirmWindow()` (`base/confirm.js`) en lui ajoutant un paramètre `cancel` pour le libellé du bouton refus (aujourd'hui fixé à « Cancel »), et l'appeler avec `danger: false` pour que « Continuer » ne soit pas rouge.
   - « Continuer » restaure tout le brouillon (étapes 2 à 4). « Nouveau » supprime le brouillon et ses fichiers, et la page reste vide.
   - Échap et le clic dehors renvoient aujourd'hui `false`, comme « Nouveau ». Ajouter un troisième résultat (« fermé sans choisir ») pour ne pas effacer le brouillon dans ce cas (voir « À trancher »).
   - Studios intégrés : la fenêtre s'ouvre quand on ouvre le Studio de l'éditeur ou de la timeline, pas au chargement du document.
   - Textes en anglais dans le code (`__('You have work in progress.')`, `__('Do you want to continue?')`, `p__('button', 'Continue')`, `p__('button', 'New')`), traduits à la main dans `messages.po`.
6. **Effacer après un envoi accepté.** Après une génération ou un envoi accepté (réponse 2xx), le brouillon de l'app est supprimé en entier, fichiers compris. La page garde ce qu'elle affiche, et la prochaine modification écrit un nouveau brouillon. Le modèle reste connu par `last-used.js`. Le brouillon est aussi supprimé sur « Nouveau » (`actionNew`) et quand un formulaire est enregistré (Assistant, Préréglage).
7. **Navigation ↑ ↓ dans les prompts envoyés, sans rien stocker.**
   - Un module `prompt-navigator.js` partagé. Il reçoit une source (`items()` déjà chargés, `loadMore()` pour la page suivante, `done()` quand tout est chargé) et le champ. Il garde en mémoire une position : la dernière est toujours le prompt en cours, pas encore envoyé.
   - ↑ remonte du plus récent au plus ancien. Quand on dépasse ce qui est chargé, il appelle `loadMore()` puis continue. Il s'arrête sans bruit au plus ancien.
   - ↓ redescend. Au bout, le prompt en cours revient tel qu'il était : il est mis de côté au premier ↑ et ne se perd jamais en naviguant.
   - Les prompts vides sont sautés, et deux prompts identiques qui se suivent n'en font qu'un (une série produit plusieurs éléments avec le même prompt).
   - Seul le prompt change. Les références, les réglages et le modèle du champ ne bougent pas. Le curseur se place en fin de texte.
   - **Règle du curseur.** ↑ ne change de prompt que si le curseur est sur la première ligne visuelle du champ, ↓ que s'il est sur la dernière, retours à la ligne automatiques compris. Sinon, les flèches déplacent le curseur comme d'habitude. Ajouter à `<x-composer-input>` les commandes `KEY_ARROW_UP_COMMAND` et `KEY_ARROW_DOWN_COMMAND` de Lexical et deux méthodes, `isCaretOnFirstLine()` et `isCaretOnLastLine()`, calculées à partir de la sélection Lexical et des rectangles du curseur. Pour le `<textarea>` de la Voix off, utiliser `selectionStart` et `selectionEnd`.
   - Pas de navigation si une touche Maj, Ctrl, Alt ou Cmd est enfoncée, si une sélection de texte est en cours, pendant une saisie IME, ni quand le menu des mentions @ du Chat est ouvert (`mentionMatches()` non vide).
   - **Sources, app par app :**
     - Studios Image et Vidéo : la liste Récents déjà chargée (`recents-store.js`, `GET /library/{images|videos}?limit=25&starting_after=…`), triée du plus récent au plus ancien. Le texte est `item.params.prompt`. Un élément sans prompt (valeur de plus de 8 192 octets retirée, gabarit verrouillé) est sauté. Utiliser la liste chronologique (`fetch()`), pas celle des épinglés ni l'onglet Créations (`templates.js`, chargé seulement à son ouverture). Page suivante : le `fetch()` existant du store, jusqu'à `loaded = true`.
     - Studio Musique : la même liste avec `compositions`, texte dans `item.params.prompt`.
     - Chat : les messages `role === 'user'` de la conversation ouverte écrits par l'utilisateur courant (`message.user.id`, une conversation pouvant être partagée) (`conversation.messages[]`, champ `content`), triés par `created_at` car la collection n'a pas d'ordre garanti. Exclure le message d'amorce d'un préréglage (part `type: 'preset'`, déjà testé par `isPresetSeed()`). La conversation est chargée en entier aujourd'hui : ↑ s'arrête au premier message. Si une pagination des messages arrive, `loadMore()` chargera la page précédente.
     - Voix off : la liste Récents `speeches`, texte dans `item.params.prompt` (ou `item.content`).
     - Missions : sur la liste, `item.prompt` de `GET /missions?without_chat=1` (50 par page, `next_offset`). Attention : cette liste contient toutes les missions que l'utilisateur a le droit de voir (partagées, lancées par une routine : `routine_id`), et `publicView()` ne donne pas leur auteur ; sauter au moins celles qui ont un `routine_id`. Dans le fil d'une mission, les lignes `role: 'instruction'` et `from_person: true` de `GET /missions/{id}/history` (50 par page, `next_cursor`) ; `from_person` vaut pour toute personne, pas seulement l'utilisateur courant.
     - Rédaction, Coach, Veille (question libre), Assistants et Préréglages : aucun prompt envoyé n'est chargé sur la page, ou ce sont des formulaires. Pas de navigation ↑ ↓.
   - Un prompt rappelé puis modifié est enregistré dans le brouillon comme n'importe quelle saisie.
8. **Conservation de 7 jours.** Chaque lecture ou écriture met à jour `savedAt`. Au démarrage, les brouillons sans utilisation depuis plus de 7 jours sont supprimés, avec les fichiers orphelins. Un brouillon dont `v` ne correspond plus est ignoré sans bruit.
9. **Plusieurs onglets.** Chaque écriture porte un `tabId` et un `savedAt`, et la dernière écriture l'emporte. Un `BroadcastChannel('portia-drafts')` prévient les autres onglets. Un onglet resté inactif ne réécrit pas par-dessus un brouillon plus récent : il propose « Brouillon modifié dans un autre onglet · Recharger ».
10. **Mode privé et déconnexion** (lot 6).
    - Mode privé de la plateforme (`Alpine.store('privateMode').active`, lu dans localStorage par `private-mode.js:88-106` ; `window.state.private_mode` ne donne que la disponibilité) : aucun brouillon n'est lu ni écrit, et aucune fenêtre ne s'ouvre. La navigation ↑ ↓ reste possible, car elle lit seulement les listes déjà chargées, elles-mêmes limitées au mode privé.
    - `window.avataworkLogout` supprime la base `avatawork-drafts` et les clés `portia:draft:*` avant d'appeler le serveur.
    - `LogoutRequestHandler` envoie `Clear-Site-Data: "storage"`, pour couvrir aussi une session expirée.
    - Au démarrage, tout brouillon d'un autre utilisateur ou d'un autre espace de travail est supprimé.
    - Ne jamais enregistrer : clés API ou BYOK, jetons, jeton CSRF, options d'administration, URLs signées, contenu d'un élément de la Bibliothèque, texte d'un commentaire d'un autre utilisateur (son identifiant seulement), réponses du serveur, enregistrement vocal en cours (déjà couvert par `recording-backup.js`).
11. **Tests.**
    - Vitest, sur le vrai code : `draft-store.js` avec un faux IndexedDB (écriture, relecture, une seule clé par app, effacement, 7 jours, quota dépassé, repli sur localStorage, Blob relu à l'identique) ; `serializeComposer()` et `restoreComposer()` (ordre des références, mélange Bibliothèque et fichiers, zone absente du modèle) ; `prompt-navigator.js` (↑ ↑ ↓ ↓ revient au prompt en cours, `loadMore()` appelé au bout de la page, doublons et vides sautés, arrêt au plus ancien) ; `isCaretOnFirstLine()` et `isCaretOnLastLine()` ; `confirmWindow()` avec `cancel` et le troisième résultat.
    - Playwright, avec la génération interceptée (`page.route` sur l'appel de génération, réponse 2xx simulée, aucun crédit consommé) : les scénarios de « C'est fini quand ».

Découpage : lot 1, le socle (`draft-store.js`, fenêtre, `prompt-navigator.js`, détection du curseur) ; lot 2, Studios Image et Vidéo ; lot 3, Musique et Chat ; lot 4, îlots de l'éditeur, de la timeline et du Chat ; lot 5, formulaires texte, Voix off et Missions ; lot 6, mode privé et déconnexion.

Hors périmètre au premier lot : l'échantillon de voix en cours d'enregistrement (`voiceControl`) et les notes de capture du transcripteur.

#### C'est fini quand

- **Recette du 11/11, Studio Image** : 2 images de la Bibliothèque, 1 image de l'ordinateur, un prompt, un format changé. Rechargement (F5) : la fenêtre « Vous avez un travail en cours » s'ouvre. « Continuer » rend le prompt, les 3 références dans le même ordre et le format. Refaire le test en rechargeant à chaque étape : juste après le choix du modèle (le modèle affiché revient, pas le dernier utilisé), pendant la saisie du prompt, après un masque peint, en mode « Modifier » (l'image source revient), et sur `/app/imagine/{id}` (aperçu et formulaire rempli). Chaque fois, « Nouveau » donne une boîte vide, et un nouveau rechargement n'ouvre plus la fenêtre.
- **Studio Vidéo** : image de départ, image de fin, vidéo source, un ordre modifié : tout revient avec « Continuer ». Une image passée depuis le Studio Image revient après un deuxième rechargement.
- **Musique, Chat, îlots, formulaires** : un rechargement à chaque étape, puis « Continuer », rend le prompt, les réglages et les pièces jointes ; « Nouveau » repart de zéro. Dans le Chat, un brouillon commencé sur une conversation est le même sur une autre conversation ou sur un nouveau chat, car il n'y en a qu'un pour l'app ; même chose avec le mode Studio ouvert. Dans l'éditeur et la timeline, la réouverture du Studio ouvre la fenêtre et « Continuer » rend la boîte.
- **Après une génération acceptée** (interceptée en test) : un rechargement n'ouvre plus la fenêtre, et le brouillon a disparu d'IndexedDB.
- **Navigation ↑ ↓** : dans chaque Studio, après 3 générations avec des prompts différents, écrire un début de prompt sans l'envoyer. ↑ affiche le dernier prompt envoyé, puis les précédents. Avec plus de 25 créations, ↑ continue sur la page suivante (requête `starting_after` visible dans l'onglet Réseau). ↓ redescend et rend, au bout, le début de prompt non envoyé, intact. Dans un prompt de plusieurs lignes, ↑ ailleurs que sur la première ligne déplace le curseur sans changer de prompt ; même chose pour ↓ ailleurs que sur la dernière ligne, retours à la ligne automatiques compris. Dans le Chat, ↑ parcourt les messages envoyés de la conversation ouverte, sans l'amorce d'un préréglage, et rien ne change quand le menu @ est ouvert. Voix off et Missions : même chose avec leurs listes (page suivante comprise).
- **Fichier lourd** : une vidéo locale de plusieurs centaines de Mo revient avec « Continuer ». Avec un quota simulé trop petit (outils du navigateur), le message « Ce fichier ne sera pas gardé » s'affiche, et « Mettre dans la Bibliothèque » le garde ensuite par identifiant.
- **Référence supprimée entre-temps** : une image de la Bibliothèque mise dans le Studio puis supprimée dans un autre onglet. Après rechargement et « Continuer », elle est retirée, le message « 1 référence n'est plus disponible et a été retirée » s'affiche et les autres références restent.
- **Après 7 jours** (horloge avancée en test) : aucune fenêtre, rien n'est restauré, le brouillon et ses fichiers sont supprimés.
- **Deux onglets** sur `/app/imagine` : une modification dans l'onglet A, puis un retour sur l'onglet B, qui propose « Recharger » et n'écrase pas le brouillon de A.
- **Mode privé** : aucun brouillon n'est écrit, aucune fenêtre ne s'ouvre au rechargement.
- **Déconnexion** : après la déconnexion puis une connexion avec un autre compte sur le même navigateur, aucun brouillon ne revient (vérifier dans l'onglet Application du navigateur qu'IndexedDB et les clés `portia:draft:*` sont vides).
- Les tests Vitest et Playwright passent, et échouent si on retire l'appel à `draft-store.js`, à `prompt-navigator.js` ou à la fenêtre.

#### À trancher

Rien : décisions prises le 11/11. Les points de détail apparus dans le code sont tranchés :

1. **Échap ou clic hors de la fenêtre** : ferme sans choisir. La page reste vide, le brouillon est gardé et la fenêtre revient au prochain chargement.
2. **Chat, quelle branche** : ↑ parcourt la branche affichée (`this.tree`), pas tous les messages de `map`.
3. **Chat, nouveau chat** : pas de navigation tant que rien n'est envoyé. **Dès le premier message envoyé dans la conversation, le mécanisme s'active** : ↑ parcourt alors les messages envoyés de cette conversation.
4. **Studio Image, périmètre de la liste** : ↑ parcourt « mes images dans cet espace de travail », y compris celles faites depuis le Chat ou l'éditeur.
5. **Îlots de l'éditeur et de la timeline** : pas de navigation ↑ ↓ dans les îlots au premier lot (le brouillon, lui, est gardé).
6. **Transfert depuis un autre Studio** (`studio.handoff`, `?image=`, `?model=`) : le transfert est un choix explicite, il remplace le brouillon sans ouvrir la fenêtre.
7. **Rédaction, un seul brouillon pour plusieurs préréglages** : « Continuer » sur un autre préréglage que celui du brouillon ouvre le préréglage d'origine (`origin`).
