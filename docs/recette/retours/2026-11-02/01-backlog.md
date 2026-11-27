#### Portia · Studios Image et Vidéo

# Backlog des retours de recette du 02/11

Ce document transforme la deuxième vague de retours de recette en tickets prêts à développer. Il est écrit pour quelqu'un qui découvre la plateforme : chaque ticket dit ce qui ne va pas, pourquoi (la cause trouvée dans le code), quels fichiers ouvrir, quoi changer et comment vérifier que c'est fini.

Analyse du code de `main` au 09/11 (commit c7d204d40) · 9 tickets en 3 lots · Retours : points 1 à 5 de la recette

## Avant de commencer

Portia est une application web PHP (gabarits Twig) avec un front en JavaScript (Alpine.js, et React pour le Studio visuel), construit avec Vite et Tailwind. Les Studios Image et Vidéo appellent des modèles d'IA, pour la plupart via le service fal.ai. Le dépôt est `lagenceXancien/portia`, branche `main`.

| Ce que vous cherchez | Où c'est |
|---|---|
| Studio Image (logique) | `resources/assets/js/app/imagine.js` |
| Studio Vidéo (logique) | `resources/assets/js/app/video.js` |
| Studio Musique (logique) | `resources/assets/js/app/composer.js` |
| Code commun aux Studios (réglages, estimation, restauration des fichiers) | `resources/assets/js/app/model-params.js`, `templates.js`, `studio-batch.js` |
| Pages des Studios | `resources/views/templates/app/imagine.twig`, `video.twig`, `composer.twig` |
| Morceaux d'écran partagés | `resources/views/snippets/` (boutons sous un résultat, fenêtre des modèles, zone des références…) |
| Liste des modèles et de ce qu'ils acceptent | `config/registry/base.json` (schéma : `config/registry/schema.json`) |
| Réception d'une génération côté serveur | `src/Presentation/RequestHandlers/Api/Ai/ImagesApi.php`, `VideoApi.php` |
| Enregistrement d'une génération et de ses références | `src/Ai/Application/CommandHandlers/GenerateImageCommandHandler.php`, `GenerateVideoCommandHandler.php`, `src/Ai/Infrastructure/Services/InputMediaStore.php` |
| Appels à fal.ai | `src/Ai/Infrastructure/Services/FalAi/` (`ImageService.php`, `VideoService.php`) |
| Traductions | `public/locale/fr-FR/` (fichier .po) |

#### Règles de la maison

- Une correction = une branche partie de `origin/main`, puis une PR vers `lagenceXancien/portia`. Rien n'est poussé, fusionné ou installé sur la recette sans l'accord d'Yves.
- Les textes de l'interface s'écrivent en anglais dans le code (`__('Remix')`) et se traduisent en français à la main dans le .po, puis `php scripts/build-locales.php`. Ne jamais lancer `app:locale:extract` : cette commande efface des traductions.
- L'interface reprend les composants existants de la plateforme (boutons, menus, fenêtres). Pas de liste déroulante ni de champ date natif du navigateur.
- Après une modification JavaScript : `npm run build`. Tests : `npx vitest run` (front), `vendor/bin/phpunit` un fichier à la fois (serveur), et le banc de bout en bout `node scripts/run-release-authenticated-e2e.mjs` avec `AVATAWORK_E2E_GREP="nom du test"`.
- Avant d'ajouter ou de modifier un modèle, lire sa page sur fal.ai (onglet API) pour avoir les vrais noms de champs et les limites.

## Vue d'ensemble

L'ordre suit la priorité demandée par la recette : d'abord ce qui fait perdre du travail, puis ce qui bloque des modèles, puis l'interface. Les estimations sont en jours de développement, tests compris, pour quelqu'un qui découvre le code.

| Ticket | Sujet | Retour | Priorité | Estimation | Dépend de |
|---|---|---|---|---|---|
| A1 | Changer de modèle ne vide plus le prompt ni les références | 5 | Haute | 2 j | — |
| A2 | « Remixer » recharge toute la génération, références comprises | 1 | Haute | 3 j | A1 |
| A3 | Remixer depuis la Musique et les autres écrans | 1 | Haute | 1 j | A2 |
| B1 | Tableau des références acceptées par chaque modèle | 4 | Moyenne | 2 j | — |
| B2 | Brancher les références de MiniMax H3 et H3 Max | 4 | Moyenne | 1,5 j | — |
| B3 | Brancher les références manquantes des autres modèles | 4 | Moyenne | 3 à 5 j | B1 |
| C1 | Bouton « Remixer » visible sans faire défiler | 2 | Interface | 1 j | — |
| C2 | Compléter le registre : marque, famille, version, date de sortie | 3 | Interface | 1,5 j | — |
| C3 | Nouveau sélecteur de modèles : groupé, trié, compact, avec recherche | 3 | Interface | 4 j | B1, C2 |

C1, C2 et B1 n'attendent rien et peuvent démarrer en parallèle de A1. La maquette finale du sélecteur (C3) peut venir de Marc-Aurèle : C2 et la logique de C3 se font sans l'attendre, seul l'habillage s'ajustera.

#### Lot A · Priorité haute

## Ne plus perdre le travail de l'utilisateur

*A1 · Haute · Retour 5 · 2 jours*

### Changer de modèle ne vide plus le prompt ni les références

#### Constat

Quand l'utilisateur change de modèle, ses images de référence disparaissent et un message lui demande de les ajouter à nouveau. La recette veut qu'elles restent, avec un simple avertissement si le nouveau modèle en accepte moins.

#### Cause trouvée

Choisir un modèle appelle `selectModel()`, qui appelle `reset()`. Cette fonction remet les réglages par défaut du modèle, ce qui est voulu, mais elle appelle aussi `clearAttachments()`, qui vide toutes les pièces jointes : `images`, `media` et `libraryReferences`. En plus, un observateur sur `adapter` refait un `reset()` et affiche le message « The added images were removed ». Le Studio Vidéo fait la même chose. Changer d'outil (Créer, Modifier…) passe aussi par `selectModel()` ou `reset()`.

