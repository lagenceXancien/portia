#### Portia · Studios Image et Vidéo

# Backlog des retours de recette du 10/11

Ce document transforme la troisième vague de retours de recette (« vague 3 », envoyée le 10/11) en tickets prêts à développer. Il est écrit pour quelqu'un qui découvre la plateforme. Chaque ticket dit ce qui ne va pas, pourquoi (la cause trouvée dans le code), quels fichiers ouvrir, quoi changer et comment vérifier que c'est fini. La vague 3 reprend aussi des points déjà traités par la recette du 02/11 : ils sont listés à part, avec le ticket qui les couvre, et ne sont pas redécoupés ici.

Analyse du code de la branche `sana` au 11/11 (commit 91829223), comparée à `origin/main` (commit 5ffd5240) · 16 tickets en 3 lots · Retours : points 1 à 17 de la vague 3

## Avant de commencer

Portia est une application web PHP (gabarits Twig) avec un front en JavaScript (Alpine.js, et React pour le Studio visuel), construit avec Vite et Tailwind. Les Studios Image et Vidéo appellent des modèles d'IA, pour la plupart via le service fal.ai. Le dépôt est `lagenceXancien/portia`, branche `main`.

La branche `sana` est une branche de test locale qui réunit les corrections de la recette du 02/11 en cours de relecture (A1 à C3, B3). Les numéros de ligne donnés ici sont ceux de `sana`. Sauf mention contraire, `origin/main` se comporte pareil sur chaque point : seuls les numéros de ligne changent. Une correction part quand même de `origin/main` (voir les règles).

| Ce que vous cherchez | Où c'est |
|---|---|
| Studio Image (logique) | `resources/assets/js/app/imagine.js` |
| Studio Vidéo (logique) | `resources/assets/js/app/video.js` |
| Studio Musique (logique) | `resources/assets/js/app/composer.js` |
| Code commun aux Studios (réglages, estimation, références, fil des créations, lots) | `resources/assets/js/app/model-params.js`, `templates.js`, `studio-batch.js`, `model-workflows.js` |
| Pages des Studios | `resources/views/templates/app/imagine.twig`, `video.twig`, `composer.twig` |
| Barre de prompt | `resources/views/snippets/media-composer.twig`, `composer-chips.twig`, `composer-attachments.twig` ; le champ lui-même : `resources/assets/js/base/composer-input-element.js` (éditeur Lexical) |
| Panneau « Réglages » et fenêtre des options | `resources/views/snippets/studio-settings-pane.twig`, `studio-options-fields.twig`, `studio-options-modal.twig` |
| Visualiseur plein écran | `resources/assets/js/base/preview-element.js` |
| Liste des modèles et de ce qu'ils acceptent | `config/registry/base.json` (schéma : `config/registry/schema.json`) |
| Réception d'une génération côté serveur | `src/Presentation/RequestHandlers/Api/Ai/ImagesApi.php`, `VideoApi.php` |
| Appels à fal.ai | `src/Ai/Infrastructure/Services/FalAi/` (`ImageService.php`, `VideoService.php`) |
| Prix et crédits | `src/Ai/Infrastructure/Services/CostCalculator.php`, `src/Billing/Application/Services/CreditConsumption.php` |
| Traductions | `locale/fr-FR/LC_MESSAGES/messages.po` |

#### Règles de la maison

- Une correction = une branche partie de `origin/main`, puis une PR vers `lagenceXancien/portia`. Rien n'est poussé, fusionné ou installé sur la recette sans l'accord d'Yves.
- Les textes de l'interface s'écrivent en anglais dans le code (`__('Replace')`) et se traduisent en français à la main dans le .po, puis `php scripts/build-locales.php`. Ne jamais lancer `app:locale:extract` : cette commande efface des traductions.
- L'interface reprend les composants existants de la plateforme (boutons, menus, fenêtres). Pas de liste déroulante ni de champ date natif du navigateur.
- Après une modification JavaScript : `npm run build`. Tests : `npx vitest run` (front), `vendor/bin/phpunit` un fichier à la fois (serveur), et le banc de bout en bout `node scripts/run-release-authenticated-e2e.mjs` avec `AVATAWORK_E2E_GREP="nom du test"`. Dans un scénario e2e, la génération est toujours interceptée (`page.route`) : aucun appel réel au fournisseur. Modèle à suivre : `tests/e2e/studio-remix-header.spec.ts`.
- Un changement de route met à jour `docs/openapi.json` (`php bin/sync-openapi-routes.php --check`). Un changement de schéma de base se fait dans `migrations/mysql/` et `migrations/sqlite/`.
- Avant d'ajouter ou de modifier un modèle, lire sa page chez le fournisseur (sur fal.ai, l'onglet API) pour avoir les vrais noms de champs et les limites.

## Points déjà couverts par la recette du 02/11

Les points 1 à 5 de la vague 3 reprennent presque mot pour mot les retours 1 à 5 du 02/11. Leurs tickets existent déjà. Ce qui est entièrement couvert n'est pas recopié ici.

#### Entièrement couverts

