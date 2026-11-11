# Plan de correction · Recette 02/11

Voir aussi : [Backlog Studios](01-backlog.md) · [Vérification des tickets](02-verification.md)

Ce plan découle de la [Vérification des tickets](02-verification.md) : chaque affirmation du backlog a été revérifiée dans le code de `main` (e7e0f308).

## Ce qui change par rapport au backlog

- **Priorité 1 nouvelle :** le remix envoie aujourd'hui des paramètres périmés (`source_image_*`, `frame_library_item_*`). C'est probablement un refus NotFound, ou une ancienne image source envoyée sans le dire. Corriger cela en premier.
- **Retiré :**
  - la numérotation `position` côté serveur, car l'ordre est déjà cohérent ;
  - la « course » de la cause 1 ;
  - la restauration de fichiers dans la Musique ;
  - l'anomalie Seedance 2.0 Ref ;
  - la mise à jour du tarif par adresse ;
  - l'ajout d'une recherche dans le sélecteur.
- **Ajouté :**
  - conserver aussi les vidéos et sons de référence (A2) ;
  - le watcher déclenché par l'épingle (A1) ;
  - le fil des créations qui envoie une vidéo vers `app/imagine` (A3).
- **Simplifié :**
  - C2 : la marque vient de `provider.name`, avec un libellé court ; on ajoute seulement `provider` aux 14 modèles hors fal.
  - B1 : on étend `scripts/audit-falai-models.js` au lieu d'écrire un script PHP.
  - B3 : 34 modèles à examiner, pas 42.

## Ordre de livraison (une branche courte et une PR par ligne)

| # | Branche | Contenu | Dépend de |
|---|---|---|---|
| 1 | `fix/remix-stale-params` | A2, causes 3 et 5 : nettoyer les paramètres rechargés | — |
| 2 | `fix/studio-keep-references` | A1 | — |
| 3 | `fix/studio-remix-full` | A2 (rangement par zone, sources, vidéos et sons) + A3 | 1, 2 |
| 4 | `feat/remix-button-header` | C1 | — |
| 5 | `chore/registry-product-meta` | C2 | — |
| 6 | `chore/references-table` | B1 | — |
| 7 | `feat/minimax-h3-references` | B2 | — (6 conseillé) |
| 8 | `feat/model-picker-grouped` | C3 | 5, 6 |
| 9+ | `feat/<famille>-references` | B3, une PR par famille | 6 |

Les PR 1, 2, 4, 5 et 6 peuvent partir en parallèle.

## PR 1 · Le remix n'envoie plus de paramètres périmés

- Dans `actionRemix` de `imagine.js:1588-1596` et `video.js:1669-1683`, retirer aussi :
  - `source_image_id`, `source_image_file_id`, `source_image_target`, `source_image_url` ;
  - `source_image_ids`, `source_image_targets` ;
  - `frame_library_item_ids`, `frame_library_item_positions`.

  La liste de clés vit dans une seule constante partagée (`FILE_PARAM_KEYS` dans `model-params.js`), réutilisée en PR 3.
- Test vitest : un remix à partir de paramètres enregistrés contenant ces clés produit un FormData sans elles.
- Test PHPUnit : `ImagesApi` refuse proprement, en 422 plutôt qu'en NotFound, un `source_image_ids` qui n'est pas une liste. Défense en profondeur.

## PR 2 · A1 : changer de modèle garde les références

- `reset()` ne fait plus que remettre les réglages (`imagine.js:881`, `video.js:565`). `clearAttachments()` est appelé explicitement là où c'est voulu : `actionNew`, `actionRemix`, `actionEdit`, `actionUpscale`. Ces fonctions l'appellent déjà.
- Les watchers `adapter` (`imagine.js:236`, `video.js:195`) ne réagissent plus qu'à un changement de clé de modèle (`adapter?.model?.key`), sans `reset()` ni toast. Cela corrige aussi le cas de l'épingle.
- Vidéo : `syncSourceVideoCompatibility` et `syncSourceAudioCompatibility` gardent la source en mémoire et la marquent comme non envoyée, au lieu de l'effacer.
- Fonction pure `sendableAttachments(config, state)` dans `model-params.js`. Elle applique `images.limit`, `frames.limit` et `media_inputs[].limit`, en comptant les `libraryReferences` et l'image source (`imageInputCount`, `imagine.js:1493`). `submit()` l'utilise dans `imagine.js:1066-1109` et `video.js:1240-1257`.
- Interface dans `studio-options-fields.twig:57-121` et `composer-attachments.twig` :
  - vignettes en trop en `opacity-50` ;
  - deux messages, ajoutés à `locale/fr-FR/LC_MESSAGES/messages.po` puis `npm run assets:locales` :
    - `This model accepts :n references: only the first :n will be sent.`
    - `This model uses no reference: they are kept for another model.`