Le prompt n'est pas effacé par ce chemin. Il l'est par un modèle (template) verrouillé (`templates.js`, `this.prompt = null`) et par les boutons « Nouveau ». Si la recette constate encore un prompt vidé après A1, demander le parcours exact pour le reproduire.

#### Fichiers

- `resources/assets/js/app/imagine.js` : `$watch('adapter')` vers la ligne 236, `selectModel()` vers 400, `selectWorkflow()` vers 443, `reset()` et `clearAttachments()` vers 880, envoi du formulaire vers 1060
- `resources/assets/js/app/video.js` : `$watch('adapter')` vers 195, `selectModel()` vers 345, son `reset()` et son envoi
- `resources/views/snippets/model-references.twig` : la zone qui affiche les références

#### Ce qu'il faut faire

1. Séparer deux gestes qui sont aujourd'hui mélangés : « remettre les réglages du modèle » (garder dans `reset()`) et « vider les pièces jointes » (sortir `clearAttachments()` de `reset()`). Les appels qui doivent vraiment tout vider (bouton « Nouveau », Remixer avant de recharger) appellent `clearAttachments()` eux-mêmes.
2. Supprimer le `reset()` en double et le message dans les observateurs `$watch('adapter')` des deux Studios.
3. Garder toutes les références en mémoire, même celles que le modèle courant ne prend pas. Ajouter une petite fonction qui calcule ce qui sera envoyé : les N premières selon la limite du modèle (`config.images.limit`, `config.frames.limit`, `limit` de chaque entrée de `config.media_inputs`). L'envoi du formulaire utilise cette fonction au lieu de tout envoyer.
4. Dans la zone des références, griser les vignettes en trop et afficher l'avertissement demandé : « Ce modèle accepte 2 références : seules les 2 premières seront envoyées ». Si le modèle n'accepte aucune référence : « Ce modèle n'utilise pas de référence : elles sont gardées pour un autre modèle ». Texte en anglais dans le code, traduit dans le .po.
5. Une zone propre à un modèle (par exemple « Vidéos de référence » de Seedance) qui n'existe pas sur le nouveau modèle : garder les fichiers sous la même clé dans `media`, ne pas les envoyer, les réafficher au retour sur un modèle qui a cette zone.
6. Faire la même chose dans le Studio Vidéo pour les images clés (`frameItems`), la vidéo source et le son source.

#### C'est fini quand

- Recette du retour 5 : prompt + 4 références sur FLUX 3, passage à un modèle qui n'en accepte qu'une, retour sur FLUX 3 : le prompt et les 4 références sont intacts, dans le même ordre.
- Sur le modèle à 1 référence, l'avertissement s'affiche et la requête envoyée ne contient qu'une image (onglet Réseau du navigateur).
- Un test vitest couvre la fonction « ce qui sera envoyé » : limite plus petite, aucune référence, zone absente.
- Un scénario du banc e2e refait la recette ci-dessus.

*A2 · Haute · Retour 1 · 3 jours · Après A1*

### « Remixer » recharge toute la génération, références comprises

#### Constat

« Remixer » recopie le prompt mais perd les images de référence. Attendu : le prompt, toutes les références dans le même ordre, le modèle, le format, la qualité, le fond et les autres options. Une nouvelle génération sans rien toucher doit envoyer exactement les mêmes paramètres que l'originale.

#### Comment ça marche aujourd'hui

À chaque génération, le serveur garde une copie de chaque fichier envoyé (`InputMediaStore::storeAll()`), avec la zone d'où il vient dans `meta.slot` (`images`, `frames` ou `media_xxx`). Ces copies reviennent au front dans `input_files`. « Remixer » appelle `actionRemix()` du Studio, qui remet le prompt et les réglages, change de modèle, puis retélécharge ces fichiers avec `restoreInputFiles()` (`model-params.js`).

#### Causes trouvées

1. **Le changement de modèle efface ce qu'on vient de remettre.** `actionRemix()` appelle `selectModel()`, puis l'observateur `$watch('adapter')` refait un `reset()` un instant plus tard, pendant que les fichiers se téléchargent. Selon la vitesse du réseau, les références arrivent avant ou après ce nettoyage. A1 supprime ce problème.
2. **Les références sont rangées selon le modèle courant, pas selon la génération.** Dans le Studio Image, `restoreReferenceImages()` met tout ce qui n'est pas une zone `media_` dans `this.images`, coupé à la limite du modèle. Si le modèle n'a pas de bloc `images`, rien n'est remis, sans message.
3. **L'image source du mode « Modifier » est jetée** (`this.sourceImage = null`) et jamais remise.
4. **Dans le Studio Vidéo, la vidéo source et le son source ne sont pas remis** (un commentaire du code le dit). Les générations vidéo vers vidéo et la synchronisation labiale perdent donc leur entrée principale.
5. **Les images choisies dans la Bibliothèque laissent une trace en double.** Elles partent en `source_image_ids[]` et `source_image_targets[]`, le serveur les transforme en fichiers (bien gardés), mais les identifiants restent aussi dans les paramètres enregistrés. `actionRemix()` ne les retire pas : ils repartent dans les paramètres au remix, sans leurs cibles. Vérifier dans l'onglet Réseau ce que ça envoie : doublon ou erreur 422.
6. **L'ordre n'est pas garanti.** Le serveur place les images de la Bibliothèque avant les fichiers envoyés depuis l'ordinateur (`ImagesApi.php`, vers la ligne 100). L'ordre enregistré peut donc différer de l'ordre affiché à l'utilisateur.
7. **Générations anciennes :** celles faites sur la recette entre le 16/10 et le 27/10 n'ont gardé aucune référence (une vérification de sécurité trop large les refusait, corrigée dans lagenceXancien/portia#103), et celles d'avant le 27/10 n'ont pas la zone d'origine. Elles ne peuvent pas être complètement rechargées.

#### Fichiers

- `resources/assets/js/app/imagine.js` : `actionRemix()` et `restoreReferenceImages()`, vers la ligne 1575
- `resources/assets/js/app/video.js` : `actionRemix()`, vers la ligne 1627
- `resources/assets/js/app/model-params.js` : `restoreInputFiles()`, vers la ligne 1135
- `src/Ai/Infrastructure/Services/InputMediaStore.php` : `storeAll()`
- `src/Presentation/RequestHandlers/Api/Ai/ImagesApi.php` et `VideoApi.php` : ordre des références

