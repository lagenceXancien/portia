# Captures à faire pour le cahier « Studio Vidéo » (video.json, version du 11/10)

Dix captures, une par clé `shot` du cahier. Chaque section dit comment atteindre l'écran sans lire le cahier, quoi cadrer et ce que cela coûte.

## Réglages communs

- Site : https://recette.avatawork.com, compte testeur membre de « L'Agence X », interface en français (Réglages › Général › Langue).
- Navigateur de bureau, fenêtre d'au moins 1 400 pixels de large (les puces de réglage n'existent qu'à partir de 1 024 pixels), thème clair, zoom 100 %. Mode privé coupé.
- Format de sortie : jpg, nom `video-<clé>.jpg` (exemple `video-1.1.jpg`), dans `docs/recette/shots/`. Même cadrage que les captures `chat-*.jpg` existantes.
- Masquer le solde de crédits s'il apparaît à l'écran, et tout nom de collègue réel.
- **Coûts.** Une seule capture consomme une génération vidéo : 5.2. Elle coûte cher (une Seedance 2.0 Fast 480p de 4 s était estimée à 479 crédits le 09/10) : choisir le modèle dont l'estimation est la plus basse et demander l'accord de l'équipe de recette avant. Les captures de l'éditeur (7.2, 7.3, 7.7, 7.8) sont gratuites si l'on part d'images déjà présentes dans la Bibliothèque : le rendu d'un montage ne coûte aucun crédit. S'il n'y a pas au moins deux images, en créer deux dans le Studio Image avec le modèle le moins cher (faible coût, quelques dizaines de crédits).
- Changement de clés par rapport à la version du 10/10 : les clés 1.4, 3.2 et 3.4 n'ont plus de capture, la capture du Chat passe de 7.1 à 8.1, et 7.2, 7.3, 7.7, 7.8 sont nouvelles (éditeur de montage). Le fichier `video.shots.json` est à refaire après les captures.
- Ordre conseillé : 1.1, 2.1, 3.3, 5.1, 8.1 (gratuites) ; puis 7.2, 7.3, 7.7, 7.8 (montage, gratuites) ; 5.2 en dernier, seulement avec accord.

## 1.1 Accueil du Studio Vidéo (aucun coût)

1. Menu de gauche, section « Applications », cliquer sur « Vidéo » (adresse `/app/video`), puis « Nouvelle vidéo ».
2. Mode atelier coupé, aucun onglet du haut actif, panneau Réglages fermé.
3. Capturer l'écran entier : titre « Vidéo », phrase « Utilisez votre imagination pour créer des vidéos incroyables. », onglets du haut, champ « Tapez une invite ici... » avec ses puces et, si elle s'affiche, la rangée de modèles de départ.
4. Champ vide, aucun menu ouvert.

## 2.1 Fenêtre « Modes & Modèles » (aucun coût)

1. Sur `/app/video`, cliquer sur le nom du modèle sous le champ (celui qui porte deux petites flèches).
2. Laisser « Rechercher des modèles » vide.
3. Capturer la fenêtre avec plusieurs cartes. S'il existe des modèles grisés « Mettre à niveau le forfait », en garder au moins un dans le cadre.
4. Ne pas cliquer sur une carte avant la capture.

## 3.3 Bloc Cinéma (aucun coût)

1. Sur `/app/video`, cliquer sur l'engrenage à droite des puces (infobulle « Afficher les options liées au modèle »).
2. Descendre jusqu'au bloc « Cinéma », activer l'interrupteur.
3. Onglet « Caméra » : choisir « Travelling » dans la colonne des mouvements.
4. Capturer le bloc avec ses onglets (« Setup », « Caméra », « Look », « Palette », « Lumière ») et les colonnes. Ne pas cliquer sur « Confirmer » avant.
5. Si le bloc manque, choisir un modèle de l'outil « Créer » (le Cinéma n'existe pas pour un modèle sans invite).

## 5.1 Composeur avec le prix estimé (aucun coût)

