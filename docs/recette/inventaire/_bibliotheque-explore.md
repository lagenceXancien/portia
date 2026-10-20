Exploration du code de la Bibliothèque (12/10, lecture seule) — à intégrer dans 05-promptkit-bibliotheque.md.

Corrections au cahier : pas de « Charger plus » sur Conversations ; aucun « Lien public » pour un élément de Bibliothèque ; la Corbeille n'existe qu'en mode d'accès strict.

Accueil : cartes selon les outils activés pour l'installation (pas selon le forfait) — Conversations, Documents, Artefacts, Images, Vidéos, Réunions, Voix off, Voix clonées (si clonage activé ; mène à app/voiceover/voices?owner=me), Voix isolées, Classifications, Musiques. 2 colonnes mobile, 3 au-delà.

Listes (25 par paquet) :
- Recherche + tri (Date, Titre) + total sur Conversations, Documents, Artefacts, Réunions, Voix off, Voix isolées, Classifications (masqués sous md). Pas de recherche sur Images, Vidéos, Musiques. Recherche serveur sur titre, texte d'un document, prompt d'un média.
- « Charger plus » seulement sur Images, Vidéos, Musiques ; ailleurs défilement.
- Conversations : titre, date, pastille « Agent », épingle ; menu Modifier, Épingler, Lier à un dossier, Supprimer.
- Documents : icône du modèle PromptKit ; Ouvrir dans l'éditeur, Lier à un dossier, Supprimer ; Corbeille : Restaurer, Supprimer définitivement.
- Artefacts : format, taille, date ; Ouvrir dans Canvas (si la conversation existe), Supprimer.
- Réunions : date · langue · durée ; Modifier, Ouvrir dans l'éditeur, Résumer, Actions à faire, Compte rendu, Email de suivi (créent ou retrouvent un document), Lier à un dossier, Supprimer.
- Voix off, Voix isolées, Classifications : titre, date.
- Musiques : vignette, modèle, crédits, lecteur avec forme d'onde.
- Images : grille, pastille « N images » pour un lot ; Vidéos : lecture muette au survol.
Menu des médias (Images, Vidéos, Musiques, Voix off, Voix isolées) : Ouvrir dans le studio, Renommer, Télécharger (une image d'un lot), Copier l'image, Télécharger l'image de couverture, Animer en vidéo / Reprendre le montage / Monter en vidéo / Dans N montages (si Vidéo activé), Lier à un dossier, Partager, Marquer comme lu/non lu, Ouvrir dans un nouvel onglet, Supprimer. Navigation clavier (flèches, Début, Fin, Échap). Nom de fichier = titre (160 car.).
Lier à un dossier : champ Titre obligatoire prérempli, recherche de dossier (100 max, actifs), bouton « Dossiers ».
Partage « Qui a accès » : Lire / Modifier / Commenter (documents) pour l'espace ; + Gérer pour un invité. Lire = lire, télécharger, utiliser ; Modifier = renommer ; Gérer = partager, supprimer, communauté ; Propriétaire = restaurer, purger, transférer. Bandeau accès Admin audité, droits hérités du dossier, membres invités, « Partager avec la communauté » (images et vidéos, niveau Gérer), « Transférer la propriété ». Conversation contenant des passages internes non partageable.
Mode d'accès : souple (défaut) = vos créations + celles partagées avec tout l'espace, une invitation seule ne fait pas apparaître l'élément, pas de Corbeille ; strict = invitations et héritage comptent, Corbeille (30 jours, écran seulement pour Documents).
Lot : seule la sélection pour un montage (Images, Vidéos, 30 max). Pas de suppression ni partage en lot. Musique/voix off ne vont pas au montage depuis la Bibliothèque.
Mode privé : listes limitées aux créations de la session, aucune phrase d'explication, pas d'« Enregistrer » ici.

Écarts :
1. Total des Documents compte tous les types (CountItemsRequestHandler.php:46-58) ; total ignore Corbeille et Montages.
2. Sans « Charger plus », une liste dont le 1er paquet tient à l'écran ne charge jamais la suite (7 listes).
3. Supprimer/Épingler affichés sans regarder les droits (Conversations, Documents, Réunions, Classifications).
4. Musiques, voix off, voix isolées : droits d'invitation sans effet sur le menu.
5. En mode strict, « définitivement » affiché alors que l'élément part en corbeille sans écran de restauration (sauf Documents).
6. Transfert de propriété et retrait d'invité sans confirmation ni notification.
7. Basculer le mode privé ne recharge pas la liste ; « Marquer comme non lu » sans effet visible.
8. Titre de liaison prérempli possiblement avec l'identifiant technique.
9. Textes : « N images », « Image 1 » en dur ; messages serveur communauté en anglais ; langue en valeur brute ; Voix off nommée « Discours » ; total des voix off parle de « transcriptions » ; titre « Image » au singulier ; « Total de » vs « Total » ; fautes source « and and », « documment ».