#### Ce qu'il faut faire

1. Faire A1 d'abord.
2. Garder l'ordre : au moment d'enregistrer, ajouter à chaque fichier sa position (`addMeta('position', n)` dans `storeAll()`, en suivant l'ordre affiché). Pour cela, le front envoie la liste dans l'ordre de la zone, et le serveur numérote dans cet ordre en mélangeant Bibliothèque et fichiers. Au rechargement, trier sur cette position.
3. Écrire une seule fonction partagée `restoreGeneration(resource)` dans `model-params.js`, utilisée par les deux Studios. Elle (a) vide les pièces jointes, (b) choisit le modèle, (c) remet les réglages après le `$nextTick` comme aujourd'hui, (d) remet chaque fichier dans sa zone d'origine (`meta.slot`), sans couper à la limite : A1 s'occupe d'avertir.
4. Retirer des paramètres rechargés tout ce qui désigne un fichier : `source_image_id`, `source_image_ids`, `source_image_targets`, `images`, `frames`, `media_*`, `source_video_*`, `source_audio_*`, `batch`.
5. Remettre l'image source du mode « Modifier » à partir de `params.source_image_id` (la même image de la Bibliothèque), et la vidéo et le son source dans le Studio Vidéo.
6. Si une génération n'a pas gardé ses références (cas 7), afficher « Les références de cette génération n'ont pas été conservées » au lieu de ne rien dire.
7. Garder le message actuel quand le modèle d'origine a été retiré (`reviseNotice()`).

#### C'est fini quand

- Recette du retour 1 : une image générée avec 3 références (dont une prise dans la Bibliothèque), « Remixer », le formulaire montre le même prompt, les 3 références dans le même ordre et les mêmes options.
- Une nouvelle génération sans rien toucher envoie les mêmes paramètres et les mêmes fichiers que l'originale. Le vérifier dans un scénario du banc e2e qui compare les deux requêtes (s'inspirer de `tests/e2e/studio-batch.spec.ts`).
- Même vérification en vidéo avec des images clés, puis avec une vidéo source.
- Un test PHPUnit vérifie que `storeAll()` numérote les fichiers dans l'ordre reçu.

*A3 · Haute · Retour 1 · 1 jour · Après A2*

### Remixer depuis la Musique et les autres écrans

#### Constat

La recette demande le même comportement depuis chaque endroit où le bouton apparaît.

#### Où le bouton apparaît

- Page de résultat Image et Vidéo, pendant et après la génération : `imagine.twig` et `video.twig` (deux fois chacun), via `snippets/generation-actions.twig`. Ces boutons appellent `actionRemix()` du Studio : A2 les corrige d'un coup.
- Fil des créations et historique : ils ouvrent la page de résultat, donc même chemin.
- Menu « … » d'un média dans l'éditeur de documents : `asset-card.js` vers la ligne 200, puis `editor.js` vers les lignes 1678 et 2138, qui appellent aussi `actionRemix()` du Studio intégré.
- Studio Musique : `composer.js`, `actionRemix()` vers la ligne 471. Il ne remet que le prompt, le modèle et les réglages, jamais de fichier.

#### Ce qu'il faut faire

1. Brancher la Musique sur `restoreGeneration()` (A2) pour ses entrées son et image.
2. Chercher toute autre entrée avec `grep -rn "actionRemix\|'remix'" resources/`, et vérifier chaque écran trouvé.

#### C'est fini quand

La recette du retour 1 passe depuis la page de résultat, le fil des créations, l'éditeur de documents et la Musique.

#### Lot B · Priorité moyenne

## Brancher les références partout où l'API les accepte

*B1 · Moyenne · Retour 4 (livrable) · 2 jours*

### Tableau des références acceptées par chaque modèle

#### Constat

La recette veut un tableau modèle → références acceptées (oui/non, maximum, type). Il servira aussi aux cartes du sélecteur (C3).

#### Ce qui existe

Le registre `config/registry/base.json` contient déjà cette information pour chaque modèle, sous trois formes :

- `config.images` : des images de référence, avec `limit` (maximum) ;
- `config.frames` : des images clés (départ, ou départ et fin) pour la vidéo ;
- `config.media_inputs` : des zones nommées (sujet, style, vidéo de référence, masque…), chacune avec son type et sa `limit`.

Il ne faut donc pas créer un second tableau à tenir à jour à la main : il deviendrait vite faux. Le tableau est produit à partir du registre. L'annexe en donne l'état actuel pour les 133 modèles image et vidéo.

#### Ce qu'il faut faire

1. Écrire un petit script `scripts/references-table.php` qui lit le registre et imprime le tableau (modèle, oui/non, maximum, types). C'est le livrable demandé par la recette.
2. Pour chaque modèle, ouvrir sa page sur fal.ai (onglet API, et les pages sœurs : `image-to-video`, `reference-to-video`, `edit`…), noter ce que l'API accepte et le comparer au registre. Consigner les écarts dans une liste qui alimente B2 et B3.
3. Un test vérifie que chaque `limit` du registre est un nombre positif et que chaque zone a un type connu (image, vidéo, son).

#### C'est fini quand

Le script produit le tableau, la liste des écarts avec l'API est écrite, et Yves l'a relue.

*B2 · Moyenne · Retour 4 · 1,5 jour*

### Brancher les références de MiniMax H3 et H3 Max

#### Cause trouvée

Dans le registre, `minimax/h3` et `minimax/h3-max` n'ont que des images clés (départ et fin, champs `image_url` et `end_image_url`). Or fal propose aussi `minimax/h3/reference-to-video`, vérifié le 09/11, qui accepte :

- `reference_image_urls` : images de sujet ou de style, jusqu'à 9 ;
- `reference_video_urls` : vidéos de mouvement, 3 au plus, de 2 à 15 s, 15 s en tout ;
- `reference_audio_urls` : sons, 3 au plus, mêmes durées ;
- 12 fichiers au total. Le prompt les désigne par leur type et leur ordre (« Image 1 », « Video 1 »).

