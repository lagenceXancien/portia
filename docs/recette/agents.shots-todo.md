# Captures à prendre pour le cahier « Agents »

Clés `shot` de `docs/recette/agents.json` (10 captures). Adresse de départ : https://recette.avatawork.com/app/chat (en local : https://avatawork.localhost/app/chat, jamais http://localhost). Interface en français, fenêtre large (au moins 1 280 px) sauf mention contraire, thème clair, compte membre de « L'Agence X » (Testeur2). Cadrer sur la zone utile, sans la barre du navigateur, et flouter noms de clients et adresses e-mail.

Les captures du 10/10 ont été prises sur la version 5.0.0 (pied de page « Version 5.0.0 », bouton fantôme en haut à droite, ligne « Utilise : L'Agence X (production) »). Si la préversion tourne en 5.1, toutes sont à refaire : la barre de gauche porte maintenant le bouton « Mode privé » à côté du « + », et la ligne « Utilise : » liste les connecteurs de la personne. La clé 5.5 n'est plus utilisée (retirer son entrée de `agents.shots.json`) ; la clé 7.2 est nouvelle.

Colonne « Coût » en crédits de l'espace, partagés avec les autres testeurs. Repères : un petit travail de texte ≈ 40 à 100 crédits ; une image Seedream 4.5 ≈ 44 ; une réponse du Chat seul ≈ 5. Total de la série ≈ 200 à 400 crédits si l'on réutilise un même travail pour 4.3 et 5.1.

| Clé | Écran à capturer | Coût |
| --- | --- | --- |
| 1.1 | Accueil du Chat avec les pastilles d'Agents | 0 |
| 1.2 | Menu « + » ouvert sur le sous-menu « Agent » | 0 |
| 1.4 | Bloc de travail d'un Agent terminé, avec livrable | 40 à 100 |
| 2.1 | Puce de l'Agent et molette de mode à côté du « + » | 0 |
| 2.3 | Carte « Autoriser cette action ? » (puis refuser) | 20 à 60 (l'image, 44, n'est pas dépensée si l'on refuse) |
| 2.6 | Carte « Plan » prête pour décision | 40 à 100 (ne pas approuver) |
| 4.3 | File d'attente et bouton de destination pendant un travail | 40 à 70 (arrêter après la capture) |
| 5.1 | Panneau « Travail » ouvert sur « Suivi » | 0 de plus si pris pendant le travail de 4.3 |
| 6.1 | Carte de routine « à activer » (puis annuler) | 5 à 20 |
| 7.2 | Page d'un connecteur : « Autorisations des outils » | 0 |

## 1.1 Accueil et pastilles d'Agents

1. Menu de gauche › « Chat », puis « + » en haut de la barre de gauche › « Nouvelle conversation ».
2. Ne pas choisir d'assistant, ne pas activer le mode privé (les pastilles disparaissent dans les deux cas).
3. Attendre une seconde que le texte gris du champ commence à s'écrire (« @NomAgent … »).
4. Survoler la première pastille pour montrer l'info-bulle « Nom · rôle ».
5. Cadrer titre « Discuter avec l'IA », pastilles et champ de saisie.

## 1.2 Menu « + » › « Agent »

1. Écran vide du Chat.
2. Cliquer sur le « + » à gauche du champ, puis sur la ligne « Agent » (sous-titre « Automatique · … »).
3. Le sous-menu doit montrer « Automatique » avec « Le chat fait appel à un Agent quand il faut agir. » et les Agents avec leur description.
4. Idéalement, un connecteur est relié au compte de test pour qu'au moins un Agent affiche « Utilise : NomDuConnecteur ». Si « Utilise : L'Agence X (production) » apparaît encore, ne pas capturer : le signaler.
5. Ne rien sélectionner. Cadrer le menu ouvert et le champ de saisie.

## 1.4 Bloc de travail d'un Agent terminé

1. Nouvelle conversation, « + » › « Agent » › « Rapports (OpenAI) ».
2. Saisir : « Rédige en 5 lignes une présentation d'agence de communication pour un site web, ton chaleureux. » Envoyer (cliquer sur « Lancer » si une carte de budget apparaît).
3. Attendre « N étapes traitées » et « Terminé ».
4. Déplier « Ma consigne pour … ».
5. Cadrer de la passation du Chat jusqu'à la phrase « C'est fait : … », avec la carte du livrable, la durée et les crédits à droite de la ligne de l'Agent et le badge « … s'en occupe ».

## 2.1 Puce et molette de mode

1. Écran vide, « + » › « Agent » › « Studio vidéo » (il propose les quatre crans).
2. À droite du « + » : la puce au nom de l'Agent et la molette.
3. Survoler la molette pour afficher l'aide, la laisser sur « Demander mon accord ».
4. Ne rien envoyer. Cadrer la ligne du « + » avec la puce et la molette.

## 2.3 Carte « Autoriser cette action ? »

1. « Studio vidéo », molette sur « Demander mon accord ».
2. Saisir : « Crée une image carrée d'une tasse de café fumante sur une table en bois. » Envoyer.
3. Attendre (environ une minute) la carte avec « Coût estimé : environ N crédits » et le bouton « Autoriser » à flèche.
4. Capturer la carte avec la ligne d'état « Studio vidéo attend votre autorisation ».
5. Ouvrir la flèche › « Refuser » › « Refuser » pour ne pas dépenser l'image, puis « Arrêter » le travail.

## 2.6 Carte « Plan »

1. « Studio vidéo », molette sur le dernier cran « Planifier d'abord » (l'icône de la puce devient une liste cochée).
2. Saisir : « Propose le plan d'un message de bienvenue de 5 lignes pour un nouveau client. » Envoyer.
3. Répondre aux trois questions (une réponse proposée chacune, puis « Continuer »).
4. Capturer la carte « Plan — Prêt pour votre décision » avec « Approuver » et sa flèche, et la phrase du Chat « Voici le plan de Studio vidéo… ». Pas de bouton « Ouvrir » attendu, sauf si l'Agent a déposé un fichier de plan.
5. Ne pas approuver. Remettre la molette sur « Demander mon accord » ensuite.

## 4.3 File d'attente pendant un travail

1. Lancer : « Rédige un texte de 400 mots sur le métier de community manager, avec un titre et trois intertitres. »
2. Pendant le travail, écrire « Merci, et résume tout en une phrase. » et envoyer avec la destination par défaut « Après le travail ».
3. Capturer « File d'attente (1) » au-dessus du champ, l'élément « Chat après le travail » et le bouton de destination ouvert (« Après le travail », « Préciser à l'Agent », « Chat »).
4. Enchaîner tout de suite la capture 5.1, puis « Arrêter » › « Arrêter ».

## 5.1 Panneau « Travail »

1. Pendant le travail de 4.3, fenêtre d'au moins 1 280 px, interrupteur « Suivre les agents » allumé : le panneau s'ouvre seul à droite.
2. Capturer l'onglet « Suivi » avec les cinq onglets (Suivi, Tâches, Livrables, Sources, Routines) et les pastilles d'Agent de l'en-tête du panneau.

## 6.1 Carte de routine « à activer »

1. Dans la conversation de 1.4 (un Agent y a rendu un texte), saisir : « Refais ce texte chaque lundi à 9 h. » Envoyer.
2. Attendre la carte : nom, état « à activer », travail, rythme « Chaque semaine · à partir du … », champ « Budget par exécution », boutons « Activer », « Annuler », « Personnaliser dans Routines ».
3. Vérifier que l'Agent nommé est bien celui qui a rendu le texte (le 09/10 la carte nommait « Analyste marché ») : sinon capturer quand même et le signaler.
4. Capturer, puis cliquer sur « Annuler ».

## 7.2 Page d'un connecteur

1. Menu du compte › « Paramètres » › « Connecteurs ». Ouvrir un connecteur de « Vos connecteurs » (le relier d'abord si besoin ; la connexion passe par la page du service, à faire par la personne elle-même).
2. Faire défiler jusqu'à « Autorisations des outils » : au moins un outil sur chacun des trois choix si possible (« Toujours autoriser », « Nécessite une approbation », « Ne jamais autoriser »), en survolant un bouton pour son info-bulle.
3. Cadrer le titre de la section, sa phrase « Choisissez quand l'IA est autorisée à utiliser ces outils. » et le bouton de rafraîchissement à droite.
4. Remettre les réglages comme avant après la capture.
