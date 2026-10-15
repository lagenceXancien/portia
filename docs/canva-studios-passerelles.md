# Lot 6 — Passerelles Canva / Studios Image et Vidéo

État vérifié le 5 septembre 2026, branche `refonte/styles`.

## Parcours existants avant modification

| Sens | Parcours disponible | Limite |
| --- | --- | --- |
| Canva → bibliothèque | `saveOutputToLibrary` enregistre le titre et les métadonnées de la ressource, puis la rattache au dossier si nécessaire. | Aucun raccourci direct vers un Studio dans le résultat Canva. |
| Bibliothèque → Studio | `images.twig` ouvre `/app/imagine/{id}` ; `videos.twig` ouvre `/app/video/{id}`. | Étape intermédiaire pour retrouver la sortie. |
| Studio → Canva | Dans Canva, ajouter Image source ou Vidéo source, ouvrir Bibliothèque, choisir la ressource. `useLibraryImage` / `useLibraryVideo` conservent son identifiant et son URL. | Pas de bouton « Envoyer vers Canva », de choix de projet cible ni de retour automatique. |
| Studio Image → Studio Vidéo | Le Studio Vidéo reçoit `?image={id}` via `attachHandoffImage`, puis retire ce paramètre de l’URL. | Ce mécanisme ne cible pas Canva. |

Sources : `resources/assets/js/app/visual-studio.jsx`, `resources/assets/js/app/imagine.js`, `resources/assets/js/app/video.js`, `resources/views/templates/app/library/images.twig`, `resources/views/templates/app/library/videos.twig`.

## Contrôles existants

`ImagineView.php` et `VideoView.php` résolvent l’identifiant UUID, vérifient le type de média et `Permission::LIBRARY_ITEM_READ`. Une ressource absente ou inaccessible redirige vers le Studio sans prévisualisation. Le raccourci ne doit ni publier la ressource ni modifier ces contrôles.

## Amélioration retenue

Ajouter dans l’onglet Résultat de l’inspecteur Canva un lien vers le Studio correspondant, seulement pour une image ou une vidéo possédant un identifiant de bibliothèque valide. Ouvrir un nouvel onglet pour conserver le Canva et son état. Ne transmettre dans le lien que l’identifiant, sans invite, URL de fournisseur ou contexte du projet.

Le retour Studio → Canva reste le parcours Bibliothèque décrit ci-dessus. Créer un transfert direct vers un projet cible demanderait un parcours distinct (choix du projet, du nœud, permissions et comportement en cas de génération en cours) ; ce n’est pas une passerelle déjà implémentée.

## Validation

Compilation esbuild réussie ; 17 tests JavaScript réussis (exécution, partage, fonctionnalités lourdes et liens Studio) ; build Vite et purge Twig effectués. Rendu des deux liens contrôlé dans Chrome sur les vrais composants avec des ressources de démonstration. Aucune génération payante ni navigation vers une ressource réelle n’a été déclenchée pour ce contrôle.
