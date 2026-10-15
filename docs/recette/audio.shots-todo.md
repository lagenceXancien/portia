# Captures à faire pour le cahier « Musique et voix » (audio.json)

Sept captures, une par clé `shot` du cahier. Chaque ligne dit comment atteindre l'écran, sans lire le cahier, et ce que la capture coûte.

## Réglages communs

- Site : https://recette.avatawork.com, compte testeur membre de « L'Agence X », interface en français (menu du compte › Paramètres › Général › Langue).
- Navigateur de bureau ordinaire (pas une Chrome pilotée à distance : le 09/10, le lecteur audio y restait sur l'indicateur de chargement), fenêtre d'au moins 1 400 pixels de large (les puces de réglage n'existent qu'à partir de 1 024 pixels), thème clair, zoom 100 %.
- Format de sortie : jpg, nom `audio-<clé>.jpg` (exemple `audio-1.1.jpg`), dans `docs/recette/shots/`. Même cadrage que les captures `video-*.jpg`.
- Masquer le solde de crédits et les noms de collègues réels s'ils apparaissent. Aucune capture n'a besoin de la voix d'une vraie personne.
- Coût total : 5,5 crédits (une seule capture payante, 3.3 : une musique « Musique Standard » de 15 s, coût mesuré le 09/10). Les six autres sont gratuites. Relever le solde (Facturation › Utilisation) avant et après 3.3.
- Voix off est coupée sur la préversion : plus de capture 6.1.
- Les captures existantes (`audio.shots.json`, prises le 09/10) portent les mêmes clés. Elles restent utilisables si l'écran n'a pas changé ; à refaire en priorité : 3.3 et 4.2 (lecteur en chargement), à vérifier : 2.4 (doit montrer l'absence de prix, c'est voulu).

## 1.1 Accueil du studio Musique (gratuit)

1. Menu de gauche, rubrique « Applications », cliquer sur « Musique » (adresse `/app/composer`).
2. Mode atelier coupé (icône « Mode atelier » en haut à droite non enfoncée), aucun onglet du haut actif, aucune musique ouverte.
3. Modèle « Musique Standard », outil « Musique ».
4. Capturer l'écran entier : titre « Musique », phrase « Décrivez un morceau, un genre ou une ambiance : le modèle le compose. », onglets « Créations » et « Bibliothèque », icônes du haut à droite, champ vide (« Décrivez la musique instrumentale à composer... ») avec les puces « Musique », « Musique Standard », « Durée » et la flèche d'envoi grisée.

## 2.2 Fenêtre « Modes & Modèles » (gratuit)

1. Sur `/app/composer`, outil « Musique », cliquer sur le nom du modèle sous le champ (deux petites flèches).
2. La fenêtre « Modes & Modèles » s'ouvre. Laisser « Rechercher des modèles » vide.
3. Capturer la fenêtre avec toutes les cartes de musique visibles (Musique Standard, Musique HQ, Google Lyria…). Garder dans le cadre une carte pâle « Mettre à niveau le forfait » s'il y en a une.
4. Ne cliquer sur aucune carte avant la capture.

## 2.4 Composeur prêt à envoyer, sans prix affiché (gratuit)

1. Sur `/app/composer`, outil « Musique », modèle « Musique Standard », puce « Durée » sur « 15s ».
2. Écrire dans le champ « Musique douce pour un hall d'hôtel ».
3. Ne pas envoyer. Capturer le bas de l'écran : le champ, la ligne de puces (Musique, Musique Standard, 15s, engrenage) et la flèche d'envoi active, sans pile de pièces à sa gauche.
4. Si une pile de pièces et un nombre apparaissent, capturer quand même et le signaler : un prix a été donné aux modèles de musique depuis le 11/10, le cahier (2.4) est alors à reprendre.

## 3.3 Résultat avec lecteur et actions (5,5 crédits)

1. Reprendre l'état de 2.4, onglet « Créations » fermé. Relever le solde.
2. Cliquer sur la flèche d'envoi. Une seule fabrication pour cette capture.
3. Attendre la fin (l'adresse devient `/app/composer/<id>`). Attendre que l'onde et la durée s'affichent, puis lancer et mettre en pause la lecture.
4. Capturer l'écran entier : lecteur avec onde et durée, icône de téléchargement, description copiable, ligne « Que souhaitez-vous faire ? » avec « Nouveau » et « Remixer ».
5. Si le lecteur reste sur l'indicateur de chargement dans un navigateur ordinaire, capturer cet état, le nommer `audio-3.3-chargement.jpg` et le signaler (constat du 09/10 confirmé).
6. Ne pas supprimer cette musique : elle sert à 4.2.

## 4.2 Page « Musiques » de la Bibliothèque (gratuit, demande la musique de 3.3)

1. Ouvrir `/app/library/compositions` (Bibliothèque, carte « Musiques »).
2. Attendre le chargement des lignes (plus de blocs gris) et de l'onde du lecteur.
3. Capturer l'écran entier : lien « Bibliothèque », titre « Musiques », « Total N musiques », en-têtes « Musique » et « Audio », la ligne avec icône, titre, date, modèle, crédits, lecteur et bouton « Actions ».
4. Laisser visibles le nom du modèle et le coût tels qu'ils s'affichent (le 09/10 : « Music Generator » et « 5.4999999945 crédits ») : la capture sert de preuve.

## 5.1 Accueil de l'Isolateur de voix, envoi verrouillé (gratuit)

1. Menu de gauche, cliquer sur « Isolateur de voix » (entrée pâle ; adresse `/app/voice-isolator`).
2. Ne déposer aucun fichier.
3. Survoler le cadenas en bas à droite pour afficher l'infobulle « Améliorez votre forfait ».
4. Capturer l'écran entier : titre « Isolateur de voix », phrase « Isolez la voix du bruit de fond. », zone « Glissez-déposez ou téléchargez le fichier ici » avec les formats, et le cadenas avec son infobulle.

## 7.1 Entrée grisée par le forfait (gratuit)

1. Sur n'importe quelle page de l'application, rubrique « Applications » du menu de gauche dépliée.
2. Survoler « Isolateur de voix » : la ligne reprend sa couleur, le cadenas et l'infobulle « Non inclus dans votre forfait » apparaissent.
3. Capturer le menu de gauche avec l'entrée survolée, son cadenas et son infobulle, et au moins une entrée normale (« Musique ») pour comparer.