Ces deux modèles n'ont pas non plus de bloc `config.product` (voir C2).

#### Fichiers

- `config/registry/base.json` : entrées `minimax/h3` et `minimax/h3-max`
- `src/Ai/Infrastructure/Services/FalAi/VideoService.php` : `hasReferenceMedia()` choisit l'adresse « référence » quand une zone de référence est remplie

#### Ce qu'il faut faire

1. Vérifier la page fal du H3 Max (les limites peuvent différer du H3).
2. Ajouter des `media_inputs` (images, vidéos, sons de référence) avec l'adresse `reference-to-video`, sur le modèle de Seedance 2.5, déjà branché de cette façon (zone `reference_videos`).
3. Vérifier dans `VideoService.php` que des références remplies basculent bien vers cette adresse, et que des images clés seules restent sur `image-to-video`. La fiche fal ne dit pas si on peut mélanger images clés et références : tester, et sinon afficher un avertissement.
4. Respecter la limite commune de 12 fichiers et le refus de mêler `target_audio_url` et sons de référence.
5. Mettre à jour le tarif si l'adresse « référence » coûte autrement.

#### C'est fini quand

Recette du retour 4 : sur MiniMax H3, une référence ajoutée, une génération, et la référence est bien transmise (requête vers `reference-to-video` visible dans les journaux) et visible dans le résultat. Un test PHPUnit sur `VideoService` vérifie le choix de l'adresse.

*B3 · Moyenne · Retour 4 · 3 à 5 jours · Après B1*

### Brancher les références manquantes des autres modèles

#### Pistes déjà repérées

- **42 modèles vidéo n'acceptent que des images clés** (aucune référence de sujet ou de style). Parmi eux, des familles qui ont une version « référence » chez fal, à vérifier en priorité : Seedance 2.0, Kling 3 et O3, Veo 3.1, Wan 3.0, Gemini Omni Flash, Grok Video, FLUX 3 vidéo.
- **Anomalie :** « Seedance 2.0 Reference to Video » et « Seedance 2.0 Fast Reference to Video » sont déclarés avec des images clés seulement, alors que leur nom dit « référence ». Vérifier leur page fal et corriger.
- **16 modèles n'acceptent aucune image.** Pour la plupart c'est normal (texte vers image seulement : FLUX.1 schnell, Recraft « Text to Image », SDXL…). À vérifier quand même : Ray 3.2, Marey, Ideogram 4 LoRA, FLUX.2 LoRA.

#### Ce qu'il faut faire

Pour chaque écart trouvé en B1, même méthode qu'en B2 : lire la page fal, ajouter la zone au registre avec la bonne limite et le bon type, vérifier le choix d'adresse dans `ImageService.php` ou `VideoService.php`, tester une vraie génération sur la recette. Une PR par famille de modèles, pour que chaque relecture reste petite.

#### C'est fini quand

La liste des écarts de B1 est vide, ou chaque écart restant a une raison écrite (par exemple : l'API le permet mais fal ne l'expose pas).

#### Lot C · Interface

## Rendre « Remixer » et le choix du modèle évidents

*C1 · Interface · Retour 2 · 1 jour*

### Bouton « Remixer » visible sans faire défiler

#### Cause trouvée

Le bouton fait partie de la rangée « What would you like to do? » placée sous le résultat (`snippets/generation-actions.twig`). Sur une grande image, il sort de l'écran.

#### Fichiers

- `resources/views/snippets/generation-actions.twig` : la rangée de boutons
- `resources/views/templates/app/imagine.twig` : génération en cours vers la ligne 95 (titre « Generating image... »), résultat terminé vers la ligne 136
- `resources/views/templates/app/video.twig` et `composer.twig` : mêmes emplacements

#### Ce qu'il faut faire

1. Placer « Remixer » dans la ligne du titre, à droite du statut « Génération en cours », et au même endroit quand la génération est terminée. Bouton avec icône et libellé, pas une simple icône.
2. Le retirer de la rangée du bas pour ne pas l'avoir deux fois.
3. Vérifier le libellé français : « Remixer », pas « Remix ».
4. Sur mobile, le titre et le bouton passent à la ligne proprement, le bouton reste dans le premier écran.
5. Faire valider l'emplacement par Marc-Aurèle, qui prépare l'interface finale.

#### C'est fini quand

Recette du retour 2 : le bouton est visible sans faire défiler, sur ordinateur (1366×768) et sur mobile (375×812), pendant et après la génération, en Image, Vidéo et Musique. Une capture de chaque cas est jointe à la PR.

*C2 · Interface · Retour 3 (préalable) · 1,5 jour*

### Compléter le registre : marque, famille, version, date de sortie

#### Cause trouvée

Pour grouper et trier, le sélecteur a besoin de quatre informations par modèle. Le registre n'en a qu'une partie :

- **Marque** (ByteDance, Google, Kuaishou…) : absente. `model-picker.js` la devine avec une table locale (`BRANDS`), et un commentaire dit déjà qu'un champ `brand` dans le registre doit la remplacer. Le champ `provider` ne convient pas : il vaut « fal.ai » pour la plupart des modèles.
- **Famille** : `config.product.family` existe, mais **31 modèles n'ont pas de bloc `product` du tout**. Ce sont surtout les plus récents (GPT Image 2.5, Nano Banana 2.1, FLUX 3, Seedance 2.5, Seedream 5, Kling 3.0 Turbo, Hailuo H3, Wan 3.0, Veo 3.1 Lite, Gemini Omni Flash…). La liste complète est dans l'annexe (famille en orange).
- **Version** : seulement dans le nom (« Kling 2.6 Pro »).
- **Date de sortie** : absente partout.

#### Ce qu'il faut faire

