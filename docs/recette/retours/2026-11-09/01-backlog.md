#### Portia · Risques relevés

# Backlog des risques relevés au 09/11

Ce document transforme en tickets prêts à développer les risques trouvés pendant la vérification et la livraison des tickets de la recette du 02/11. Il est écrit pour quelqu'un qui découvre la plateforme : chaque ticket dit ce qui ne va pas, pourquoi (la cause trouvée dans le code), quels fichiers ouvrir, quoi changer et comment vérifier que c'est fini. Il est séparé du backlog du 02/11 : les tickets A1 à C3 de ce backlog ne changent pas, et un risque qui en vient le dit (« Retour B2 (PR 7 de la recette du 02/11) »). Il suit la même forme : un lot par priorité, et dans chaque ticket Constat, Cause trouvée, Fichiers, Ce qu'il faut faire, C'est fini quand. Une section s'ajoute dans chaque ticket, « À trancher », qui liste les questions à régler avant ou pendant le développement. Les identifiants R-A1 à R-C9 suivent les lots (A haute, B moyenne, C basse), comme A1 à C3 dans le backlog du 02/11.

Mise à jour du 10/11 : la règle « une PR fait son ticket du 02/11, et rien d'autre » a été appliquée aux PR 1 à 9. Tout point de leurs notes de décision ou de leur code que le ticket ne demande pas a été déplacé ici : soit ajouté à un ticket existant (marqué « ajouté le 10/11 »), soit dans un nouveau ticket (R-A3 à R-A5, R-B7 à R-B10, R-C5 à R-C9), soit dans « Points relevés en passant ». Les prix fournisseurs cités dans ces nouveaux tickets ont été vérifiés le 10/11.

Analyse du code de `main` au 09/11 (commit f6cd541f), complétée le 10/11 avec les branches des PR 1 à 9 · 24 tickets en 3 lots, un lot par priorité · Source : vérification et livraison des tickets de la recette du 02/11

## Avant de commencer

Portia est une application web PHP (gabarits Twig) avec un front en JavaScript (Alpine.js, et React pour le Studio visuel), construit avec Vite et Tailwind. Les Studios Image et Vidéo appellent des modèles d'IA, pour la plupart via le service fal.ai. Le dépôt est `lagenceXancien/portia`, branche `main`.

Plusieurs risques viennent de la **PR 7 de la recette du 02/11** (ticket B2, références de MiniMax H3 et H3 Max). Elle est sur la branche `feat/minimax-h3-references` (commit `06bfe12b`), pas encore sur `main`. Quand un ticket cite « 06bfe12b », les numéros de ligne sont ceux de cette branche ; sinon ce sont ceux de `main`.

| Ce que vous cherchez | Où c'est |
|---|---|
| Studio Image (logique) | `resources/assets/js/app/imagine.js` |
| Studio Vidéo (logique) | `resources/assets/js/app/video.js` |
| Code commun aux Studios (réglages, références) | `resources/assets/js/app/model-params.js` |
| Affichage des erreurs renvoyées par le serveur | `resources/assets/js/api.js` |
| Liste des modèles, de ce qu'ils acceptent et de leurs tarifs | `config/registry/base.json` (schéma : `config/registry/schema.json`) |
| Réception d'une génération côté serveur | `src/Presentation/RequestHandlers/Api/Ai/ImagesApi.php`, `VideoApi.php` |
| Vérification des droits sur les fichiers de la Bibliothèque | `src/Ai/Application/CommandHandlers/GenerateImageCommandHandler.php`, `GenerateVideoCommandHandler.php` |
| Appels à fal.ai | `src/Ai/Infrastructure/Services/FalAi/` (`ImageGeneratorService.php`, `VideoService.php`, `Client.php`) |
| Débit final après une génération fal | `src/Ai/Infrastructure/Services/FalAi/VideoWebhookProcessor.php`, `ImageWebhookProcessor.php` |
| Calcul du prix (réservation et débit) | `src/Ai/Infrastructure/Services/CostCalculator.php` |
| Transformation des erreurs en réponse HTTP | `src/Presentation/Middlewares/ExceptionMiddleware.php` |
| Porte de dette statique (CI) | `scripts/static-debt-gate.mjs`, `scripts/static-analysis-baseline.json` |
| Traductions | `locale/fr-FR/LC_MESSAGES/messages.po` |

#### Règles de la maison

- Une correction = une branche partie de `origin/main` (`fix/`, `feat/`, `chore/`), puis une PR vers `lagenceXancien/portia`. Rien n'est poussé, fusionné ou installé sur la recette sans l'accord d'Yves. Une fusion sur `main` déploie en production.
- Les textes de l'interface s'écrivent en anglais dans le code (`__('Remix')`) et se traduisent en français à la main dans `locale/fr-FR/LC_MESSAGES/messages.po`, puis `npm run assets:locales`. Ne jamais lancer `app:locale:extract` : cette commande efface des traductions. Le backlog du 02/11 dit `public/locale/fr-FR/` et `php scripts/build-locales.php` : c'est la même étape. `npm run assets:locales` lance `php scripts/build-locales.php`, qui lit `locale/*/LC_MESSAGES/messages.po` et écrit les catalogues du navigateur dans `resources/assets/locales/generated/`. Le dossier `public/locale/` n'existe pas dans le dépôt : le `.po` à éditer est celui de `locale/`.
- Les textes anglais du code utilisent l'apostrophe typographique ’ (U+2019) : `isn’t`, `can’t`, `model’s`. Les recopier tels quels dans le `.po` et les assertions des tests ; avec l'apostrophe droite ', la traduction n'est pas trouvée et `assertStringContainsString` échoue.
- L'interface reprend les composants existants de la plateforme (boutons, menus, fenêtres). Pas de liste déroulante ni de champ date natif du navigateur.
- Après une modification JavaScript : `npm run build`. Tests : `npx vitest run` (front), `vendor/bin/phpunit` un fichier à la fois (serveur), et le banc de bout en bout `node scripts/run-release-authenticated-e2e.mjs` avec `AVATAWORK_E2E_GREP="nom du test"`.
- Avant de toucher à un modèle fal, lire sa page sur fal.ai (onglet API) pour avoir les vrais noms de champs, les limites et les prix. Les faits fal cités ici viennent de fal.ai, vérifiés le 09/11 par l'agent de la PR 7 : les relire avant d'écrire le registre.
- Aucune clé API ni aucun prix fal en dur dans `config/registry/base.json`, les tests ou les fixtures. Les tarifs en crédits se règlent dans l'admin.

## Vue d'ensemble

L'ordre suit la règle demandée : d'abord la sécurité, puis l'argent, puis ce qui fait perdre du travail ou afficher des erreurs à l'utilisateur, puis l'outillage. Les estimations sont en jours de développement, tests compris, pour quelqu'un qui découvre le code.

| Ticket | Sujet | Retour | Priorité | Estimation | Dépend de |
|---|---|---|---|---|---|
| R-A1 | Le serveur refuse les clés de fichier `source_*` envoyées par le client | main · A2 | Haute | 1 à 1,5 j | — |
| R-A2 | Facturer les références de MiniMax H3 et H3 Max | B2 | Haute | 2,5 à 3 j | PR 7 |
| R-A3 | Retirer Pika 2.2 et Veo 3.1 Lite, que fal.ai supprime | main · B3 · B1 | Haute | 0,5 à 1 j | — (avant le 17/11) |
| R-A4 | Veo 3.1 Fast accepte 10 images mais n'en utilise que 2 | main · B1 | Haute | 0,5 à 1 j | — (avant le 17/11) |
| R-A5 | Kling O3 Pro et O3 Standard : 4 images nommées « @element » font échouer la vidéo | main · B3 | Haute | 1 j | PR 9 Kling |
| R-B1 | Le prix tient compte de l'adresse fal réellement appelée | main · B2 | Moyenne | 3 à 4 j | — |
| R-B2 | Vérifier tous les fichiers avant d'en envoyer un seul chez fal, et rendre les crédits image | main · B2 · B3 | Moyenne | 2 j | PR 7 |
| R-B3 | Montrer à l'utilisateur le vrai motif d'un refus | main · B2 | Moyenne | 1,5 à 2 j | — |
| R-B4 | Vérifier la durée des clips de référence H3 et Wan 3.0 avant l'envoi | B2 · B3 | Moyenne | 2 à 2,5 j | PR 7, PR 9 Wan, R-B2 |
| R-B5 | Lancer les contrôles PHP en local, et ne pas déployer une CI rouge | poste | Moyenne | 2 à 3 j | — |
| R-B6 | Valider le registre des modèles contre son schéma | main | Moyenne | 1,5 à 2 j | — |
| R-B7 | Tarifs en crédits face au prix fal : MiniMax Video-01 et Kling 4K | main · B3 | Moyenne | 1 à 1,5 j | — |
| R-B8 | Wan 3.0 : compter les secondes des vidéos de référence, si fal les facture | B3 | Moyenne | 0,5 j, plus un test d'environ 2 $ | PR 9 Wan |
| R-B9 | Grok Video : mettre de côté le prix des images et estimer sur ce qui est envoyé | main · B3 | Moyenne | 1 j | PR 9 Grok, choix du supplément image |
| R-B10 | Copies des vidéos et sons de référence : conservation, place prise, confidentialité | A2 | Moyenne | 1 à 1,5 j | PR 3 |
| R-C1 | Convertir « @image1 » en « Image 1 » pour MiniMax H3 | A1 · B2 | Basse | 1 à 1,5 j | PR 7 |
| R-C2 | Options de H3 non branchées et descriptions périmées | B2 | Basse | 2 j | PR 7 |
| R-C3 | Réparer le contrôle `qa:falai` et le lancer en CI | main | Basse | 0,5 à 1 j | — |
| R-C4 | Nettoyer les 11 erreurs de mise en forme de `VideoService.php` | main | Basse | 0,25 j | PR 7 fusionnée |
| R-C5 | Remix : tenir dans les cas que le ticket A2 ne couvre pas | A2 | Basse | 1 à 1,5 j | PR 1, PR 3 |
| R-C6 | Signaler les références gardées qui ne partiront pas | A1 | Basse | 0,5 j | PR 2 |
| R-C7 | Textes faux du catalogue vidéo : exemples Kling O3 et description Grok Video | main · B3 | Basse | 0,5 j | — |
| R-C8 | Grok Video : citer les images dans le texte et prévenir des limites du mode référence | B3 | Basse | 1 j | PR 9 Grok |
| R-C9 | Fonctions vidéo des fournisseurs pas encore proposées | B3 | Basse | à estimer par fonction | — |

Colonne « Retour » : `main` = défaut déjà présent dans le code de `main` ; A1, A2, B1, B2, B3 = ticket de la recette du 02/11 d'où vient le risque (A1 = PR 2, A2 = PR 1 et PR 3, B1 = PR 6, B2 = PR 7, B3 = PR 9 Kling, Wan, divers et Grok) ; `poste` = postes de développement.

R-A3 et R-A4 sont à faire avant le 17/11, date à laquelle fal.ai retire Veo 3.1 Lite et le mode « plusieurs images » de Veo 3.1 Fast. R-A1, R-A3, R-A4, R-B1, R-B3, R-B5, R-B6, R-B7, R-C3 et R-C7 n'attendent rien et peuvent démarrer tout de suite, en parallèle. Les tickets qui dépendent de la PR 7 se font sur sa branche avant la fusion ou juste après : R-A2 est à trancher avant la fusion (voir son « À trancher »). R-B2 et R-B4 touchent le début de `VideoService::generateVideo()` : les confier à la même personne, ou faire R-B2 en premier. R-A2 et R-B1 touchent tous deux `CostCalculator` et les webhooks : même conseil, qui vaut aussi pour R-B7, R-B8 et R-B9.

#### Lot A · Priorité haute

## Sécurité, facturation et modèles en panne

*R-A1 · Haute · Retour main · A2 (PR 1 de la recette du 02/11) · 1 à 1,5 jour*

### Le serveur refuse les clés de fichier `source_*` envoyées par le client

#### Constat

Les routes de génération d'image et de vidéo recopient dans la commande toutes les clés envoyées par le client. Seules `images`, `frames` et `preset` sont écartées. Un client peut donc envoyer lui-même des clés que seul le serveur devrait écrire : `source_image_object_key`, `source_video_object_key`, `source_audio_object_key`, `source_*_url` et `source_*_content_type`. Il lui suffit de ne pas envoyer d'id (`source_image_id`, `source_video_id`, `source_audio_id`) : sans id, rien n'écrase ces clés et la vérification des droits ne porte que sur les ids.

Avec une clé `*_object_key`, le service fal lit directement ce fichier dans notre stockage et l'envoie au CDN de fal comme image ou vidéo source. Rien ne vérifie que le fichier appartient à l'espace de travail de l'appelant. Un utilisateur authentifié (clé API ou session) peut ainsi obtenir dans sa Bibliothèque une variante, un upscale ou une quasi-copie du fichier d'un autre espace, ou d'un collègue dont le fichier est privé. Il doit connaître la clé du fichier (`<workspaceId>/<userId>/<uuid4>.<ext>`), non devinable, mais lisible dans toute URL de fichier exposée (lien partagé, présentation client publique, ancien membre, journaux).

Limites : `ProviderMediaInspector` n'accepte que de vrais fichiers image, vidéo ou son, et `ProviderStorageReader` plafonne la lecture à 25, 50 ou 128 Mo : on ne peut pas lire un `.env`. Avec une clé `*_url`, c'est fal qui télécharge l'adresse, pas notre serveur : ce n'est pas une SSRF chez nous, c'est l'équivalent d'un envoi de fichier, mais le refus des URL de capacité (`frame_urls`) est contourné dans son principe. `inputSeconds()` lit aussi la vidéo indiquée pour estimer le prix.

Les utilisateurs normaux ne sont pas touchés : l'interface n'envoie jamais ces clés (aucun fichier de `resources/assets/js` ne contient `object_key`), et les paramètres enregistrés sont nettoyés avant d'être stockés. Il faut un appel API forgé. Le plan du 02/11 ne couvre pas ce cas : la PR 1 (A2) nettoie les paramètres du remix côté navigateur, ce qui ne protège pas le serveur. La PR 7 ne change rien sur ce point.

#### Cause trouvée

Les handlers traitent le corps de la requête comme une liste ouverte de paramètres pour le fournisseur. Les services fal se fient au nom de la clé (`source_image_object_key`…) sans savoir qui l'a écrite. Les droits sont vérifiés sur l'id de la Bibliothèque, alors que le service lit la clé dérivée (object_key ou url).

#### Fichiers

- `src/Presentation/RequestHandlers/Api/Ai/ImagesApi.php` : boucle qui recopie le corps dans la commande, lignes 86-95 ; `resolveSourceImage` qui s'arrête sans id, lignes 177-180 ; écriture normale de `source_image_object_key` par le serveur, ligne 230
- `src/Presentation/RequestHandlers/Api/Ai/VideoApi.php` : même boucle, lignes 100-109 ; sortie sans id pour la vidéo, lignes 190-193, et pour le son, lignes 255-258 ; écritures serveur, lignes 230 et 295 ; refus de `frame_urls`, lignes 86-92
- `src/Ai/Application/Commands/GenerateImageCommand.php` : `param()` stocke n'importe quelle clé, lignes 49-53
- `src/Ai/Application/CommandHandlers/GenerateImageCommandHandler.php` : droits vérifiés sur les ids seulement, lignes 150-156
- `src/Ai/Application/CommandHandlers/GenerateVideoCommandHandler.php` : idem, lignes 62-68
- `src/Ai/Infrastructure/Services/FalAi/ImageGeneratorService.php` : `resolveSourceImageUrl`, lignes 490-513
- `src/Ai/Infrastructure/Services/FalAi/VideoService.php` : `resolveSourceVideoUrl` et `resolveSourceAudioUrl`, lignes 899-949 ; `inputSeconds()`, lignes 859-875
- `src/Ai/Infrastructure/Services/ProviderNetwork/ProviderStorageReader.php` : le docblock dit « Reads an authorized stored source » mais la fonction ne vérifie aucun droit, ligne 11
- `src/Shared/Infrastructure/FileSystem/Cdn.php` : `generatePath`, forme des clés, lignes 64-85
- `tests/Unit/Ai/LibrarySourceAuthorizationTest.php` : aucun test du cas d'une clé envoyée par le client

#### Ce qu'il faut faire

1. Avant de figer la liste, faire un `git grep` de `source_image_`, `source_video_` et `source_audio_` dans `resources/assets/js` et `packages/`, et comparer avec ce que les handlers et les services lisent. Le but : ne bloquer aucune clé que le Studio envoie vraiment (`*_target` en fait partie).
2. Dans `ImagesApi::handle` (lignes 86-95) et `VideoApi::handle` (lignes 100-109), écarter les clés réservées au serveur avant `$cmd->param()`. Écrire un petit helper partagé dans `src/Presentation/RequestHandlers/Api/Ai/`, `isServerOnlyParam(string $key): bool`, qui renvoie vrai pour toute clé commençant par `source_image_`, `source_video_` ou `source_audio_`, sauf les entrées publiques : `source_image_id`, `source_image_ids`, `source_image_ids[]`, `source_image_file_id`, `source_image_target`, `source_video_id`, `source_video_target`, `source_audio_id`, `source_audio_target`. Les autres (`*_object_key`, `*_url`, `*_filename`, `*_content_type`) ne sont écrites que par `resolveSource*`, appelés juste après. Le plus simple est de les ignorer sans rien dire (un ancien client ne casse pas) ; un 422 comme pour `frame_urls` est possible.
3. Facultatif (+0,5 j), défense en profondeur : dans `GenerateImageCommandHandler` et `GenerateVideoCommandHandler`, à côté de la vérification des ids, refuser une commande qui contient `source_*_object_key` sans l'id correspondant. Cela protège aussi les appelants internes (agents, Visual Studio, cron).
4. Tests PHPUnit dans `tests/Unit/Ai/LibrarySourceAuthorizationTest.php`, avec les stubs existants (`new ImagesApi(...)`, `providerFactoryWithNoCalls`) : une requête avec `source_image_object_key=ws-b/u/x.png` sans `source_image_id`, et la commande envoyée au dispatcher ne contient pas cette clé. Même chose pour `VideoApi`.
5. Ajouter une ligne dans `docs/developer/SECURITY.md` : les clés `source_*` dérivées sont réservées au serveur.

