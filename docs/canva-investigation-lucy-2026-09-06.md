# Investigation Lucy et disponibilité des modèles Fal — 6 septembre 2026

Branche : `refonte/styles`. Investigation sans nouvelle génération, sans modification du catalogue effectif, sans migration et sans modification de code de production. Zéro crédit supplémentaire engagé ; bilan précédent inchangé.

## Conclusion

Le résultat de la requête Lucy existante renvoie encore un HTTP 500 chez Fal. Son endpoint est officiellement déprécié et annoncé comme non pris en charge. Le défaut confirmé côté Avatawork est de continuer à présenter ce modèle comme disponible. Le retrait fournisseur est l’explication principale à examiner, mais les données accessibles ne permettent pas de démontrer le mécanisme interne exact du 500.

Le même défaut de catalogue concerne six modèles actifs dans la configuration effective, couvrant neuf endpoints. Il concerne donc Canva et les Studios qui utilisent ce registre partagé.

## Preuve sur la requête Lucy existante

- Ressource locale : `01a07633-e58c-7229-b80c-4168ba2cd2a5`.
- Requête Fal : `01a07633-f7ac-7080-808c-c9c5ffe8f183`.
- Deux lectures ciblées du statut et du résultat, dont la seconde avec `logs=1` ; aucune soumission.
- Statut : HTTP 200, `COMPLETED`, temps d’inférence déclaré d’environ 1,076 seconde.
- Résultat : HTTP 500, `detail = Internal Server Error`.
- Journaux demandés : liste vide. Pas de catégorie dans le corps ni dans `X-Fal-Error-Type`, pas de `X-Fal-Retryable`, pas de nombre d’unités facturables.