| Point de la vague 3 | Partie | Ticket qui couvre | Phrase du ticket |
|---|---|---|---|
| 1. Remixer reprend toute la génération | Constat | A2 #228, Constat | « « Remixer » recopie le prompt mais perd les images de référence. » |
| 1 | Attendu : tout recharger (prompt, références dans l'ordre, modèle, format, qualité, fond, autres options) | A2 #228, Constat | « Attendu : le prompt, toutes les références dans le même ordre, le modèle, le format, la qualité, le fond et les autres options. » |
| 1 | Recette (3 références, Remixer, mêmes paramètres envoyés) | A2 #228, C'est fini quand | « Recette du retour 1 : une image générée avec 3 références (dont une prise dans la Bibliothèque), « Remixer », le formulaire montre le même prompt, les 3 références dans le même ordre et les mêmes options. » et « Une nouvelle génération sans rien toucher envoie les mêmes paramètres et les mêmes fichiers que l'originale. » |
| 2. Remixer plus visible | Constat | C1 #233, Cause trouvée | « Le bouton fait partie de la rangée « What would you like to do? » placée sous le résultat (`snippets/generation-actions.twig`). Sur une grande image, il sort de l'écran. » |
| 2 | Attendu (à côté du statut, libellé et icône) | C1 #233, Ce qu'il faut faire 1 | « Placer « Remixer » dans la ligne du titre, à droite du statut « Génération en cours », et au même endroit quand la génération est terminée. Bouton avec icône et libellé, pas une simple icône. » |
| 2 | Recette (visible sans défiler, ordinateur et mobile) | C1 #233, C'est fini quand | « Recette du retour 2 : le bouton est visible sans faire défiler, sur ordinateur (1366×768) et sur mobile (375×812), pendant et après la génération, en Image, Vidéo et Musique. » |
| 3. Sélecteur de modèles | Constat | C3 #235, Cause trouvée | « une grille de grandes cartes sur deux colonnes, avec description, sans groupe ni tri. » |
| 3 | a. Fournisseur puis famille | C3 #235, Ce qu'il faut faire 1 (données : C2 #234) | « Structure : premier niveau la marque, deuxième niveau la famille. Exemple : ByteDance → Seedance (2.5, 2.0…), Seedream (5, 4…) ; Kuaishou → Kling. » |
| 3 | b. Tri par date, versions précédentes repliées | C3 #235, Ce qu'il faut faire 2 (date : C2 #234, `released`) | « Tri : dans chaque famille, la version la plus récente en premier (`product.released`, puis le nom). Les anciennes versions sont repliées sous « Versions précédentes (n) ». » |
| 3 | d. Recherche, groupes repliables, modèle sélectionné visible | C3 #235, Ce qu'il faut faire 4 et 5 | « Recherche en haut, active dès l'ouverture : taper « kling » filtre aussitôt et ouvre les groupes qui contiennent un résultat. » et « Groupes repliables : le groupe du modèle sélectionné est ouvert à l'ouverture, ce modèle est mis en évidence et amené dans la vue. » |
| 3 | Recette (Kling en moins de 3 s, sous Kuaishou, références et coût visibles) | C3 #235, C'est fini quand | « Recette du retour 3 : à l'ouverture, la dernière version de Kling se trouve en moins de 3 secondes sans faire défiler. Toutes les versions de Kling sont sous Kuaishou, la plus récente en haut. Chaque ligne montre d'un coup d'œil les références acceptées et le prix. » |
| 4. Références manquantes (MiniMax H3) | Constat | B2 #231, Cause trouvée | « Dans le registre, `minimax/h3` et `minimax/h3-max` n'ont que des images clés (départ et fin, champs `image_url` et `end_image_url`). Or fal propose aussi `minimax/h3/reference-to-video` » |
| 4 | Livrable (tableau modèle → références, sert aux cartes) | B1 #230, Constat et Ce qu'il faut faire 1 | « La recette veut un tableau modèle → références acceptées (oui/non, maximum, type). Il servira aussi aux cartes du sélecteur (C3). » |
| 4 | Recette (référence sur H3 transmise) | B2 #231, C'est fini quand | « Recette du retour 4 : sur MiniMax H3, une référence ajoutée, une génération, et la référence est bien transmise (requête vers `reference-to-video` visible dans les journaux) et visible dans le résultat. » |
| 5. Changement de modèle ou d'outil | Attendu 2 : ne rien supprimer, avertir | A1 #227, Ce qu'il faut faire 4 | « Dans la zone des références, griser les vignettes en trop et afficher l'avertissement demandé : « Ce modèle accepte 2 références : seules les 2 premières seront envoyées ». » |
| 5 | Attendu 3 : références en trop gardées et rendues sur un modèle compatible | A1 #227, Ce qu'il faut faire 3 et 5 (et R-C6 #255 pour l'avis de zone absente) | « Garder toutes les références en mémoire, même celles que le modèle courant ne prend pas. » et « garder les fichiers sous la même clé dans `media`, ne pas les envoyer, les réafficher au retour sur un modèle qui a cette zone. » |
| 5 | Recette image (FLUX 3, 4 références, modèle à 1 référence, retour) | A1 #227, C'est fini quand | « Recette du retour 5 : prompt + 4 références sur FLUX 3, passage à un modèle qui n'en accepte qu'une, retour sur FLUX 3 : le prompt et les 4 références sont intacts, dans le même ordre. » |

#### Partiellement couverts : ce qui reste

| Point | Ce qui est couvert | Ce qui reste | Où c'est repris |
|---|---|---|---|
| 1. « Partout (page de résultat, historique, galerie, image et vidéo) » | A3 #229, C'est fini quand : « La recette du retour 1 passe depuis la page de résultat, le fil des créations, l'éditeur de documents et la Musique. » | Aucun ticket ne nomme la « galerie ». Il faut aussi vérifier qu'une vidéo ouverte depuis l'historique arrive bien dans le Studio Vidéo. | Nouveau ticket **E3** |
| 3c. Cartes réduites et épurées | C3 #235, Ce qu'il faut faire 3 : « Lignes compactes : nom et version, puis 2 ou 3 repères seulement […] Pas de description dans la liste » | C3 ne dit pas « pas de grandes vignettes ». | Pas de nouveau ticket : ajouter « pas d'image dans la liste » à l'étape 3 de C3 (commentaire sur #235). Au passage, vérifier dans C2 #234 que les modèles nommés « Hailuo H3 » sont rangés sous MiniMax. |
| 4. « Passer en revue tous les modèles proposés » | B1 #230, Ce qu'il faut faire 2 : « Pour chaque modèle, ouvrir sa page sur fal.ai […] » ; B3 #232 : « Pour chaque écart trouvé en B1, même méthode qu'en B2 […] » | B1 et B3 ne regardent que les pages fal.ai. Les modèles hors fal (OpenAI, xAI, Stability, ClipDrop…) ne sont jamais comparés à leur propre API. | Nouveau ticket **F4** |
| 5. Constat et attendu 1 (prompt et références gardés au changement d'outil) | A1 #227, Cause trouvée : « Changer d'outil (Créer, Modifier…) passe aussi par `selectModel()` ou `reset()`. » ; « Si la recette constate encore un prompt vidé après A1, demander le parcours exact pour le reproduire. » | Le prompt vidé n'est pas corrigé par A1. Le passage « Modifier » → « Créer » en vidéo (zones différentes) n'a ni étape ni critère dans A1. | Nouveau ticket **E2** |
| 5. Recette vidéo (Kling O1 Pro en « Modifier » → Seedance 2.5 en « Créer ») | A1 #227, Ce qu'il faut faire 6 : « Faire la même chose dans le Studio Vidéo pour les images clés (`frameItems`), la vidéo source et le son source. » | A1 ne réaffiche les fichiers que dans une zone de même nom. Les deux modèles n'ont pas les mêmes zones. | Nouveau ticket **E2** |
| 16. La barre de prompt disparaît | D1 #265, titre : « Garder le prompt, les réglages et les références après un rechargement » | D1 évite la perte quand on recharge. La disparition de la barre elle-même n'est dans aucun ticket. | Nouveau ticket **E1** |

#### Priorité suggérée par la recette : deux remarques

- Le point 12 est cité deux fois : avec les points qui « bloquent certains usages » et avec les « petits bugs, sans doute rapides ». Ce backlog le range dans les blocages (F3). Si le second « 12 » voulait dire autre chose, le dire à Yves.
- Le point 11 n'apparaît dans aucune ligne de la priorité suggérée. Il est rangé ici avec l'interface et le confort (G2).

## Vue d'ensemble

L'ordre suit la priorité demandée par la recette : d'abord ce qui fait perdre du travail, puis ce qui bloque des modèles (avec le petit bug du visualiseur et les crédits), puis l'interface. Les estimations sont en jours de développement, tests compris, pour quelqu'un qui découvre le code.

| Ticket | Sujet | Retour | Priorité | Estimation | Dépend de |
|---|---|---|---|---|---|
| E1 | La barre de prompt reste affichée quand une création est ouverte | 16 | Haute | 0,5 à 1 j | — |
| E2 | Changer d'outil en vidéo garde les références, et le prompt n'est plus vidé | 5 | Haute | 1 à 1,5 j | A1 #227, E1 |
| E3 | Remixer depuis la galerie et l'historique vidéo | 1 | Haute | 0,5 j | A2 #228, A3 #229 |
| F1 | Étiquettes @video1 pour les vidéos de référence | 7 | Moyenne | 0,5 à 1 j | R-C1 #259 (à coordonner) |
| F2 | Choisir le rôle de chaque image : départ, fin ou référence | 8 | Moyenne | 2 à 3 j | B1 #230 |
| F3 | Seedance 2.5 dans l'outil « Modifier » | 12 | Moyenne | 0,5 à 1 j (+0,5 j pour le prix) | R-B1 #241 pour le prix |
| F4 | Vérifier les références des modèles hors fal | 4 | Moyenne | 1 à 2 j | B1 #230 |
| F5 | Le son s'arrête quand on quitte une vidéo | 6 | Moyenne | 0,5 j | — |
| F6 | Crédits : compteur visible, coût et solde après, confirmation | 10 | Moyenne | 3 à 4 j | R-B1 #241, R-B9 #249 |
| G1 | Remplacer une référence sans décaler les numéros, réordonner par glisser-déposer | 9 | Basse | 1,5 à 2 j | A1 #227 |
| G2 | « Surprenez-moi » et « Améliorer » hors du champ, avec Annuler | 11 | Basse | 0,5 à 1 j | — |
| G3 | Noms de fichiers lisibles au téléchargement | 13 | Basse | 1 à 1,5 j | — |
| G4 | Aperçu des références au survol, avec le nom du fichier | 14 | Basse | 0,5 à 1 j | G7 (place des vignettes) |
| G5 | Comparer deux résultats, avancer image par image, favori | 14 | Basse | 2,5 à 3 j | F5 |
| G6 | Prévenir à la fin d'une génération | 15 | Basse | 1 j (+1,5 à 2 j pour l'estimation du temps restant) | — |
| G7 | Retirer le panneau « Réglages » | 17 | Basse | 1,5 à 2,5 j | E1 |

E1, E3, F1, F3, F5, G2, G3 et G6 n'attendent rien et peuvent démarrer en parallèle. E2 se fait après A1 et de préférence après E1, qui supprime le chemin le plus probable du prompt vidé. G7 change l'endroit où vivent les outils et les vignettes : G1, G4 et E2 doivent le savoir avant de placer leurs boutons. F6 peut démarrer tout de suite, mais le chiffre affiché ne sera juste qu'avec R-B1 et R-B9.

#### Lot E · Priorité haute

## Ne plus perdre le travail de l'utilisateur (suite)

*E1 · Haute · Retour 16 · 0,5 à 1 jour*

### La barre de prompt reste affichée quand une création est ouverte

#### Constat

En passant d'Image à Vidéo, la barre de prompt disparaît. Il faut actualiser la page pour la revoir, ce qui vide les références et remet le format, la résolution et la durée à zéro. Attendu : la barre est là directement, quel que soit le chemin, dans les deux sens.

#### Cause trouvée

Le menu Image / Vidéo / Musique en lui-même ne fait pas disparaître la barre. C'est un vrai lien (`snippets/head/studio-switcher.twig`, lignes 40 à 46) : la page se recharge et la barre est là. Vérifié dans l'app locale avec Playwright : Image vers Vidéo, Vidéo vers Image, Retour et Suivant du navigateur, `/app/video` ouvert directement. Le prompt tapé suit (`studio-handoff.js`).

La barre disparaît en fait **dès qu'une création est ouverte**, en Vidéo comme en Image :

- elle n'existe que sous la condition `<template x-if="form && adapter?.model">` (`media-composer.twig`, ligne 29) ;
- `select()` met `this.form = false` (`video.js` vers 1397, `imagine.js` vers 1181) ;
- `select()` est appelé au chargement d'une adresse `/app/video/<id>` (`video.js` vers 199), au clic dans les Récents, dans le fil des créations et dans les modèles.

On arrive sur une adresse `/app/video/<id>` par le bouton Retour (chaque création ouverte ajoute une entrée d'historique), par un lien de la Bibliothèque (`videos.twig`, ligne 73) ou par le lien « Video Studio » du chat. La page montre alors la vidéo sans barre. Pour la faire revenir, il faut « Nouveau » (`actionNew()`, `video.js` vers 1685), qui vide le prompt, les réglages et les pièces jointes, ou recharger `/app/video`. C'est la perte de travail décrite.

`form` est un héritage de l'ancienne interface, où le formulaire et la vue d'un résultat s'excluaient. Après une génération, la barre reste déjà visible (`showBatch()`, `studio-batch.js` vers 201) : seule l'ouverture d'un résultat la cache. Même logique sur `origin/main`.

Limite : la bibliothèque de test locale est vide, donc le cas d'une vraie adresse `/app/video/<id>` est déduit du code et simulé en appelant `select()`.

#### Fichiers

- `resources/views/snippets/media-composer.twig` : condition d'affichage de la barre, ligne 29
- `resources/assets/js/app/video.js` : ouverture au chargement vers 199, `select()` vers 1397, `actionNew()` vers 1685, `remove()` vers 1444
- `resources/assets/js/app/imagine.js` : `select()` vers 1181
- `resources/assets/js/app/composer.js` : même logique `form` dans la Musique, vers 422 à 481
- `resources/views/templates/app/video.twig` : hauteur du lecteur vers la ligne 177, bandeau de la vidéo et du son source sous la condition `form && (sourceVideo || sourceAudio)` ligne 268
- `resources/assets/js/app/templates.js` : `stepCreationByKey()` vers 301, qui ignore ← → quand `this.form` est vrai

#### Ce qu'il faut faire

1. Faire dépendre la barre de la seule présence d'un modèle : dans `media-composer.twig`, remplacer `form && adapter?.model` par `adapter?.model`, ou garder `form` mais ne plus le mettre à `false` à l'ouverture d'une création.
2. Dans `select()` des deux Studios, retirer `this.form = false` et ne toucher ni au prompt, ni aux références, ni aux réglages. Ouvrir une création ne doit rien effacer.
3. « Nouveau » garde son rôle de remise à zéro voulue, mais n'est plus le seul moyen de retrouver la barre. Vérifier `remove()` et les autres endroits qui lisent `form`, et supprimer `form` s'il ne sert plus. Deux lecteurs à ne pas casser : `stepCreationByKey()` (`templates.js` vers 301) ne fait passer ← → d'une création à l'autre que si `form` est faux, donc un `form` toujours vrai coupe cette navigation ; et le bandeau de la vidéo et du son source (`video.twig`, ligne 268) ne s'affiche que si `form` est vrai. Remplacer ces deux conditions par `preview` (création ouverte) ou l'équivalent.
4. Faire la même chose dans la Musique si le propriétaire le confirme (voir À trancher).
5. Vérifier la mise en page avec une vidéo ouverte : la barre en pied de page ne masque ni le lecteur ni ses actions, à 1366×768 et à 375×812.
6. Ne pas traiter ici la conservation après un rechargement : c'est D1 #265. Le dire dans la PR.

#### C'est fini quand

- Recette du retour 16 : sur Image, je passe sur Vidéo par le menu du titre, la barre est là. Après 5 allers-retours, elle est toujours là, avec le prompt transmis.
- Depuis une vidéo ouverte (`/app/video/<id>`), je passe sur Image puis je clique Retour : la vidéo ET la barre s'affichent.
- J'ouvre une vidéo depuis les Récents ou le fil des créations : la barre garde le prompt, les références, le format, la résolution et la durée déjà choisis. Même chose pour une image dans le Studio Image, et depuis un lien de la Bibliothèque ou du chat.
- Un test vitest sur le vrai `video.js` et le vrai `imagine.js` (comme `tests/js/video-image-handoff.test.js`) : après `select(item)`, le prompt, `frameItems` / `media` et les réglages sont inchangés, et la condition d'affichage reste vraie.
- Un scénario e2e (création fournie directement, `/api/library/*` intercepté) : 3 allers-retours Image ↔ Vidéo plus un Retour vers `/app/video/<id>`, la barre est visible à chaque fois, à 1366×768 et 375×812.

#### À trancher

1. Le chemin exact suivi par la recette : le menu seul ne reproduit pas le bug. Une capture ou l'adresse affichée au moment du bug suffit à confirmer.
2. Barre toujours visible quand un résultat est ouvert (recommandé), ou bouton « Reprendre » qui la fait revenir sans rien effacer ?
3. En ouvrant une création, la barre garde le travail en cours (recommandé) ou se remplit avec les réglages de la création ? Le second cas, c'est « Remixer ».
4. La Musique dans la même PR ?

*E2 · Haute · Retour 5 · 1 à 1,5 jour · Après A1 (#227), de préférence après E1*

### Changer d'outil en vidéo garde les références, et le prompt n'est plus vidé

#### Constat

La vague 3 répète le retour 5 : le prompt et/ou les références sont effacés au changement de modèle, et en vidéo, passer de « Modifier » à « Créer » oblige à recharger images et vidéos. Recette : références chargées dans « Modifier » avec Kling O1 Pro, passage dans « Créer » avec Seedance 2.5, elles sont toujours là. A1 #227 couvre le changement de modèle. Il laisse deux trous : le prompt vidé, et le changement d'outil entre deux modèles qui n'ont pas les mêmes zones.

#### Cause trouvée

**Les zones ne portent pas le même nom d'un modèle à l'autre.** A1 garde les fichiers sous la même clé et ne les réaffiche que sur un modèle qui a cette zone. Or :

- Kling O1 Pro en « Modifier » a une vidéo source (`media_input` `video`, champ `video_url`, limitée à `video.edit`) et jusqu'à 4 images de référence ;
- Seedance 2.5 en « Créer » a des images clés (`frames`, 9 au plus) et une zone « Vidéos de référence » (`reference_videos`, 10 au plus).

Aucune zone n'est commune : les fichiers restent en mémoire mais ne s'affichent pas. Les fonctions qui reconnaissent une vidéo source existent déjà : `SOURCE_VIDEO_WORKFLOWS` (`video.js`, ligne 42), `isSourceVideoInput()` vers 1542, qui reconnaît toute entrée en `video/*`, et `sourceVideoMatchesInput()` vers 1570.

**Le prompt.** A1 a établi que le changement de modèle ne vide pas le prompt. Les chemins qui le vident : un modèle (template) verrouillé (`templates.js`, `this.prompt = null`) et « Nouveau » (`actionNew()`, `video.js` vers 1685, qui met `prompt = null`). E1 a montré que « Nouveau » est souvent le seul moyen de retrouver la barre après avoir ouvert une création : c'est le chemin le plus probable du prompt « effacé ». Ce n'est pas encore reproduit avec la recette.

Pas encore vérifié : ce qui se passe exactement, avec A1 en place, sur le parcours Kling O1 Pro « Modifier » → Seedance 2.5 « Créer ». La première étape est de le rejouer.

#### Fichiers

- `resources/assets/js/app/video.js` : `SOURCE_VIDEO_WORKFLOWS` ligne 42, `referenceSlots()` vers 679 à 750, `isSourceVideoInput()` vers 1542, `sourceVideoMatchesInput()` vers 1570, `actionNew()` vers 1685
- `resources/assets/js/app/model-workflows.js` : `activeModelConfig()` vers 232 et `filterWorkflowItems()` vers 326 (zones visibles par outil)
- `resources/assets/js/app/templates.js` : modèle verrouillé qui vide le prompt
- `config/registry/base.json` : cartes Kling O1 Pro et Seedance 2.5

#### Ce qu'il faut faire

1. Rejouer la recette vidéo sur une branche qui contient A1 et noter, pour chaque fichier chargé, où il est gardé et pourquoi il ne s'affiche pas.
2. Ajouter une règle de correspondance entre zones de même nature quand la zone d'origine n'existe pas sur le nouveau modèle : vidéo source ↔ première vidéo de référence, images de référence ↔ images clés ou images de référence. Le fichier garde sa place d'origine en mémoire, pour revenir à sa zone si on revient au premier outil.
3. Afficher ce qui a été déplacé (« La vidéo à modifier est utilisée comme vidéo de référence ») et ce qui ne peut pas l'être (avis de zone absente de R-C6 #255).
4. Demander à la recette le parcours exact du prompt vidé. Si c'est « Nouveau » après avoir ouvert une création, E1 le règle. Sinon, corriger le chemin trouvé.
5. Si G7 déplace les outils hors de la barre, brancher le changement d'outil au nouvel endroit sans dupliquer l'état (`selectWorkflow()` reste la seule source).

#### C'est fini quand

- Recette vidéo du retour 5 : une vidéo et 2 images chargées dans « Modifier » avec Kling O1 Pro, passage dans « Créer » avec Seedance 2.5 : la vidéo et les images sont visibles et seront envoyées. Retour dans « Modifier » : tout est à sa place d'origine.
- Le prompt reste intact sur tout le parcours, et sur le parcours que la recette aura donné.
- Un test vitest sur le vrai `videoView` couvre la correspondance des zones (vidéo source → vidéo de référence, aller et retour).
- Un scénario e2e (génération interceptée) rejoue la recette vidéo et vérifie le contenu de la requête envoyée.

#### À trancher

- Faut-il vraiment transférer d'une zone à l'autre (proposé), ou seulement garder et avertir ?
- Le parcours exact du prompt vidé, à demander à la recette.

*E3 · Haute · Retour 1 · 0,5 jour · Après A2 (#228) et A3 (#229)*

### Remixer depuis la galerie et l'historique vidéo

#### Constat

La vague 3 demande le même « Remixer » depuis la page de résultat, l'historique et la galerie, en image et en vidéo. A3 #229 liste la page de résultat, le fil des créations, l'éditeur de documents et la Musique, mais aucun écran appelé « galerie ».

#### Cause trouvée

Rien n'est cassé de façon vérifiée : il manque un écran dans la liste d'A3. La Bibliothèque ouvre une vidéo par un lien `app/video/<id>` (`videos.twig`, ligne 73), et cette page arrive aujourd'hui sans barre de prompt (voir E1).

Une vérification antérieure avait relevé que `openCreation` ouvrait toujours `app/imagine/<id>`, même pour une vidéo. Sur `sana`, `openCreation` (`templates.js` vers 343 à 351) ouvre déjà chaque création dans son propre Studio. C'est la seule différence entre `sana` et `origin/main` dans ce fichier. Elle vient du commit `6f8f4852`, présent seulement dans des branches locales (`fix/studio-remix-full`, `e2e/a2-recipe`, `e2e/a3-recipe`…). Au 11/11, aucune branche distante ne le contient et `gh pr list --head fix/studio-remix-full` ne trouve aucune PR. Il faut donc le mettre dans une PR.

#### Fichiers

- `resources/assets/js/app/templates.js` : `openCreation()` vers 343
- `resources/views/` : la vue Bibliothèque des images et des vidéos (`videos.twig`, ligne 73)

#### Ce qu'il faut faire

1. Demander à la recette quel écran elle appelle « galerie » (sans doute la Bibliothèque) et l'ajouter à la liste et aux critères d'A3.
2. Vérifier que la redirection d'`openCreation` vers le bon Studio est dans une PR vers `main`, sinon l'y mettre.
3. Rejouer la recette du retour 1 depuis cet écran, pour une image et pour une vidéo.

#### C'est fini quand

- La recette du retour 1 passe depuis la galerie et depuis l'historique, en image et en vidéo : une vidéo s'ouvre dans le Studio Vidéo et « Remixer » recharge tout.
- Le scénario e2e d'A2 a un cas qui part de la galerie.

#### À trancher

Quel écran est la « galerie ».

#### Lot F · Priorité moyenne

## Débloquer les modèles vidéo, et voir ce qu'on dépense

*F1 · Moyenne · Retour 7 · 0,5 à 1 jour · À coordonner avec R-C1 (#259)*

### Étiquettes @video1 pour les vidéos de référence

#### Constat

Dans « Créer » avec Seedance 2.5, « @image1 » devient une étiquette, mais « @video1 » reste du texte simple, et la vignette d'une vidéo n'affiche que « Vidéos ». Attendu : @video1, @video2… utilisables comme les images.

#### Cause trouvée

Le serveur fait déjà le travail : `VideoService::normalizeReferenceTags()` (`VideoService.php` vers 461, appelé vers 219) réécrit `@video1` en `@Video1` et `@audio1` en `@Audio1` dès que `frames.reference_mode` vaut `image_urls` (ou que `frames.reference_tag` vaut `Image`, ou que `elements_also` est vrai), et les vidéos partent dans `video_urls` vers `/reference-to-video`. Le test `testSeedance25TakesReferenceVideosWithItsPicturesAsReferences` (`FalAiPayloadBuilderTest.php` vers 907) le vérifie. Si l'utilisateur tape « @video1 », le modèle reçoit bien la vidéo.

Ce qui manque est l'affichage :

- `tagNames()` et `tagPattern()` (`video.js` vers 399 à 435) ne lisent que la config `frames` et ne renvoient que `image` et `element`. Pour Seedance 2.5, le motif ne reconnaît donc que `@image1` ;
- `referenceSlots()` met `referenceTag: null` en dur sur toutes les zones `media_inputs` (`video.js` vers 747). `referenceItemLabel()` (`model-params.js` vers 1527) se rabat alors sur le libellé court du registre, « Vidéos » ;
- le texte d'aide (`promptPlaceholder()`, `video.js` vers 1219) ne cite que @image1 et @element1 ;
- le registre n'a aucun champ `reference_tag` sur un `media_input` : le schéma ne le connaît que sous `frames`.

Le commentaire de `tagNames()` demande pourtant de rester aligné sur `normalizeReferenceTags`. Kling 4.0 (`kling/v4`) a le même défaut. MiniMax H3 et Wan 3.0 aussi, mais leur forme d'étiquette se décide dans R-C1 #259.

Côté fournisseur, vérifié le 11/11 sur la page API de `bytedance/seedance-2.5/reference-to-video` (https://fal.ai/models/bytedance/seedance-2.5/reference-to-video/api) : le prompt cite « @Image1 », « @Video1 », « @Audio1 » ; jusqu'à 30 images, 10 vidéos (1,8 à 30,2 s chacune, 30,2 s en tout), 10 sons (mêmes durées), 50 fichiers en tout.

#### Fichiers

- `resources/assets/js/app/video.js` : `tagNames()` / `tagPattern()` vers 399, `referenceSlots()` vers 718 et 747, `promptPlaceholder()` vers 1219
- `resources/assets/js/app/model-params.js` : `referenceItemLabel()` vers 1527
- `config/registry/base.json` et `schema.json` : `media_inputs` de `bytedance/seedance-2.5` et `kling/v4`
- `src/Ai/Infrastructure/Services/FalAi/VideoService.php` : `normalizeReferenceTags()` vers 461, rien à changer pour Seedance
- `tests/Unit/Ai/FalAiPayloadBuilderTest.php` vers 907

#### Ce qu'il faut faire

1. Schéma et registre : autoriser `reference_tag` sur un `media_input`, puis le mettre (« Video ») sur `reference_videos` de Seedance 2.5 et de Kling 4.0. Pas sur H3 ni Wan tant que #259 n'a pas tranché.
2. `tagNames()` : parcourir aussi les `media_inputs` actifs qui portent `reference_tag`, avec la même règle que le serveur (seulement quand il réécrit ces étiquettes), pour que le motif reconnaisse `@video1`.
3. `referenceSlots()` : remplacer `referenceTag: null` par `input.reference_tag || null`. Les vignettes affichent alors @Video1, @Video2… dans l'ordre d'envoi du serveur (vidéo de la Bibliothèque d'abord si elle cible cette zone, puis les fichiers). Une vidéo « Non envoyée » ne décale pas les autres (lien avec G1).
4. Texte d'aide : « Use @image1 and @video1 to refer to the added files » quand le modèle a une zone vidéo étiquetée, traduit dans le .po.
5. Optionnel : faire lire au serveur le `reference_tag` du `media_input` plutôt que de déduire la règle du mode des images clés, en gardant le test Seedance au vert.

#### C'est fini quand

- Recette du retour 7 : Seedance 2.5, « Créer », une vidéo de référence, je tape « @video1 » : c'est une étiquette colorée comme « @image1 ». La vignette affiche « @Video1 » (« @Video2 » pour la 2e).
- L'appel part vers `/bytedance/seedance-2.5/reference-to-video` avec `video_urls` = la vidéo et un prompt qui contient « @Video1 » (journaux du fournisseur ou détails de la génération).
- Vitest sur le vrai `videoView()` : le motif reconnaît @video1 pour Seedance 2.5 et Kling 4.0, rien ne change pour H3 et Wan.
- PHPUnit : deux vidéos, « @video2 » donne « @Video2 », `video_urls` dans l'ordre.
- Un scénario e2e (génération interceptée) : la requête contient la vidéo et le prompt, et l'étiquette existe dans la barre.

#### À trancher

- Brancher aussi les sons de référence (`audio_urls`, @audio1) et relever la limite d'images de 9 à 30 sur Seedance 2.5 ? Cela relève de B3 #232.
- Kling 4.0 dans le même ticket ?
- Une vidéo « Non envoyée » garde-t-elle son numéro ?

*F2 · Moyenne · Retour 8 · 2 à 3 jours · Après B1 (#230)*

### Choisir le rôle de chaque image : départ, fin ou référence

> **Mise à jour du 11/11, après les nouveaux commits de `main` (le `main` prime).** Le point d'accès MCP des Studios (a18af72b, `StudioMcpRequestHandler.php:110` et `:213`) envoie déjà les images d'une vidéo comme images clés, dans l'ordre, et dit aux clients « la première est l'image de départ ». Ce comportement sans rôle ne doit pas changer : un test le vérifie, MCP compris. L'outil MCP `create_video` s'ajoute aux clients à mettre à jour, à côté du Studio visuel : soit il passe les rôles, soit sa description est corrigée (elle est fausse pour Seedance 2.5 avec 3 images ou plus, qui partent en références).

#### Constat

En « Créer » avec Seedance 2.5, il n'y a pas d'emplacement pour l'image de départ, et les détails de la génération affichent « Frame type : auto » sans contrôle. Contournement : charger l'image de départ en premier et l'écrire dans le prompt. Attendu : choisir sur chaque vignette « image de départ », « image de fin » ou « référence », selon ce que le modèle accepte.

#### Cause trouvée

Le rôle n'est pas une donnée dans Portia : le serveur le déduit, sans que l'utilisateur le voie. Dans `VideoService.php` :

- `resolveFrameType()` (vers 379) : 1 ou 2 images sans étiquette @image restent en mode « auto », qui part vers `/bytedance/seedance-2.5/image-to-video` (vers 286) avec `image_url` (départ), ou `image_url` + `end_image_url` (départ et fin) (vers 518 à 546) ;
- 3 images ou plus, ou une étiquette @imageN dans le prompt : mode « reference », vers `/reference-to-video` avec `image_urls`. L'image de départ est alors perdue sans rien dire ;
- une vidéo ou un son de référence force aussi « reference » (vers 226, `hasReferenceMedia`). Mettre une image en premier n'en fait qu'une suggestion au modèle.

À l'écran, les étiquettes « Départ » / « Fin » n'existent que si la carte déclare `frames.labels` (`video.js` vers 692). 31 cartes le font, pas Seedance 2.5 (`base.json` vers 3798 à 3833).

Les détails stockent les paramètres bruts de la requête (`VideoService.php` vers 84), pas le chemin réellement choisi. `insights.js` (vers 193) affiche toute clé inconnue sous un nom « humanisé », d'où « Frame type : auto ». Le Studio Vidéo n'envoie `frame_type` que si `frames.mode` existe, ce qui n'est pas le cas de Seedance 2.5 : la valeur vient probablement du Studio visuel (`visual-studio.jsx` vers 5453, qui envoie toujours « auto ») ou d'un paramètre resté d'un autre modèle. À confirmer sur l'élément vu en recette.

Règle du fournisseur, vérifiée le 11/11 :

- chez fal, `image-to-video` prend `image_url` (obligatoire) et `end_image_url`, sans référence (https://fal.ai/models/bytedance/seedance-2.5/image-to-video/api) ; `reference-to-video` prend `image_urls`, `video_urls`, `audio_urls`, sans image de départ (https://fal.ai/models/bytedance/seedance-2.5/reference-to-video/api) ; aucun champ de rôle par image ;
- chez ByteDance (BytePlus ModelArk, https://docs.byteplus.com/docs/en/modelark/seedance-2-5.md), `content.role` vaut `first_frame` ou `last_frame` pour les images clés, et `reference_image`, `reference_video` ou `reference_audio` dans le mode « omni reference » (`omni_reference_task_type`), qui est un mode distinct ;
- Replicate (https://replicate.com/bytedance/seedance-2.5/versions/fa8b2706824084e968dfe1d1cdff8e0193b40ef908827e3d2940a927704a5f43/api) écrit, pour l'image de départ comme pour l'image de fin : « Cannot be combined with reference images, videos, or audios. »

On ne peut donc pas mettre une image « départ » et d'autres « référence » dans la même génération : les rôles s'excluent.

#### Fichiers

- `config/registry/base.json` (Seedance 2.5 vers 3798, exemples de `labels` vers 3601 et 4549) et `schema.json`
- `src/Ai/Infrastructure/Services/FalAi/VideoService.php` : vers 84, 226, 286, 379, 518
- `src/Presentation/RequestHandlers/Api/Ai/VideoApi.php` et `docs/openapi.json`
- `resources/assets/js/app/video.js` : étiquettes vers 692, `orderable` vers 717, `referenceConflicts` vers 1166 (déjà utilisé pour « images clés ou références, pas les deux »), envoi de `frame_type` vers 1321
- `resources/views/snippets/studio-options-fields.twig` vers 87, `composer-attachments.twig`
- `resources/assets/js/app/insights.js` vers 193, `visual-studio.jsx` vers 5453
- `resources/assets/js/app/model-references.mjs`, `scripts/references-table.js` (tableau de B1, sur `sana` seulement, pas encore sur `origin/main`)
- `tests/Unit/Ai/FalAiPayloadBuilderTest.php` vers 907, `tests/Unit/Ai/VideoReferenceEndpointTest.php`

#### Ce qu'il faut faire

1. Registre : décrire les rôles possibles de chaque carte (par exemple `frames.roles` = départ, fin, référence) et leur exclusivité (départ/fin contre références et `media_inputs`), dans le schéma. Remplir Seedance 2.5, puis les autres cartes qui ont deux adresses (Seedance 2.0, Veo 3.1, Kling…) si le propriétaire l'accepte.
2. Ajouter une colonne « rôles » au tableau de B1 #230 et aux repères du sélecteur (C3 #235).
3. Vignettes : un petit menu « Image de départ / Image de fin / Référence » (composant de la plateforme, pas de liste native), limité aux rôles de la carte, une seule image de départ et une seule de fin. Sans choix, garder le comportement actuel, mais l'afficher sur la vignette.
4. Exclusivité : une image marquée départ ou fin fait passer les autres images, vidéos et sons en « Non envoyé » (état existant d'A1), avec un message clair. Une image de fin sans image de départ bloque l'envoi. Réutiliser `referenceConflicts` et les raisons de blocage existantes.
5. Envoi : transmettre les rôles (par exemple `frame_roles[]` dans l'ordre affiché), les valider dans `VideoApi.php` (rôles autorisés par la carte, un départ et une fin au plus) et documenter dans `docs/openapi.json`.
6. `VideoService` : quand des rôles sont fournis, ils décident à la place de `resolveFrameType()` et `hasReferenceMedia()`. Départ/fin : `image-to-video`, refus s'il y a des références. Sans rôle, rien ne change (API, anciens clients).
7. Détails : enregistrer le chemin réel (adresse appelée, rôle de chaque image) et l'afficher (« Image de départ : nom du fichier ») à la place du `frame_type` brut.
8. Studio visuel : envoyer le même champ de rôle au lieu de « auto » systématique.
9. Remixer (A2 #228, A3 #229, R-C5 #254) restaure aussi les rôles.

#### C'est fini quand

- Recette du retour 8 : Seedance 2.5, « Créer », j'ouvre le menu d'une vignette, je la marque « Image de départ » (elle affiche « Départ »), je génère. La requête part vers `/bytedance/seedance-2.5/image-to-video` avec `image_url` = cette image, la vidéo commence dessus, et les détails disent « Image de départ : nom du fichier ».
- Une image de départ plus une vidéo de référence : message clair, la vidéo est « Non envoyé », rien ne part en silence vers `reference-to-video`. Une image de fin sans image de départ bloque « Générer » avec une raison.
- PHPUnit sur la vraie carte : départ donne `image-to-video` sans `image_urls` ; départ + fin donne `image_url` + `end_image_url` ; référence donne `reference-to-video` ; départ + vidéo de référence est refusé ; sans rôle, rien ne change. `VideoApi` refuse un rôle inconnu de la carte et deux images de départ.
- Vitest : les vignettes exposent les rôles de la carte, l'exclusivité marque les bonnes références « Non envoyé », l'envoi transmet les rôles dans l'ordre affiché.
- Un scénario e2e (génération interceptée) : la requête porte le rôle départ, et les détails d'un élément simulé affichent « Image de départ ».

#### À trancher

- Les rôles s'excluent chez le fournisseur : bloquer, ou garder en « Non envoyé » avec un avertissement (proposé) ?
- Sans choix : garder la déduction actuelle en l'affichant, ou tout mettre en « Référence » par défaut ?
- Seedance 2.5 seulement d'abord, ou toutes les cartes à deux adresses dans le même ticket (+0,5 à 1 j) ?
- L'origine du « Frame type : auto » vu en recette, à confirmer sur l'élément.

*F3 · Moyenne · Retour 12 · 0,5 à 1 jour, plus 0,5 jour pour le prix · Prix : avec R-B1 (#241)*

### Seedance 2.5 dans l'outil « Modifier »

#### Constat

« Modifier » ne propose que Kling (O1 Pro, O1 Standard). Pour retoucher une vidéo avec Seedance 2.5, il faut passer par « Créer » avec une vidéo de référence, qui refait la vidéo au lieu de la retoucher. Attendu : dans « Modifier », tous les modèles dont l'API sait retoucher une vidéo.

#### Cause trouvée

L'API sait le faire, Portia ne le demande pas. Vérifié le 11/11 sur la page API de fal `bytedance/seedance-2.5/reference-to-video` (https://fal.ai/models/bytedance/seedance-2.5/reference-to-video/api) : un champ `task` accepte `auto`, `reference` (par défaut), `editing` et `extension`. « Editing modifies a reference video and automatically coerces aspect_ratio and duration to auto. » Il n'y a pas d'adresse d'édition séparée. La page du modèle (https://fal.ai/models/bytedance/seedance-2.5/reference-to-video, lue le 11/11) ajoute : la durée de la vidéo en entrée est facturée en plus de la sortie (« input video duration is billed alongside output »), le prix est multiplié par 0,6 dès qu'une vidéo de référence est fournie, et en retouche « the model preserves original motion and camera work while applying your edits ». Elle ne dit rien de plus sur ce qui est conservé.

Côté Portia :

- la carte Seedance 2.5 ne déclare que « Créer » et « Référence » (`product.workflows`, `base.json` vers 4032 sur `sana` ; sur `main`, pas de liste, donc la même valeur par défaut via `legacyAdapterWorkflows()` dans `model-workflows.js` vers 83). `adapterMatchesWorkflow()` l'écarte donc de « Modifier » ;
- sa seule entrée vidéo est `reference_videos` (`video_urls`, 10 au plus), sans outil associé. Le champ `task` n'existe pas dans la carte : l'appel part sans `task`, et fal reste en `reference`, qui génère une nouvelle vidéo ;
- le serveur ne reçoit pas l'outil actif (l'envoi, `video.js` vers 1278 à 1300, ne transmet pas `workflow`). `task=editing` doit donc être attaché à une entrée vidéo réservée à « Modifier », pas à toute la carte : un champ fixe au niveau de la carte forcerait `editing` aussi dans « Créer ».

Que la recette ne voie que Kling O1 Pro et O1 Standard vient des droits du plan : Kling 4.0 Edit et Bria sont aussi déclarés pour « Modifier ».

Risque de prix : en retouche, la durée passe à `auto`. `CostCalculator.php` (vers 336 à 353) part alors de la plus longue durée du modèle (environ 30 s), sans compter la durée de la source ni la facturation entrée + sortie.

#### Fichiers

- `config/registry/base.json` : carte `bytedance/seedance-2.5` (vers 3776 à 4040) ; modèle à suivre : l'entrée `video` de Kling O1 Pro, limitée à `video.edit`
- `config/registry/schema.json`
- `src/Ai/Infrastructure/Services/FalAi/VideoService.php` : paramètres envoyés vers 177 à 195, champs fixes vers 216, `media_inputs` vers 313 à 336
- `src/Ai/Infrastructure/Services/CostCalculator.php` vers 336
- `resources/assets/js/app/model-workflows.js` : vers 83, 112, 232, 326
- `resources/assets/js/app/video.js` : `actionEdit` vers 1755
- `tests/Unit/Ai/VideoReferenceEndpointTest.php`, `tests/js/video-wan-references.test.js`

#### Ce qu'il faut faire

1. Registre : ajouter `video.edit` aux outils de Seedance 2.5, limiter `reference_videos` à « Créer » et « Référence ».
2. Ajouter une entrée « Video to edit » (champ `video_urls`, 1 au plus, obligatoire, MP4 ou MOV, adresse `reference-to-video`, réservée à `video.edit`) qui porte un champ fixe `task: editing`.
3. `VideoService` (vers 330) : quand une entrée remplie déclare des champs fixes, les ajouter au corps de la requête. Ainsi `task=editing` ne part que si la vidéo à retoucher part. Déclarer ce champ dans le schéma.
4. Limiter le format et la durée à « Créer » et « Référence », puisque fal les force à `auto` en retouche.
5. Décider du sort des images de référence dans « Modifier » (voir À trancher).
6. `CostCalculator` : en retouche, estimer d'après la durée de la source et la facturation entrée + sortie à 0,6. À faire avec R-B1 #241.
7. Décider de la place de Seedance dans `actionEdit` (aujourd'hui Kling O1 Pro puis O1 Standard).

#### C'est fini quand

- Recette du retour 12 : « Modifier », avec un plan qui donne Seedance 2.5 : la carte apparaît à côté de Kling. Choisie, elle montre une seule zone obligatoire « Vidéo à retoucher », sans format ni durée. Une retouche avec une vraie clé (une seule génération) garde la vidéo d'origine et ne change que la retouche demandée.
- En « Créer » et « Référence », Seedance 2.5 n'a pas changé (vidéos de référence, images, format, durée).
- PHPUnit sur le vrai `VideoService` (client fal simulé) : en « Modifier », l'appel part vers `reference-to-video` avec `video_urls` = la source et `task` = `editing` ; en « Créer », pas de `task` ; sans vidéo source, jamais `editing`.
- Vitest : en `video.edit`, la config active de Seedance 2.5 ne contient que la zone de retouche, sans format ni durée.
- Le prix affiché pour une source de 8 s ne se base pas sur 30 s (test `CostCalculator`).
- Un scénario e2e (génération interceptée) : la requête contient le modèle Seedance 2.5 et la vidéo source.

#### À trancher

- fal dit seulement que la retouche garde le mouvement et les mouvements de caméra d'origine : un essai payant est nécessaire pour valider l'attente de la recette (« la vidéo d'origine est conservée et seule la retouche change »).
- Proposer aussi « Prolonger » (`task=extension`) : nouvel outil, ou option dans « Modifier » ?
- Garder les images de référence (@Image1) dans la retouche ?
- Kling ou Seedance en premier dans « Modifier » ?
- Seedance 2.0 et 2.0 Fast : à vérifier sur fal avant de les ajouter, pas fait ici.
- Kling 4.0 Edit et Bria sont dans « Modifier » mais absents de la recette : choix du plan à confirmer.

*F4 · Moyenne · Retour 4 · 1 à 2 jours · Après B1 (#230)*

### Vérifier les références des modèles hors fal

#### Constat

La vague 3 demande de passer en revue « tous les modèles proposés » et de brancher les références partout où l'API les accepte. B1 #230 et B3 #232 ne vérifient que les pages fal.ai.

#### Cause trouvée

Une quinzaine de modèles ne passent pas par fal et ne sont comparés à aucune API dans B1 : OpenAI `gpt-image-2`, GPT Image 2.5 (Flare, Sunburst), Grok Image et Grok Video sur xAI, SD Core, SD Ultra, SDXL 1.0 et ClipDrop (liste de l'annexe du 02/11). Grok Video est déjà en partie traité par R-C8 #257 et R-C9 #258. Rien n'a été vérifié ici sur les API de ces fournisseurs.

#### Fichiers

- `config/registry/base.json` : les cartes de ces modèles
- `scripts/references-table.js` (tableau de B1, sur `sana` seulement) et le service de chaque fournisseur dans `src/Ai/Infrastructure/Services/`

#### Ce qu'il faut faire

1. Pour chaque modèle hors fal, lire la documentation de l'API du fournisseur (OpenAI, xAI, Stability, ClipDrop) et noter ce qu'elle accepte : oui/non, maximum, type, rôles (pour F2).
2. Comparer au registre et ajouter les écarts à la liste de B1.
3. Pour chaque écart, même méthode qu'en B3 : ajouter la zone au registre, vérifier le service du fournisseur, tester une vraie génération sur la recette.
4. Pour Grok, partir de ce que R-C8 et R-C9 ont déjà établi.

#### C'est fini quand

Le tableau de B1 couvre aussi les modèles hors fal, chaque écart est branché ou a une raison écrite, et Yves a relu la liste.

#### À trancher

Rien.

*F5 · Moyenne · Retour 6 · 0,5 jour*

### Le son s'arrête quand on quitte une vidéo

#### Constat

En sortant du visualiseur, la vidéo continue de jouer en arrière-plan : on entend le son. Attendu : pause dès qu'on ferme.

#### Cause trouvée

Ce n'est pas le visualiseur qui continue de jouer, c'est le lecteur de la page derrière lui.

- Le visualiseur plein écran se met bien en pause : `close()` appelle `pause()` (`preview-element.js` vers 557), puis `clear()` vide le conteneur (vers 205). La croix, le clic sur le fond et Échap passent tous par `close()`, et sa vidéo n'a pas d'autoplay.
- Le résultat du Studio Vidéo est lu par `<video controls autoplay>` (`video.twig` vers 177) : il démarre seul, avec le son. « Ouvrir en grand » appelle `viewCreation()` (`templates.js` vers 253), qui ouvre le visualiseur sans mettre ce lecteur en pause. À la fermeture, le visualiseur s'arrête mais le lecteur de la page continue.
- Deuxième cas : le bloc résultat est masqué par `x-show="!activeTab"` (`video.twig`, ligne 61), pas retiré de la page. Un clic sur l'onglet « Créations », « Modèles » ou « Communauté » cache la vidéo, qui continue de jouer.

Les autres sorties coupent déjà le son (fermer la génération, passer à une autre création, changer de page) : l'élément est retiré et le navigateur le met en pause. Même code sur `origin/main` (lecteur à la ligne 166).

#### Fichiers

- `resources/views/templates/app/video.twig` : bloc résultat ligne 61, lecteur vers 177, bouton « Ouvrir en grand » vers 179
- `resources/assets/js/app/templates.js` : `selectTab()` / `closeTab()` vers 196, `viewCreation()` vers 253
- `resources/assets/js/base/preview-element.js` : `close()` vers 552, rien à changer
- `tests/js/studio-creations.test.js` vers 148

#### Ce qu'il faut faire

1. Dans `templates.js`, ajouter `pauseCreationPlayback()`, qui met en pause toute vidéo ou piste audio de la colonne du résultat (repérée par un `x-ref` ou un attribut sur le lecteur de `video.twig`).
2. L'appeler au début de `viewCreation()`, avant d'ouvrir le visualiseur.
3. L'appeler quand un onglet s'ouvre (`selectTab()` ou un `$watch('activeTab')`). Ne pas remplacer `x-show` par `x-if`, ce qui rechargerait la vidéo au retour.
4. Optionnel : pause aussi quand l'onglet du navigateur passe en arrière-plan, comme `timeline-editor.js` vers 162 (à valider).
5. Ne pas toucher `preview-element.js`, seulement verrouiller son comportement par un test.

#### C'est fini quand

- Recette du retour 6 : une vidéo avec du son joue dans le Studio Vidéo, « Ouvrir en grand », plus aucun son de la page derrière. Je lance la lecture dans le visualiseur, je le ferme (croix, Échap, fond) : plus aucun son.
- Une vidéo qui joue, clic sur « Créations », « Modèles » ou « Communauté » : le son s'arrête.
- Les sorties qui marchaient restent bonnes.
- Vitest : `viewCreation()` et `selectTab()` mettent en pause un lecteur en cours ; `PreviewController.close()` met en pause et vide. Les tests échouent si on retire l'appel à `pause()`.
- Un scénario e2e (vidéo interceptée, petit mp4 local) : après chaque sortie, toutes les vidéos de la page sont en pause.

#### À trancher

- Le visualiseur reprend-il là où en était la page ? Recommandé : pause simple partout.
- Pause aussi quand l'onglet du navigateur passe en arrière-plan ?
- Garder l'autoplay avec le son à l'ouverture d'un résultat, ou démarrer en muet ?
- À confirmer avec la recette : le son s'entend-il en sortant du visualiseur ou en passant à un onglet ? La correction couvre les deux.

*F6 · Moyenne · Retour 10 · 3 à 4 jours · Chiffre juste après R-B1 (#241) et R-B9 (#249)*

### Crédits : compteur visible, coût et solde après, confirmation

#### Constat

On ne voit ni le solde restant ni ce qu'on a dépensé, et le coût d'une génération n'est pas clair avant de lancer. Attendu : un compteur toujours visible (restants, consommés par création, sur la journée, par projet, avec historique), le coût, le total et le solde après à côté de « Générer », et une confirmation au-delà d'un seuil choisi par l'utilisateur.

#### Cause trouvée

Les briques existent mais ne sont pas montrées dans le Studio :

- **Coût** : il s'affiche déjà à côté de « Générer » (`media-composer.twig` vers 111 à 121), avec « · N créations » pour un lot (calcul dans `model-params.js` vers 1249). Il est masqué en facturation par session et quand le modèle n'a pas d'estimation. L'infobulle dit « Minimum credits required ». Le solde après n'est affiché nulle part.
- **Solde** : seulement sur la page Facturation (`billing.twig`, ligne 53) et dans le bandeau rouge de `topbar.twig` (ligne 36), qui n'apparaît qu'à 0 crédit ou moins. Ni l'en-tête, ni le menu du compte, ni la navigation mobile ne le montrent.
- **Mise à jour** : `studio-batch.js` (vers 179) retranche l'estimation, pas le débit réel. Les Studios n'appellent jamais `refreshWorkspace()` (`state.js`, ligne 35). Si la facture finale diffère de la réservation, le chiffre reste faux jusqu'au rechargement.
- **Confirmation** : aucune. Le seul garde-fou, `creditShortfall()` (`studio-batch.js` vers 127), bloque un lot plus cher que le solde, et ne vérifie pas une création seule.
- **Historique** : le Journal d'utilisation (`/app/logs/usage`) est une liste paginée sans filtre de date ni de projet (`ListUsageLogs.php` vers 53). Le rapport de consommation donne le détail par type, membre et création pour un projet ou l'espace de travail, sur mois, mois dernier, trimestre ou tout (`CreditConsumption.php` vers 102), sans « aujourd'hui ». Le rapport de l'espace est réservé au propriétaire et aux admins (`ReadWorkspaceConsumption.php`, ligne 40). Le coût réel d'une création est dans ses détails (`item.cost`).

Le prix affiché n'est juste que si l'estimation l'est : R-B1 #241 (prix selon l'adresse réellement appelée) et R-B9 #249 (réservation Grok Video) en dépendent, comme R-A2 #237, R-B7 #247 et R-B8 #248.

#### Fichiers

- `resources/views/snippets/media-composer.twig` vers 26 et 111
- `resources/assets/js/app/model-params.js` vers 1249, `studio-batch.js` vers 127 et 179, `state.js` vers 35
- `resources/views/sections/header.twig`, `snippets/account-menu.twig`, `sections/mobile-nav.twig`, `sections/topbar.twig`
- `resources/views/templates/app/usage-logs.twig`, `src/Presentation/RequestHandlers/Api/Workspaces/ListUsageLogs.php`
- `src/Billing/Application/Services/CreditConsumption.php` vers 102, `ReadWorkspaceConsumption.php`
- `resources/views/snippets/consumption.twig`, `resources/assets/js/app/consumption.js`
- `docs/openapi.json`

#### Ce qu'il faut faire

1. Compteur dans l'en-tête et la navigation mobile, lu depuis le solde de l'espace de travail : solde restant et dépensé aujourd'hui. Au clic : aujourd'hui / ce mois, lien vers le journal, lien vers la consommation. En facturation par session, solde en monnaie ou rien (voir À trancher).
2. À côté du coût dans la barre : « solde après » (solde moins total), en rouge s'il devient négatif. L'infobulle donne le coût unitaire, le nombre et le total, et dit « coût estimé » au lieu de « minimum ».
3. Rafraîchir le solde réel (`refreshWorkspace()`) quand une génération se termine, échoue ou est annulée.
4. Ajouter la période « aujourd'hui » à `CreditConsumption` et au rapport, et une « consommation du jour » pour soi à un membre qui n'est pas admin.
5. Journal : filtres de date et de projet (validés et limités à l'espace de travail), colonne création ou projet, lien depuis le compteur. Mettre à jour `docs/openapi.json`.
6. Seuil : une préférence de l'utilisateur stockée côté serveur (vide = jamais). Avant d'envoyer, si le total dépasse le seuil : « Cette création coûte X crédits (solde après : Y). Continuer ? ». Aussi pour une création seule et pour la touche Entrée.

#### C'est fini quand

- Recette du retour 10 : avant de générer, je vois le coût, le total d'un lot et le solde après. Après la génération, sans recharger, le compteur a baissé du montant réellement débité (égal à celui des détails), et la ligne est en tête du journal avec le même montant.
- Le compteur est visible sur ordinateur et à 375 px, sans défiler.
- Avec un seuil de 50 et une génération estimée à 80 : confirmation ; Annuler n'envoie rien, Confirmer envoie. Sous le seuil, rien.
- Vitest sur le vrai `studio-batch.js` et `model-params.js` : solde après pour 1 et N créations, refus sans envoi au-delà du seuil, rafraîchissement à la fin.
- PHPUnit : la période « aujourd'hui » ; le journal filtré ne renvoie que les lignes de l'espace demandé (test avec deux espaces).
- Un scénario e2e (génération et suivi interceptés) : coût et solde après visibles, confirmation au-delà du seuil, compteur mis à jour du montant renvoyé.

#### À trancher

- Qui voit quoi : le solde de l'espace pour tout membre ? « Consommé » est-il celui de l'utilisateur ou de l'espace ?
- Facturation par session : solde en monnaie ou rien ?
- Seuil par utilisateur seulement, ou aussi un plafond fixé par l'admin ?
- L'estimation est un minimum pour certains modèles : afficher une fourchette ou « environ » ?
- « La journée » : fuseau de l'utilisateur ou UTC ?
- Le ticket est gros : le découper (compteur et solde après, puis journal et seuil) si la relecture le demande.

#### Lot G · Priorité basse

## Interface et confort

*G1 · Basse · Retour 9 · 1,5 à 2 jours · Après A1 (#227)*

### Remplacer une référence sans décaler les numéros, réordonner par glisser-déposer

#### Constat

Pour changer une référence, il faut la supprimer et en ajouter une autre, qui arrive à la fin : toutes les suivantes changent de numéro et le prompt ne correspond plus. Attendu : un bouton « Remplacer » qui garde le numéro (@image8 reste @image8), et le glisser-déposer plutôt que les flèches Avancer / Reculer.

#### Cause trouvée

Une référence n'a pas de numéro propre : c'est sa position dans la liste.

- L'étiquette est calculée depuis l'index (`studio-options-fields.twig`, ligne 86).
- `removeReferenceItem()` (`video.js` vers 842) retire avec un `filter` : les suivantes reculent. Les ajouts (`attachReferenceFiles()` vers 812, `confirmReferenceLibrary()` vers 990) vont toujours à la fin.
- Aucune action « Remplacer » n'existe. `moveReferenceItem()` (vers 871) échange une case avec sa voisine, seulement pour les images clés et dans le panneau ou la fenêtre d'options. La pile de la barre de prompt (`composer-attachments.twig` vers 72) n'a que l'aperçu et la suppression.
- Studio Image : même logique, sans flèches (`imagine.js` vers 687, 773, 803), et la Bibliothèque passe avant les fichiers (`referenceZones()`, vers 593) : l'ordre affiché n'est pas l'ordre d'ajout.

Le serveur respecte déjà l'ordre et les numéros (`VideoApi::orderFrames()` vers 406, `normalizeReferenceTags()`) : la correction est seulement côté front. Le plugin de tri d'Alpine est déjà chargé (`index.js`, lignes 10 et 310) et sert dans la timeline (`tracks.twig`, ligne 92 ; `reorder()` dans `timeline-editor.js` vers 789). Même comportement sur `origin/main`.

#### Fichiers

- `resources/assets/js/app/video.js` : clés des entrées vers 595, ajouts vers 812 et 990, suppression vers 842, déplacement vers 871
- `resources/assets/js/app/imagine.js` : vers 593, 687, 773, 803
- `resources/assets/js/app/model-params.js`
- `resources/views/snippets/studio-options-fields.twig` vers 86 à 103, `composer-attachments.twig` vers 72
- `src/Presentation/RequestHandlers/Api/Ai/VideoApi.php` : `orderFrames()` vers 406, rien à changer

#### Ce qu'il faut faire

1. `video.js` : ajouter `replaceReferenceItem(slot, item, newEntry)`, qui remplace l'entrée à sa place (images clés ou zone média) et libère l'aperçu de l'ancien fichier.
2. Studio Image : d'abord tenir une seule liste ordonnée qui mêle Bibliothèque et fichiers (comme `frameItems` en vidéo), puis la même fonction.
3. `model-params.js` : `pickReplacement(slot, item)` retient la cible, puis ouvre le choix de fichier (un seul) ou la Bibliothèque (un seul). Les fonctions d'ajout remplacent au lieu d'ajouter quand une cible est retenue. Cela doit marcher quand la zone est pleine.
4. Bouton « Replace » (traduit « Remplacer », déjà dans les catalogues) sur chaque vignette du panneau et de la pile de la barre, y compris sur une référence « Non envoyée ».
5. Remplacer les flèches par le glisser-déposer (plugin de tri, sur le modèle de la timeline), avec une solution au clavier et un délai au toucher sur mobile. Possible aussi depuis la pile de la barre (G7 retire le panneau).
6. Ne pas renuméroter le prompt : remplacer garde les numéros, déplacer les change. Après un déplacement, prévenir : « Les numéros @image ont changé : vérifiez le prompt ».
7. Vérifier que la miniature se met à jour quand le nouveau fichier a le même nom à la même place ; sinon, donner un identifiant à chaque entrée (utile aussi à D1 #265).

#### C'est fini quand

- Recette du retour 9 : Studio Vidéo, Seedance 2.5, 8 références, « Remplacer » sur la 3e : la nouvelle porte @image3, les 7 autres gardent leur image et leur numéro, le prompt n'a pas changé. Ça marche aussi zone pleine et sur une référence « Non envoyée ».
- Glisser la 5e en 2e position décale les étiquettes comme attendu ; le même déplacement est possible au clavier, depuis la barre.
- Vitest sur le vrai `videoView` : remplacer l'index 2 donne la requête attendue (nouvelle référence en position 2, rien d'autre ne bouge, ancien aperçu libéré). Même test sur le vrai `imagineView` (fichier ↔ Bibliothèque). Test du réordonnancement.
- Un scénario e2e (génération interceptée) : 8 images, remplacer la 3e, générer : le nouveau fichier est en 3e position et le prompt contient toujours « @image3 ».

#### À trancher

- Après un glisser-déposer, réécrire les @imageN du prompt ou seulement prévenir ?
- Solution au clavier : flèches dans un menu, ou Alt+flèches ?
- Étendre le réordonnancement aux vidéos de référence (F1) et au Studio Image ?
- Si F2 ajoute des rôles, le rôle suit la vignette quand on la remplace ou la déplace.

*G2 · Basse · Retour 11 · 0,5 à 1 jour*

### « Surprenez-moi » et « Améliorer » hors du champ, avec Annuler

#### Constat

Le bouton touche le champ du prompt : un clic un peu à côté du texte remplace tout le prompt. Attendu : éloigner le bouton et pouvoir annuler (Ctrl+Z ou bouton « Annuler »).

#### Cause trouvée

Les deux boutons sont posés **dans** la zone du texte :

- « Surprenez-moi » est dans une ligne en surimpression à l'intérieur du champ (`media-composer.twig` vers 42 à 51), en position absolue au-dessus du texte (`input.css` vers 168 à 187). Il n'apparaît que sur un champ vide ;
- quand le champ contient du texte, la même place revient à « Améliorer » (`media-composer.twig` vers 52 à 59), placé à 8 px après le dernier caractère (`composer-input-element.js` vers 587 à 620), 1 s après l'arrêt de la frappe, dès 3 caractères. Cliquer juste après la fin du texte pour y mettre le curseur tombe sur « Améliorer », qui réécrit tout le prompt. C'est très probablement le geste décrit ;
- les deux appellent `composePrompt()` (`prompt-tools.js` vers 103, par `enhance()` et `surprise()` vers 90 à 101), qui passe par `typeWrite()` : le champ est vidé puis le texte réécrit (vers 83 et 67) sans garder l'ancien. Si l'option `billing.charge_for_prompt_composer` est active, le clic coûte des crédits ;
- Ctrl+Z ne rend pas l'ancien prompt : toute écriture par programme passe par `_setText()` avec le tag `history-merge` (`composer-input-element.js` vers 409), qui la sort exprès de l'historique d'annulation de Lexical.

Aucun test ne couvre ces boutons. Même code sur `origin/main`.

#### Fichiers

- `resources/views/snippets/media-composer.twig` vers 32 à 59
- `resources/assets/css/input.css` vers 148 à 207
- `resources/assets/js/base/composer-input-element.js` : constantes lignes 11 et 20, historique vers 209, `_setText()` vers 368, placement vers 587
- `resources/assets/js/app/prompt-tools.js` vers 67 à 140

#### Ce qu'il faut faire

1. Sortir les deux boutons du champ, dans une petite barre sous le texte (ou dans la rangée références / options), à au moins 8 px du texte. Le texte indicatif revient au rendu natif de l'élément. Supprimer la surimpression et le placement en fin de texte.
2. Garder la règle : « Surprenez-moi » sur un champ vide, « Améliorer » dès 3 caractères. Les boutons ne bougent pas pendant la frappe.
3. Ajouter au champ un remplacement qui entre dans l'historique (tag `history-push` au lieu de `history-merge`), distinct de `_setText()`, qui reste pour le Remix et la liaison de valeur.
4. `composePrompt()` : garder le prompt d'avant, et faire qu'un seul Ctrl+Z le ramène.
5. Après un remplacement, un lien ou un toast « Undo » (traduit « Annuler ») qui rétablit l'ancien prompt, et qui disparaît à la première frappe ou après 10 s environ.
6. Coordonner avec D1 #265 (↑ ↓ dans les prompts déjà envoyés, même champ) pour ne pas créer deux historiques.

#### C'est fini quand

- Recette du retour 11 : Studio Image et Vidéo, je tape un prompt, j'attends 2 s, je clique juste à droite du dernier mot : le curseur se place, aucun appel à `/api/ai/prompts` (onglet Réseau), le prompt est intact.
- Aucun des deux boutons ne recouvre le texte, sur ordinateur et à 375 px.
- Après un clic volontaire, un seul Ctrl+Z (Cmd+Z) ramène le prompt d'avant, même s'il venait d'un Remix. « Annuler » fait de même.
- Vitest sur le vrai `composer-input-element.js` (vrai Lexical) : saisie, remplacement, annulation, valeur identique au texte d'origine. Ce test échoue sur le code actuel.
- Vitest sur `composePrompt()` : l'ancien prompt est gardé ; une erreur de l'API laisse le prompt intact.
- Un scénario e2e (`/api/ai/prompts` intercepté), à 1366×768 et 375×812 : le clic à côté ne déclenche rien ; Ctrl+Z et « Annuler » restaurent.

#### À trancher

- Confirmer avec la recette que le bouton en cause était « Améliorer ». Traiter les deux (recommandé) ?
- Où placer la barre des deux boutons ?
- Faut-il confirmer ou rembourser quand l'option de facturation du compositeur de prompt est active ?
- Garder l'animation d'écriture progressive ?

*G3 · Basse · Retour 13 · 1 à 1,5 jour*

### Noms de fichiers lisibles au téléchargement

#### Constat

Les fichiers téléchargés portent un identifiant (« 1d43335a-….mp4 »), impossible à retrouver au montage. Attendu : un nom comme « projet_début-du-prompt_date_1.mp4 », et pouvoir renommer une création.

#### Cause trouvée

Les fichiers sont stockés sous un identifiant (`Cdn.php`, ligne 82), et chaque bouton fabrique son propre nom :

1. lecteur du résultat en Vidéo (`video.twig` vers 177) : le « Télécharger » natif du navigateur reprend l'identifiant. C'est très probablement le chemin de la recette, faute d'autre bouton visible sur la page ;
2. menu « … » de l'en-tête Vidéo (`head/video.twig`, ligne 4) : `video.mp4` pour toutes les vidéos ;
3. menu « … » de l'en-tête Image (`head/imagine.twig`, ligne 6) et menu ⋮ d'une tuile (`creation-menu.twig`, ligne 19) : titre + extension, avec repli « image » même pour une vidéo ;
4. visualiseur plein écran (`templates.js` vers 265, `preview-element.js` vers 604 et 618) : titre ou prompt brut, sans extension ni nettoyage, parfois vide ;
5. Bibliothèque : `mediaFilename()` (`library-media-actions.js` vers 61) donne titre, numéro dans le lot et extension. C'est le seul nom correct, et il est testé ;
6. Studio visuel : attribut de téléchargement vide.

Aucun chemin ne met le projet, la date ou un numéro. Aucune route serveur ne fixe le nom des images et vidéos (`DownloadLibraryFileRequestHandler.php` vers 28 ne couvre que conversations, transcriptions, voix et documents). Le titre est généré par l'IA à partir du prompt, ce n'est pas le début du prompt.

Le renommage existe déjà (clic sur le titre dans l'en-tête, `head.twig` vers 91, `PATCH /library/{id}`), mais le nouveau titre n'atteint que les chemins 3 et 5.

Réserve : le navigateur ignore le nom demandé quand le fichier vient d'une autre origine. L'adresse du CDN se construit sur `option.site.domain` (`LocalCdnAdapter.php` vers 44). La configuration de production n'a pas été vérifiée.

#### Fichiers

- `resources/assets/js/app/library-media-actions.js` vers 61 (à déplacer dans un module partagé)
- `resources/views/snippets/head/video.twig`, `head/imagine.twig`, `creation-menu.twig`, `cards/media.twig`
- `resources/views/templates/app/video.twig` vers 177
- `resources/assets/js/app/templates.js` vers 265, `resources/assets/js/base/preview-element.js` vers 604
- `resources/assets/js/app/visual-studio.jsx` (vers 8532, 12314, 12479), `visual-studio/media-preview.jsx` vers 119
- `src/Presentation/RequestHandlers/Api/Library/DownloadLibraryFileRequestHandler.php`, `docs/openapi.json`

#### Ce qu'il faut faire

1. Faire valider le format (voir À trancher).
2. Un seul calcul de nom, tiré de `mediaFilename()` : projet, titre (ou les premiers mots du prompt), date, numéro dans le lot, extension. Il retire les caractères interdits sous Windows et macOS, limite la longueur, ne renvoie jamais un nom vide.
3. L'utiliser partout : en-têtes Image et Vidéo (retirer `video.mp4`), menu ⋮, carte média du chat, visualiseur (un champ de nom séparé du titre affiché), Bibliothèque.
4. Page Vidéo : un bouton « Download » visible sous le lecteur, et `controlsList="nodownload"` sur le lecteur.
5. Pour ne pas dépendre de l'origine du CDN : une route serveur de téléchargement des images et vidéos qui vérifie les droits de lecture, envoie le fichier en flux et fixe le nom par `Content-Disposition`. Le nom calculé côté serveur est renvoyé au front pour n'avoir qu'une règle. Mettre à jour `docs/openapi.json`.
6. Ajouter « Rename » au menu ⋮ des tuiles (même enregistrement que l'en-tête).
7. Studio visuel si le propriétaire l'inclut (environ 2 h).

#### C'est fini quand

- Recette du retour 13 : je télécharge une vidéo depuis le bouton visible : par exemple « MonEspace_chien-sur-la-plage_2026-11-11_1.mp4 ». Le lecteur ne propose plus son propre téléchargement.
- Le même nom sort de l'en-tête, du menu ⋮, du visualiseur, du chat et de la Bibliothèque, pour une image et une vidéo. Un lot de 4 donne _1 à _4. Une création sans titre prend le début du prompt.
- Après un renommage, le nom reprend le nouveau titre.
- Le nom est bon même si le CDN est sur une autre origine.
- Vitest sur le calcul du nom (caractères interdits, accents, longueur, lot, extension manquante).
- PHPUnit sur le nom côté serveur et sur la route ; un utilisateur d'un autre espace de travail reçoit 403 ou 404.
- Un scénario e2e (génération interceptée) : le nom proposé au téléchargement suit le format, pour une vidéo et une image.

#### À trancher

- « Projet » : l'espace de travail, le dossier de travail, ou rien ?
- Début du prompt (demandé) ou titre généré, celui qu'on renomme ? Proposé : le titre, avec le prompt en repli.
- Format de la date, et sens du « _1 » (rang dans le lot ou numéro de prise).
- Studio visuel et médias du chat dans le périmètre ?
- À vérifier en production : `option.site.domain` correspond-il à l'hôte servi ? Sinon la route serveur devient obligatoire.

*G4 · Basse · Retour 14 (références) · 0,5 à 1 jour · Après G7 pour l'emplacement*

### Aperçu des références au survol, avec le nom du fichier

#### Constat

Pour vérifier l'ordre des références, il faut ouvrir chaque image. Attendu : vignettes agrandies au survol, avec le nom du fichier.

#### Cause trouvée

Rien de cassé : la fonction n'existe pas.

- Fermée, la pile de la barre fait 24 px, montre jusqu'à 3 vignettes (au-delà, les 2 dernières et un compteur « +n ») et une infobulle « Images » (`composer-attachments.twig` vers 45). Il faut cliquer pour la déplier.
- Dépliée, une vignette survolée passe de 24 à 36 px (vers 78). L'infobulle affiche `referenceItemLabel()` (`model-params.js` vers 1527) : rôle, étiquette ou libellé court, jamais le nom du fichier. En Image, toutes les vignettes disent « Reference » dans l'outil « Créer », « Source » dans les autres (`imagine.js` vers 674). Le nom existe pourtant (`item.name`, `video.js` vers 601, 610, 621).
- Un clic ouvre le visualiseur sur une seule référence (`previewReference()`, `model-params.js` vers 1532) : les flèches ne passent pas aux autres.
- Le panneau Réglages montre le nom seulement dans une infobulle native, et le rôle passe avant (`studio-options-fields.twig`, ligne 71). Ce panneau doit disparaître (G7).

#### Fichiers

- `resources/views/snippets/composer-attachments.twig` vers 45 à 79
- `resources/assets/js/app/model-params.js` vers 1527 à 1538
- `resources/assets/js/app/imagine.js` vers 674, `video.js` vers 601
- `resources/views/snippets/studio-options-fields.twig` ligne 71

#### Ce qu'il faut faire

1. `referenceItemTitle(entry)` dans `model-params.js` : « rôle · nom » (par exemple « @image2 · logo.png »). L'utiliser dans l'infobulle de la pile et dans le panneau tant qu'il existe.
2. Au survol (après environ 150 ms, aussi au focus clavier, fermeture sur Échap), une carte flottante d'environ 240 px : image ou vidéo muette, nom, rôle, et « Non envoyée » avec sa raison (A1, R-C6 #255). Survoler la pile fermée la déplie ou montre la dernière référence.
3. Un clic ouvre le visualiseur sur toutes les références, dans l'ordre d'envoi : ← → passent de l'une à l'autre.

#### C'est fini quand

- Recette du retour 14 (références) : je survole une vignette de la barre, je vois l'image en grand (au moins 200 px) avec son nom (« Image de départ · fichier.jpg »). En Image, chaque référence montre son propre nom.
- Un clic ouvre le visualiseur, ← → suivent l'ordre d'envoi, la première est @image1 ou l'image de départ.
- Vitest sur `referenceItemTitle` et sur l'ordre de la galerie des références (références « Non envoyées » comprises).
- Un scénario e2e : survol d'une référence, l'aperçu et le nom sont visibles.

#### À trancher

- Vidéo de référence au survol : lecture muette ou image fixe ?
- Sur mobile, un appui long ouvre-t-il l'aperçu ?

*G5 · Basse · Retour 14 (résultats) · 2,5 à 3 jours · Après F5*

### Comparer deux résultats, avancer image par image, favori

#### Constat

Pour choisir entre deux prises, il faut passer de l'une à l'autre. Attendu : comparer deux résultats côte à côte, avancer image par image au clavier, marquer une prise en « favori ».

#### Cause trouvée

La navigation a été pensée création par création :

- ← → passent à la création précédente ou suivante (`templates.js` vers 300 à 341), comme le visualiseur. `viewCreation()` (vers 253) n'envoie qu'une image par création ;
- une création à plusieurs images n'affiche les autres qu'en vignettes de 80 px (`imagine.twig` vers 196), et ← → les sautent ;
- rien ne permet de voir deux résultats côte à côte ;
- le lecteur vidéo est le lecteur natif (`video.twig` vers 177). Les flèches y changent même de création, car le filtre de `templates.js` (vers 311) n'exclut pas `video` ;
- pas de favori dans les Studios. Une épingle existe seulement dans Récents (`recents.js` vers 136, `POST /library/{id}` avec `is_pinned`). Elle est portée par l'élément, donc la même pour tout l'espace de travail (`AbstractLibraryItemEntity.php`, ligne 106) ;
- les prises d'un lot sont déjà regroupées par rangée (`creationRows`, `templates.js` vers 382), et le store `montagePick` (`montage.js`, ligne 40) sait déjà sélectionner plusieurs créations.

#### Fichiers

- `resources/assets/js/app/templates.js` vers 253, 300 à 341, 382
- `resources/views/templates/app/imagine.twig` vers 196, `video.twig` vers 177
- `resources/views/snippets/creations-feed.twig`, `creation-menu.twig`
- `resources/assets/js/base/preview-element.js` vers 250, `resources/assets/css/preview.css`
- `resources/assets/js/app/recents.js` vers 136, `montage.js` ligne 40

#### Ce qu'il faut faire

1. Image par image : dans `viewCreation()`, déplier toutes les images de chaque création, pour que ← → passent par toutes avant la suivante. Même chose sur la page.
2. Vidéo : exclure `video` et `audio` du filtre des flèches, pour que le lecteur garde ses touches. Si « image par image » veut dire photogramme : touches , et . (1/fps, 25 par défaut, comme `timeline-editor.js` vers 666).
3. Comparer : cocher deux créations ou deux images (sur le modèle de `montagePick`), ou « Compare » sur une rangée de lot. Une vue double : même hauteur, modèle et réglages sous chacun ; ← → avancent les deux côtés ensemble, Tab change le côté actif, Échap ferme.
4. Favori : une étoile dans le menu ⋮, dans l'en-tête d'une création ouverte et des deux côtés de la vue Comparer ; une étoile sur la tuile et un filtre « Favoris seulement ». S'appuyer sur `is_pinned` (aucune migration) ou sur un favori par utilisateur, selon la décision.
5. Textes en anglais, traduits dans le .po.

#### C'est fini quand

- Recette du retour 14 (résultats) : j'ouvre deux résultats côte à côte et je les parcours image par image avec les flèches ; Échap ferme.
- Une création Image à 4 sorties en plein écran : → montre les sorties 2, 3, 4, puis la création suivante.
- Focus sur le lecteur vidéo : ← → ne changent plus de création.
- Une prise marquée Favori garde son étoile après rechargement, et le filtre ne montre qu'elle.
- Vitest sur le vrai `templates.js` : `viewCreation()` avec plusieurs images, flèches ignorées sur un lecteur vidéo, paire Comparer (deux au plus, flèches synchronisées).
- Un scénario e2e (génération interceptée, deux prises) : Comparer affiche deux médias, ArrowRight change les deux ; Favori envoie la requête attendue.

#### À trancher

- « Image par image » : image suivante, ou photogramme suivant d'une vidéo ? « Prise » fait penser à la vidéo.
- Favori : l'épingle existante (partagée par l'espace de travail, remonte aussi dans Récents) ou un favori par utilisateur (champ, migrations MySQL et SQLite, API : environ 1 jour de plus) ?
- Comparer : 2 prises seulement, ou jusqu'à 4 ? Des prises d'autres lots ou d'autres modèles ?

*G6 · Basse · Retour 15 · 1 jour, plus 1,5 à 2 jours pour l'estimation du temps restant*

### Prévenir à la fin d'une génération

#### Constat

Il faut surveiller l'onglet pour savoir quand une génération est terminée. Attendu : un son ou une notification du navigateur à la fin, et le temps restant estimé pendant la génération.

#### Cause trouvée

Rien n'a été conçu pour prévenir.

- Aucune notification du navigateur ni son de fin dans le code front. Le titre de l'onglet ne change pas.
- Le suivi ne fait que mettre l'écran à jour : `followCreations()` (`templates.js` vers 465) relit les lignes en cours toutes les 5 s, seulement si l'onglet Créations est ouvert ; `checkProgress()` (`imagine.js` vers 1201, `video.js` vers 1416) suit l'aperçu ouvert et n'envoie qu'une mesure produit à la fin. Si on ferme l'onglet Créations sans aperçu ouvert, plus rien ne suit le lot.
- Temps restant : l'écran affiche un message fixe et une barre seulement si le fournisseur donne un pourcentage (`media-progress.twig` vers 22). Seul Luma le donne (`src/Ai/Infrastructure/Services/Luma/VideoWebhookProcessor.php` vers 77). Le registre n'a qu'une note de vitesse de 1 à 5. L'élément n'enregistre pas d'heure de fin fiable (`AbstractLibraryItemEntity.php` vers 427 et 569) : il n'y a aucun historique de durée par modèle.

D'après la documentation MDN (https://developer.mozilla.org/en-US/docs/Web/API/Notification/requestPermission_static, lue le 11/11), la demande de permission exige HTTPS, devrait suivre un geste de la personne (un clic), et Chrome et Firefox la refusent dans un cadre d'une autre origine.

#### Fichiers

- `resources/assets/js/app/templates.js` vers 465, `studio-batch.js` vers 201
- `resources/assets/js/app/imagine.js` vers 1201, `video.js` vers 1416
- `resources/assets/js/app/generation-notice.js` (nouveau)
- `resources/views/snippets/media-progress.twig`, `creations-feed.twig`
- Étape 2 : `src/Ai/Domain/Entities/AbstractLibraryItemEntity.php`, `src/Presentation/Resources/Api/ImageResource.php` et `VideoResource.php`, migrations MySQL et SQLite, `docs/openapi.json`

#### Ce qu'il faut faire

1. Nouveau module `generation-notice.js` : si l'onglet est caché, une notification du navigateur (si permise ; au clic, retour sur le Studio avec la création ouverte), sinon un son court. Dans tous les cas, le titre de l'onglet indique qu'elle est prête jusqu'au retour. Onglet visible : un toast.
2. Demander la permission une seule fois, au premier clic sur « Générer », jamais au chargement. Mémoriser un refus (préférence locale, dans un try/catch).
3. Appeler ce module à chaque passage d'« en cours » à terminé ou échoué, dans `followCreations()` et `checkProgress()`, sans doublon par élément.
4. Continuer à suivre les générations lancées dans la page même si l'onglet Créations est fermé. Un onglet caché ralentit les minuteries : une notification jusqu'à 1 min après la fin est acceptable.
5. Étape 1 du temps restant : afficher le temps écoulé, et le pourcentage quand le fournisseur en donne un. Ne rien inventer.
6. Étape 2 (à décider) : enregistrer l'heure de début et de fin, calculer une médiane par modèle, l'exposer dans l'API et afficher « environ X min restantes ».

#### C'est fini quand

- Recette du retour 15 : je lance une génération, je change d'onglet ; à la fin, une notification « Image prête » (ou un son) arrive, et le titre de l'onglet l'indique. Un clic sur la notification ramène sur la création. Même chose en vidéo et pour un lot de 4, une notification par élément, sans doublon. Un échec donne « n'a pas abouti ».
- La permission n'est demandée qu'au premier « Générer » ; après un refus, plus jamais.
- Une génération est signalée même après fermeture de l'onglet Créations.
- Le temps écoulé s'affiche pendant la génération.
- Vitest sur le vrai module : notifie seulement si caché et permis, sinon son ; pas de doublon ; titre rétabli au retour. Test de `followCreations()` : un passage d'en cours à terminé notifie une fois.
- Un scénario e2e (génération et suivi interceptés, permission accordée, onglet caché simulé) : la notification est appelée.
- Étape 2 : PHPUnit sur l'heure de fin et la médiane (sans les échecs ni les autres espaces de travail).

#### À trancher

- Un réglage pour couper le son ? Son par défaut, ou seulement si la notification est refusée ?
- Temps écoulé seul (étape 1) ou estimation serveur (étape 2) ?
- Médiane par espace de travail ou sur toute la plateforme (attention aux fuites entre espaces) ?
- Aussi pour le chat et les autres apps, ou seulement les Studios Image et Vidéo ?
- Le Studio est-il parfois chargé dans un cadre d'une autre origine ? Alors la permission sera refusée.

*G7 · Basse · Retour 17 · 1,5 à 2,5 jours · Après E1*

### Retirer le panneau « Réglages »

#### Constat

Le panneau « Réglages » prend une colonne entière, chaque option est un grand bouton, il faut faire défiler pour atteindre la durée, et il prend la place du résultat. Attendu : retirer le panneau, garder modèle, format, résolution, durée et nombre de fois en petits sélecteurs dans la barre, mettre le reste dans « Plus d'options », et sortir les outils (Créer, Référence, Modifier…) de la barre.

#### Cause trouvée

Un choix de conception, pas un bug.

- Le panneau (`studio-settings-pane.twig` vers 17 à 102, titre « Setup », traduit « Réglages ») montre l'outil en gros boutons, puis tout `studio-options-fields.twig`. Il est inclus dans Image, Vidéo et Musique (`imagine.twig` ligne 53, `video.twig` ligne 53, `composer.twig` ligne 85).
- Il revient à chaque visite : la colonne retient le dernier panneau ouvert (`sidebar.js` vers 11 et 74, réappliqué par `main.twig`, ligne 84), et le « Mode atelier » le rouvre à chaque chargement (`templates.js` vers 155, `toggleAtelier()` vers 500).
- La barre a déjà presque tout (`composer-chips.twig`) : outil (vers 39 à 61, donc l'outil est aujourd'hui dans la barre, à l'inverse de l'attendu), modèle, jusqu'à 3 réglages, nombre de fois, style, et un engrenage qui ouvre la fenêtre des options (vers 185) : c'est déjà un « Plus d'options ».
- Ses limites expliquent qu'on ait besoin du panneau : réglages, nombre de fois et style sont masqués sous 1024 px (vers 74) ; `quickModelParams()` coupe à 3 (`model-params.js` vers 678), donc la résolution ou le format peut disparaître en Image ; une durée à plus de 12 pas, ou sans options, ne donne aucun sélecteur (vers 648) ; les sélecteurs disparaissent quand les références sont dépliées (`media-composer.twig`, ligne 107).

Même code sur `origin/main`. Sur `sana`, le panneau montre aussi l'état « Non envoyée » et l'avis de zone d'A1.

#### Fichiers

- `resources/views/snippets/composer-chips.twig`, `media-composer.twig`
- `resources/views/snippets/studio-settings-pane.twig`, `head/studio.twig` (bouton Réglages vers 6, Mode atelier vers 16)
- `resources/views/templates/app/imagine.twig`, `video.twig`, `composer.twig`
- `resources/views/snippets/studio-options-modal.twig`, `studio-options-fields.twig`
- `resources/assets/js/app/model-params.js` vers 648 à 686, `imagine.js` ligne 112, `video.js` ligne 69
- `resources/assets/js/app/templates.js` vers 155 et 500, `resources/assets/js/base/sidebar.js`
- `tests/js/image-outputs.test.js` (tests existants de `quickModelParams`), `tests/e2e/studio-batch.spec.ts` (modèle)

#### Ce qu'il faut faire

1. Retirer le panneau des Studios Image et Vidéo, et le bouton Réglages de l'en-tête. La timeline garde son propre panneau « settings » (`timeline/panel.twig`), qui partage la même clé.
2. Ne plus rouvrir le panneau au chargement ni par le Mode atelier.
3. Rendre les sélecteurs visibles sur tablette et téléphone (retirer le masquage sous 1024 px ; la ligne passe déjà à la ligne).
4. Garantir les sélecteurs essentiels : Image = format, résolution, puis qualité ; Vidéo = résolution, format, durée. Ne pas compter le nombre d'images dans la limite quand « Nombre de fois » est affiché. Une durée sans options ou à plus de 12 pas donne quand même un petit sélecteur.
5. Transformer l'engrenage en « More options » libellé (icône et texte), qui ouvre la fenêtre des options existante (ou un panneau ancré sur la barre) avec le reste : prompt négatif, réglages rares, cinéma, détail des zones de références. L'avis de zone de R-C6 #255 et l'état « Non envoyée » d'A1 y restent visibles.
6. Sortir l'outil de la barre et le placer à l'endroit choisi par le propriétaire, sans dupliquer l'état (`selectWorkflow()` reste la seule source). E2 et G1 se branchent sur ce nouvel emplacement.
7. Vérifier que la colonne libérée revient au résultat.

#### C'est fini quand

- Recette du retour 17 : Image et Vidéo, à 1280 px et 390 px, sans ouvrir de panneau ni défiler, je change le modèle, le format, la résolution, la durée et le nombre de fois depuis la barre, puis je génère. La zone de résultat occupe toute la largeur.
- Après rechargement, même avec les préférences locales d'une ancienne session (panneau « settings », Mode atelier), aucun panneau Réglages ne s'ouvre.
- « Plus d'options » s'ouvre depuis la barre et contient les options rares ; le point rouge signale une option modifiée.
- L'outil n'est plus dans la barre mais reste choisissable, et changer d'outil filtre toujours les modèles.
- La timeline ouvre toujours son panneau.
- Vitest sur le vrai `model-params.js` : avec les réglages de modèles réels du registre (dont Seedance ou Kling), format, résolution et durée sont proposés ; une durée à pas nombreux donne un sélecteur.
- Un scénario e2e (génération interceptée), à 1280 et 390 px : sélecteurs visibles sans défiler, plus de panneau dans les Studios, et les choix se retrouvent dans la requête envoyée.

#### À trancher

1. Où vont les outils : onglets de l'en-tête à côté de Créations / Modèles, menu du sélecteur de modèle, ou rangée au-dessus de la barre ?
2. Garder le Mode atelier (réduit à l'onglet Créations) ou le retirer ?
3. La Musique perd-elle aussi son panneau ?
4. « Plus d'options » : la fenêtre actuelle, ou un panneau ancré sur la barre ?
5. Sur téléphone : tous les sélecteurs, ou seulement modèle, format et durée ?