#### À trancher

- En production, le stockage est-il public (URL permanentes) ou privé (URL signées qui expirent) ? La gravité réelle en dépend : faible si public, plus élevée si privé, puisque la faille donne alors un accès permanent.
- Des appelants internes (AgentWork, Visual Studio, workers Temporal) remplissent-ils eux-mêmes `source_*_object_key` ? Si oui, le filtre reste dans les handlers HTTP et ne passe pas dans la commande.
- Ignorer ces clés sans rien dire, ou les refuser en 422 ?

#### C'est fini quand

- Le test `testImageHandlerDropsClientSuppliedSourceObjectKey` échoue sur `origin/main` (la clé arrive dans `$cmd->params`) et passe après la correction. Même chose pour `VideoApi` avec `source_video_object_key`, `source_video_url`, `source_audio_object_key` et `source_audio_url`.
- `LibrarySourceAuthorizationTest`, `FalAiPayloadBuilderTest`, `VideoFrameOrderTest` et `composer analyse` passent toujours.
- À la main, avec curl, la clé API de l'espace A et la clé d'un fichier de l'espace B : un POST de génération d'image avec `source_image_object_key=<clé B>` sans id. Aujourd'hui fal reçoit l'image de B ; après, la génération part sans source ou est refusée selon le modèle.
- Dans le Studio : éditer une image depuis la Bibliothèque, remixer une vidéo avec une source vidéo et son, faire un upscale. Tout fonctionne comme avant.

*R-A2 · Haute · Retour B2 (PR 7 de la recette du 02/11) · 2,5 à 3 jours · Après la PR 7, sur sa branche*

### Facturer les références de MiniMax H3 et H3 Max au-delà de la franchise

#### Constat

Avec la PR 7, H3 et H3 Max acceptent 9 images, 3 vidéos et 3 sons de référence. Chez fal, sur H3 reference-to-video, chaque image de référence au-delà des 5 premières coûte 0,08 $ ; sur H3 Max, 4 096 jetons de référence sont inclus, puis 0,02 $ les 1 000 (une image carrée compte environ 1 024 jetons, une image de vidéo environ 576 à 1 008). Notre calcul ne compte pas ces suppléments : une génération H3 avec 9 images coûte jusqu'à 4 × 0,08 = 0,32 $ de plus que ce qui est réservé et débité. Sur H3 Max, 9 images carrées (environ 9 216 jetons) dépassent la franchise d'environ 5 120 jetons, soit environ 0,10 $, sans compter les vidéos de référence.

La plateforme paie la différence sur chaque génération de tous les workspaces, dès la fusion de la PR 7. La marge peut devenir négative sur une génération courte en basse résolution chargée de références. Il suffit à l'utilisateur de joindre le maximum autorisé. Le Studio affiche aussi un prix trop bas, et aucune alerte ne signale la perte.

#### Cause trouvée

Le tarif de H3 et H3 Max dans le registre est un seul prix à la seconde (`rates: [{key: "minimax/h3", type: null, unit: "seconds"}]`). `CostCalculator` ne sait multiplier un tarif que par une quantité de sortie (secondes, images produites, unités facturées par fal) ou choisir un palier selon un réglage (`TIERED`). Il n'a aucune notion de « N fichiers gratuits, puis X par fichier » ni de « N jetons inclus, puis X les 1 000 ». La PR 7 a ajouté les `media_inputs` de référence pour construire l'appel à fal, sans tarif. Aucun mécanisme de ce type n'existe à réutiliser (`git grep` de `per_reference|per_image|per_input|reference_tokens|surcharge` : rien).

Le débit final ne reprend pas l'estimation : il vaut `billable_units` renvoyé par fal × le tarif. Le supplément ne serait couvert que si fal le comptait dans `billable_units`, ce que le code ne permet pas de vérifier et qui est peu probable pour une unité « seconds ».

#### Fichiers

- `config/registry/base.json` (06bfe12b) : tarif à la seconde de H3 Max, lignes 14898-14904, et de H3, vers 15095-15101 ; `media_inputs_limit` et les trois `media_inputs` de référence, sans prix, lignes 14910-14958
- `src/Ai/Infrastructure/Services/CostCalculator.php` (06bfe12b) : `calculate()`, lignes 68-76 ; `tieredRate()`, lignes 192-231 ; `estimate()`, lignes 302-375 ; `TIERED`, ligne 395
- `src/Ai/Infrastructure/Services/FalAi/VideoService.php` (06bfe12b) : estimation et réservation, lignes 73-80 ; meta `reserved_credit`, ligne 129
- `src/Ai/Infrastructure/Services/FalAi/VideoWebhookProcessor.php` (06bfe12b) : débit final, lignes 163-194
- `tests/Unit/Ai/CostCalculatorTest.php` : fixtures de registre à imiter

#### Ce qu'il faut faire

1. Registre : dans les entrées `minimax/h3` et `minimax/h3-max`, ajouter dans `rates` une ligne dédiée, avec sa propre clé réglable dans l'admin. Par exemple `{"key": "minimax/h3-reference-image", "type": "reference", "unit": "image", "included": 5}` pour H3, et `{"key": "minimax/h3-max-reference-tokens", "type": "reference", "unit": "1k tokens", "included": 4096, "tokens_per_image": 1024, "tokens_per_video": ...}` pour H3 Max. Mettre à jour `schema.json` si le validateur rejette ces clés, régénérer le registre fusionné. Aucun prix fal en dur : le tarif en crédits se règle dans l'admin.
2. Dans `CostCalculator`, ajouter `referenceSurcharge(array $found, ?array $params): float`. Elle compte les fichiers de chaque `media_inputs` dans `$params` (même normalisation que `VideoService::normalizeUrlList()`), retire `included` et multiplie le reste par `$this->rates[$rate['key']] ?? $rate['default']`. Pour H3 Max, convertir d'abord en jetons avec un forfait pessimiste par image (1 024) et par vidéo, puis diviser par 1 000. Exclure les lignes `type: reference` de `rateFor()` et `tieredRate()`, pour qu'elles ne soient jamais prises pour un palier.
3. Ajouter ce supplément à la fin de `estimate()` pour les modèles vidéo. La réservation de `VideoService::generateVideo()` (ligne 73) en tiendra compte sans autre changement.
4. Débit final dans `VideoWebhookProcessor` (lignes 174-183), à partir de `(array) $entity->getRequestParams()`. Avant, vérifier sur une vraie génération H3 avec 9 images si fal compte déjà le supplément dans `billable_units` : si oui, ne pas l'ajouter une seconde fois. Noter le résultat dans un commentaire daté. Vérifier aussi que les paramètres stockés contiennent encore les références après `stripSourceVideoParams()`.
5. Studio : le prix y vient de `StudioModels`, qui reprend la logique `TIERED`. Lui faire ajouter le supplément quand on joint des références, ou appeler l'estimation serveur.
6. Tests dans `CostCalculatorTest.php`, dans le style des fixtures existantes.

#### À trancher

- Produit, avant la fusion de la PR 7 : accepte-t-on cette perte en attendant le correctif, ou abaisse-t-on la limite à 5 images sur H3 (`limit` dans `media_inputs`) ?
- fal compte-t-il déjà le supplément dans `billable_units` / `x-fal-billable-units` ? À mesurer (étape 4). Si oui, seule la réservation est trop basse.
- Combien de jetons compte une vidéo de référence sur H3 Max ? fal ne dit pas combien d'images il prend par seconde : choisir un forfait pessimiste.
- Les sons de référence ont-ils un coût ? Aucun n'a été signalé.
- (ajouté le 10/11, venant de la PR 7 de la recette du 02/11) Périmètre : l'étape 5 du ticket B2 (« Mettre à jour le tarif si l'adresse « référence » coûte autrement ») couvre déjà H3 et H3 Max. Avec la limite à 5 images sur H3, H3 est réglé dans la PR 7, mais le supplément H3 Max reste dû au ticket B2, sauf si le produit l'en sort explicitement. Ce ticket garde de toute façon la suite : lever plus tard la limite de 5 images sur H3. Les prix fal ont été revérifiés le 10/11 : sur H3, « the first 5 reference images are free and each additional image costs $0.08 » ; sur H3 Max, 4 096 jetons de référence inclus, puis 0,02 $ les 1 000 (une image carrée compte 1 024 jetons).

#### C'est fini quand

- Un test `CostCalculatorTest`, qui échoue aujourd'hui, vérifie que `estimate('minimax/h3')` avec 9 URL dans `reference_images` et `duration=5` dépasse l'estimation avec 5 URL de 4 × le tarif `minimax/h3-reference-image`.
- De 0 à 5 images, l'estimation est exactement celle d'aujourd'hui.
- Sur `minimax/h3-max`, 9 images donnent un supplément d'environ ceil((9 × 1024 − 4096) / 1000) × le tarif par 1 000 jetons, et 4 images n'en donnent aucun.
- Un test `VideoWebhookProcessor` avec `billable_units = 5` et 9 images débite 5 × le tarif + le supplément, ou, si l'étape 4 a montré que fal le compte déjà, vérifie qu'il n'est pas ajouté deux fois.
- `composer analyse` passe et le registre se valide.
- En préproduction, dans le Studio, sur H3 avec 9 images, le prix affiché augmente dès la 6e image, et le débit du workspace est au moins égal au coût fal de la requête (tableau de bord fal, converti au taux de crédit en vigueur).

*R-A3 · Haute · Retour main · B3 et B1 (Retour : PR 9 divers et PR 6 de la recette du 02/11) · 0,5 à 1 jour · Avant le 17/11*

### Retirer Pika 2.2 et Veo 3.1 Lite, que fal.ai supprime

#### Constat

Deux modèles du catalogue vidéo ne marchent plus, ou ne marcheront plus dans une semaine :

- **Pika 2.2** (carte `fal-ai/pika/v2.2`) : fal.ai a supprimé ses adresses le 29/10/2026. Le modèle est encore dans notre catalogue. S'il est activé dans l'admin, un utilisateur qui le choisit reçoit une erreur à chaque essai. Les vidéos Pika déjà faites restent dans la Bibliothèque. Pikascenes, l'option de Pika qui part de plusieurs photos, disparaît avec lui : le travail prévu dessus dans le ticket B3 n'a plus lieu d'être.
- **Veo 3.1 Lite** (carte `fal-ai/veo3.1/lite`) : fal.ai a annoncé qu'il l'arrête le 17/11/2026. Aujourd'hui, le modèle marche normalement. Après cette date, chaque essai finira en erreur. Le même jour, fal.ai retire aussi le mode « plusieurs images » de Veo 3.1 Fast (voir R-A4) ; le reste de Veo 3.1 Fast reste disponible.

fal.ai conseille MiniMax H3 Max à la place de Pika. Son prix et son rendu sont différents : c'est un choix produit séparé, qui peut attendre.

#### Cause trouvée

Le catalogue vient de `config/registry/base.json`. Rien ne vérifie qu'une adresse fal existe encore : quand un fournisseur retire un modèle, personne n'est prévenu, et la carte reste proposée jusqu'à ce qu'on la retire à la main.

#### Fichiers

- `config/registry/base.json` : cartes `fal-ai/pika/v2.2` et `fal-ai/veo3.1/lite`
- `tests/Unit/Ai/FalAiPayloadBuilderTest.php` : tests génériques qui passent sur toutes les cartes, à garder verts
- `scripts/audit-falai-models.js` et `scripts/references-table.js` (PR 6) : leur sortie change quand une carte disparaît
- L'écran d'administration des modèles, où une carte peut être activée ou non

#### Ce qu'il faut faire

1. Relire les pages fal.ai de Pika 2.2 et de Veo 3.1 Lite pour confirmer les dates (29/10 et 17/11/2026).
2. Retirer les deux cartes du catalogue proposé aux utilisateurs (voir « À trancher » : supprimer la carte ou seulement la désactiver).
3. Vérifier que les vidéos Pika et Veo 3.1 Lite déjà faites s'ouvrent toujours dans la Bibliothèque, et que le Remix d'une de ces vidéos affiche le message habituel « modèle retiré » au lieu d'une erreur.
4. Proposer Veo 3.1 Fast à la place de Veo 3.1 Lite (par exemple dans la description ou le message « modèle retiré »).
5. Lancer les tests PHP et `npm run qa:falai`, puis noter le retrait dans la liste des écarts du ticket B1.

#### C'est fini quand

- Le Studio vidéo ne propose plus ni Pika 2.2 ni Veo 3.1 Lite, avant le 17/11.
- Une vidéo Pika déjà faite s'ouvre dans la Bibliothèque, et son Remix ne plante pas.
- `FalAiPayloadBuilderTest` et `composer analyse` passent.

#### À trancher

- Supprimer les cartes du registre, ou les garder désactivées pour l'historique des générations ?
- Remplacer Pika par MiniMax H3 Max : choix produit à faire plus tard (prix et rendu différents).
- Faut-il prévenir les espaces de travail qui utilisaient ces modèles ?

*R-A4 · Haute · Retour main · B1 (Retour : PR 6 de la recette du 02/11) · 0,5 à 1 jour · Avant le 17/11*

### Veo 3.1 Fast accepte 10 images mais n'en utilise que 2

#### Constat

La carte `fal-ai/veo3.1/fast` annonce 10 images clés : le tableau des références de la PR 6 affiche « Frames (10), images clés ». Mais notre code n'en utilise que 2, le départ et la fin. Dès la 3e image, soit les images sont ignorées alors que les crédits sont consommés, soit la génération est refusée. Le défaut est déjà en ligne. De plus, fal.ai retire le mode « plusieurs images » de Veo 3.1 Fast le 17/11/2026.

#### Cause trouvée

L'écart n'est pas entre le registre et l'API de fal (qui accepte 10 images), mais entre le registre et notre code. La carte n'a que deux adresses à images, `endpoint_1` (image-to-video) et `endpoint_2` (first-last-frame-to-video) : dès 3 images, `generateVideo()` ne trouve pas d'`endpoint_3` et retombe sur l'adresse par défaut `/fal-ai/veo3.1/fast`, et `assignFramesToBody` ne sait remplir que 1 ou 2 images clés (au-delà, il envoie `image_urls`).

#### Fichiers

- `config/registry/base.json` : carte `fal-ai/veo3.1/fast`, bloc `frames`
- `src/Ai/Infrastructure/Services/FalAi/VideoService.php` : `assignFramesToBody`
- `scripts/references-table.js` (PR 6) : la ligne de Veo 3.1 Fast dans le tableau
- `tests/Unit/Ai/FalAiPayloadBuilderTest.php`

#### Ce qu'il faut faire

1. Relire la page fal.ai de Veo 3.1 Fast (mode « plusieurs images » retiré le 17/11).
2. Dans le registre, limiter `frames` à 2 images, avec les libellés départ et fin.
3. Test PHPUnit : avec 2 images, le corps contient l'image de départ et de fin ; une 3e image est refusée par le Studio.
4. Noter l'écart et sa correction dans la liste des écarts du ticket B1.

#### C'est fini quand

- Le Studio vidéo n'accepte plus que 2 images sur Veo 3.1 Fast.
- Le tableau des références affiche « Frames (2), départ/fin » pour `fal-ai/veo3.1/fast`.
- Les tests passent et une génération avec 2 images aboutit en recette.

#### À trancher

- Limiter à 2 tout de suite (recommandé), ou brancher les 10 images jusqu'au 17/11 ? Brancher un mode qui disparaît dans une semaine ne vaut pas le travail.

*R-A5 · Haute · Retour main · B3 (Retour : PR 9 Kling de la recette du 02/11) · 1 jour · Après la PR 9 Kling*

### Kling O3 Pro et O3 Standard : 4 images nommées « @element » font échouer la vidéo

#### Constat

Sur Kling O3 Pro (`fal-ai/kling-video/o3/pro`) et O3 Standard (`fal-ai/kling-video/o3/standard`), quand l'utilisateur tape lui-même « @element » pour nommer 4 images, la vidéo échoue. Le défaut est déjà en production. La PR 9 Kling donne le même réglage à Kling O3 4K : pour O3 4K, la correction fait partie du ticket B3 et se fait dans la PR 9 Kling.

#### Cause trouvée

Avec le réglage `elements_also`, dès que le texte contient une balise « @Element1 »…, chaque image est envoyée deux fois, une fois dans `image_urls` et une fois dans `elements` (`assignFramesToBody`, `bodyPromptHasElementTags`). 4 images en font donc 8, au-delà des 7 que fal.ai accepte. Rien ne compte les images avant l'envoi. Une deuxième cause existe : la liste de références plus un JSON « éléments » écrit à la main dans les options avancées peut aussi dépasser 7.

#### Fichiers

- `config/registry/base.json` : cartes `fal-ai/kling-video/o3/pro` et `fal-ai/kling-video/o3/standard` (`image_urls`, `elements_also`)
- `src/Ai/Infrastructure/Services/FalAi/VideoService.php` : conversion des balises (« @Element1 ») et construction de `image_urls` et `elements`
- `tests/Unit/Ai/FalAiPayloadBuilderTest.php`

#### Ce qu'il faut faire