« COMPLETED » signifie ici que le résultat peut être consulté, pas que la génération a réussi. Le synchroniseur local attend bien la lecture du résultat avant de conclure. [Contrat de la file Fal](https://fal.ai/docs/documentation/model-apis/inference/queue).

Paramètres persistés : invite synthétique française de rotation, ratio `16:9`, `frame_type = auto`. Aucune durée persistée sur cet essai Lucy. Le constructeur de payload n’envoie que les paramètres déclarés par le modèle ; le contrat Lucy utilise `prompt`, `image_url` et `aspect_ratio`. Le test ciblé de téléversement confirme que l’image est envoyée au stockage Fal puis référencée par `image_url` sur `/decart/lucy-14b/image-to-video`. Aucune incompatibilité de payload n’a été reproduite. Le corps exact envoyé lors de l’essai historique n’a pas été journalisé : la reconstruction et les tests ne valent pas une capture de cette requête.

Le succès ultérieur de Kling avec la même image montre que la chaîne commune peut fonctionner, sans prouver toutes les contraintes propres à Lucy. Le domaine local HTTPS n’est pas la frame transmise au fournisseur. [Schéma et avis de retrait Lucy](https://fal.ai/models/decart/lucy-14b/image-to-video/api).

## Catalogue : défaut confirmé au-delà de Lucy

Inventaire : **145 endpoints distincts** image/vidéo extraits des configurations du service Fal. Requêtes GET publiques de métadonnées, sans clé et sans génération. Résultat : **126 actifs, 9 dépréciés, 7 sans statut explicite et 3 absents de l’API de métadonnées**. « Actif » ne prouve pas qu’une génération réelle réussit.

| Modèle local | Endpoints dépréciés | Configuration effective |
| --- | ---: | --- |
| Lucy-14B | 1 | activé, non marqué en retrait |
| Imagen 3 | 1 | activé, non marqué en retrait |
| Imagen 3 Fast | 1 | activé, non marqué en retrait |
| Veo 2 | 2 : texte et image | activé, non marqué en retrait |
| Veo 3 | 2 : texte et image | activé, non marqué en retrait |
| Veo 3 Fast | 2 : texte et image | activé, non marqué en retrait |

Sources primaires : [Lucy](https://fal.ai/models/decart/lucy-14b/image-to-video/api), [Imagen 3](https://fal.ai/models/fal-ai/imagen3/api), [Imagen 3 Fast](https://fal.ai/models/fal-ai/imagen3/fast/api), [Veo 2](https://fal.ai/models/fal-ai/veo2/api), [Veo 3](https://fal.ai/models/fal-ai/veo3/api), [Veo 3 Fast](https://fal.ai/models/fal-ai/veo3/fast/api). Les variantes image-vers-vidéo sont également marquées dépréciées par l’API de métadonnées.

Les trois routes `fal-ai/imagen4/preview`, `/preview/fast` et `/preview/ultra` retournent chacune 404 dans l’API de métadonnées et restent activées localement. Cela justifie une vérification des anciens alias ; cela ne démontre pas à lui seul un 404 de génération. Ne pas les remplacer automatiquement sans comparer leurs contrats.

Les sept statuts absents concernent Seedream 5 Lite texte/édition, FLUX Pro historique, Topaz image/vidéo et Reve texte/remix. Ils restent **indéterminés**, pas déclarés dépréciés.

[Inventaire complet des preuves publiques](canva-fal-endpoints-2026-09-06.json). L’API a renvoyé un 404 global lorsqu’un lot contenait une route inconnue ; les trois routes Preview ont été isolées. Une recherche avec `status=deprecated` a renvoyé des objets marqués `active` : seuls les statuts explicites de chaque objet ont été retenus. Une limitation 429 a interrompu une passe ; les contrôles manquants ont ensuite été repris. [Contrat de recherche Fal](https://fal.ai/docs/platform-apis/v1/models).

## Lacunes communes constatées dans Avatawork

### P1 — Le retrait éditorial n’empêche pas une nouvelle génération

`resources/assets/js/app/model-picker.js:156` et `ModelRegistry.php:449` définissent `attributes.deprecated` comme « en retrait, toujours utilisable ». Mettre uniquement ce drapeau ne protégerait donc pas les utilisateurs contre un fournisseur qui ne prend plus le modèle en charge.

Le chemin serveur vidéo vérifié n’utilise pas ce drapeau : `VideoService::parseDirectory()` sélectionne les cartes par type ; `supportsModel()` vérifie leur présence. Le contrôle du plan dans `WorkspaceEntity::isModelGranted()` est distinct de la disponibilité fournisseur. La correction doit protéger aussi les anciens projets/imports et les appels directs, avant réservation et soumission, et préserver la lecture des médias historiques.

### P1 — L’audit local ne couvre pas la disponibilité fournisseur

`scripts/audit-visual-studio-model-routing.js:31` ne sélectionne que les cartes portant `config.product`. Lucy n’a pas cette métadonnée : il échappe à cette sélection. L’audit des 108 modèles est un contrôle de cohérence du routage local, pas un certificat de disponibilité ni de conformité dynamique à tous les schémas fournisseurs.

### P2 — Des diagnostics fournisseur peuvent être perdus

`FalAi/Client.php:429` extrait la catégorie seulement du corps JSON ; il ne lit pas `X-Fal-Error-Type`, pourtant documenté par Fal. Cela ne masque aucune catégorie dans le cas Lucy relu, puisque cet en-tête y est vide, mais peut réduire le diagnostic pour d’autres modèles.

Un résultat HTTP 500 sans indication contraire est traité comme terminal ; 502–599 et les indications explicites de reprise restent temporaires. Le résultat Lucy durablement en 500 est compatible avec ce traitement. Les tests actuels vérifient cette politique ; ils ne prouvent pas qu’un 500 sans catégorie est toujours définitif. Éviter tout changement global vers une relance automatique : distinguer lecture temporairement indisponible, exécution échouée et nouvelle génération payante. [En-têtes Fal](https://fal.ai/docs/documentation/model-apis/common-parameters).

### P2 — Cinq tests de contrats ne sont plus adaptés au registre chiffré

`tests/Unit/Ai/FalAiPayloadBuilderTest.php:2007` lit directement `config/registry/registry.json` et attend `directory`. Le fichier local est une enveloppe chiffrée (`_format`, `ciphertext`, etc.). Il ne faut ni le déchiffrer en clair sur disque ni désactiver sa protection pour satisfaire les tests.

La suite complète produit **58 tests, 1 échec et 4 erreurs**, dus à cette lecture. Les tests unitaires devraient utiliser des fixtures déterministes et le registre de base ; le chargement chiffré et la fusion des surcharges doivent être testés séparément avec une clé de test. Le contrat effectif en production mérite un audit d’intégration dédié, sans exposer de secrets.

## Validations réalisées

- `FalProviderFailureHandlingTest` : 7 tests, 25 assertions, réussis.
- `FalQueuePollingSecurityTest` : 6 tests, 34 assertions, réussis.
- Test isolé `testUploadsVideoFrameToFalStorageBeforeBuildingPayload` : 1 test, 113 assertions, réussi.
- `FalAiPayloadBuilderTest` complet : 58 tests, 12 157 assertions ; 1 échec et 4 erreurs de lecture du registre chiffré. Suite non déclarée réussie.
- Aucun JSX/CSS ou code de production modifié : pas de nouveau bundle ni contrôle visuel requis pour ce rapport.

## Corrections prioritaires proposées

1. **Bloquer les nouvelles générations des six modèles dont le retrait est confirmé**, au niveau serveur et dans les sélecteurs, en conservant projets et résultats historiques. Le contrôle doit résister aux surcharges du registre et précéder la réservation fournisseur. Pas de substitution silencieuse par un modèle plus cher.
2. **Vérifier les trois alias Imagen 4 Preview** et proposer une migration explicite seulement après validation des schémas, paramètres et prix. Les sept métadonnées sans statut restent en enquête.
3. **Étendre l’audit à toutes les cartes effectivement exposées et à chaque endpoint de leurs parcours**. Ajouter une vérification de cycle de vie distincte, datée, avec statut inconnu explicite, gestion de pagination/429/404 par lot et preuves de source. Garder les tests déterministes hors réseau ; ne pas appeler Fal à chaque rendu de sélecteur.
4. **Réparer les tests de registre**, sans dépendre du fichier privé de l’installation, puis comparer les contrats entrants/sortants aux schémas des fournisseurs.
5. **Conserver une catégorie d’erreur issue du corps ou de l’en-tête, avec identifiant de corrélation interne et diagnostic assaini**. Ne pas exposer prompts, clés, URLs de capacité ou réponses brutes dans le partage public.
6. Pour attribuer formellement le 500 Lucy au retrait : demander à Fal la cause de la requête référencée ci-dessus. Aucune demande externe n’a été envoyée et aucune relance payante ne serait probante à elle seule.

Le journal de crédits précédent est conservé sans libérer de réserve sur la seule base de cet audit. Aucun modèle n’a été désactivé ou remplacé pendant cette investigation.