1. Ajouter au schéma (`config/registry/schema.json`), dans `config.product` : `brand` (texte), `version` (texte, par exemple « 2.6 Pro ») et `released` (mois au format `AAAA-MM`).
2. Remplir ces champs et `family` pour les 133 modèles. Famille = la ligne de produits sans la version (« Kling », « Seedance », « Nano Banana »). Les dates viennent de la page fal ou de l'annonce du fournisseur.
3. Ajouter un bloc `product` complet aux 31 modèles qui n'en ont pas (studios, outils, fonctions, rang), en copiant un modèle proche de la même famille.
4. Remplacer la table `BRANDS` de `model-picker.js` par la lecture de `product.brand`, avec la table en secours tant que tout n'est pas rempli.
5. Un test fait échouer le banc si un modèle image ou vidéo actif n'a pas `brand`, `family` ou `released`.

#### C'est fini quand

Les 133 modèles ont les quatre informations, le test passe, et rien ne change encore à l'écran : C3 s'en servira.

*C3 · Interface · Retour 3 · 4 jours · Après C2 et B1*

### Nouveau sélecteur de modèles : groupé, trié, compact, avec recherche

#### Cause trouvée

Les Studios utilisent une fenêtre commune, `snippets/studio-models-modal.twig` : une grille de grandes cartes sur deux colonnes, avec description, sans groupe ni tri. Elle sert aux Studios Image, Vidéo et Musique, au chat, à l'éditeur de documents et à la timeline : la changer une fois corrige tous ces écrans.

La logique de groupe existe déjà dans `resources/assets/js/app/model-picker.js` (`groupAdaptersByBrand()`, `groupAdaptersByFamily()`, `configAcceptsReferences()`, `adapterChips()`). Elle sert au Studio visuel (React) et au chat, mais pas à cette fenêtre.

#### Ce qu'il faut faire

1. **Structure** : premier niveau la marque, deuxième niveau la famille. Exemple : ByteDance → Seedance (2.5, 2.0…), Seedream (5, 4…) ; Kuaishou → Kling.
2. **Tri** : dans chaque famille, la version la plus récente en premier (`product.released`, puis le nom). Les anciennes versions sont repliées sous « Versions précédentes (n) ».
3. **Lignes compactes** : nom et version, puis 2 ou 3 repères seulement : références (« Réfs 9 » ou « Sans réf. »), coût en crédits, image ou vidéo. Pas de description dans la liste : elle s'affiche au survol, ou dans un panneau de détail à droite sur grand écran.
4. **Recherche** en haut, active dès l'ouverture : taper « kling » filtre aussitôt et ouvre les groupes qui contiennent un résultat. Entrée choisit le premier résultat.
5. **Groupes repliables** : le groupe du modèle sélectionné est ouvert à l'ouverture, ce modèle est mis en évidence et amené dans la vue. Mémoriser les groupes ouverts dans le navigateur.
6. **À garder** : épingler, « Upgrade plan » pour un modèle non inclus dans le forfait, lien vers le détail du modèle, noms affichés par `adapterDisplayName()`.
7. Réutiliser les fonctions de `model-picker.js` plutôt que les réécrire, et les composants existants de la plateforme pour les boutons et les repères.

#### C'est fini quand

- Recette du retour 3 : à l'ouverture, la dernière version de Kling se trouve en moins de 3 secondes sans faire défiler. Toutes les versions de Kling sont sous Kuaishou, la plus récente en haut. Chaque ligne montre d'un coup d'œil les références acceptées et le prix.
- Tests vitest sur le groupement et le tri (dates, versions précédentes, recherche).
- Captures sur ordinateur et sur mobile, dans les deux thèmes, jointes à la PR.

#### Annexe

## Références acceptées aujourd'hui, modèle par modèle

État du registre au 09/11 pour les 133 modèles image et vidéo actifs. C'est la base du tableau de B1 : il dit ce que Portia sait envoyer, pas encore ce que l'API accepte. Une famille en orange signale un modèle sans bloc `product` (C2).