1. Sur `/app/video`, choisir le modèle dont l'estimation est la plus basse.
2. Puce de durée : valeur la plus courte. Puce de résolution : la plus basse si elle existe.
3. Écrire : « Un plan large d'un marché de Treichville au lever du jour, lumière douce, caméra fixe. »
4. Ne pas envoyer. Capturer le bas de l'écran : champ, ligne de puces (modèle, réglages, style, engrenage) et, à droite, la pile de pièces avec le nombre de crédits puis la flèche d'envoi.
5. Si aucun nombre n'apparaît, noter le cas et ne pas utiliser ce compte pour la capture.

## 5.2 Écran « Génération de la vidéo... » (coût élevé : une vraie génération, plusieurs centaines de crédits)

1. Accord de l'équipe de recette d'abord. Reprendre l'état de 5.1.
2. Cliquer une seule fois sur la flèche d'envoi. Cette génération sert aussi de plan pour les captures de montage si elle arrive avant elles.
3. Capturer dès que l'écran affiche « Génération de la vidéo... » avec « Cela peut prendre un moment. Vous pouvez quitter cette page. ». Si la barre et « Votre vidéo est en cours (... % terminé). » s'affichent, la capture est meilleure avec elles.
4. Laisser la génération se terminer.

## 7.2 Vue d'ensemble de l'éditeur de montage (aucun coût)

1. Studio Vidéo, onglet « Créations », bouton « Images » : survoler une vignette et cocher le rond « Choisir pour un montage » sur trois images (ou deux images et une vidéo).
2. Dans la barre « 3 créations choisies », cliquer sur « Monter en vidéo ». L'éditeur s'ouvre (onglet « Retoucher le montage »).
3. Cliquer sur « Médias » dans le rail de gauche pour ouvrir le panneau de droite.
4. Placer la tête de lecture au milieu du deuxième plan, film en pause.
5. Capturer l'écran entier : rail à gauche, scène au centre avec le badge « Aperçu en direct », ligne de temps avec ses pistes, panneau « Médias » à droite, barre du haut avec « Rendre le film ».

## 7.3 Section Transitions (aucun coût)

1. Dans le même montage, cliquer sur « Transitions » dans le rail.
2. Cliquer sur un losange entre deux plans de la ligne de temps (il devient sélectionné), sans changer la transition.
3. Capturer la scène, la ligne de temps avec le losange visible et le panneau des tuiles de transitions (« Coupe franche », « Fondu enchaîné », « Par le noir »…).

## 7.7 Film rendu (aucun coût : le rendu est gratuit)

1. Dans le même montage, ajouter un titre (« Texte » › « Ajouter un titre », texte « Collection Lagune ») pour que l'image soit parlante.
2. Cliquer sur « Rendre le film », attendre « Nouvelle version prête. » (compter quelques minutes).
3. Menu « ... » ouvert, ou panneau Détails ouvert sur « Analyses » (Version, Durée, Plans, Format) : choisir l'un des deux.
4. Capturer l'écran avec le bouton du haut devenu « Rendre une nouvelle version » et l'indication de version.
5. Si le serveur répond « Le montage n'est pas disponible sur ce serveur. », noter le cas et ne pas produire la capture.

## 7.8 Brouillons dans la Bibliothèque (aucun coût)

1. Ouvrir un second montage avec « Monter en vidéo » sur une seule image, déplacer un plan, attendre « Brouillon enregistré à ... », fermer l'onglet sans rendre.
2. Aller dans Bibliothèque › Vidéos, onglet « Montages ».
3. Capturer la zone « Brouillons » avec la carte « Jamais rendu · 1 plan » et, si possible, le film rendu de 7.7 en dessous.
4. Deuxième cadrage facultatif : la fenêtre « Supprimer ce montage » ouverte (corbeille de la carte), avant de cliquer sur « Annuler ».
5. Après la capture, supprimer le brouillon de test (« Supprimer ce montage », confirmer).

## 8.1 Mode Vidéo dans le Chat (aucun coût)

1. Ouvrir le Chat (menu de gauche), nouvelle conversation, champ vide.
2. Cliquer sur « + » (infobulle « Ajouter et choisir »), puis « Mode Studio », puis « Mode Vidéo ».
3. Attendre la ligne de puces du Studio dans la zone de saisie (modèle, réglages, style, prix en crédits).
4. Ne rien envoyer. Capturer la zone de saisie avec la pastille « Vidéo » et la ligne de puces.
5. Si « Mode Studio » est absent du menu « + », le forfait n'inclut pas la génération de médias dans le Chat : le noter.