1. Si la PR 9 Kling corrige le code commun (chaque image envoyée une seule fois, compte avant l'envoi) : ajouter ici les tests pour O3 Pro et O3 Standard, et faire une vraie génération sur chacun.
2. Sinon : envoyer chaque image une seule fois, compter `image_urls` et `elements` avant l'envoi, et refuser au-delà de 7 avec un message clair et traduit.
3. Test PHPUnit sur O3 Pro et O3 Standard avec 4 images nommées « @element ».

#### C'est fini quand

- Le test avec 4 images nommées envoie au plus 7 éléments sur O3 Pro et O3 Standard.
- Une vraie génération avec 4 images nommées aboutit sur chacun des deux modèles.
- Les tests Kling existants restent verts.

#### À trancher

- Dans quelle liste garder une image nommée « @element » : `image_urls` ou `elements` ? À relire sur les pages fal.ai.
- La correction de la PR 9 Kling sera-t-elle partagée ? Si oui, ce ticket ne garde que les tests et les générations.

#### Lot B · Priorité moyenne

## Prix juste, générations fiables, contrôles qui tournent

*R-B1 · Moyenne · Retour main · B2 (PR 7 de la recette du 02/11) · 3 à 4 jours*

### Le prix tient compte de l'adresse fal réellement appelée

#### Constat

Un modèle du catalogue (une « carte ») peut appeler plusieurs adresses fal (endpoints) selon ce que l'utilisateur joint : text-to-video sans image, image-to-video avec une image clé, first-last-frame avec deux images, reference-to-video ou video-to-video/edit avec des références, `/edit` pour une retouche d'image. Sur les 128 cartes fal du registre (53 image, 66 vidéo, 9 composition), environ 63 déclarent au moins un endpoint autre que leur défaut : 24 image, 39 vidéo, aucune composition. Exemples : Veo 3.1 a 4 endpoints ; Kling O1 image-to-video bascule vers reference-to-video et video-to-video/edit ; Kling v4, Kling O3, Seedance 2.5, Gemini Omni Flash et H3 / H3 Max basculent vers reference-to-video ; les modèles image « /edit » (Nano Banana, FLUX 2…) basculent vers edit.

Or le prix ne connaît pas l'endpoint : c'est toujours unités fal × un seul tarif rattaché à la carte, qui ne peut varier qu'avec la résolution, la taille ou la qualité. Quand un endpoint est plus cher chez fal pour le même nombre d'unités, nous facturons le tarif du défaut et la marge réelle est inconnue, voire négative. L'inverse existe : si le défaut est le plus cher, le client paie trop et la réservation, trop haute, peut bloquer un workspace qui a peu de crédits. Quand fal compte plus d'unités sur un endpoint (par exemple source + sortie pour un montage), la facture le reflète déjà. L'écart de prix entre endpoints n'a été vérifié chez fal que pour H3 (voir R-A2).

#### Cause trouvée

1. `VideoService::buildRequestPayload` choisit l'endpoint mais ne l'enregistre ni dans les paramètres ni dans les meta. L'estimation (faite avant) et le webhook de facturation (fait après) ne peuvent pas le connaître.
2. `CostCalculator::tieredRate` ne choisit un palier qu'à partir des réglages de `TIERED`, dont l'endpoint ne fait pas partie. Aucun `rates[].type` du registre ne parle d'endpoint.
3. `app:sync:fal-pricing` interroge l'API de prix de fal, mais seulement pour les cartes `type === 'video'` (ligne 57), et pour chacune seulement `config.endpoint`, l'endpoint par défaut. Les cartes image, dont les « /edit », ne sont jamais interrogées, ni les endpoints de remplacement des cartes vidéo. Son contrôle de marge ne les voit jamais : personne n'est alerté.

#### Fichiers

- `src/Ai/Infrastructure/Services/CostCalculator.php` : `calculate()`, lignes 68-129, aucune mention d'endpoint ; `TIERED`, ligne 395
- `src/Ai/Infrastructure/Services/FalAi/VideoService.php` : estimation avant le choix de l'endpoint, ligne 73 ; meta enregistrées sans endpoint, lignes 129-133 ; endpoint par défaut, ligne 160 ; choix selon les images clés, lignes 283-289 ; selon les `media_inputs`, lignes 324-326
- `src/Ai/Infrastructure/Services/FalAi/VideoWebhookProcessor.php` : coût final, lignes 163-194
- `src/Ai/Infrastructure/Services/FalAi/ImageWebhookProcessor.php` : même calcul pour les images, lignes 195-203
- `src/Presentation/Commands/SyncFalPricingCommand.php` : seules les cartes vidéo sont retenues, ligne 57, et seul leur `config.endpoint` est interrogé, lignes 80 et 123-125 ; contrôle de marge, lignes 103-105
- `config/registry/base.json` : Veo 3.1, 4 endpoints et un seul tarif, lignes 10304-10307 ; Kling O1 image-to-video, lignes 12986 et 13006 ; Kling v4, lignes 11463, 11486, 11500 ; Seedance 2.5, lignes 3479-3507 ; Nano Banana 2.1, ligne 1486
- `config/registry/schema.json` : `type` des tarifs, chaîne libre
- `tests/Unit/Ai/CostCalculatorTest.php`

#### Ce qu'il faut faire

1. Retenir l'endpoint : dans `VideoService::generateVideo()` (ligne 51), après `[$endpoint, $body] = $this->buildRequestPayload(...)` (ligne 95), écrire `$entity->addMeta('falai_endpoint', $endpoint)`. Même chose dans le service image fal qui choisit `images.endpoint`.
2. Ajouter un réglage `endpoint` à `CostCalculator::TIERED`, dont la valeur est le dernier segment utile de l'adresse (`reference-to-video`, `image-to-video`, `first-last-frame-to-video`, `video-to-video/edit`, `edit`). `tieredRate()` sait déjà lire un type « réglage:valeurs », donc `type: "endpoint:reference-to-video"` ou `"endpoint:reference-to-video+resolution:1080p"` marche sans nouveau code de correspondance. Précaution : l'endpoint ne doit pas entrer dans les valeurs « sans nom », pour ne pas toucher les tarifs existants comme `4k`.
3. Estimer avec le bon endpoint : extraire de `buildRequestPayload` une fonction pure `resolveEndpoint($card, $params)`, sans téléversement, qui reprend les lignes 160, 222-227, 283-289 et 307-326. L'appeler pour `estimate($model, params: $params + $seconds + ['endpoint' => …])`, et la réutiliser dans `buildRequestPayload` pour que l'estimation et l'appel ne divergent pas.
4. Facturer avec le bon endpoint : dans `VideoWebhookProcessor` (lignes 175-179) et `ImageWebhookProcessor` (lignes 199-203), passer `params: (array) $entity->getRequestParams() + ['endpoint' => $entity->getMeta('falai_endpoint')]`. Sans meta (générations anciennes), garder le comportement actuel.
5. Voir les écarts : dans `SyncFalPricingCommand`, retenir aussi les cartes image (la boucle de la ligne 57 ne garde aujourd'hui que `type === 'video'`), puis interroger tous les endpoints de chaque carte (`config.endpoint`, `frames.endpoint`, `frames.endpoint_*`, `media_inputs[].endpoint`, `images.endpoint`), ranger le résultat par endpoint, et avertir quand un prix unitaire diffère de celui du défaut sans tarif `endpoint:` qui le couvre.
6. Lancer la commande corrigée, puis ajouter des tarifs `type: "endpoint:…"` seulement là où fal publie un prix unitaire différent. Les suppléments par fichier de référence de H3 ne sont pas un prix par endpoint : ils relèvent de R-A2.

#### À trancher

- Pour les cartes autres que H3, on ne sait pas lesquelles ont chez fal un prix unitaire différent selon l'endpoint. Lancer l'API `/v1/models/pricing` sur tous les endpoints avant de saisir des tarifs (la commande actuelle n'interroge aucune carte image : il faut l'étape 5, ou un appel à la main), en priorité Veo 3.1, Kling O1, Kling v4, Kling O3, Seedance 2.5, Gemini Omni Flash et les « /edit » d'image.
- Les vrais tarifs sont dans l'admin (option `credit_rate`) et la plupart des `rates` n'ont pas de `default` : l'écart réel de marge n'est pas visible dans le code.
- Les générations passées n'ont pas la meta `falai_endpoint` : leur coût réel ne pourra pas être recalculé.
- (ajouté le 10/11, venant de la PR 9 Kling de la recette du 02/11) Kling O3 4K et Kling 3 4K coûtent 0,42 $/s chez fal sur leurs deux adresses : il n'y a pas d'écart par adresse à couvrir ici (la vérification de marge est dans R-B7). Le jour où Portia acceptera des vidéos comme « éléments » sur Kling, leur prix pourrait dépendre de ce qui est joint : à vérifier alors chez fal.

#### C'est fini quand

- Un test `CostCalculatorTest` qui échoue aujourd'hui : une carte avec `{key: m, type: null}` = 10 et `{key: m-ref, type: "endpoint:reference-to-video"}` = 15, et `calculate(5, 'm', params: ['endpoint' => 'reference-to-video'])` vaut 75, et non 50.
- Un test montre qu'un tarif existant `type: "4k"` ne s'applique pas parce que l'endpoint porterait la valeur « 4k ». Le reste de `CostCalculatorTest` passe sans changement.
- Un test `VideoService` : avec Veo 3.1 et une image de référence, `estimate` reçoit `endpoint = reference-to-video` et l'entité porte `falai_endpoint = /fal-ai/veo3.1/reference-to-video`.
- Un test `VideoWebhookProcessor` : avec la meta reference-to-video et 5 unités, le débit vaut 5 × le tarif `endpoint:reference-to-video` ; sans la meta, le tarif de base, comme avant.
- `php bin/console app:sync:fal-pricing` affiche une ligne par endpoint pour Veo 3.1, Kling O1 et Kling v4, et signale tout endpoint au prix différent sans tarif déclaré.
- `composer analyse` passe.

*R-B2 · Moyenne · Retour main · B2 (PR 7 de la recette du 02/11) · 2 jours · Après la PR 7, sur sa branche ou après sa fusion*

### Vérifier tous les fichiers avant d'en envoyer un seul chez fal, et rendre les crédits image en cas d'échec

#### Constat

Dans les deux services fal, les crédits sont réservés d'abord. Ensuite chaque fichier joint (image clé, référence image, vidéo ou son, source de la Bibliothèque) est validé puis envoyé tout de suite au CDN de fal, un par un. Les refus tombent après ces envois.

- Sur la PR 7, le contrôle `assertMediaInputsFit` (12 fichiers au plus, pas de mélange images clés et références sur H3) s'exécute après tous les envois. Une requête H3 de 13 fichiers envoie ses 13 fichiers chez fal, puis elle est refusée. Le blocage du Studio de la PR 7 évite ce cas en usage normal, mais pas par l'API, et il n'a pas de test.
- Sur `main`, avec deux fichiers dont le second a un mauvais type ou une mauvaise extension, le premier est déjà parti.
- (ajouté le 10/11, venant de la PR 9 divers de la recette du 02/11) Même cas sur MiniMax Video-01 : le refus « This model takes a start image or a subject reference, not both. » (`VideoService::buildRequestPayload`, branche `feat/video-references-misc`) tombe dans la boucle des `media_inputs`, après l'envoi au CDN de fal de l'image de départ et de la photo du sujet (dans le test du commit 89007cee, start.png et woman.png passent par `uploadFileToCdn` avant l'exception). Aucun crédit n'est perdu, mais les photos de l'utilisateur sont déjà parties chez fal. À traiter avec les autres refus de ce ticket.
- Défaut voisin, sur `main` : dans `ImageGeneratorService::generateImage`, l'appel à `buildRequestPayload` n'est pas protégé. Si la préparation échoue (type refusé, image invalide, panne du CDN fal), les crédits réservés, déjà enregistrés par `em->flush()`, ne sont pas rendus. Le solde disponible baisse sans rien de généré et peut bloquer les générations suivantes. `VideoService`, lui, rend bien les crédits.

Conséquences : des photos, vidéos ou sons d'un utilisateur (visages, voix) partent chez un tiers pour rien et y restent (rien ne les supprime), ce qui complique une réponse RGPD ou une revue de sécurité. Les envois (jusqu'à 128 Mo par vidéo) consomment bande passante et temps PHP, avec la clé fal de la plateforme ou du workspace, à chaque nouvel essai.

#### Cause trouvée

Les fichiers sont validés et envoyés dans la même boucle. Aucune étape ne compte et ne vérifie tous les fichiers avant le premier envoi. Les règles de la carte (`media_inputs_limit`, `frames.excludes_media_inputs`) portent sur le nombre d'URL obtenues après l'envoi, pas sur ce qui a été soumis. Côté image, le `try/catch` qui rend les crédits n'entoure que `sendRequest`.

#### Fichiers

- `src/Ai/Infrastructure/Services/FalAi/VideoService.php` (`main`) : réservation puis `flush()`, lignes 75-82 ; préparation protégée par `unallocate`, lignes 94-105 ; images clés envoyées une à une, lignes 264-271 ; sources vidéo et son envoyées, lignes 291-304 (envois lignes 914 et 940) ; `uploadFiles`, contrôles de type (ligne 776) et d'extension (ligne 798) dans la boucle d'envoi (ligne 806)
- même fichier (06bfe12b) : boucle `media_inputs` puis `assertMediaInputsFit`, lignes 309-331 ; `assertMediaInputsFit`, lignes 396-410
- `src/Ai/Infrastructure/Services/FalAi/ImageGeneratorService.php` (`main`) : réservation puis `flush()`, lignes 89-97 ; `buildRequestPayload` sans `try/catch`, ligne 109 ; seul `sendRequest` est protégé, lignes 124-132 ; `uploadFiles` pour `images` et les `media_inputs`, lignes 242 et 403 ; refus de type possible après un premier envoi, lignes 473-476
- `src/Ai/Application/CommandHandlers/GenerateImageCommandHandler.php` : le `catch` autour de `generateImage` ne fait que `discard($files)`, lignes 93-102
- `src/Ai/Infrastructure/Services/FalAi/Client.php` : `uploadFileToCdn`, deux appels HTTP vers fal, lignes 271-314
- `config/registry/base.json` (06bfe12b) : `media_inputs_limit`, lignes 14910 et 15107 ; `excludes_media_inputs`, ligne 15159
- `tests/Unit/Ai/FalAiPayloadBuilderTest.php` (06bfe12b) : `testMiniMaxH3RefusesWhatItsReferenceEndpointCannotTake` n'utilise que des URL, jamais de fichier

#### Ce qu'il faut faire

1. Vidéo : ajouter `countSubmittedInputs(array $card, array $params): array{int,int}` dans `VideoService`, qui compte sans rien envoyer les images clés (`frame_urls` ou `frames`, plafonnées à `frames.limit`) et, pour chaque `media_inputs`, les fichiers `media_<key>`, les URL `<key>` et la source vidéo ou son ciblée (`source_*_target`, présence de `source_*_object_key` ou `source_*_url`), plafonnés à leur `limit`. Reprendre les règles de `resolveMediaInputUrls` (`array_unique`, `array_slice`) pour que le compte soit identique.
2. Dans `generateVideo`, appeler `assertMediaInputsFit($card['config'], ...$this->countSubmittedInputs($card, $params))` juste après le contrôle du prompt, avant `estimate` et `reserve`. L'appel actuel, après la boucle, reste en filet de sécurité.
3. Vidéo et image : séparer validation et envoi. Découper `uploadFiles` en `prepareFiles(...)` (type MIME, `ProviderImageUpload::fromUploadedFile`, `ProviderUploadReader::read`, `ProviderMediaInspector`, extension, sans appel réseau) et `uploadPrepared(...)` (la boucle d'envoi). Valider tous les fichiers de la requête avant le premier envoi, y compris la boucle `$params['frames']` (ligne 264).
4. Image : entourer `$this->buildRequestPayload(...)` (ligne 109) du même `try { … } catch (Throwable $th) { $workspace->unallocate($estimate); throw $th; }` que `VideoService`.
5. Tests dans `FalAiPayloadBuilderTest.php` avec un faux `Client` qui compte les appels à `uploadFileToCdn` (ou `expects(self::never())`) et de vrais `UploadedFileInterface` (`Laminas\Diactoros\UploadedFile`), au lieu de simples URL.
6. Noter dans la PR 7, ou dans ce ticket, que le blocage du Studio n'est qu'un confort : c'est le contrôle serveur, avant tout envoi, qui protège.

#### À trancher

- Corriger dans la PR 7 avant sa fusion, ou après, dans ce ticket ?
- En BYOK, `BillingService::reserve` n'alloue rien, mais `VideoService` (lignes 103 et 121) et `ImageGeneratorService` (ligne 131) appellent quand même `unallocate($estimate)` en cas d'échec. Ce retrait peut libérer la réservation d'une autre génération en cours du même workspace. À confirmer ; si c'est le cas, passer par une méthode de `BillingService` qui ne rend que ce qui a été réservé.
- fal facture-t-il le stockage de son CDN, et combien de temps garde-t-il les fichiers ? À vérifier dans la documentation et la facturation fal.

#### C'est fini quand

- Un test qui échoue sur 06bfe12b : `generateVideo` sur `minimax/h3-max` avec 9 images, 3 vidéos et 1 son en fichiers lève une `DomainException` dont le message contient « 12 », et `uploadFileToCdn` n'est jamais appelé.
- Un test : sur `minimax/h3`, une image clé et une image de référence en fichiers lèvent « can’t combine key frames with references », sans aucun envoi.
- Un test qui échoue sur `main` : un `media_input` de deux fichiers dont le second a un type interdit lève « This file type isn’t allowed. » sans aucun envoi (un envoi aujourd'hui).
- Un test qui échoue sur `main` : `ImageGeneratorService::generateImage` avec un fichier `images` en `application/pdf` ; après l'exception, `$workspace->getAllocatedCreditCount()->value` est revenu à sa valeur de départ.
- `testMiniMaxH3RoutesReferencesToReferenceToVideo`, `testMiniMaxH3RefusesWhatItsReferenceEndpointCannotTake` et `composer analyse` passent.
- À la main par l'API, sans le Studio : une requête H3 de 13 fichiers est refusée, aucun appel à `rest.fal.ai/storage/upload/initiate` n'apparaît dans les journaux, et le solde réservé n'a pas bougé.

*R-B3 · Moyenne · Retour main · B2 (PR 7 de la recette du 02/11) · 1,5 à 2 jours*

### Montrer à l'utilisateur le vrai motif d'un refus

#### Constat

Quand une génération est refusée pour une saisie que l'utilisateur pourrait corriger, il ne voit jamais le motif.

- **Vidéo** : toute la route `/api/ai/videos`, Studio compris, transforme ce refus en « The AI provider could not complete this request. » (code `ai_provider_error`), affiché tel quel en toast. Dans le Studio vidéo de la PR 7, les deux nouveaux refus (plus de 12 fichiers, images clés mêlées aux références) sont bloqués avant l'envoi, mais d'autres refus passent : vidéo ou son source impossible à préparer, type ou extension refusé, images clés non résolues. Par l'API (clé X-Api-Key), tous les refus sont masqués, y compris les deux nouveaux.
- **Image, synthèse vocale, compositions** : c'est pire. `ImagesApi`, `SpeechesApi` et `CompositionsApi` n'attrapent pas ces refus : l'utilisateur reçoit une erreur 500 « An unexpected error occurred! Please try again later! » (`unexpected_error`), journalisée comme un bug. Exemples : « The number of images requested exceeds the model’s limits. », « xAI accepts at most three reference images. », « This file type isn’t supported. », « A prompt is required. ».
- **Chat** : l'outil `GenerateVideo` remet au modèle de langage le texte brut de toute exception, y compris des messages techniques (« Provider response URLs are not accepted »). Et le classificateur d'échecs marque ces refus comme « réessayables » alors qu'un nouvel essai échouera pareil.

L'utilisateur réessaie à l'identique, échoue encore, puis contacte le support ou abandonne. Pas de perte d'argent : les crédits sont libérés et le refus a lieu avant l'appel à fal. Côté supervision, une saisie invalide pollue les journaux d'erreurs 500.

#### Cause trouvée

Une seule classe, `Ai\Domain\Exceptions\DomainException`, sert à deux familles : les refus de saisie (trop de fichiers, type, prompt vide) et les incidents techniques qu'il ne faut pas exposer (« xAI returned an invalid image », « Image generation failed. »). Ne sachant pas les distinguer, `VideoApi` et `FalAiKlingVoiceApi` emballent tout dans `AiProviderException`, au message fixe, et les autres contrôleurs ne prévoient rien. `GenerationFailureClassifier` n'a pas de catégorie pour cette classe. Enfin, `assertMediaInputsFit` formate son message avec `sprintf` : même transmis, il ne serait pas trouvé dans le catalogue de traductions. Une correction naïve, renvoyer `getMessage()` de toute `DomainException`, ferait apparaître des messages internes des fournisseurs.

#### Fichiers

- `src/Presentation/RequestHandlers/Api/Ai/VideoApi.php` : `catch (ApiException | DomainException $th) { throw new AiProviderException($th); }`, lignes 163-164
- `src/Presentation/Exceptions/AiProviderException.php` : message fixe, `ai_provider_error`, lignes 15-18
- `src/Presentation/Middlewares/ExceptionMiddleware.php` : branche `HttpException` (texte générique) et branche `\Throwable` (erreur 500 `unexpected_error`)
- `src/Presentation/RequestHandlers/Api/Ai/ImagesApi.php` : seuls `ApiException` et `ClientExceptionInterface` sont attrapés, lignes 146-151 ; même manque dans `SpeechesApi.php` (lignes 98-118) et `CompositionsApi.php` (lignes 67-81) ; `FalAiKlingVoiceApi.php` emballe comme `VideoApi`
- `src/Ai/Infrastructure/Services/FalAi/VideoService.php` : refus de saisie lignes 67, 776, 798 ; messages techniques lignes 236 et 849 ; « The source video couldn’t be prepared. », ligne 300 ; sur 06bfe12b, `assertMediaInputsFit`, lignes 396-410
- `src/Ai/Infrastructure/Services/FalAi/ImageGeneratorService.php` : refus de saisie lignes 69, 321 et 473
- `src/Ai/Infrastructure/Services/xAi/ImageService.php` : refus de saisie lignes 69 et 96 ; incidents techniques lignes 138, 153 et 190
- `src/Ai/Infrastructure/Services/OpenAi/ImageService.php` : refus ligne 69 ; incident technique ligne 154
- `src/Ai/Application/CommandHandlers/GenerateVideoCommandHandler.php` : « Frame URLs must be resolved from authorized library items. », ligne 216
- `src/Ai/Application/Services/GenerationFailureClassifier.php` : liste `CATEGORIES`, repli « Generation failed. Please try again. » réessayable
- `src/Ai/Infrastructure/Services/Tools/GenerateVideo.php` : texte brut remis au LLM, lignes 218-219
- `resources/assets/js/api.js` : toast du message reçu, lignes 166-172 ; `resources/assets/js/app/video.js` (06bfe12b) : blocage avant envoi, lignes 1119-1123
- `tests/Unit/Presentation/ExceptionMiddlewareTest.php`, `tests/Unit/Ai/GenerationFailureClassifierTest.php`, `tests/Unit/Ai/FalAiPayloadBuilderTest.php`

#### Ce qu'il faut faire

1. Créer `src/Ai/Domain/Exceptions/InvalidGenerationInputException.php`, `final class InvalidGenerationInputException extends DomainException` (l'héritage garde le comportement actuel partout où l'on attrape déjà `DomainException`). Constructeur `(string $message, array $placeholders = [], ?string $param = null)` : message modèle non formaté, valeurs à substituer (`[':count' => 12]`), nom du champ fautif.
2. Dans `assertMediaInputsFit` (PR 7), remplacer les deux `new DomainException(...)` par `new InvalidGenerationInputException('This model takes at most :count reference files in all.', [':count' => (int) $limit], 'media')` et `new InvalidGenerationInputException('This model can’t combine key frames with references: keep one or the other.', [], 'frames')`, sans `sprintf`.
3. Convertir les seuls refus de saisie : `VideoService.php` lignes 67, 776, 798 ; `ImageGeneratorService.php` lignes 69, 321, 473 ; `xAi/ImageService.php` lignes 69 et 96 ; `OpenAi/ImageService.php` ligne 69. Laisser en `DomainException` simple : `xAi/ImageService.php` 138, 153, 190 ; `OpenAi/ImageService.php` 154 ; `VideoService.php` 236 et 849 ; `GenerateVideoCommandHandler.php` 216.
4. Dans `VideoApi.php`, avant le `catch` de la ligne 163 : `catch (InvalidGenerationInputException $th) { throw new UnprocessableEntityException(strtr(__($th->getMessage()), $th->placeholders), param: $th->param, previous: $th, errorCode: 'invalid_generation_input'); }`. Vérifier la signature de `UnprocessableEntityException` (passer par `HttpException` si `errorCode` n'y est pas). Même catch dans `ImagesApi.php` (avant la ligne 148), `SpeechesApi.php`, `CompositionsApi.php` et `FalAiKlingVoiceApi.php`.
5. Filet dans `ExceptionMiddleware::process` : un `catch` de `InvalidGenerationInputException`, sur le modèle de `ContentRefusedException`, qui renvoie un 422 `invalid_generation_input` avec le message traduit et `param`. Un futur contrôleur qui oublie le catch ne renverra plus d'erreur 500.
6. Dans `GenerationFailureClassifier::CATEGORIES`, avant `provider_error` : `'code' => 'invalid_input'`, `'types' => [InvalidGenerationInputException::class]`, `'retryable' => false`, message « This request doesn’t fit the model’s limits. Change the attached files or the settings. ».
7. Chat : dans `Tools/GenerateVideo.php` (ligne 218), et l'équivalent image s'il existe, ne garder le texte brut que pour `InvalidGenerationInputException` et `CallException` ; pour le reste, un texte neutre (« The video provider rejected the request. ») et une entrée de journal.
8. Traductions : ajouter les nouveaux textes à la main dans le `.po`, puis `npm run assets:locales`.
9. Documenter le 422 `invalid_generation_input` sur `/ai/videos` et `/ai/images` dans `docs/openapi.json`, puis `php bin/sync-openapi-routes.php --check`.

#### À trancher

- Le tri entre refus de saisie et incident technique doit être validé par quelqu'un qui connaît les fournisseurs. Exemple : « The source video couldn’t be prepared. » (`VideoService.php:300`) peut venir d'un fichier corrompu comme d'un échec de téléversement.
- Le passage au LLM du texte brut de toute exception (étape 7) : dans ce ticket ou dans un ticket séparé ?
- Des clients de l'API publique s'appuient-ils sur `ai_provider_error` pour ces cas ? Pas vérifiable dans le code : prévoir une mention dans les notes de version.
- Les îlots éditeur (Tiptap, Visual Studio React) qui appellent ces routes passent probablement par `api.js` : non vérifié.

#### C'est fini quand

- Un test (par exemple `tests/Unit/Presentation/VideoApiErrorTest.php`, ou dans `ExceptionMiddlewareTest`) fait lever `InvalidGenerationInputException('This model takes at most :count reference files in all.', [':count' => 12], 'media')` et obtient un 422 avec `code = invalid_generation_input`, un message qui contient « 12 » et `param = media`. Aujourd'hui : `ai_provider_error`.
- Le même test sur `ImagesApi` avec « The number of images requested exceeds the model’s limits. » renvoie un 422 avec ce message. Aujourd'hui : erreur 500.
- Une `DomainException` simple (« xAI returned an invalid image. ») reste masquée : `VideoApi` renvoie toujours `ai_provider_error`, sans le texte d'origine.
- `GenerationFailureClassifierTest` classe `InvalidGenerationInputException` en `invalid_input` avec `retryable === false`.
- Dans `FalAiPayloadBuilderTest` (PR 7), les tests de la limite de 12 et du mélange vérifient le type `InvalidGenerationInputException`.
- À la main : un `curl` avec la clé API sur `fal-ai/minimax/h3` avec 13 fichiers renvoie un 422 traduit dans la langue du compte, sans débit. Dans le Studio image, demander trop d'images affiche le vrai motif, et le journal ne contient plus « Unhandled request exception » pour ce cas.
- `composer analyse` et `php bin/sync-openapi-routes.php --check` passent.

*R-B4 · Moyenne · Retour B2 (PR 7 de la recette du 02/11) et B3 (PR 9 Wan, ajouté le 10/11) · 2 à 2,5 jours · Après la PR 7, la PR 9 Wan et R-B2 (même endroit du code)*

### Vérifier la durée des clips de référence H3 et Wan 3.0 avant l'envoi

#### Constat

Avec la PR 7, H3 et H3 Max acceptent 3 vidéos et 3 sons de référence, mais personne ne vérifie leur durée. Chez fal, chaque clip doit durer de 2 à 15 s, et 15 s au plus en tout par type de média. Ni le Studio ni le serveur ne le contrôlent, et le registre n'a aucun champ pour le dire. Un clip de 20 s part jusqu'à fal, qui refuse la génération.

La plupart des vidéos de téléphone et des extraits musicaux dépassent 15 s, et deux clips de 10 s dépassent déjà le total : le cas sera fréquent. L'utilisateur attend l'envoi (jusqu'à 128 Mo par vidéo), puis voit soit une erreur à l'envoi, soit une vidéo en échec dans sa Bibliothèque avec le message technique de fal. Rien ne lui dit de couper son clip. Aucun crédit n'est perdu : la réservation est rendue dans les deux cas. Le coût est l'attente, l'envoi inutile chez fal et la confiance dans une fonction qui vient d'être annoncée.

(ajouté le 10/11, venant de la PR 9 Wan de la recette du 02/11) Même cas sur Wan 3.0 et Wan 3.0 Prime. La PR 9 Wan (branche `feat/wan-references`, commit 137b1b6f) leur ajoute jusqu'à 5 vidéos et 5 sons de référence, avec une limite de 15 s de vidéos de référence en tout. Comme pour H3, elle a recopié les limites de nombre de fichiers, pas celles de durée : ni le registre (pas de `min_seconds`, `max_seconds` ni `total_max_seconds`), ni `video.js`, ni `VideoService` ne font respecter ces 15 s. Le code à étendre est le même (`assertMediaInputsFit` et `referenceConflicts`, recopiés tels quels). Sans contrôle, fal refuse les clips trop longs et la réservation est rendue. La note de décisions du 02/11 annonçait un message « 15 s de vidéos de référence au maximum » dans la PR 9 Wan : il n'est pas dans le ticket B3 et se fait ici.

#### Cause trouvée

La PR 7 a recopié dans le registre les limites de nombre de fichiers, pas celles de durée. Côté serveur, l'outil qui lit la durée existe déjà : `MediaDuration` lit l'en-tête des MP4, MOV, WebM, WAV, FLAC, OGG et MP3, sans ffprobe. Il ne sert qu'à estimer le prix, jamais à valider. Côté Studio, `video.js` ne lit jamais la durée d'un fichier : l'ajout ne filtre que le nombre et le type MIME.

#### Fichiers

- `config/registry/base.json` (06bfe12b) : `reference_videos` et `reference_audios` sans borne de durée, lignes 14925-14960 (H3 Max) et 15122-15157 (H3)
- `config/registry/schema.json` : à compléter si les nouvelles clés sont refusées
- `src/Ai/Infrastructure/Services/FalAi/VideoService.php` (06bfe12b) : réservation avant la construction du corps, lignes 71-76 ; crédits rendus si l'envoi échoue, lignes 100-104 et 118-122 ; `assertMediaInputsFit` appelé après les envois, ligne 331, contrôle du seul nombre, lignes 396-410 ; envoi au CDN, ligne 833 ; `inputSeconds()`, lecture de la durée d'une source de la Bibliothèque, lignes 886-902
- `src/Ai/Infrastructure/Services/MediaDuration.php` (06bfe12b) : `ofInputs()`, ligne 21 ; `seconds()`, ligne 44
- `src/Ai/Infrastructure/Services/FalAi/VideoWebhookProcessor.php` (06bfe12b) : crédits rendus sur un échec signalé par fal, lignes 105-109
- `src/Ai/Application/CommandHandlers/GenerateVideoCommandHandler.php` (06bfe12b) : fichiers stockés puis supprimés en cas d'exception, lignes 106-117
- `resources/assets/js/app/video.js` (06bfe12b) : `referenceConflicts()`, lignes 1111-1128 ; ajout des références, lignes 760-782 ; `addMedia`, lignes 1442-1455
- `resources/assets/js/app/transcriber.js` : lecture de durée à imiter, ligne 35
- `tests/Unit/Ai/FalAiPayloadBuilderTest.php`

#### Ce qu'il faut faire

1. Registre, cartes `minimax/h3` et `minimax/h3-max` : ajouter à `reference_videos` et `reference_audios` `"min_seconds": 2`, `"max_seconds": 15`, `"total_max_seconds": 15`, après relecture du schéma API de fal. Vérifier que `schema.json` les accepte, sinon les déclarer comme nombres facultatifs. Régénérer le registre fusionné.
2. Serveur, dans `VideoService` : ajouter `assertMediaDurationsFit(array $config, array $params)`. Pour chaque `media_input` qui a des bornes, lire la durée de chaque fichier de `$params['media_<key>']` avec `MediaDuration::seconds()` sur une copie du flux (comme `ofInputs()`), et celle de la source de la Bibliothèque quand elle vise cette entrée (`source_video_object_key` ou `source_audio_object_key`, via `$this->cdn->readStream()`, comme `inputSeconds()`). Lever une erreur claire, par exemple « Each reference clip must last 2 to 15 s, 15 s in all. » (en `InvalidGenerationInputException` si R-B3 est livré). Une durée illisible (`null`) laisse passer le fichier.
3. Appeler cette vérification au tout début de `generateVideo()`, avant `inputSeconds()` et `billing->reserve()` (ligne 71), au même endroit que le contrôle avancé de R-B2.
4. Studio, dans `video.js` : à l'ajout d'un fichier audio ou vidéo (`addMedia` et zone des références), lire sa durée avec un élément `<audio>` ou `<video>` et `loadedmetadata`, comme `transcriber.js:35`, et la garder dans `this.mediaSeconds`. Dans `referenceConflicts()`, ajouter un blocage traduit avec `__()` quand un clip sort des bornes ou qu'un total dépasse `total_max_seconds`. Le bouton Générer et la liste des blocages lisent déjà `referenceConflicts()`.
5. Traductions à la main dans le `.po`, puis `npm run assets:locales` et `npm run build`.
6. Tests : dans `FalAiPayloadBuilderTest.php`, un WAV fabriqué en mémoire (un en-tête suffit, `MediaDuration::wav` lit `fmt` et `data`). Un test Vitest qui monte `videoView()` avec un `loadedmetadata` simulé.

#### À trancher

- Quand fal refuse-t-il : dès la mise en file (exception, `unallocate`) ou plus tard par le webhook d'échec (vidéo FAILED visible, `billing->release`) ? À confirmer par un vrai appel en recette.
- Les bornes exactes, et le total s'applique-t-il aussi aux sons sur H3 Max ? À relire sur le schéma API de fal.
- Durée illisible (format exotique, M4A sans en-tête `mvhd`) : laisser passer, comme proposé, ou refuser ?
- Les sources de la Bibliothèque passées en URL (`normalizeUrlList`) ne passent pas par `MediaDuration` : les télécharger pour les mesurer, ou laisser fal trancher ?
- (ajouté le 10/11, venant de la PR 9 Wan de la recette du 02/11) Bornes de Wan 3.0 et Wan 3.0 Prime : relire leurs pages fal (durée minimale et maximale par clip, total de 15 s, et si le total vaut aussi pour les sons), puis ajouter les mêmes clés à leurs `media_inputs` `reference_videos` et `reference_audios`.
- Couper le clip automatiquement côté serveur avec `AudioPreparation::clip` (ligne 114) : décision produit, hors de ce ticket. Vérifier d'abord ce dont cette fonction a besoin sur l'hébergement : le commentaire de `MediaDuration` (lignes 9-11) dit seulement que ffprobe y manque, il ne dit rien de ffmpeg.

#### C'est fini quand

- Un test qui échoue sur 06bfe12b : `generateVideo` sur `minimax/h3` avec `media_reference_audios` = un WAV de 16 s lève une erreur qui parle de durée, et ni `billing->reserve()` ni `uploadFileToCdn()` ne sont appelés.
- Deux sons de 10 s (20 s en tout) sont refusés, un son de 1 s aussi, et un son de 10 s passe et part vers `/minimax/h3/reference-to-video`.
- Un fichier à la durée illisible n'est pas bloqué.
- Un test Vitest qui monte `videoView()` avec un clip de 20 s obtient un `referenceConflicts()` non vide et `canSubmit()` faux (`video.js:1045`, qui lit `referenceConflicts()` ligne 1056).
- À la main (`npm run dev`) : sur Hailuo H3, une vidéo de téléphone de 30 s affiche le message de durée sous Générer et le bouton reste désactivé ; coupée à 10 s, la génération aboutit chez fal.
- Par l'API (`POST /ai/videos`), le clip de 30 s reçoit une erreur 4xx avec le message de durée, et le solde ne bouge pas.
- (ajouté le 10/11) Les mêmes tests passent sur `alibaba/wan-3.0` et `alibaba/wan-3.0-prime` : plus de 15 s de vidéos de référence en tout sont refusées avant l'envoi, dans le Studio et par l'API.
- `composer analyse` et `npm run test:unit` passent.

*R-B5 · Moyenne · Retour poste · 2 à 3 jours*

### Lancer les contrôles PHP en local, et ne pas déployer une CI rouge

#### Constat

AGENTS.md demande `composer analyse` avant chaque push PHP, et présente `npm run qa:static-debt` comme la porte de dette de la CI, qui ne doit pas régresser. Rien ne permet de lancer l'un ou l'autre vite en local, surtout sous Windows. La porte de dette statique enchaîne PHPStan, PHPCS puis PHPMD sur tout `src/` (3 676 fichiers PHP, dont 1 008 dans `src/Presentation`, que PHPMD analyse et PHPStan exclut), avec 15 minutes maximum par outil. On ne peut lancer ni un seul outil ni les seuls fichiers modifiés. PHPStan tourne sur un seul processus, PHPMD sans cache, et le cache PDepend est supprimé à chaque passage. Le conteneur Docker, seule autre voie documentée, installe les dépendances avec `--no-dev` : ni phpstan, ni phpmd, ni phpcs, ni phpunit. Les problèmes de poste rencontrés (PHP 8.5 par défaut sans mbstring, `composer install` bloqué faute de zip) viennent de l'environnement, mais aucun document ne fixe la version de PHP ni les extensions locales, alors que la CI les fixe.

Conséquence : on pousse sans avoir lancé les contrôles et on découvre les régressions en CI, avec 35 minutes par aller-retour. Pire : `deploy-vps.yml` déploie à chaque push sur `main` sans attendre la CI. Une PR fusionnée avec une CI rouge ou encore en cours part en production, par exemple avec une erreur PHPStan qui devient une erreur 500. Seule la protection de branche GitHub peut l'empêcher, et ce réglage n'est pas visible dans le dépôt. Les comptes rendus des PR 1 à 7 de la recette du 02/11 doivent indiquer que `composer analyse` et `qa:static-debt` n'ont pas été lancés en local.

#### Cause trouvée

Les outils sont réglés pour donner le même résultat d'une machine à l'autre, au prix de la vitesse. Cela convient à la CI Linux, qui a 35 minutes, mais rien n'est prévu pour le poste du développeur : pas de mode « un outil » ou « fichiers modifiés », pas de recette Docker avec les dépendances de développement, pas de liste des prérequis PHP.

#### Fichiers

- `scripts/static-debt-gate.mjs` : délai de 15 minutes par outil, ligne 12 (arrêt ligne 425, message ligne 484) ; commande phpstan, ligne 18 ; commande phpmd sans cache, ligne 32 ; choix de `PHP_BINARY` déjà géré, ligne 395 ; boucle séquentielle et dossier PDepend supprimé, lignes 445-480 ; `parseArguments`, ligne 759
- `phpstan.neon.dist` : `maximumNumberOfProcesses: 1` (« avoid orphaned workers on Windows »), `src/Presentation` exclu
- `phpmd.xml`, `phpcs.xml.dist` : règles et périmètre
- `composer.json` : scripts `phpstan`, `phpmd`, `analyse` ; prérequis `php ^8.2` et extensions, lignes 13-18, sans mbstring ni zip
- `Dockerfile` : `composer install --no-dev`, ligne 78 ; `Makefile` : aucune cible qa
- `.github/workflows/ci.yml` : job `php-quality`, 35 minutes, lignes 26-29 ; PHP 8.2 et extensions, lignes 48-50 ; porte de dette, ligne 110
- `.github/workflows/deploy-vps.yml` : déclenché par tout push sur `main`, lignes 3-5
- `docs/developer/DEVELOPMENT-GUIDE.md` (lignes 198-236) et `docs/developer/INSTALLATION.md` (§10) : commandes sans durée ni prérequis Windows

#### Ce qu'il faut faire

1. Cible `make qa` : un conteneur jetable `php:8.2.34-cli-bookworm` (la même image que `scripts/first-start.sh`), avec les extensions de la CI installées par `install-php-extensions`, qui fait `composer install` avec les dépendances de développement dans un volume nommé pour `vendor/`, puis `node scripts/static-debt-gate.mjs --check` et `composer unit-test`. Copier ou synchroniser le code dans le conteneur plutôt que le monter depuis C: (lenteur décrite dans `docker-compose.dev.yml`). Ne pas toucher au `--no-dev` du Dockerfile de production.
2. Dans `static-debt-gate.mjs`, une option `--tool=phpstan|phpcs|phpmd` dans `parseArguments`, filtrée dans `runAnalyzers`, qui ne compare que la partie de la référence de cet outil.
3. Cache PHPMD : ajouter `--cache --cache-file var/cache/static-debt/phpmd.cache` à la commande phpmd, et garder un dossier PDepend stable `var/cache/static-debt/pdepend`. Vérifier que les empreintes sont identiques avec et sans cache.
4. Lire `STATIC_DEBT_TIMEOUT_MINUTES` (15 par défaut) ; prévoir un `phpstan.neon` local ignoré par git qui inclut `phpstan.neon.dist` et rend le parallélisme par défaut sous Linux ou WSL. La CI garde 1.
5. Documenter dans `DEVELOPMENT-GUIDE.md` (section QA) et `AGENTS.md` (Commands) : PHP 8.2 et la liste exacte des extensions de `ci.yml:50`, `composer check-platform-reqs` en premier, `PHP_BINARY` pour choisir PHP 8.2 quand le PATH donne 8.5, la durée attendue de chaque outil, et le chemin conseillé sous Windows (WSL2 ou `make qa`).
6. Garde-fou : faire dépendre `deploy-vps.yml` de la réussite de `ci.yml` (`workflow_run` avec `conclusion == 'success'`), ou confirmer et documenter que la protection de `main` exige le job « PHP 8.2 tests and installation gate ».

#### À trancher

- La protection de branche de `main` exige-t-elle le job `php-quality` ? C'est elle qui décide si un déploiement avec une CI rouge peut arriver.
- En combien de temps la CI passe-t-elle aujourd'hui ? Relever la durée des derniers passages GitHub Actions ; les 15 minutes locales de PHPMD n'ont pas été remesurées.
- Garder PHPMD sur `src/Presentation` alors que PHPStan l'exclut ? Le retirer réduirait d'environ 27 % les fichiers analysés, mais il faudrait régénérer la référence de dette.

#### C'est fini quand

- Sur un poste Windows avec seulement Docker Desktop, `make qa` se termine et donne le même verdict `--check` que la CI sur le même commit ; la durée est notée dans la PR.
- `node scripts/static-debt-gate.mjs --check --tool=phpmd` ne lance que PHPMD ; un test Vitest de `parseArguments` et `runAnalyzers` avec des outils simulés échoue aujourd'hui et passe après.
- Un deuxième passage PHPMD avec cache est nettement plus court (temps notés dans la PR) et donne les mêmes empreintes que `scripts/static-analysis-baseline.json`.
- `STATIC_DEBT_TIMEOUT_MINUTES=1` fait échouer la porte avec le message de délai ; sans la variable, le délai reste 15 minutes.
- `DEVELOPMENT-GUIDE.md` et `AGENTS.md` listent la version de PHP, les extensions, `PHP_BINARY` et `make qa`, et un nouveau venu les suit sous Windows sans l'erreur mbstring ou zip.
- Un push sur `main` avec une CI rouge ne déclenche pas `deploy-vps.yml` (vérifié sur une branche de test), ou la règle de protection est vérifiée et notée dans `docs/GIT_WORKFLOW.md`.

*R-B6 · Moyenne · Retour main · 1,5 à 2 jours*

### Valider le registre des modèles contre son schéma

#### Constat

`config/registry/base.json` annonce suivre `config/registry/schema.json` (`"$schema": "./schema.json"`), mais rien ne le vérifie jamais : ni au chargement, ni dans un test, ni en CI. Validé avec la bibliothèque `justinrainbow/json-schema` déjà présente dans `vendor/`, le fichier de `main` est invalide, avec 40 erreurs, les mêmes sur la PR 7 : 12 `is_enabled` et 12 `estimation` non déclarés (outils fal : lipsync, rembg, object-removal, product-shot, tryon, pixverse…), 7 `fal_units_per_second` (kling/v4, alibaba/wan-3.0, flux-3-max…), 3 `use_for` (Kling O1 standard image-to-video, H3 Max, Luma Ray 3.2 image-to-video), 3 `attributes.pro` (Recraft), 2 modalités de sortie hors liste (Recraft vector) et `capabilities.reasoning=true` au lieu d'un objet sur `openrouter/deepseek/deepseek-v4-pro`. Toutes ces clés sont réellement lues par le code : c'est le schéma qui est en retard, pas les données qui sont fausses.

Surtout, le bloc `models[].config` est déclaré comme un objet libre : les clés qui pilotent le Studio et l'appel fal (`images`, `frames`, `media_inputs`, `product`, et avec la PR 7 `media_inputs_limit` et `frames.excludes_media_inputs`) ne sont jamais vérifiées. Rien ne casse aujourd'hui, mais une faute de frappe passe sans bruit. Exemple sur la PR 7 : écrire `media_input_limit`, ou placer `excludes_media_inputs` hors de `frames`, fait sauter à la fois dans le Studio et sur le serveur le plafond de 12 fichiers et l'interdiction du mélange sur H3. L'appel part alors chez fal, qui le refuse après coup. Une erreur dans les tarifs (`rates`, `multiplier`, `fal_units_per_second`) peut aussi fausser le coût sans alerte. La PR 5 (C2) va ajouter `product.version` et `product.released` avec le même trou.

#### Cause trouvée

Le schéma a été écrit une fois et n'a pas suivi les nouvelles clés, puisque rien ne vérifie l'accord entre les deux fichiers. `qa-falai-product.js` et `audit-falai-models.js` font des contrôles métier sur `base.json`, mais ne lisent pas le schéma et ne tournent pas en CI (voir R-C3).

#### Fichiers

- `config/registry/schema.json` : `config` en objet libre, lignes 260-263 ; `additionalProperties: false` au niveau du modèle sans `use_for`, `is_enabled`, `estimation` ni `fal_units_per_second`, lignes 265-270
- `config/registry/base.json` : `$schema`, ligne 2 ; `use_for`, lignes 13051, 14893 et 15303 ; sur 06bfe12b, `media_inputs_limit` lignes 14910 et 15107, `excludes_media_inputs` ligne 15159
- `src/Shared/Infrastructure/Services/ModelRegistry.php` : `load()` fait un simple `json_decode`, lignes 617-622 ; `normalizeReasoningProfiles()` montre la forme attendue de `reasoning`
- `src/Ai/Infrastructure/Services/FalAi/VideoService.php` (06bfe12b) : lecture avec `?? null`, ligne 398, et `?? false`, ligne 405
- `resources/assets/js/app/video.js` (06bfe12b) : même lecture côté Studio, lignes 1119-1123
- `.github/workflows/ci.yml` : aucune validation du registre ; `php vendor/bin/phpunit`, ligne 125
- `composer.json`, `composer.lock` (ligne 729 : `justinrainbow/json-schema` n'arrive que par `composer/composer`)

#### Ce qu'il faut faire

1. Mettre `schema.json` à jour : au niveau du modèle, `use_for` (texte), `is_enabled` (booléen), `estimation` (objet), `fal_units_per_second` (nombre) ; `pro` (booléen) dans `attributes` ; la modalité de sortie des Recraft vector dans l'enum `modalities.output`, après avoir vérifié sa valeur exacte dans `base.json`. Pour `capabilities.reasoning`, accepter aussi un booléen, ou corriger `deepseek-v4-pro`.
2. Décrire `config` : `images`, `frames` (dont `excludes_media_inputs` en booléen), `media_inputs`, `media_inputs_limit` (entier ≥ 1), `product`. Commencer avec `additionalProperties: true` sur `config` pour ne rien casser, puis passer à `false` une fois toutes les clés recensées (`git grep "\$config\['"` sur `src/Ai/Infrastructure/Services/FalAi/`, et `config.` dans `video.js` et `imagine.js`).
3. Test `tests/Unit/Ai/RegistrySchemaTest.php` : valider `base.json` et `import.json` contre le schéma avec `JsonSchema\Validator`, et afficher la liste des erreurs en cas d'échec. Déclarer `justinrainbow/json-schema` en `require-dev`.
4. Le test tourne en CI sans étape en plus, puisque la CI lance déjà PHPUnit.
5. Ajouter une ligne dans `docs/developer/MODULES.md` (section Ai) : toute nouvelle clé de carte se déclare dans le schéma. Prévenir les auteurs des PR 5 et 7 de déclarer leurs clés ici ou de se rebaser sur ce ticket.

#### À trancher

- `config` strict tout de suite, ou d'abord seulement les clés connues ?
- Valider aussi au chargement le registre enregistré par l'admin (`var/registry/registry.json`, chiffré), ou seulement les fichiers versionnés ?
- Qui déclare `product.version` et `product.released` : ce ticket ou la PR 5 ?
- `capabilities.reasoning` et la modalité Recraft : élargir le schéma ou corriger la donnée ?
- (ajouté le 10/11, venant de la PR 6 de la recette du 02/11) Notre contrôle du catalogue accepte une mention de format trop vague (« toutes les images ») au lieu d'une liste précise de types de fichiers. Faut-il que le schéma exige une liste précise de types dans `images`, `frames` et `media_inputs` ? Aujourd'hui, `base.json` ne contient aucun `image/*` littéral. Le contrôle en cause est le test de la PR 6, `tests/js/references-table.test.js` (« prints a kind for every declared mime ») : il ne lit que ce qui précède « / » dans chaque type, donc `image/*` passerait. Le schéma est l'endroit naturel pour exiger une liste précise ; le test de la PR 6 peut ensuite s'y appuyer.

#### C'est fini quand

- `RegistrySchemaTest` échoue sur `origin/main` avec les 40 erreurs, et passe après le correctif.
- Renommer `media_inputs_limit` en `media_input_limit` (une fois la PR 7 fusionnée), ou écrire `"media_inputs_limit": "douze"`, fait échouer le test en nommant la clé ; remettre ensuite la valeur d'origine.
- Une clé inventée au niveau d'un modèle (`"foo": 1`) fait échouer le test.
- Le job PHP de la CI exécute `RegistrySchemaTest` (visible dans `var/reports/phpunit.xml`).
- `composer.json` déclare `justinrainbow/json-schema` en `require-dev` et `composer validate --strict` passe.

*R-B7 · Moyenne · Retour main · B3 (Retour : PR 9 divers et PR 9 Kling de la recette du 02/11) · 1 à 1,5 jour*

### Tarifs en crédits face au prix fal : MiniMax Video-01 et Kling 4K

#### Constat

Deux cas où l'on ne sait pas si nos crédits couvrent ce que fal nous facture. Les deux existent déjà en ligne, avec ou sans références.

- **MiniMax Video-01** (`fal-ai/minimax/video-01`) : fal facture 0,50 $ par vidéo, avec ou sans sujet de référence (page fal du 10/11 : « Your request will cost $0.5 per video »). La durée n'est pas réglable et fal ne l'indique pas ; les « environ 6 s » souvent cités viennent d'une analyse, pas d'une source officielle. Portia facture ce modèle à la seconde, avec le tarif réglé dans l'admin : selon ce tarif, l'utilisateur paie plus ou moins que les 0,50 $ que la vidéo nous coûte. Il est possible que Portia facture déjà le vrai montant renvoyé par fal : c'est à vérifier.
- **Kling O3 4K et Kling 3 4K** (`fal-ai/kling-video/o3/4k`, `fal-ai/kling-video/v3/4k`) : fal facture 0,42 $/s, sur leurs deux adresses (pages fal du 10/11). Personne n'a vérifié que notre tarif en crédits couvre ce prix. S'il est plus bas, chaque génération 4K nous fait perdre de l'argent.

#### Cause trouvée

Les tarifs en crédits se règlent dans l'admin (option `credit_rate`) et la plupart des `rates` du registre n'ont pas de valeur par défaut : la marge réelle n'est pas visible dans le code. Le débit final vaut les unités renvoyées par fal (`billable_units`) × le tarif. Pour Video-01, l'unité du tarif est la seconde, alors que fal facture la vidéo. Le contrôle de marge de `app:sync:fal-pricing` n'interroge que l'adresse par défaut des cartes vidéo (voir R-B1).

#### Fichiers

- `config/registry/base.json` : `rates` des cartes `fal-ai/minimax/video-01`, `fal-ai/kling-video/o3/4k` et `fal-ai/kling-video/v3/4k`
- `src/Ai/Infrastructure/Services/CostCalculator.php` : `calculate()` et `estimate()`
- `src/Ai/Infrastructure/Services/FalAi/VideoWebhookProcessor.php` : débit final
- `src/Presentation/Commands/SyncFalPricingCommand.php` : contrôle de marge
- `tests/Unit/Ai/CostCalculatorTest.php`

#### Ce qu'il faut faire

1. Relever, pour une vidéo Video-01 récente, les crédits débités et les `billable_units` renvoyés par fal. Si le débit correspond déjà à 0,50 $ plus la marge, noter le résultat dans un commentaire daté et s'arrêter là pour Video-01.
2. Sinon, appliquer l'option choisie (voir « À trancher ») : A, un prix fixe par vidéo (0,50 $ plus la marge habituelle, converti en crédits), en vérifiant d'abord si `CostCalculator` sait déjà facturer « par vidéo » ; B, régler le tarif à la seconde dans l'admin pour que la durée réelle couvre 0,50 $ plus la marge ; C, ne rien changer.
3. Kling 4K : lancer `php bin/console app:sync:fal-pricing` sur ces deux cartes, ou lire leur tarif dans l'admin, et comparer avec 0,42 $/s plus la marge. Corriger le tarif dans l'admin si besoin.
4. Tests dans `CostCalculatorTest.php` pour le cas choisi sur Video-01.

#### C'est fini quand

- Pour Video-01, le prix d'une vidéo en crédits est noté dans le ticket, et il couvre 0,50 $ plus la marge (ou le choix C est écrit).
- Pour Kling O3 4K et Kling 3 4K, le tarif à la seconde en crédits couvre 0,42 $ plus la marge, chiffres notés dans le ticket.
- `composer analyse` passe.

#### À trancher

- Video-01 : A (prix fixe par vidéo, recommandé, puisque c'est ainsi que fal facture), B (tarif à la seconde ajusté, faux si la durée change) ou C (rien) ?
- Quelle marge viser sur les modèles 4K ?

*R-B8 · Moyenne · Retour B3 (Retour : PR 9 Wan de la recette du 02/11) · 0,5 jour, plus un test d'environ 2 $ · Après la PR 9 Wan et sa vraie génération de recette*

### Wan 3.0 : compter les secondes des vidéos de référence dans les crédits mis de côté, si fal les facture

#### Constat

La PR 9 Wan permet d'ajouter des vidéos de référence à Wan 3.0 et Wan 3.0 Prime (jusqu'à 5). Portia fait payer une vidéo Wan 3.0 en deux temps : au lancement, elle met de côté des crédits calculés avec la seule durée de la vidéo demandée ; à la fin, elle débite ce que fal a vraiment facturé, converti en crédits.

Le prix de la vidéo produite est confirmé sur la page fal du 10/11 : 0,05 $ par seconde en 480p, 0,10 $ en 720p, 0,20 $ en 1080p. La page de prix ne dit pas si les vidéos de référence sont payées en plus ; seule la documentation technique de fal parle de ces secondes. Si fal les facture, la somme mise de côté est bien trop faible. Exemple hypothétique, au même tarif que la vidéo produite : une vidéo de 5 s en 720p, 0,50 $ mis de côté ; avec 15 s de vidéos de référence, le débit final vaut 2,00 $, soit 4 fois la somme mise de côté. Un utilisateur qui n'avait que 0,50 $ se retrouve à −1,50 $. Si fal ne les facture pas, il n'y a pas de problème.

#### Cause trouvée

Le registre n'a aucun tarif par seconde de référence pour Wan 3.0, et l'estimation ne compte que la durée de sortie. Le débit final, lui, suit la facture de fal. Le ticket B3 ne parle pas de prix : la PR 9 Wan ne change rien à la facturation, mais rend le cas possible.

#### Fichiers

- `config/registry/base.json` : cartes `alibaba/wan-3.0` et `alibaba/wan-3.0-prime`, `rates` et `media_inputs` de référence
- `src/Ai/Infrastructure/Services/FalAi/VideoService.php` : estimation et réservation au début de `generateVideo()` ; `inputSeconds()`
- `src/Ai/Infrastructure/Services/MediaDuration.php` : lit déjà la durée d'un fichier pour estimer le prix
- `src/Ai/Infrastructure/Services/CostCalculator.php` : `estimate()`
- `src/Ai/Infrastructure/Services/FalAi/VideoWebhookProcessor.php` : débit final

#### Ce qu'il faut faire

1. Lire sur la facture fal le coût de la vraie génération de recette demandée par le ticket B3 (une vidéo Wan 3.0 avec 15 s de vidéos de référence, environ 2 $).
2. Si les secondes de référence sont facturées : les ajouter à l'estimation (durée lue avec `MediaDuration`, comme `inputSeconds()`), avec le tarif de la résolution choisie.
3. Si elles ne le sont pas : noter le résultat dans un commentaire daté près du tarif, et fermer le ticket.
4. Tests dans `CostCalculatorTest.php` ou `FalAiPayloadBuilderTest.php` : 5 s en 720p avec 15 s de références mettent de côté le prix de 20 s.

#### C'est fini quand

- La facture fal du test est notée dans le ticket, avec la conclusion (facturé ou non).
- Si c'est facturé : la somme mise de côté couvre le débit final pour une vidéo avec références, et un test le vérifie.
- `composer analyse` passe.

#### À trancher

- Tester avant la mise en ligne de la PR 9 Wan (recommandé), ou mettre en ligne tout de suite et corriger juste après, avec le risque de soldes négatifs pendant quelques jours ?

*R-B9 · Moyenne · Retour main · B3 (Retour : PR 9 Grok de la recette du 02/11) · 1 jour · Après la PR 9 Grok et le choix du supplément image*

### Grok Video : mettre de côté le prix des images, et estimer sur ce qui est vraiment envoyé

#### Constat

Portia facture une vidéo Grok à la seconde, plus un « tarif image » réglé dans l'admin pour chaque image jointe. Deux écarts existent entre la somme mise de côté au lancement et le débit final :

- La somme mise de côté ne compte pas les images, alors que le débit final les compte. Avec une image au plus, l'écart restait petit. Avec la PR 9 Grok, qui accepte jusqu'à 14 images sur Grok Video 1.5 et 7 sur Grok Video, il peut aller jusqu'à 14 fois le tarif image : un solde peut passer sous zéro.
- L'estimation lit les réglages demandés par l'utilisateur (par exemple 1080p et 15 s), alors que la requête envoyée à xAI est bornée (durée de 1 à 15 s, et en mode référence 720p, et 10 s au plus sur Grok Video). La somme mise de côté est alors trop haute, ce qui peut bloquer un espace de travail qui a peu de crédits. Le débit final est déjà juste.

xAI ne facture que les secondes : 0,02 $/s pour Grok Video 1.5 Lite, 0,05 $/s pour Grok Video, 0,08 $/s pour Grok Video 1.5, sans supplément pour les images (page de prix xAI du 10/11).

#### Cause trouvée

`CostCalculator::estimate()` n'ajoute jamais le tarif image, alors que `settleCost` le multiplie par `input_image_count` au débit final. L'estimation reçoit les paramètres bruts de l'utilisateur et non le corps envoyé. La branche `feat/grok-video-references` contient déjà une correction du second point (estimation sur la durée et la résolution du corps envoyé), que le ticket B3 ne demande pas : elle est à retirer de cette branche et à refaire ici.

#### Fichiers

- `src/Ai/Infrastructure/Services/xAi/VideoService.php` : appel de l'estimation ; `input_image_count`
- `src/Ai/Infrastructure/Services/xAi/VideoUploadProcessor.php` : `settleCost()`, lignes 85-95
- `src/Ai/Infrastructure/Services/CostCalculator.php` : `estimate()`
- `tests/Unit/Ai/XAiVideoReferencesTest.php` (PR 9 Grok)

#### Ce qu'il faut faire

1. Selon le choix fait dans la recette du 02/11 sur le supplément image (A par image, B à zéro, C forfait) : ajouter à l'estimation le supplément correspondant. Avec B, rien à ajouter.
2. Estimer sur la durée et la résolution réellement envoyées à xAI.
3. Tests : avec 10 images, la somme mise de côté est au moins égale au débit final ; avec 1080p et 15 s demandés en mode référence sur Grok Video, l'estimation porte sur 720p et 10 s.

#### C'est fini quand

- Pour une vidéo Grok avec références, la somme mise de côté couvre le débit final, et un test le vérifie.
- L'estimation et le débit final portent sur les mêmes durée et résolution.
- `composer analyse` passe.

#### À trancher

- Rien de plus que le choix du supplément image, fait dans la recette du 02/11. Si le supplément passe à 0, seule l'étape 2 reste.

*R-B10 · Moyenne · Retour A2 (Retour : PR 3 de la recette du 02/11) · 1 à 1,5 jour · Après la PR 3*

### Copies des vidéos et sons de référence : durée de conservation, place prise et confidentialité

#### Constat

Pour que « Remixer » remette tous les fichiers, la PR 3 garde désormais une copie des vidéos (jusqu'à 128 Mo chacune) et des sons (jusqu'à 50 Mo chacun) envoyés comme références, en plus des images. Exemple : 3 vidéos de 100 Mo avec Seedance, c'est 300 Mo de plus à nos frais ; si un modèle accepte vraiment 10 vidéos (à confirmer), une génération peut peser environ 1,3 Go.

- Les copies sont effacées quand l'utilisateur supprime la génération, et jamais avant.
- Aucun espace de travail n'a de plafond de stockage, ni pour ces fichiers ni pour le reste.
- Ce sont des visages et des voix, gardés sans date de fin : il faudra sans doute le mentionner dans la politique de confidentialité (RGPD).
- Portia ne partage aucun lien vers ces copies, mais personne n'a vérifié qu'une personne qui devinerait l'adresse d'un fichier ne pourrait pas l'ouvrir.

Le ticket A2 ne demande que de remettre les fichiers : ces points de conservation, de place et de confidentialité n'en font pas partie.

#### Cause trouvée

`InputMediaStore::storeAll()` garde les fichiers (nouvelle `storeMedia()` de la PR 3) sans date d'expiration. Rien ne mesure la place prise par espace de travail.

#### Fichiers

- `src/Ai/Infrastructure/Services/InputMediaStore.php` : `storeAll()`, `storeMedia()` (PR 3)
- `cron.php` : point d'entrée des tâches régulières, pour une tâche d'expiration
- R-A1, « À trancher » : le stockage de production est-il public ou privé ? La réponse vaut aussi pour ces copies.

#### Ce qu'il faut faire

1. Vérifier, avant la mise en ligne de la PR 3 si possible, qu'une adresse devinée n'ouvre pas une copie (voir la question de R-A1 sur le stockage public ou privé).
2. Ajouter une durée de conservation (30 jours par défaut) : une tâche régulière, qui supporte d'être lancée deux fois ou d'être manquée, efface les copies plus anciennes. Après ce délai, « Remixer » remet les réglages et affiche que les références n'ont pas été conservées.
3. Mesurer chaque semaine, pendant un mois, la place prise par ces copies, et la donner au produit.
4. Faire mettre à jour la politique de confidentialité.

#### C'est fini quand

- Un test montre qu'une copie plus vieille que la durée choisie est effacée, et qu'une plus récente est gardée.
- Le Remix d'une génération dont les copies ont expiré affiche le message « non conservées » et remet les réglages.
- La vérification d'accès est notée dans le ticket, avec son résultat.
- La place prise est relevée chaque semaine pendant un mois.

#### À trancher

- Quelle durée de conservation (30 jours par défaut) ?
- Faut-il un plafond de stockage par espace de travail ?
- Mettre en ligne la PR 3 avant ou après ce ticket ?
- Qui met à jour la politique de confidentialité ?

#### Lot C · Priorité basse

## Finitions des Studios, du catalogue et outillage

*R-C1 · Basse · Retour A1 · B2 (PR 2 et PR 7 de la recette du 02/11) · 1 à 1,5 jour · Après la PR 7*

### Convertir « @image1 » en « Image 1 » pour MiniMax H3

#### Constat

Le Studio n'insère ni ne suggère « @image1 » pour H3 : les cartes H3 n'ont pas de `frames.reference_tag`, donc aucune balise n'est colorée et l'aide reste « Type a prompt here... ». Mais si le prompt contient « @image1 », « @video1 » ou « @audio1 », il part chez fal sans changement, alors que l'endpoint MiniMax reference-to-video attend « Image 1 », « Video 1 », « Audio 1 » (source : fal.ai, vérifié le 09/11 par l'agent PR7). Un tel prompt arrive de trois façons :

1. L'utilisateur passe de Seedance ou Kling à H3 en gardant son prompt : la PR 2 (A1) conserve désormais les références au changement de modèle.
2. L'agent de mission, à qui la consigne de son outil vidéo apprend la forme « @Image1… » pour tous les modèles.
3. L'utilisateur qui a pris l'habitude de cette forme et la tape à la main.

fal accepte l'appel, mais le modèle risque de mélanger les rôles ou d'ignorer une référence : pas d'erreur, une vidéo ratée et facturée au prix fort (multiplicateur 10 sur H3 Max), à refaire. Cet effet sur la qualité est déduit de la forme attendue par MiniMax ; il n'a pas été mesuré.

#### Cause trouvée

La conversion des balises dépend seulement de `reference_mode`, `reference_tag` et `elements_also` sur la carte, et ne sait produire que des balises précédées de « @ » : « @Image1 » (Seedance, Kling), « @Video1 » et « @Audio1 » (`preg_replace_callback`, lignes 459-463), ou « @Element1 ». Elle ne produit jamais la forme espacée « Image 1 ». La PR 7 n'a ajouté aux cartes H3 que des `media_inputs`, sans réglage qui dise la forme de balise du modèle. Le test de la PR 7 n'essaie que la forme « Image 1 » écrite à la main.

#### Fichiers

- `src/Ai/Infrastructure/Services/FalAi/VideoService.php` (06bfe12b) : appel à `normalizeReferenceTags`, seule transformation du prompt, lignes 214-220 ; `normalizeReferenceTags`, lignes 451-475
- `config/registry/base.json` (06bfe12b) : `minimax/h3-max`, lignes 14890-14980, et `minimax/h3` vers la ligne 15088, sans `reference_tag` ; exemples avec `"reference_tag": "Image"`, lignes 3494 et 3984
- `config/registry/schema.json` : accepter la nouvelle clé
- `resources/assets/js/app/video.js` (06bfe12b) : `tagNames()`, lignes 396-421 ; texte d'aide, lignes 1173-1183 ; `referenceTag` du slot des images clés, ligne 659
- `resources/assets/js/app/model-params.js` (06bfe12b) : `referenceItemLabel`, lignes 1299-1302
- `src/AgentWork/Application/MissionMedia.php` (06bfe12b) : consigne « @Image1… » commune à tous les modèles, ligne 1248
- `tests/Unit/Ai/FalAiPayloadBuilderTest.php` (06bfe12b) : Seedance 2.5, lignes 826-843 ; H3, lignes 846-866

#### Ce qu'il faut faire

1. Registre : ajouter aux deux cartes H3 un réglage de forme de balise, par exemple `config.reference_prompt_style: "spaced"` (valeurs : `at` pour « @Image1 », `spaced` pour « Image 1 »). Vérifier que `schema.json` l'accepte, régénérer le registre fusionné.
2. Serveur : dans `normalizeReferenceTags`, lire ce réglage (en passant la carte, ou à l'appel ligne 216). Avec `spaced`, remplacer `/(@|#)(image|video|audio)\s*(\d+)/i` par `ucfirst(strtolower($1)) . ' ' . $2` avec `preg_replace_callback`. Les autres modèles ne changent pas.
3. Studio : dans `tagNames()` et le texte d'aide de `video.js`, reconnaître ce style pour H3, et afficher par exemple `__('Use @image1, @video1 or @audio1 to reference the added files')`. Garder vrai le commentaire « Mirrors FalAi\VideoService::normalizeReferenceTags ». En option, donner un `referenceTag` aux slots media H3 dans `referenceItemLabel`.
4. Agent : dans `MissionMedia.php:1248`, préciser que @image1/@video1/@audio1 sont acceptés et convertis selon le modèle.
5. Tests PHPUnit à côté de `testMiniMaxH3RoutesReferencesToReferenceToVideo`, et un test Vitest de `tagNames()` pour H3.
6. Traduction à la main dans le `.po`, puis `npm run assets:locales`.

#### À trancher

- La forme exacte attendue (espace, majuscule obligatoire ?) et si MiniMax comprend quand même « @image1 » : à confirmer sur la documentation fal / MiniMax.
- Sur H3 Max, avec des images clés et des références ensemble, « Image 1 » se compte-t-il à partir des références seulement ?
- Le Studio montre-t-il « @image1 » (homogène avec les autres modèles, converti au départ) ou directement « Image 1 » ?

#### C'est fini quand

- Un test PHPUnit qui échoue sur 06bfe12b : `@image1 … @video1 … @audio1` envoyé à `minimax/h3` et `minimax/h3-max` devient `Image 1 … Video 1 … Audio 1` dans `$payload['prompt']`.
- `testSeedance25TakesReferenceVideosWithItsPicturesAsReferences` et les tests Kling avec @Element1 restent verts.
- Un test Vitest : `tagNames()` renvoie image, video, audio pour H3 (`[]` aujourd'hui).
- À la main : prompt avec @image1 sur Seedance 2.5, 2 images de référence, passage à Hailuo H3, génération : la requête vers fal (journaux du fournisseur) contient « Image 1 ».
- Une mission d'agent qui génère une vidéo H3 avec références envoie un prompt au format « Image N ».
- `composer analyse` et `npm run test:unit` passent.

*R-C2 · Basse · Retour B2 (PR 7 de la recette du 02/11) · 2 jours, dont 0,1 jour pour les descriptions · Après la PR 7*

### Options de H3 non branchées et descriptions périmées

#### Constat

Les cartes H3 et H3 Max de la PR 7 ne déclarent que les trois listes de références (9 images, 3 vidéos, 3 sons) et deux images clés (départ, fin). Quatre options que fal propose ne sont pas branchées (source : fal.ai, vérifié le 09/11 par l'agent PR7) :

1. le son cible `target_audio_url`, sur les deux modèles, qu'on ne peut pas combiner avec `reference_audio_urls` ;
2. l'image clé intermédiaire de H3 Max, `middle_image_url`, et son instant `middle_frame_time` ;
3. `reference_conditions` sur H3 Max ;
4. la valeur `adaptive` du format d'image sur l'endpoint reference-to-video.

Les descriptions disent encore « from text or start/end frames » et ne parlent pas des références. Aucun risque d'argent ni de sécurité : rien de branché n'envoie un appel invalide. L'utilisateur ne peut pas caler une vidéo sur une voix ou une musique, ni fixer une image intermédiaire, ni suivre le format des références ; il contourne avec un son de référence ou un format fixe, avec un résultat parfois moins fidèle.

#### Cause trouvée

La PR 7 visait seulement les trois listes et la limite de 12 fichiers. Le moteur ne sait pas non plus décrire ces options sans code nouveau : `assignFramesToBody` ne gère que 1 ou 2 images clés (au-delà, il envoie `image_urls`) ; les exclusions n'existent qu'entre images clés et références, pas entre deux `media_inputs` ; `config.params` s'applique à toute la carte quel que soit l'endpoint, donc `adaptive` serait proposé aussi en text-to-video et image-to-video. Les descriptions n'ont pas été mises à jour.

#### Fichiers

- `config/registry/base.json` (06bfe12b) : description de H3 Max, ligne 14892, et de H3, ligne 15090 ; `media_inputs` de H3 Max, lignes 14910-14957 ; `frames` de H3 Max, lignes 14958-14980 ; `aspect_ratio` de H3 Max sans `adaptive`, lignes 14982-15010
- `src/Ai/Infrastructure/Services/FalAi/VideoService.php` (06bfe12b) : boucle `config.params`, lignes 174-193 ; `assertMediaInputsFit`, lignes 396-410 ; `assignFramesToBody`, lignes 480-545 ; `assignMediaUrls`, qui sait déjà envoyer une URL unique, ligne 1069
- `resources/assets/js/app/video.js` : liste des conflits, vers les lignes 1119-1125

#### Ce qu'il faut faire

1. Tout de suite, dans la PR 7 ou juste après (0,1 j) : réécrire les descriptions de `minimax/h3-max` (ligne 14892) et `minimax/h3` (ligne 15090), par exemple « from text, start/end frames, or up to 9 reference images, 3 clips and 3 sounds ». Régénérer le registre fusionné.
2. Le reste sur une branche `feat/` à part, faible priorité. Son cible : ajouter aux deux cartes un `media_input` `{key: 'target_audio', field: 'target_audio_url', multiple: false, limit: 1, endpoint: '/minimax/h3[-max]/reference-to-video', mime audio}` et une clé d'exclusion générique, par exemple `"excludes": ["reference_audios"]`.
3. Faire respecter cette exclusion dans `assertMediaInputsFit` (message traduit, sur le modèle de celui des images clés) et dans la liste des conflits de `video.js`.
4. Image intermédiaire de H3 Max : dans `frames`, `limit` 3, un `middle_image_field: 'middle_image_url'` et un troisième libellé « Image intermédiaire ». Dans `assignFramesToBody`, avec 3 URL et ce champ défini, remplir départ, intermédiaire et fin au lieu de `image_urls`. Ajouter `middle_frame_time` dans `config.params`, bornes recopiées du schéma fal.
5. `adaptive` et `reference_conditions` : soit une clé `endpoints` facultative sur un paramètre, lue dans la boucle des lignes 174-193 et dans le Studio pour masquer l'option, soit renoncer à `adaptive`. Pour `reference_conditions`, relire d'abord le schéma fal. Rien d'urgent.

#### À trancher

- À confirmer dans le schéma fal : la forme de `reference_conditions`, les bornes de `middle_frame_time`, si `middle_image_url` est accepté hors reference-to-video, si `adaptive` est refusé en text-to-video et image-to-video.
- Produit : faut-il vraiment un ticket pour ces options ? Recommandation : les descriptions tout de suite, le reste en faible priorité.

#### C'est fini quand

- Les deux descriptions H3 citent les références.
- Un test PHPUnit qui échoue aujourd'hui : avec `minimax/h3` et un son cible, le corps contient `target_audio_url` en chaîne et l'endpoint vaut `/minimax/h3/reference-to-video`.
- Un test : son cible et sons de référence ensemble sont refusés avant tout appel à fal.
- Un test : sur `minimax/h3-max`, 3 images clés donnent `image_url`, `middle_image_url` et `end_image_url`, jamais `image_urls`.
- Un test Vitest qui monte le composant vidéo avec un son cible et un son de référence : Générer est bloqué et le conflit s'affiche.
- À la main : une génération H3 avec un son cible réussit et suit ce son ; `adaptive` n'est proposé que si l'endpoint reference-to-video sera utilisé.

*R-C3 · Basse · Retour main · 0,5 à 1 jour*

### Réparer le contrôle `qa:falai` et le lancer en CI

#### Constat

Sur `main`, `node scripts/qa-falai-product.js` s'arrête avec « fal.ai QA failed with 20 issue(s) ». Ce sont 20 faux positifs : `config/registry/registry.json` absent, six libellés français qui n'existent plus dans `model-params.js` (« Améliorer l'invite », « Direction de carrelage »…), les primitives `range-control` et `color-control` absentes des gabarits et de `visual-studio.jsx`, des helpers (`activeMediaInputs()`, `adapterDisplayName()`…) absents de `imagine.twig` et `video.twig`, et des `type="url"`. Le second script de `npm run qa:falai`, `audit-falai-models.js`, passe seul (111 modèles, un avertissement non bloquant sur `fal-ai/object-removal`). Aucun workflow CI ne lance `qa:falai` : il est cassé depuis plusieurs semaines sans que personne ne le voie.

Personne n'est touché directement, mais les vérifications utiles du script (studios et workflows connus, tableaux `product.*`, liste des modèles productisés) sont noyées. Celui qui ajoute un modèle fal, comme pour la PR 7, ne sait pas s'il a cassé quelque chose et finit par ignorer l'échec. Une vraie erreur (workflow inconnu, modèle sans studio) peut arriver sur `main` et rendre un modèle invisible ou mal routé. À corriger avant de s'appuyer sur ce contrôle pour la recette des PR 5, 6 et 7.

#### Cause trouvée

Le script vérifie un état ancien du code. Il exige `config/registry/registry.json`, un fichier généré, ignoré par git, que `ModelRegistry` a déplacé dans `var/registry/` et supprime à la première sauvegarde admin : il ne peut pas exister dans un checkout propre, et il contient des clés admin chiffrées. Les autres contrôles cherchent des chaînes littérales qui ont changé, probablement lors de la reprise V5.1 du 15/10 (commit `1c90e44e`) ; le dernier commit sur le script (23/10, `efb6342f`) n'a ajouté que des modèles. Comme `qa:falai` n'est pas en CI, l'échec n'a pas été vu.

#### Fichiers

- `scripts/qa-falai-product.js` : `registryFiles`, ligne 7 ; `validateRegistry()` ; liste de textes littéraux dans `validateFrontendPresentation()`
- `scripts/audit-falai-models.js` : ne lit déjà que `base.json`, ligne 8
- `package.json` : `qa:falai`, ligne 21
- `src/Shared/Infrastructure/Services/ModelRegistry.php` : suppression de l'ancien fichier, lignes 204-205 ; `STORED` et `LEGACY`, lignes 214-215
- `.gitignore` : `config/registry/registry.json`, lignes 69-70
- `resources/assets/js/app/model-params.js` : libellés actuels en anglais, lignes 57, 58 et 84
- `resources/views/snippets/model-param-field.twig` : `<input type="color">` bruts, lignes 66 et 78 ; `type="url"`, ligne 105
- `resources/assets/js/app/visual-studio.jsx` : `type="color"`, ligne 11054 ; `type="url"`, ligne 11161
- `.github/workflows/ci.yml` : job qui lance `npm run test:unit` et `qa:performance`, vers les lignes 206-221

#### Ce qu'il faut faire

1. Ligne 7 : `const registryFiles = ['base.json'];`, comme `audit-falai-models.js`. Ne pas lire `var/registry/registry.json`. Pour valider les imports, lire les fichiers listés par `config/registry/import.json`.
2. Dans `validateFrontendPresentation()`, retirer ou réécrire les textes périmés. Mieux : vérifier la présence de la clé (`enhance_prompt:`, `tiling_mode:`, `H264_output:`) plutôt que le libellé, qui passe par la traduction.
3. `range-control`, `color-control`, `activeMediaInputs`, `adapterDisplayName` : vérifier dans `resources/assets/css/input.css` et `resources/views/snippets/timeline/macros.twig` s'ils existent encore. Abandonnés volontairement en V5.1 : supprimer ces vérifications. Sinon, ouvrir un ticket d'interface séparé.
4. `type="url"` du lien LoRA (« .safetensors file link ») : décider avec le produit s'il est accepté ; si oui, retirer la règle ou ajouter une exception ciblée.
5. Ajouter dans `ci.yml`, après `npm run build`, une étape `npm run qa:falai 2>&1 | tee var/reports/falai-qa.txt`, sur le modèle des étapes voisines.
6. Mentionner `npm run qa:falai` dans `AGENTS.md` (Commands), à lancer après toute modification de `config/registry/base.json`.

#### À trancher

- Les primitives et helpers ont-ils été abandonnés volontairement en V5.1, ou est-ce une régression d'interface ?
- `qa:falai` doit-il bloquer la CI, ou seulement produire un rapport ?

#### C'est fini quand

- Sur un checkout propre, sans `config/registry/registry.json` ni `var/registry/`, `npm run qa:falai` se termine avec le code 0 et affiche « fal.ai product QA passed. » puis « fal.ai base catalogue audit passed ».
- Un workflow inconnu (`video.foo`) ajouté à un modèle fal fait échouer `npm run qa:falai` avec « has unknown workflow video.foo » ; annuler ensuite.
- Le job CI de la PR montre l'étape `qa:falai` au vert, et rouge avec la modification de test.
- `grep "Améliorer\|Image principale" scripts/qa-falai-product.js` ne renvoie rien, et `registryFiles` ne contient plus `registry.json`.
- Sur `feat/minimax-h3-references` rebasée, `npm run qa:falai` passe ou ne signale que de vrais problèmes propres à H3.

*R-C4 · Basse · Retour main · 0,25 jour · Après la fusion de la PR 7*

### Nettoyer les 11 erreurs de mise en forme de `VideoService.php`

#### Constat

Sur `main`, phpcs (règles PSR12) trouve 11 erreurs dans `src/Ai/Infrastructure/Services/FalAi/VideoService.php`, à la ligne 131 et aux lignes 866-868 (893-895 sur la PR 7, qui ajoute des lignes plus haut sans changer ces erreurs). Ce sont des blocs `if`, `try` et `finally` écrits sur une seule ligne. La porte de dette de la CI les tolère : elles sont dans la référence (4 empreintes, 12 occurrences permises, 11 utilisées). Aucun effet pour les utilisateurs, la facturation ou la sécurité. Mais ces erreurs se mêlent à celles d'une PR quand on lance phpcs sur ce fichier, ce qui a induit en erreur pendant la relecture de la PR 7. Et trois règles d'erreur sont déjà à leur plafond : `ScopeClosingBrace.ContentBefore` (5 sur 5), `ControlSignature.NewlineAfterOpenBrace` (5 sur 5) et `ControlSignature.SpaceAfterCloseBrace` (1 sur 1) ; la quatrième empreinte est un avertissement `LineLength` (1 permis). Une seule nouvelle ligne compacte dans ce fichier fera échouer la CI avec une erreur « count-increase » surprenante.

#### Cause trouvée

Des lignes compactes ont été écrites autour de `MediaDuration::seconds()` et sont entrées dans la référence lors de la reprise V5.1 (commits `1c90e44e` du 15/10 et `247cb5ee` du 16/10, « acknowledged by Yves »). La porte compte les occurrences par empreinte (fichier, règle, message), pas les lignes : les déplacer ne change rien.

#### Fichiers

- `src/Ai/Infrastructure/Services/FalAi/VideoService.php` : ligne 131 et lignes 866-868 (893-895 après la PR 7)
- `scripts/static-analysis-baseline.json` : 4 empreintes phpcs de ce fichier
- `scripts/static-debt-gate.mjs` : règle d'échec « count-increase », ligne 319
- `.github/workflows/ci.yml` : étape de la porte, lignes 109-110

#### Ce qu'il faut faire

1. Ne pas le faire dans la PR 7, pour garder son diff lisible : une branche courte après sa fusion, par exemple `chore/fal-video-phpcs`.
2. Découper sur plusieurs lignes les blocs de la ligne 131 et des lignes 866-868 (893-895). `php vendor/bin/phpcbf` sur ce seul fichier, puis relire le diff à la main.
3. `node scripts/static-debt-gate.mjs --check` : des réductions, aucune régression.
4. Facultatif : resserrer la référence avec `--write-baseline`. Ce mode réécrit tout le fichier : vérifier que le diff ne touche que les empreintes de ce fichier, et faire valider par Yves comme pour `247cb5ee`.
5. `composer unit-test` pour confirmer que le comportement n'a pas changé.

#### À trancher

- Resserrer la référence avec `--write-baseline` (étape 4) dans ce ticket, ou la laisser telle quelle ? Si oui, Yves valide le diff de `scripts/static-analysis-baseline.json`, comme pour `247cb5ee`.

#### C'est fini quand

- `php vendor/bin/phpcs src/Ai/Infrastructure/Services/FalAi/VideoService.php` ne renvoie aucune erreur (11 aujourd'hui).
- `node scripts/static-debt-gate.mjs --check` passe sans régression.
- Si la référence est resserrée, elle ne contient plus d'empreinte phpcs pour ce fichier, et rien d'autre n'a changé.
- Le diff de `VideoService.php` ne contient que des retours à la ligne et de l'indentation, et les tests du service vidéo fal passent.

*R-C5 · Basse · Retour A2 (Retour : PR 1 et PR 3 de la recette du 02/11) · 1 à 1,5 jour · Après la PR 1 et la PR 3*

### Remix : tenir dans les cas que le ticket A2 ne couvre pas

#### Constat

Avec les PR 1 et 3, « Remixer » remet le texte, les réglages et les fichiers d'une génération. Plusieurs cas restent fragiles, et le ticket A2 ne les demande pas :

1. **Un futur modèle** qui garde un fichier sous un nom de clé nouveau verra ce fichier renvoyé au Remix : doublon ou refus. Le Remix ne reconnaît que les clés de fichiers que les Studios utilisent aujourd'hui (`images`, `frames`, `batch`, et les préfixes `media_`, `source_image_`, `source_video_`, `source_audio_`, `frame_library_item_`). La PR 1 le dit elle-même : « A file key that a future model stores under a different name would still be sent. »
2. **Deux Remix de suite** : si l'utilisateur lance un second Remix pendant que le premier télécharge encore ses fichiers, les deux peuvent se mélanger. Ce cas existait déjà avant les PR.
3. **Un fichier gardé qui ne se télécharge plus**, ou une source de la Bibliothèque supprimée : le fichier manque, sans message.
4. **Un fichier trop gros ou d'un type non reconnu** n'est pas gardé (128 Mo pour une vidéo, 50 Mo pour un son). S'il manque un fichier sur trois, il est perdu sans message : le message « non conservées » ne s'affiche que si aucun fichier n'a été gardé.
5. **La Musique** n'affiche pas l'avis « modèle retiré » au Remix, contrairement aux Studios Image et Vidéo.

La branche de la PR 3 (`fix/studio-remix-full`) contient déjà du code pour les cas 2, 3 et 5 (compteur `remixTurn`, condition `lost` élargie, avis dans `composer.js`). Ce code n'est pas demandé par le ticket A2 : il est à retirer de la branche et à reprendre ici.

#### Cause trouvée

La liste des clés de fichiers est écrite en dur (`REMIX_FILE_KEYS` et `REMIX_FILE_PREFIXES` dans `remixParams()`), au lieu d'être lue dans le registre. La restauration est asynchrone et rien n'empêche deux restaurations en même temps. Le message ne distingue pas « rien gardé » et « une partie perdue ».

#### Fichiers

- `resources/assets/js/app/model-params.js` : `remixParams()`, `REMIX_FILE_KEYS`, `REMIX_FILE_PREFIXES` ; `restoreGeneration()` et `putBackInputFile()` (PR 3)
- `resources/assets/js/app/imagine.js`, `resources/assets/js/app/video.js` : `actionRemix()`
- `resources/assets/js/app/composer.js` : Remix de la Musique
- `config/registry/base.json` : `media_inputs`, `images` et `frames` de chaque carte
- `tests/js/studio-remix.test.js`, `tests/js/studio-remix-submit.test.js`, `tests/js/studio-remix-restore.test.js`

#### Ce qu'il faut faire

1. Construire la liste des clés de fichiers à partir du registre (`media_inputs`, `images`, `frames` de la carte), et garder la liste en dur comme filet. À défaut, ajouter un essai de Remix à la liste de contrôle de l'ajout d'un modèle.
2. Reprendre le compteur de la PR 3 : un second Remix annule le premier.
3. Afficher un message quand une partie des fichiers manque (fichier non téléchargeable, source supprimée, fichier non gardé).
4. Musique : afficher l'avis « modèle retiré », comme dans les autres Studios.
5. Tests Vitest pour chaque cas.

#### C'est fini quand

- Un test Vitest avec une carte qui déclare une clé de fichier inconnue de la liste en dur montre que cette clé n'est pas renvoyée au Remix.
- Deux Remix de suite donnent les fichiers du second seulement.
- Un Remix où un fichier sur trois manque affiche un message.
- `npm run test:unit` passe.

#### À trancher

- Lire les clés dans le registre, ou seulement ajouter l'essai de Remix à la liste de contrôle d'un nouveau modèle ?
- Quel texte pour « une partie des références n'a pas été conservée » ?

*R-C6 · Basse · Retour A1 (Retour : PR 2 de la recette du 02/11) · 0,5 jour · Après la PR 2*

### Signaler les références gardées qui ne partiront pas

#### Constat

Avec la PR 2, les références restent quand on change de modèle. Le ticket A1 demande deux messages, déjà livrés : quand le modèle accepte moins de références (« Ce modèle accepte 2 références : seules les 2 premières seront envoyées »), et quand il n'en accepte aucune. Un cas reste sans message : des références sont gardées dans une zone que le nouveau modèle n'a pas, alors qu'il a d'autres zones. Elles restent en mémoire, ne partent pas, et rien ne le dit. La note de décisions du 02/11 proposait « 2 images ne seront pas envoyées avec ce modèle » : c'est un troisième message, que le ticket ne demande pas.

Deux idées voisines, elles aussi hors ticket : un petit message « Vos 3 images sont gardées » quand on applique un template (option C de la décision sur les templates), et une icône dans la zone de saisie qui répète l'avertissement (ajoutée par la PR 2, à retirer de sa branche).

#### Cause trouvée

`referenceZoneNotice()` ne s'affiche que sous une zone pleine, et `referenceNotice()` que pour un modèle sans zone. Une zone absente n'est pas affichée, donc ses fichiers gardés n'ont nulle part où montrer un avis.

#### Fichiers

- `resources/assets/js/app/model-params.js` : `referenceZoneNotice()`, `referenceNotice()`, `sendableAttachments()` (PR 2)
- `resources/assets/js/app/imagine.js`, `resources/assets/js/app/video.js` : `referencePlan()`, `referenceZones()`
- `resources/views/snippets/studio-options-fields.twig`, `resources/views/snippets/composer-attachments.twig`
- `locale/fr-FR/LC_MESSAGES/messages.po`

#### Ce qu'il faut faire

1. Afficher dans le panneau des options un avis quand des références sont gardées dans une zone absente du modèle choisi (texte en anglais dans le code, traduit dans le `.po`, puis `npm run assets:locales`).
2. Si le produit le veut : le message « Vos N images sont gardées » à l'application d'un template.
3. Test Vitest : passer d'un modèle avec une zone vidéo à un modèle sans cette zone affiche l'avis.

#### C'est fini quand

- L'avis s'affiche dans le cas de la zone absente, et disparaît en revenant à un modèle qui a la zone.
- `npm run test:unit` passe.

#### À trancher

- Le texte du message, et s'il faut aussi l'icône dans la zone de saisie.
- Le message à l'application d'un template est-il voulu ?

*R-C7 · Basse · Retour main · B3 (Retour : PR 9 Kling et PR 9 Grok de la recette du 02/11) · 0,5 jour*

### Textes faux du catalogue vidéo : exemples Kling O3 et description Grok Video

#### Constat

Des textes du catalogue, déjà en ligne, sont faux :

- **Kling O3 Pro et O3 Standard** : l'exemple de l'option avancée « éléments » utilise `image_url` et `text`, alors que fal attend `frontal_image_url` et `reference_image_urls`. Un utilisateur qui recopie l'exemple obtient une génération refusée ou ratée.
- **Kling O3 Pro, O3 Standard et O3 4K** : l'exemple de l'option « plusieurs textes » (`multi_prompt`) utilise `timestamp` au lieu de `prompt` et `duration`.
- **Grok Video** : la description promet de « transformer une vidéo existante », ce que Portia ne permet pas, et ses accents sont cassés (« vid?os »).

R-C2 corrige les descriptions de H3 seulement.

#### Cause trouvée

Les exemples ont été recopiés d'une carte à l'autre sans relire le format de fal. Les accents cassés viennent d'un problème d'encodage à l'écriture de la description.

#### Fichiers

- `config/registry/base.json` : cartes `fal-ai/kling-video/o3/pro`, `fal-ai/kling-video/o3/standard`, `fal-ai/kling-video/o3/4k` (exemples des options `elements` et `multi_prompt`) ; carte Grok Video (description)

#### Ce qu'il faut faire

1. Relire sur les pages fal le format de `elements` et de `multi_prompt` pour les trois Kling O3.
2. Corriger les exemples dans le registre.
3. Réécrire la description de Grok Video sans « transformer une vidéo existante », en UTF-8, et chercher d'autres « ? » à la place d'accents dans le registre.
4. Régénérer le registre fusionné et lancer `npm run qa:falai`.

#### C'est fini quand

- Les exemples recopiés tels quels donnent une génération acceptée par fal sur O3 Pro et O3 Standard.
- La description de Grok Video ne parle plus de transformer une vidéo et s'affiche avec ses accents.

#### À trancher

- Rien.

*R-C8 · Basse · Retour B3 (Retour : PR 9 Grok de la recette du 02/11) · 1 jour · Après la PR 9 Grok*

### Grok Video : citer les images dans le texte et prévenir des limites du mode référence

#### Constat

Avec la PR 9 Grok, les images jointes deviennent des références dès qu'il y en a plus que d'images épinglées, ou dès que le texte cite « @image ». Trois points restent, que le ticket B3 ne demande pas :

1. **La forme des citations** : xAI attend `<IMAGE_0>`, `<IMAGE_1>`… et non « @image1 ». La branche de la PR 9 Grok contient une conversion (`preg_replace_callback`), hors ticket, à retirer de la branche et à reprendre ici. C'est l'équivalent Grok de R-C1, qui ne couvre que H3.
2. **« @image5 » avec 2 images** : la demande n'est pas refusée tout de suite. Il faudrait la refuser avec un message clair, avant de mettre des crédits de côté.
3. **Les limites du mode référence** : dès que les images servent de références, le serveur passe la vidéo en 720p, et à 10 s au plus sur Grok Video (limites de xAI). Le Studio n'en dit rien : l'utilisateur choisit 1080p ou 15 s et reçoit autre chose.

#### Cause trouvée

Le choix du mode référence et les limites sont appliqués côté serveur seulement, sans retour vers le Studio. Rien ne compare les numéros cités dans le texte au nombre d'images jointes.

#### Fichiers

- `src/Ai/Infrastructure/Services/xAi/VideoService.php` : `frameMode()`, branche du mode référence (bornes 720p et durée, conversion des citations)
- `config/registry/base.json` : cartes Grok Video et Grok Video 1.5 (`reference_mode`, `reference_tag`, `reference_auto`, `reference_duration_max`)
- `resources/assets/js/app/video.js` : texte d'aide et liste des blocages avant l'envoi
- `tests/Unit/Ai/XAiVideoReferencesTest.php`

#### Ce qu'il faut faire

1. Convertir « @imageN » en `<IMAGE_{N-1}>` en mode référence (reprendre le code retiré de la PR 9 Grok).
2. Refuser avant la réservation une citation d'image qui n'existe pas, avec un message traduit.
3. Dans le Studio, signaler le passage en 720p, et à 10 s au plus sur Grok Video, quand les images servent de références.
4. Tests PHPUnit et Vitest.

#### C'est fini quand

- « @image1 » arrive chez xAI sous la forme `<IMAGE_0>`.
- « @image5 » avec 2 images est refusé sans réserver de crédits.
- Le Studio affiche l'avis 720p / 10 s dans le mode référence.

#### À trancher

- Montrer « @image1 » dans le Studio (comme les autres modèles, converti au départ) ou directement `<IMAGE_0>` ?

*R-C9 · Basse · Retour B3 (Retour : PR 9 Grok, PR 9 Kling et PR 9 divers de la recette du 02/11) · À estimer fonction par fonction*

### Fonctions vidéo des fournisseurs pas encore proposées

#### Constat

En branchant les références (ticket B3), plusieurs fonctions des fournisseurs ont été repérées, que Portia ne propose pas. Aucune n'est un défaut : ce sont des fonctions en plus, à ajouter si des clients les demandent.

- **Grok (xAI)** : dernière image imposée (avec 2 images sans citation, Grok 1.5 les prend comme départ et fin ; code déjà écrit dans la branche de la PR 9 Grok, `"last_frame": true`, hors ticket, à retirer de la branche), images imposées à un moment précis, sons de référence, image de départ en plus des références, retouche et prolongation d'une vidéo. La retouche et la prolongation sont sans doute les plus visibles.
- **Kling** : transfert de mouvement (`v2.6` motion-control, par exemple une danse filmée qui anime un avatar), et transformation d'une vidéo (`o3/4k` video-to-video). Option avancée « éléments » en JSON sur O3 4K (code déjà écrit dans la branche de la PR 9 Kling, hors ticket, à retirer de la branche).
- **Marey** : le champ `reference_image_url` n'existe que sur les adresses de transfert de mouvement ou de pose, avec une vidéo de contrôle.
- **Hunyuan** : modifier une vidéo existante (adresse video-to-video, sans carte dans le catalogue).

#### Cause trouvée

Le ticket B3 ne portait que sur les références manquantes des cartes existantes. Ces fonctions demandent de nouvelles cartes ou de nouveaux modes.

#### Fichiers

- `config/registry/base.json` : cartes Grok, Kling, Marey et Hunyuan
- `src/Ai/Infrastructure/Services/xAi/VideoService.php` et `src/Ai/Infrastructure/Services/FalAi/VideoService.php`

#### Ce qu'il faut faire

1. Faire choisir au produit les fonctions voulues, dans l'ordre.
2. Pour chacune : lire la page du fournisseur, ajouter la carte ou le mode au registre, brancher l'appel, tester une vraie génération, vérifier le prix.

#### C'est fini quand

- Chaque fonction retenue a sa PR, avec une vraie génération en recette et son prix vérifié. Les autres sont notées comme écartées, avec la raison.

#### À trancher

- Quelles fonctions, et dans quel ordre ? Proposition : retouche et prolongation Grok d'abord.

#### Annexe

## Risques écartés

Chaque risque examiné qui ne donne pas de ticket, ou dont une partie a été écartée, est noté ici avec la raison, pour que rien ne se perde.

| Risque | Décision | Raison |
|---|---|---|
| F4 · Les vidéos et sons joints ne sont pas gardés pour le remix | Déjà relevé ou prévu, pas de ticket ici | Le fichier est écarté à trois endroits : `InputMediaStore::storeAll()` avale l'exception de `store()` ; `store()` appelle `ImageUploadHelper::resolveType()` avant le contrôle `ALLOWED_MIME`, et cette fonction ne connaît que les images (jpeg, png, webp, gif, ico, 5 Mo, `getimagesizefromstring`) ; `restoreInputFiles` ignore côté navigateur tout ce qui n'est pas `image/`. Élargir `ALLOWED_MIME` seul ne change rien : il faut une branche séparée pour la vidéo et le son. |
| F1 · Un clip H3 trop long fait perdre des crédits | Partie écartée (le reste est R-B4) | La réservation est rendue dans les deux cas d'échec : `unallocate` (`VideoService.php:103/121`) ou `billing->release` (`VideoWebhookProcessor.php:109`). |
| F6 · Le Studio pousse à écrire « @image1 » sur H3 | Partie écartée (le reste est R-C1) | Les cartes H3 n'ont pas de `reference_tag` : `tagNames()` renvoie une liste vide, l'aide reste générique, et aucun sélecteur n'insère de balise. Le risque passe par le prompt gardé d'un autre modèle, l'agent ou la saisie à la main. |
| F2 · Le message disparaît seulement hors du Studio | Précisé (le reste est R-B3) | Il disparaît sur toute la route `/api/ai/videos`, Studio compris. Les deux refus de la PR 7 sont bloqués dans le Studio avant l'envoi, mais pas par l'API. |
| S1 · SSRF par `source_*_url` | Partie écartée (le reste est R-A1) | C'est fal qui télécharge l'adresse, pas notre serveur : équivalent d'un envoi de fichier. Seul le principe du refus de `frame_urls` est contourné. |
| S1 · Exfiltration de fichiers quelconques (`.env`…) | Écarté | `ProviderMediaInspector` n'accepte que de vrais fichiers image, vidéo ou son, et `ProviderStorageReader` plafonne à 25, 50 ou 128 Mo. |
| Q4 · Erreurs phpcs aux lignes 893-895 de `main` | Corrigé dans R-C4 | Ces lignes sont celles de la PR 7 ; sur `main`, les mêmes 11 erreurs sont à la ligne 131 et aux lignes 866-868. |

### Points relevés en passant, sans ticket

| Point | Pourquoi il n'a pas de ticket |
|---|---|
| H3 propose 480P, 768P, 2K et 4K (`base.json` vers 15214-15232) mais n'a qu'un tarif sans palier : une vidéo 4K est payée comme une 480P | Hors périmètre de R-A2. Vérifier la grille de fal et ouvrir un ticket si le prix varie avec la résolution. |
| En BYOK, `unallocate` peut rendre des crédits qui n'ont jamais été réservés | Non confirmé : noté dans « À trancher » de R-B2. |
| `audit-falai-models.js` plante (ENOENT) hors d'un checkout complet, car il lit `FalAiPayloadBuilderTest.php` | Sans conséquence pour la CI. |
| La protection de branche GitHub de `main` | Pas visible dans le dépôt : noté dans « À trancher » de R-B5, à vérifier dans les réglages GitHub. |
| (ajouté le 10/11, PR 2) `mediaTotalCount()` dans `imagine.js` n'est plus appelé nulle part, déjà sur `main` ; la copie de `video.js` l'est devenue avec la PR 2 | Code mort sans effet. À supprimer lors d'un prochain passage dans ces fichiers. La PR 2 doit retirer sa modification de la copie de `video.js`. |
| (ajouté le 10/11, PR 2) Le texte « The added images were removed: add them again for this model. » reste dans `locale/fr-FR/LC_MESSAGES/messages.po` alors que la PR 2 a retiré son seul usage | Sans effet. Le retirer à la main lors d'une prochaine mise à jour du `.po`. |
| (ajouté le 10/11, PR 7 et PR 9 Wan) Ordre de mise en ligne : H3 d'abord, puis Wan, en relançant les tests entre les deux | Ce n'est pas un défaut : la branche Wan recopie le contrôle de la PR 7. Il suffit de rebaser la branche Wan sur la PR 7 et de ne garder qu'une copie. |

## Issues GitHub

Chaque ticket a son issue sur `lagenceXancien/portia` (créées le 10/11). Une sous-issue reste ouverte quand son parent est fermé. Si, à la reprise d'un ticket, la vérification dans le code montre qu'il n'est pas légitime, l'issue est simplement fermée (« not planned »).

| Ticket | Issue | Lien avec la recette du 02/11 |
|---|---|---|
| R-A1 | [#236](https://github.com/lagenceXancien/portia/issues/236) | liée à #228 |
| R-A2 | [#237](https://github.com/lagenceXancien/portia/issues/237) | sous-issue de #231 |
| R-A3 | [#238](https://github.com/lagenceXancien/portia/issues/238) | liée à #232, #230 |
| R-A4 | [#239](https://github.com/lagenceXancien/portia/issues/239) | liée à #230 |
| R-A5 | [#240](https://github.com/lagenceXancien/portia/issues/240) | liée à #232 |
| R-B1 | [#241](https://github.com/lagenceXancien/portia/issues/241) | liée à #231 |
| R-B2 | [#242](https://github.com/lagenceXancien/portia/issues/242) | liée à #231, #232 |
| R-B3 | [#243](https://github.com/lagenceXancien/portia/issues/243) | liée à #231 |
| R-B4 | [#244](https://github.com/lagenceXancien/portia/issues/244) | sous-issue de #231 |
| R-B5 | [#245](https://github.com/lagenceXancien/portia/issues/245) | — |
| R-B6 | [#246](https://github.com/lagenceXancien/portia/issues/246) | liée à #231, #234, #230 |
| R-B7 | [#247](https://github.com/lagenceXancien/portia/issues/247) | liée à #232 |
| R-B8 | [#248](https://github.com/lagenceXancien/portia/issues/248) | sous-issue de #232 |
| R-B9 | [#249](https://github.com/lagenceXancien/portia/issues/249) | liée à #232 |
| R-B10 | [#250](https://github.com/lagenceXancien/portia/issues/250) | sous-issue de #228 |
| R-C1 | [#259](https://github.com/lagenceXancien/portia/issues/259) | sous-issue de #231 |
| R-C2 | [#251](https://github.com/lagenceXancien/portia/issues/251) | sous-issue de #231 |
| R-C3 | [#252](https://github.com/lagenceXancien/portia/issues/252) | liée à #231 |
| R-C4 | [#253](https://github.com/lagenceXancien/portia/issues/253) | liée à #231 |
| R-C5 | [#254](https://github.com/lagenceXancien/portia/issues/254) | sous-issue de #228 |
| R-C6 | [#255](https://github.com/lagenceXancien/portia/issues/255) | sous-issue de #227 |
| R-C7 | [#256](https://github.com/lagenceXancien/portia/issues/256) | liée à #232 |
| R-C8 | [#257](https://github.com/lagenceXancien/portia/issues/257) | sous-issue de #232 |
| R-C9 | [#258](https://github.com/lagenceXancien/portia/issues/258) | sous-issue de #232 |
