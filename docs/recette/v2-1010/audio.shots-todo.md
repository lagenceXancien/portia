# Captures à faire pour le cahier « Musique et voix » (audio.json)

Huit captures, une par clé `shot` du cahier. Chaque ligne dit comment atteindre l'écran, sans lire le cahier.

## Réglages communs

- Site : https://recette.avatawork.com, compte testeur configuré, interface en français (Réglages › Général › Langue).
- Navigateur de bureau, fenêtre d'au moins 1 400 pixels de large (les puces de réglage n'existent qu'à partir de 1 024 pixels), thème clair, zoom 100 %.
- Format de sortie : jpg, nom `audio-<clé>.jpg` (exemple `audio-1.1.jpg`), dans `docs/recette/shots/`. Même cadrage que les captures `video-*.jpg` existantes.
- Masquer le solde de crédits s'il apparaît à l'écran. Aucune capture n'a besoin de données personnelles ni de la voix d'une vraie personne.
- Une seule capture consomme des crédits : 3.3 (une musique courte). Les sept autres sont gratuites.
- Les modèles disponibles dépendent du forfait du compte. Pour 2.2 et 2.4, utiliser un compte dont le forfait donne accès à plusieurs modèles audio.

## 1.1 Accueil du studio Musique (gratuit)

1. Menu de gauche, cliquer sur « Musique » (adresse `/app/composer`).
2. S'assurer que le mode atelier est coupé (icône « Mode atelier » en haut à droite non enfoncée) et qu'aucun onglet du haut n'est actif.
3. Capturer l'écran entier : titre « Musique », phrase « Décrivez un morceau, un genre ou une ambiance : le modèle le compose. », onglets « Créations » et « Bibliothèque », icônes du haut à droite, champ de saisie avec sa ligne de puces et la flèche d'envoi grisée.
4. Champ vide, aucun menu ouvert.

## 2.2 Fenêtre « Modes & Modèles » (gratuit)

1. Sur `/app/composer`, outil « Musique », cliquer sur le nom du modèle sous le champ (celui qui porte les deux petites flèches).
2. La fenêtre « Modes & Modèles » s'ouvre. Laisser « Rechercher des modèles » vide.
3. Capturer la fenêtre avec plusieurs cartes visibles. Si une carte est grisée « Mettre à niveau le forfait », la garder dans le cadre.
4. Ne cliquer sur aucune carte avant la capture.

## 2.4 Composeur avec le prix estimé en crédits (gratuit)

1. Sur `/app/composer`, choisir un modèle, la durée la plus courte dans la puce « Durée » (si elle existe).
2. Écrire dans le champ « Musique douce pour un hall d'hôtel ».
3. Ne pas envoyer. Capturer le bas de l'écran : le champ, la ligne de puces (outil, modèle, durée, engrenage) et, à droite, la petite pile de pièces avec le nombre de crédits suivie de la flèche d'envoi active.
4. Si aucun nombre n'apparaît (modèle sans prix ou mode session), ne pas utiliser ce compte pour la capture.

## 3.3 Résultat avec lecteur et actions (consomme des crédits)

1. Reprendre l'état de 2.4 avec le modèle dont l'estimation est la plus basse, durée la plus courte. Relever le nombre affiché.
2. Cliquer sur la flèche d'envoi. Une seule fabrication pour cette capture.
3. Attendre la fin (l'adresse devient `/app/composer/<id>`). Mettre le lecteur en pause.
4. Capturer l'écran entier : lecteur avec onde et durée, description copiable, ligne « Que souhaitez-vous faire ? » avec « Nouveau » et « Remixer ».
5. Ne pas ouvrir de menu. Coût : estimation affichée en 2.4, à relever.

## 4.2 Carte « Musiques » de la Bibliothèque (gratuit, demande une musique existante)

1. Avoir au moins une musique créée (celle de 3.3 convient).
2. Ouvrir `/app/library/compositions` (Bibliothèque, carte « Musiques »).
3. Attendre le chargement des lignes (plus de squelettes gris).
4. Capturer l'écran entier : fil d'Ariane « Bibliothèque », titre « Musiques », « Total N musiques », ligne avec jaquette ou icône de note, titre, date, modèle, crédits, lecteur et bouton « Actions ».

## 5.1 Accueil de l'Isolateur de voix (gratuit)

1. Menu de gauche, cliquer sur « Isolateur de voix » (adresse `/app/voice-isolator`).
2. Ne déposer aucun fichier.
3. Capturer l'écran entier : titre « Isolateur de voix », phrase « Isolez la voix du bruit de fond. », zone « Glissez-déposez ou téléchargez le fichier ici » avec les formats, et la flèche d'envoi (ou le cadenas si le forfait ne l'ouvre pas : le noter dans le nom du fichier).

## 6.1 Liste des voix de « Voix off » (gratuit)

1. Menu de gauche, cliquer sur « Voix off » (adresse `/app/voiceover`, qui renvoie vers `/app/voiceover/voices`).
2. Attendre le chargement des cartes et des échantillons.
3. Capturer l'écran entier : titre « Voix off », filtres, plusieurs cartes avec nom, langues, échantillon à écouter et « Utiliser cette voix ». Garder dans le cadre une carte « Mettre à niveau le forfait » si elle existe.
4. Ne lancer aucun échantillon, ne pas cliquer sur « Clonez votre voix ».

## 7.1 Entrées grisées par le forfait (gratuit, demande un compte au forfait limité)

1. Se connecter avec un compte dont le forfait n'inclut pas la musique ni l'isolateur (par exemple un compte neuf au forfait Free).
2. Dans le menu de gauche, survoler « Musique » ou « Isolateur de voix ». Le cadenas et l'infobulle « Non inclus dans votre forfait » n'apparaissent qu'au survol.
3. Capturer le menu de gauche avec une entrée grisée, son cadenas et son infobulle visibles.
4. Option : ouvrir `/app/composer` avec ce compte et capturer le cadenas qui remplace la flèche d'envoi.
