# Journal de crédits — recette Canva du 6 septembre 2026

Budget autorisé : **6 000 crédits**, échecs compris. Projet : `01a07408-ebf6-71d1-999f-08b2aabb5e1e`.

**Coût confirmé : 462 crédits. Réserves conservées : 725,45 crédits. Total engagé : 1 187,45 / 6 000 crédits. Disponible : 4 812,55 crédits.**
Les trois premières ressources indiquent zéro en base : cela ne démontre pas une absence de facturation fournisseur et leurs réserves restent conservées. La quatrième ressource indique un coût confirmé de 462 crédits, qui remplace sa réservation sans double comptage.

| Envoi UTC | Modèle | Paramètres | Réserve avant envoi | Résultat |
| --- | --- | --- | ---: | --- |
| 09:56:43 | `ideogram/v4` | 1 image, 16:9, Turbo | 8,25 | Réussi à 09:56:56 ; fichier JPEG 1024 × 576 |
| 09:56:57 | `fal-ai/kling-video/o1/standard/image-to-video` | 3 s, image de bibliothèque, aucune résolution configurable | 277,20 | Échec à 09:57:09 : durée refusée |
| 10:11:44 | `decart/lucy-14b` | Durée fixe 5 s, 16:9, même image | 440,00 | Échec à 10:12:24 : Internal Server Error |
| 10:45:59 | `fal-ai/kling-video/o1/standard/image-to-video` | 5 s, même image, depuis HTTPS | 462,00 | Réussi à 10:47:33 ; MP4 1280 × 720 ; coût confirmé 462 |

## Choix et diagnostic avant reprise

Ideogram 4 était le raster texte → image accessible le moins coûteux (8,25), devant FLUX.2 Pro / Krea Turbo (16,50). AuraSR (1,10) est une amélioration d’image et ne convient pas au départ textuel. Les modèles vectoriels et de synchronisation labiale ont été exclus.

Kling O1 Standard à 3 s était estimé à 277,20, devant Lucy-14B (440) et Kling 3 Standard à 5 s (462). La durée était proposée par le catalogue et le [schéma officiel fal.ai](https://fal.ai/models/fal-ai/kling-video/o1/standard/image-to-video/api), mais ce parcours a renvoyé « Duration only support 5 or 10 seconds when no refer image » (`input_value_error`). Le journal confirme une image préparée (`hasFrame: true`). Ne pas conclure que l’image était absente.

Avant la reprise Lucy, vérification du transfert serveur : `VideoApi` retrouve l’image par son identifiant autorisé, lit le stockage et transmet un fichier ; `VideoService` téléverse ce fichier au CDN fournisseur. Le domaine local d’aperçu n’est pas transmis comme frame. Le prix fixe de 440 a été réservé avant l’envoi, après correction de l’estimation qui réutilisait une ancienne durée de 3 s.

Seul le nœud vidéo a été relancé. L’image n’a pas été régénérée. Lucy n’a pas été relancé ; sa cause précise reste inconnue. La reprise Kling à 5 s est documentée ci-dessous. Aucun test réel d’annulation ni relance automatique.

## Ressources conservées

- Image réussie : `01a07626-212f-7313-ba49-4ecd92d3bf2a` ; état persistant 3, coût Avatawork 0.
- Vidéo Kling échouée : `01a07626-5876-716a-822e-7be4c946d2a2` ; état 4, coût Avatawork 0, erreur de valeur d’entrée.
- Vidéo Lucy échouée : `01a07633-e58c-7229-b80c-4168ba2cd2a5` ; état 4, coût Avatawork 0, Internal Server Error.

L’image et les journaux sont conservés dans le projet de recette. Les allers-retours Studio Image et bibliothèque n’ont déclenché aucune nouvelle génération.

## Reprise HTTPS — durée Kling corrigée

À la demande de l’utilisateur, nouvelle recette sur `https://avatawork.localhost` : domaine accessible dans Chrome, session authentifiée et aperçus image lisibles. Le constat précédent de configuration défaillante est remplacé par ce contrôle positif sur l’origine correcte.

Avant envoi : Kling O1 Standard, même image initiale de bibliothèque, **5 secondes**, coût affiché du nœud **462 crédits**. Réserve supplémentaire inscrite avant lancement du seul nœud vidéo. Cumul réservé : **1 187,45 crédits** ; disponible hors réserves : **4 812,55 crédits**. Cette reprise corrige la durée explicitement refusée lors du premier essai. Aucune régénération image.

Résultat de la reprise : vidéo `01a07653-425c-739f-8765-5ac1a99adcb2`, état persistant 3, coût enregistré 462. Lecture réelle dans Canva (durée mesurée 5,041667 s, aucune erreur média), ouverture dans Studio Vidéo, puis sélection du même identifiant par Vidéo source → Bibliothèque. Aucun appel fournisseur lors de ces allers-retours. Les médias et la durée de 5 s sont conservés après rechargement.