- Corriger au passage le commentaire périmé `imagine.js:566` qui cite `model-references.twig`.
- Tests :
  - vitest sur `sendableAttachments` : limite plus petite, zéro référence, zone absente, Bibliothèque et fichiers mêlés ;
  - mettre à jour `tests/js/video-image-handoff.test.js`.

## PR 3 · A2 + A3 : « Remixer » recharge tout

- **Serveur :** `InputMediaStore` garde aussi les vidéos et sons envoyés dans une zone `media_*` (`ALLOWED_MIME`, `:44-50`), dans les limites de taille existantes. Étendre `tests/Unit/Ai/InputMediaSlotsTest.php`.
- **Front :** `restoreGeneration(resource)` dans `model-params.js`, utilisé par `imagine.js:1577` et `video.js:1627`. Étapes :
  1. Vider les pièces jointes et les sources.
  2. `selectModel`.
  3. Remettre les réglages dans `$nextTick`, sans les `FILE_PARAM_KEYS`.
  4. Ranger chaque fichier de `input_files` dans sa zone `meta.slot` (`images`, `frameItems` ou `media[key]`), y compris pour une zone absente du modèle courant, et pour tous les types (plus seulement `image/*`). Pas de coupe : A1 avertit.
  5. Remettre les sources depuis les identifiants enregistrés : image de « Modifier » via `/library/images/{source_image_id}` et `createSourceImage` (`imagine.js:1255`) ; vidéo et son via les mêmes appels que `actionEdit` et `actionUpscale` du Studio Vidéo.
  6. Si les paramètres annoncent des références mais que `input_files` est vide, afficher `The references of this generation were not kept.`
  7. Garder `reviseNotice`.
- `restoreInputFiles` ne lit plus `activeMediaInputs()` à l'arrivée des fichiers : le rangement suit `meta.slot`.
- **A3 :**
  - Musique : ajouter seulement `reviseNotice` à `composer.js:472` ; il n'y a aucun fichier à remettre.
  - Vérifier l'éditeur (`editor.js:2133-2145`, `:3942`).
  - Corriger `openCreation` (`templates.js:344`) pour qu'une vidéo ouvre `app/video`.
- **Tests :**
  - étendre `tests/js/studio-remix.test.js` ;
  - nouveau scénario e2e `tests/e2e/studio-remix.spec.ts`, sur le modèle de `studio-batch.spec.ts` : génération avec 3 références dont une de la Bibliothèque, puis remix, puis nouvel envoi, et comparaison des deux corps multipart.

## PR 4 · C1 : bouton « Remixer » en tête

- Ajouter un paramètre `remix` à `generation-actions.twig` pour masquer le bouton du bas.
- Placer le bouton dans la ligne du titre de l'état en cours (`imagine.twig:100`, `video.twig:100`) et au-dessus du résultat terminé (`imagine.twig:203`, `video.twig` à l'équivalent).
- Motif : `flex gap-2 items-center` + `ms-auto`, comme dans `imagine.twig:220-235`, avec les classes de `generation-actions.twig:35-38`.
- Musique : seulement à l'état terminé, près du prompt (`composer.twig:156`), puisqu'il n'y a pas d'état « en cours » avec actions.
- Captures 1366×768 et 375×812 jointes à la PR.

## PR 5 · C2 : version, date et marque

- Dans `base.json` :
  - ajouter `product.version` et `product.released` (`AAAA-MM`) aux 133 modèles ;
  - ajouter un bloc `product` aux 31 qui n'en ont pas ;
  - ajouter `provider: {name, icon}` aux 14 modèles hors fal (openai, xai, stabilityai, clipdrop, luma).
- La marque vient de `provider.name`, avec une table de libellés courts (« Kuaishou AI Team » → « Kuaishou ») dans `adapterBrand` (`model-picker.js:146`). `BRANDS` reste en secours.
- Validation : étendre `FalAiPayloadBuilderTest::testRegistryFilesHaveUniqueModelKeysAndValidProductContracts` et `validateProductizedModel` de `scripts/audit-falai-models.js`. Le schéma ne décrit pas `config`, donc il ne peut pas servir.
- Au passage, retirer ou déclarer `use_for` (`base.json:14893`), absent du schéma.

## PR 6 · B1 : tableau des références

- Ajouter un mode `--references` à `scripts/audit-falai-models.js`, ou un script voisin, en Markdown. Une ligne par modèle :
  - `images` et sa limite ;
  - `frames` : limite et mode (départ et fin, ou référence) ;
  - chaque `media_inputs` avec sa limite et un genre déduit de `mime`.