| Modèle | Type | Famille | Références acceptées |
|---|---|---|---|
| **AuraSR**<br>`fal-ai/aura-sr` | Image | AuraSR | Images de référence : 1 max |
| **Bria Background Remove**<br>`fal-ai/bria/background/remove` | Image | Background Remover | Image (?) : 1 max |
| **Remove Background**<br>`fal-ai/imageutils/rembg` | Image | Background Remover | Image (?) : 1 max |
| **ClipDrop**<br>`clipdrop` | Image | *sans famille* | **Aucune** |
| **Face Enhancement**<br>`fal-ai/image-editing/face-enhancement` | Image | Face Enhance | Portrait image (?) : 1 max |
| **Face Retoucher**<br>`fal-ai/retoucher` | Image | Face Enhance | Portrait image (?) : 1 max |
| **FLUX 1.1 [pro/ultra]**<br>`fal-ai/flux-pro/v1.1-ultra` | Image | FLUX 1.1 [pro/ultra] | Images de référence : 1 max |
| **FLUX 1.1 [pro]**<br>`fal-ai/flux-pro/v1.1` | Image | FLUX 1.1 [pro] | Images de référence : 1 max |
| **FLUX 3**<br>`blackforestlabs/flux-3/text-to-image` | Image | *sans famille* | Images de référence : 10 max |
| **FLUX.1 [dev]**<br>`fal-ai/flux/dev` | Image | FLUX.1 [dev] | **Aucune** |
| **FLUX.1 [pro]**<br>`fal-ai/flux-pro` | Image | FLUX.1 [pro] | Images de référence : 1 max |
| **FLUX.1 [schnell]**<br>`fal-ai/flux/schnell` | Image | FLUX.1 [schnell] | **Aucune** |
| **FLUX.1 Kontext [max]**<br>`fal-ai/flux-pro/kontext/max` | Image | FLUX.1 Kontext [max] | Images de référence : 1 max |
| **FLUX.1 Kontext [pro]**<br>`fal-ai/flux-pro/kontext` | Image | FLUX.1 Kontext [pro] | Images de référence : 1 max |
| **FLUX.2 [dev]**<br>`fal-ai/flux-2` | Image | FLUX.2 [dev] | Images de référence : 3 max |
| **FLUX.2 [dev] LoRA**<br>`fal-ai/flux-2/lora` | Image | FLUX.2 [dev] | **Aucune** |
| **FLUX.2 [flex]**<br>`fal-ai/flux-2-flex` | Image | FLUX.2 [flex] | Images de référence : 3 max |
| **FLUX.2 [pro]**<br>`fal-ai/flux-2-pro` | Image | FLUX.2 [pro] | Images de référence : 3 max |
| **GPT Image 2**<br>`gpt-image-2` | Image | *sans famille* | Images de référence : 16 max |
| **GPT Image 2**<br>`openai/gpt-image-2` | Image | GPT Image 2 | Images de référence : 10 max<br>Mask (?) : 1 max |
| **GPT Image 2 Edit**<br>`openai/gpt-image-2/edit` | Image | GPT Image 2 | Images de référence : 10 max<br>Mask (?) : 1 max |
| **GPT Image 2.5 Flare**<br>`gpt-image-2.5-flare` | Image | *sans famille* | Images de référence : 16 max |
| **GPT Image 2.5 Sunburst**<br>`gpt-image-2.5-sunburst` | Image | *sans famille* | Images de référence : 16 max |
| **Grok Image**<br>`grok-imagine-image` | Image | *sans famille* | Images de référence : 10 max |
| **Grok Image 2.0**<br>`grok-imagine-image-2.0` | Image | *sans famille* | Images de référence : 5 max |
| **Ideogram 4**<br>`ideogram/v4` | Image | Ideogram 4 | Images de référence : 1 max |
| **Ideogram 4 Image to Image**<br>`ideogram/v4/image-to-image` | Image | Ideogram 4 | Images de référence : 1 max |
| **Ideogram 4 Image to Image LoRA**<br>`ideogram/v4/image-to-image/lora` | Image | Ideogram 4 | Images de référence : 1 max |
| **Ideogram 4 LoRA**<br>`ideogram/v4/lora` | Image | Ideogram 4 | **Aucune** |
| **Ideogram 4 Tiling**<br>`ideogram/v4/tiling` | Image | Ideogram 4 | Source Image (?) : 1 max<br>Mask (?) : 1 max |
| **Ideogram 4 Tiling LoRA**<br>`ideogram/v4/tiling/lora` | Image | Ideogram 4 | Source Image (?) : 1 max<br>Mask (?) : 1 max |
| **Ideogram 4.5**<br>`ideogram/v4.5` | Image | *sans famille* | Images de référence : 1 max |
| **Kling Image 3**<br>`fal-ai/kling-image/v3/text-to-image` | Image | Kling Image 3 | Images de référence : 1 max |
| **Kling Image 3 Image to Image**<br>`fal-ai/kling-image/v3/image-to-image` | Image | Kling Image 3 | Images de référence : 1 max |
| **Kling O1 Image**<br>`fal-ai/kling-image/o1` | Image | Kling O1 | Images de référence (?) : 10 max |
| **Krea 2 Large**<br>`krea/v2/large/text-to-image` | Image | Krea 2 | Style References (?) : 10 max |
| **Krea 2 Medium**<br>`krea/v2/medium/text-to-image` | Image | Krea 2 | Style References (?) : 10 max |
| **Krea 2 Medium Turbo**<br>`krea/v2/medium/turbo/text-to-image` | Image | Krea 2 | Style References (?) : 10 max |
| **Nano Banana**<br>`fal-ai/nano-banana` | Image | Nano Banana | Images de référence : 4 max |
| **Nano Banana 2**<br>`fal-ai/nano-banana-2` | Image | *sans famille* | Images de référence : 4 max |
| **Nano Banana 2.1**<br>`google/nano-banana-2.1` | Image | *sans famille* | Images de référence : 14 max |
| **Nano Banana Pro**<br>`fal-ai/nano-banana-pro` | Image | Nano Banana Pro | Images de référence : 4 max |
| **Object Removal**<br>`fal-ai/object-removal` | Image | Object Removal | Image (?) : 1 max<br>Zone à retirer (?) : 1 max |
| **Photon 1**<br>`luma/photon-1` | Image | *sans famille* | Images de référence : 1 max |
| **Photon Flash 1**<br>`luma/photon-flash-1` | Image | *sans famille* | Images de référence : 1 max |
| **Bria Product Shot**<br>`fal-ai/bria/product-shot` | Image | Product Shot | Product image (?) : 1 max<br>Scene reference (?) : 1 max |
| **Recraft 4.1 Pro Text to Image**<br>`fal-ai/recraft/v4.1/pro/text-to-image` | Image | Recraft 4.1 | **Aucune** |
| **Recraft 4.1 Pro Text to Vector**<br>`fal-ai/recraft/v4.1/pro/text-to-vector` | Image | Recraft 4.1 | **Aucune** |
| **Recraft 4.1 Pro Utility Text to Image**<br>`fal-ai/recraft/v4.1/utility/pro/text-to-image` | Image | Recraft 4.1 | **Aucune** |
| **Recraft 4.1 Text to Image**<br>`fal-ai/recraft/v4.1/text-to-image` | Image | Recraft 4.1 | **Aucune** |
| **Recraft 4.1 Text to Vector**<br>`fal-ai/recraft/v4.1/text-to-vector` | Image | Recraft 4.1 | **Aucune** |
| **Recraft 4.1 Utility Text to Image**<br>`fal-ai/recraft/v4.1/utility/text-to-image` | Image | Recraft 4.1 | **Aucune** |
| **Reve**<br>`fal-ai/reve` | Image | Reve | Images de référence : 6 max |
| **SD Core**<br>`sd-core` | Image | *sans famille* | **Aucune** |
| **SD Ultra**<br>`sd-ultra` | Image | *sans famille* | **Aucune** |
| **SDXL 1.0**<br>`stable-diffusion-xl-1024-v1-0` | Image | *sans famille* | **Aucune** |
| **Seedream 4**<br>`fal-ai/bytedance/seedream/v4` | Image | Seedream 4 | Images de référence : 10 max |
| **Seedream 4.5**<br>`fal-ai/bytedance/seedream/v4.5` | Image | Seedream 4.5 | Images de référence : 10 max |
| **Seedream 5 Lite**<br>`fal-ai/bytedance/seedream/v5/lite/text-to-image` | Image | Seedream 5 | Images de référence : 10 max |
| **Seedream 5 Lite Edit**<br>`fal-ai/bytedance/seedream/v5/lite/edit` | Image | Seedream 5 | Images de référence : 10 max |
| **Seedream 5.0 Lite**<br>`fal-ai/bytedance/seedream/v5/lite` | Image | *sans famille* | Images de référence : 10 max |
| **Seedream 5.0 Pro**<br>`bytedance/seedream/v5/pro` | Image | *sans famille* | Images de référence : 10 max |
| **Topaz Image Upscale**<br>`fal-ai/topaz/upscale/image` | Image | Topaz | Images de référence : 1 max |
| **FASHN Virtual Try-On**<br>`fal-ai/fashn/tryon/v1.5` | Image | Virtual Try-On | Model photo (?) : 1 max<br>Garment photo (?) : 1 max |
| **Bria détourage vidéo**<br>`bria/video/background-removal/v3` | Vidéo | Bria | Vidéo (?) : 1 max |
| **FLUX Video Upscale**<br>`blackforestlabs/flux-video-upscale` | Vidéo | FLUX | Vidéo (?) : 1 max |
| **FLUX 3**<br>`blackforestlabs/flux-3` | Vidéo | *sans famille* | Image de départ |
| **FLUX 3 Max**<br>`blackforestlabs/flux-3-max` | Vidéo | *sans famille* | Images clés : 2 (départ/fin) |
| **Gemini Omni Flash 1.1**<br>`google/gemini-omni-flash/v1.1` | Vidéo | *sans famille* | Images clés : 10 |
| **Grok Video**<br>`grok-imagine-video` | Vidéo | *sans famille* | Image de départ |
| **Grok Video 1.5**<br>`grok-imagine-video-1.5` | Vidéo | *sans famille* | Image de départ |
| **Grok Video 1.5 Lite**<br>`grok-imagine-video-1.5-lite` | Vidéo | *sans famille* | Image de départ |
| **Hailuo H3**<br>`minimax/h3` | Vidéo | *sans famille* | Images clés : 2 (départ/fin) |
| **Hailuo H3 Max**<br>`minimax/h3-max` | Vidéo | *sans famille* | Images clés : 2 (départ/fin) |
| **Hunyuan Video**<br>`fal-ai/hunyuan-video` | Vidéo | Hunyuan Video | Image de départ |
| **Kling 1.6**<br>`fal-ai/kling-video/v1.6/standard` | Vidéo | Kling 1.6 | Image de départ |
| **Kling 1.6 Pro**<br>`fal-ai/kling-video/v1.6/pro` | Vidéo | Kling 1.6 Pro | Images clés : 2 (départ/fin) |
| **Kling 2 Master**<br>`fal-ai/kling-video/v2/master` | Vidéo | Kling 2 Master | Image de départ |
| **Kling 2.1 Master**<br>`fal-ai/kling-video/v2.1/master` | Vidéo | Kling 2.1 Master | Image de départ |
| **Kling 2.5 Pro**<br>`fal-ai/kling-video/v2.5-turbo/pro` | Vidéo | Kling 2.5 Pro | Images clés : 2 (départ/fin) |
| **Kling 2.6 Pro**<br>`fal-ai/kling-video/v2.6/pro` | Vidéo | Kling 2.6 Pro | Image de départ |
| **Kling 3 4K**<br>`fal-ai/kling-video/v3/4k` | Vidéo | Kling 3.0 | Images clés : 2 (départ/fin) |
| **Kling 3 Pro**<br>`fal-ai/kling-video/v3/pro` | Vidéo | Kling 3.0 | Images clés : 4 |
| **Kling 3 Pro Motion Control**<br>`fal-ai/kling-video/v3/pro/motion-control` | Vidéo | Kling 3.0 | Source Image (?) : 1 max<br>Motion Video (?) : 1 max |
| **Kling 3 Standard**<br>`fal-ai/kling-video/v3/standard` | Vidéo | Kling 3.0 | Images clés : 4 |
| **Kling 3.0 Turbo Pro**<br>`fal-ai/kling-video/v3/turbo/pro` | Vidéo | *sans famille* | Image de départ |
| **Kling 3.0 Turbo Standard**<br>`fal-ai/kling-video/v3/turbo/standard` | Vidéo | *sans famille* | Image de départ |
| **Kling 4.0**<br>`kling/v4` | Vidéo | Kling 4.0 | Images clés : 10<br>Images de référence (?) : 10 max<br>Vidéos de référence (?) : 5 max |
| **Kling 4.0 Edit**<br>`kling/v4/video-to-video/edit` | Vidéo | Kling 4.0 | Vidéo (?) : 1 max<br>Images de référence (?) : 10 max |
| **Kling O1 Edit V2V Pro**<br>`fal-ai/kling-video/o1/video-to-video/edit` | Vidéo | Kling O1 | Vidéo (?) : 1 max<br>Images de référence (?) : 4 max |
| **Kling O1 Edit V2V Standard**<br>`fal-ai/kling-video/o1/standard/video-to-video/edit` | Vidéo | Kling O1 | Vidéo (?) : 1 max<br>Images de référence (?) : 4 max |
| **Kling O1 Pro**<br>`fal-ai/kling-video/o1/image-to-video` | Vidéo | Kling O1 | Images clés : 2 (départ/fin)<br>Références ou image de départ (?) : 7 max<br>Vidéo (?) : 1 max<br>Images de référence (?) : 4 max |
| **Kling O1 Reference I2V Pro**<br>`fal-ai/kling-video/o1/reference-to-video` | Vidéo | Kling O1 | Références ou image de départ (?) : 7 max |
| **Kling O1 Reference I2V Standard**<br>`fal-ai/kling-video/o1/standard/reference-to-video` | Vidéo | Kling O1 | Références ou image de départ (?) : 7 max |
| **Kling O1 Reference V2V Pro**<br>`fal-ai/kling-video/o1/video-to-video/reference` | Vidéo | Kling O1 | Vidéo (?) : 1 max<br>Images de référence (?) : 4 max |
| **Kling O1 Reference V2V Standard**<br>`fal-ai/kling-video/o1/standard/video-to-video/reference` | Vidéo | Kling O1 | Vidéo (?) : 1 max<br>Images de référence (?) : 4 max |
| **Kling O1 Standard**<br>`fal-ai/kling-video/o1/standard/image-to-video` | Vidéo | Kling O1 | Images clés : 2 (départ/fin)<br>Références ou image de départ (?) : 7 max<br>Vidéo (?) : 1 max<br>Images de référence (?) : 4 max |
| **Kling O3 4K**<br>`fal-ai/kling-video/o3/4k` | Vidéo | Kling O3 | Images clés : 2 (départ/fin) |
| **Kling O3 Pro**<br>`fal-ai/kling-video/o3/pro` | Vidéo | Kling O3 | Images clés : 4<br>Images de référence (?) : 4 max |
| **Kling O3 Standard**<br>`fal-ai/kling-video/o3/standard` | Vidéo | Kling O3 | Images clés : 4<br>Images de référence (?) : 4 max |
| **Kling Lip Sync**<br>`fal-ai/kling-video/lipsync/audio-to-video` | Vidéo | Lip Sync | Source video (?) : 1 max<br>Audio track (?) : 1 max |
| **LatentSync Lip Sync**<br>`fal-ai/latentsync` | Vidéo | Lip Sync | Source video (?) : 1 max<br>Audio track (?) : 1 max |
| **Sync Lip Sync 2.0**<br>`fal-ai/sync-lipsync/v2` | Vidéo | Lip Sync | Source video (?) : 1 max<br>Audio track (?) : 1 max |
| **Marey**<br>`moonvalley/marey/t2v` | Vidéo | Marey | **Aucune** |
| **Marey Image**<br>`moonvalley/marey/i2v` | Vidéo | Marey | Image de départ |
| **Minimax**<br>`fal-ai/minimax/video-01` | Vidéo | Minimax | Image de départ |
| **Minimax Director**<br>`fal-ai/minimax/video-01-director` | Vidéo | Minimax Director | Image de départ |
| **Minimax Live**<br>`fal-ai/minimax/video-01-live` | Vidéo | Minimax Live | Image de départ |
| **MuseTalk Lip Sync**<br>`fal-ai/musetalk` | Vidéo | MuseTalk | Video source (?) : 1 max<br>Voice or vocal audio (?) : 1 max |
| **Pika 2.2**<br>`fal-ai/pika/v2.2` | Vidéo | Pika 2.2 | Image de départ |
| **PixVerse Effets sonores**<br>`fal-ai/pixverse/sound-effects` | Vidéo | PixVerse | Video source (?) : 1 max |
| **PixVerse Swap**<br>`fal-ai/pixverse/swap` | Vidéo | PixVerse | Video source (?) : 1 max<br>Target image (?) : 1 max |
| **Ray 3.2**<br>`luma/agent/ray/v3.2/text-to-video` | Vidéo | Ray 3.2 | **Aucune** |
| **Ray 3.2 Image**<br>`luma/agent/ray/v3.2/image-to-video` | Vidéo | Ray 3.2 | Images clés : 2 (départ/fin) |
| **Seedance 1.0 Pro**<br>`fal-ai/bytedance/seedance/v1/pro` | Vidéo | Seedance 1.0 | Images clés : 2 (départ/fin) |
| **Seedance 2.0**<br>`bytedance/seedance-2.0/text-to-video` | Vidéo | Seedance 2.0 | Images clés : 9 |
| **Seedance 2.0 Fast**<br>`bytedance/seedance-2.0/fast/text-to-video` | Vidéo | Seedance 2.0 | Images clés : 9 |
| **Seedance 2.0 Fast Image to Video**<br>`bytedance/seedance-2.0/fast/image-to-video` | Vidéo | Seedance 2.0 | Images clés : 2 (départ/fin) |
| **Seedance 2.0 Fast Reference to Video**<br>`bytedance/seedance-2.0/fast/reference-to-video` | Vidéo | Seedance 2.0 | Images clés : 9 |
| **Seedance 2.0 Image to Video**<br>`bytedance/seedance-2.0/image-to-video` | Vidéo | Seedance 2.0 | Images clés : 2 (départ/fin) |
| **Seedance 2.0 Reference to Video**<br>`bytedance/seedance-2.0/reference-to-video` | Vidéo | Seedance 2.0 | Images clés : 9 |
| **Seedance 2.5**<br>`bytedance/seedance-2.5` | Vidéo | *sans famille* | Images clés : 9<br>Vidéos de référence (?) : 10 max |
| **Sync Lipsync 3**<br>`fal-ai/sync-lipsync/v3` | Vidéo | Sync Lipsync | Video source (?) : 1 max<br>Voice or vocal audio (?) : 1 max |
| **Topaz Video Upscale**<br>`fal-ai/topaz/upscale/video` | Vidéo | Topaz | Vidéo (?) : 1 max |
| **VEED Lip Sync**<br>`veed/lipsync` | Vidéo | VEED | Video source (?) : 1 max<br>Voice or vocal audio (?) : 1 max |
| **Veo 3.1**<br>`fal-ai/veo3.1` | Vidéo | Veo 3.1 | Images clés : 10 |
| **Veo 3.1 (Fast)**<br>`fal-ai/veo3.1/fast` | Vidéo | Veo 3.1 | Images clés : 10 |
| **Veo 3.1 (Lite)**<br>`fal-ai/veo3.1/lite` | Vidéo | *sans famille* | Images clés : 2 (départ/fin) |
| **Wan 2.1**<br>`fal-ai/wan` | Vidéo | Wan 2.1 | Image de départ |
| **Wan 2.1 Pro**<br>`fal-ai/wan-pro` | Vidéo | Wan 2.1 Pro | Image de départ |
| **Wan 2.2**<br>`fal-ai/wan/v2.2-5b` | Vidéo | Wan 2.2 | Image de départ |
| **Wan 3.0**<br>`alibaba/wan-3.0` | Vidéo | *sans famille* | Images clés : 2 (départ/fin) |
| **Wan 3.0 Prime**<br>`alibaba/wan-3.0-prime` | Vidéo | *sans famille* | Images clés : 2 (départ/fin) |