- La sortie remplace l'annexe du backlog dans Obsidian.
- Liste des écarts avec l'API fal, relue par Yves. Elle porte sur les **34** modèles vidéo limités au départ et à la fin, et sur les 16 modèles sans image.
- Test : chaque `limit` est supérieure à 0 et chaque `mime` commence par `image/`, `video/` ou `audio/`.

## PR 7 · B2 : MiniMax H3 et H3 Max

- Dans `base.json:14888-15186`, ajouter des `media_inputs` `reference_images`, `reference_videos` et `reference_audios`, chacun avec `endpoint: /minimax/h3[-max]/reference-to-video`. Les limites viennent de la page fal (EXTERNE, à relire).
- Une zone d'images avec son propre `endpoint` impose l'adresse (`VideoService.php:324-325`). Pour que des images clés et des références vidéo ou son ensemble basculent aussi, ajouter `frames.endpoint_reference` (voir `hasReferenceMedia`, `:385-403`).
- La limite commune de 12 fichiers et l'exclusion de `target_audio_url` ne s'expriment pas dans le registre. On ajoute un blocage dans `submitBlockers` côté front et un refus dans `VideoService`.
- Tarif : si l'adresse « référence » est plus chère, il faut un palier dans les rates ; le coût ne dépend pas de l'adresse.
- Test `FalAiPayloadBuilderTest`, sur le modèle de `testSeedance25TakesReferenceVideosWithItsPicturesAsReferences` (826).

## PR 8 · C3 : sélecteur groupé

- Réécrire la grille de `studio-models-modal.twig:20-70`. Le changement touche les 12 inclusions ; la fenêtre `models-modal.twig` du chat n'est pas concernée.
- Nouvelle méthode `groupedWorkflowAdapters(query)` (marque, puis famille), qui branche enfin :
  - `groupAdaptersByBrand` et `groupAdaptersByFamily` (`model-picker.js:284,303`) ;
  - un tri par `product.released`, puis `byRankThenName` ;
  - « Versions précédentes (n) » repliées ;
  - des repères tirés d'`adapterChips` et `configAcceptsReferences`, avec le nombre de références et le coût.
- La recherche existante (`:17,22`) ouvre maintenant les groupes, et Entrée choisit le premier résultat. Les groupes ouverts sont mémorisés dans `localStorage`, dans un try/catch.
- Tests vitest : `model-picker-retired.test.js`, `model-levels.test.js`, et un nouveau `model-picker-grouped.test.js`.

## PR 9+ · B3

Une PR par famille, dans l'ordre de la liste B1 :
1. Kling 2.x et O3 4K.
2. Wan 3.0.
3. Grok Video.
4. FLUX 3 vidéo.
5. Hailuo et Minimax anciens.

Les 8 modèles qui prennent déjà des références par `frames` sont exclus. Même méthode que la PR 7.

## Vérification d'ensemble

- **Par PR :**
  - `npx vitest run` sur les fichiers touchés ;
  - `php vendor/bin/phpunit tests/Unit/Ai/FalAiPayloadBuilderTest.php` et `InputMediaSlotsTest.php` ;
  - `composer analyse` si du PHP change ;
  - `npm run build`, `npm run qa:falai:audit` et `npm run qa:static-debt`.
- **Recette locale** (`scripts/first-start.sh`, `npm run dev`), dans l'onglet Réseau :
  - PR 1 : remix d'une image faite avec une référence de la Bibliothèque. Avant correction, l'envoi est refusé ; après, il passe, et aucun `source_image_ids` ne figure dans le corps.
  - Retour 5 (PR 2) : prompt + 4 références sur FLUX 3, puis un modèle à 1 référence, puis retour. Tout est intact et une seule image part. Épingler un modèle ne vide plus rien.
  - Retour 1 (PR 3) : un remix, puis un nouvel envoi, donnent un corps identique (e2e). Même chose en vidéo avec des images clés, une vidéo source, et Seedance 2.5 avec une vidéo de référence.
  - Retour 2 (PR 4) : le bouton est visible sans défiler.
  - Retour 3 (PR 8) : Kling 4.0 se trouve sous Kuaishou en moins de 3 s.
  - Retour 4 (PR 7) : sur H3, la requête part vers `reference-to-video` dans les journaux.
- Rien n'est poussé sur `main` ni installé sur la recette sans l'accord d'Yves.

## Points ouverts

- Les limites et champs fal de H3 (`reference-to-video`) et des familles B3 sont à relire sur fal.ai ; on ne peut pas les vérifier dans le code.
- Le cas de l'épingle qui vide les références (A1) est déduit du code et doit être confirmé en recette.
- Les générations faites du 16/10 au 27/10 n'ont gardé aucune référence. On ne peut pas les récupérer ; seul le message s'affichera.
