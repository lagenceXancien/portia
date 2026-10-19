# Constats produit relevés pendant la préparation de la recette (08/10/2026)

Relevés sur recette.avatawork.com avec le compte Testeur2, neuf, puis invité dans « l'Agence X ». À trier dans le backlog produit. Ce ne sont pas des étapes de recette.

## Arrivée d'un compte neuf
- Aucun onboarding : un compte neuf arrive directement sur un Chat vide, dans un espace « Personal » au forfait Free, sans explication de l'espace, du forfait ni de ce qui est fermé.
- Image, Vidéo, Musique et Isolateur de voix sont grisés, Canva porte un cadenas, sans message qui dise pourquoi ni comment les ouvrir.
- Le bandeau rouge « Votre adresse e-mail n'est pas vérifiée. Cliquez ici » envoie probablement un e-mail : sans boîte de réception, le compte reste bloqué.

## Invitations
- L'invitation n'accepte qu'une adresse e-mail. Il n'existe aucun lien à copier dans l'écran « Équipe » : sans boîte de réception, il faut retrouver l'identifiant de l'invitation à la main.
- L'acceptation refuse un compte dont l'adresse n'est pas vérifiée. Sur recette la règle de vérification est « aucune », donc personne ne peut vérifier son adresse. Contournement du 08/10 : `is_email_verified = 1` posé en base sur le VPS pour testeur2@lagencex.com (testeur1@lagencex.com est resté à 0).
- Le toast de refus d'invitation (« Cette invitation a été envoyée à … Connectez-vous avec cette adresse ») est clair, mais n'apparaît qu'une fois connecté avec un autre compte.

## Affichage
- Après chaque navigation, les icônes s'affichent quelques secondes en carrés vides avant que la police d'icônes soit chargée (observé après acceptation d'invitation et sur la page Espace de travail).

## Équipe de recette
- Le 08/10, la liste de l'équipe de « l'Agence X » est passée de 5 membres à 3 : « RAG ACL Test » et « Audit Microsoft temporaire » ne sont plus listés. À confirmer comme voulu.

## Défauts probables relevés dans le code par les rédacteurs des cahiers (non vérifiés à l'écran, à confirmer en recette)

### Chat
- Aucune estimation de coût avant l'envoi d'un message texte, et pas de bouton « Ajouter des crédits » sur un refus du Chat (seulement pour un Agent bloqué par son budget).
- Canvas et Toile cohabitent dans les libellés (« Ouvrir dans Canvas » et « Modifier dans la Toile »). « Plan » est traduit « Planifier » côté Agent.
- La fenêtre de suppression change de titre selon l'entrée : « Supprimer la conversation » depuis le menu de la conversation, « Supprimer l'élément » depuis « Récents ».
- Le bouton « Réessayer » n'apparaît que sur une réponse restée vide à la réouverture, pas juste après une coupure réseau.

### Bibliothèque
- Les conversations sont toujours réordonnées côté navigateur (épinglées puis activité récente) : le tri par titre ou par date croissante peut être sans effet. L'entrée « Par défaut » du tri est masquée.
- Sur une liste de 25 ou 50 éléments, « Charger plus » peut renvoyer une page vide et masquer la liste.
- Une liste n'a aucun traitement d'erreur : sans réseau, elle peut rester en cases grises.
- Supprimer une image avec la corbeille active l'y envoie, mais la fenêtre annonce une suppression définitive et il n'existe pas d'écran de corbeille pour les images.
- La fenêtre « Lier à un dossier » tutoie (« Crée un dossier… ») alors que le reste de l'application vouvoie. La page Voix off parle de « discours » et de « transcriptions ».
- Le bouton « Sélectionner » du partage n'apparaît qu'au survol (invisible sur téléphone). La barre de recherche et de tri est masquée sous la largeur tablette.

### Studios Image et Vidéo
- Après un « Remixer » (Image), le style pourrait s'appliquer deux fois (le texte du style est déjà dans la consigne stockée).
- Changer de modèle remet les réglages à zéro et retire les images ajoutées, sans avertissement. Les épingles et le dernier modèle sont gardés dans le navigateur, pas dans le compte.
- Deux textes probablement restés en anglais : l'onglet « Setup » du Cinéma et le mot « maximum » dans « Vos images générées ». Libellés trompeurs : « Invite négatif » (sans e), « Modes & Modèles » pour la fenêtre des moteurs, « Améliorer » qui désigne deux fonctions.
- La suppression d'un style se fait sans confirmation.

### Agents
- Plusieurs libellés repris de l'ancienne documentation n'ont pas été retrouvés dans la traduction : à contrôler à l'écran (« Ajouter et choisir », « Calcul du coût… », « Vous avez épuisé vos crédits », onglets de la page Routines).

## Points d'utilité à préciser avec l'équipe produit (les cahiers l'écrivent honnêtement)
- Documents ou Artefacts : quelle différence d'usage ? Usage réel de « Marquer comme non lu ».
- À quoi servent les cartes Classifications et Voix isolées en agence ? Ce que fait « nourrir le contexte IA » dans « Lier à un dossier ».
- Connecteurs listés sous « Utilise : » dans le Chat ; critères du Chat pour confier un travail à un Agent ; ce que l'administration bloque encore en « Accès complet » ; nombre de travaux simultanés ; jusqu'où l'Agent lit le dossier de travail.
- Outils vidéo « Mouvement », « Synchronisation labiale », « Échanger », « Son » ; avis « Utile » / « Un problème » ; lien public d'une conversation ; « Ancienne recherche web » et « Ancienne lecture web ».

## Constats vus à l'écran pendant les captures (09/10, compte Testeur2 dans « l'Agence X »)

### Agents
- Les descriptions des Agents affichent encore « (essai t20) » et « Utilise : L'Agence X (production) » : des libellés de test visibles par les membres.
- Avec « Studio vidéo » en mode « Demander mon accord », une demande d'image a démarré directement (99 crédits comptés) : aucune carte « Autoriser cette action ? » n'est apparue. À confirmer si l'action est autorisée d'avance pour cet Agent.
- « Rapports (Claude) » est proposé dans la liste mais répond qu'il ne peut pas créer d'images.
- Mode par défaut d'un Agent : « Décider pour moi » pour Rapports (Claude), « Demander mon accord » pour Studio vidéo : pas uniforme.
- Carte de routine après « Refais ce texte chaque lundi à 9 h. » : elle est attribuée à « Analyste marché » (le texte venait de Rapports) et propose un budget par exécution de 605 crédits, pour un texte de 400 mots qui avait coûté 55 crédits.
- Un travail court de rédaction (texte de 400 mots) a coûté 55 crédits, et le Chat a signalé « Chat · envoi à vérifier » sur le message mis en file d'attente.

### Studios et crédits
- Studio Vidéo : l'estimation par défaut de Seedance 2.0 est de 4,99 k crédits, soit plus que le solde de l'espace (environ 1 k). Seedance 2.0 Fast en 480p et 4 s reste à 479 crédits, et l'option « sans audio » ne change pas l'estimation affichée.
- Studio Image : GPT Image 2 est le modèle par défaut à 160 crédits l'image, alors que Krea 2 Medium Turbo coûte 16,50.
- Solde de l'espace de recette : 3 000 crédits par mois, 64 % déjà utilisés le 09/10 (environ 1,07 k restants avant les essais).

### Comportement
- Le premier clic après la fermeture d'une fenêtre ou après un chargement de page n'est parfois pas pris en compte (menus, puces) : il faut cliquer deux fois. Une génération lancée juste après l'ouverture du Studio n'est pas toujours envoyée.
- Le panneau « Travail » reste ouvert d'une conversation à l'autre.

## Routines (défauts probables relevés dans le code, non vérifiés à l'écran)
- Le « + » du menu › « Routine » ouvre le formulaire de création d'une Veille, pas celui d'une routine d'Agent.
- L'entrée de menu « Routines » est masquée si le forfait n'a pas la Veille, alors que la page accepte les routines d'Agent seules.
- Avec les notifications coupées, un échec de routine n'est plus signalé, alors que l'écran promet le contraire. Le toast « Le résultat vous sera envoyé » est alors faux.
- Une routine proposée par le Chat ne contrôle pas « Chaque heure » ni le budget maximum de l'Agent. Budget par défaut différent : 1 fois l'estimation (carte du Chat) contre 3 fois (formulaire). Une routine du Chat expire à 90 jours par défaut, celle du formulaire à un an.
- Sur petit écran, les colonnes « État » et « Prochaine exécution » sont masquées : on ne voit pas qu'une routine est en pause.
- Le formulaire prérempli depuis la carte du Chat ne reprend pas la date de fin. Retirer le dossier supprime en silence un déclencheur lié au dossier.
- « Lancer une fois maintenant » reste proposé sur une routine en pause ou terminée. L'historique ne se rafraîchit pas seul.
- « Aucune exécution pour l'instant » renvoie à « Lancer maintenant », le menu dit « Lancer une fois maintenant ». Le fichier de traduction garde des textes obsolètes (« Automatismes »), avec deux traductions pour « Supprimer l'automatisme ».

## Sources et Assistants (défauts probables relevés dans le code, non vérifiés à l'écran)
- Selon `ACCESS_POLICY_MODE` (valeur de recette inconnue), une source passée en « Espace de travail » n'apparaît pas dans la liste d'un collègue, et les invitations individuelles et niveaux d'accès n'ont aucun effet.
- Plusieurs messages serveur n'ont pas de traduction française : fichier vide, trop gros ou refusé, page inaccessible, « Only an administrator can publish… », « Custom assistant limit reached… », avatar invalide, « source_in_use » affiché brut. « Embeddings » apparaît dans un message d'échec.
- L'assistant cherche dans ses documents sans revérifier les droits du lecteur : un document « Seulement moi » joint à un assistant partagé peut ressortir chez un collègue. Joindre un document à un assistant déjà public contourne la confirmation de publication (audit du 06/09).
- Pas de citation automatique pour les fichiers d'un assistant (5 extraits de 1 000 caractères sans nom de fichier), seul SharePoint produit un bloc « Sources ».
- Un PDF sans texte est marqué indexé, donc « prêt ». Dans un lot dont un fichier échoue, seule la première erreur s'affiche. Le sélecteur laisse choisir un .md que le serveur refuse ; les formats lus diffèrent entre l'ajout direct et SharePoint.
- Pas de bouton « Dupliquer » pour un assistant, pas de contrôle de doublon. Le menu d'un lien dit « Supprimer » alors que la fenêtre dit « Détacher le fichier ». L'épingle et le menu des cartes d'assistant n'apparaissent qu'au survol (inaccessibles sur téléphone).
- Le bouton « Créer » est grisé au plafond, mais `/app/assistants/new` s'ouvre quand même et le serveur refuse après la saisie.

## À préciser avec l'équipe produit (Routines, Sources et Assistants)
- La Veille (page partagée avec les Routines, sans recette), les déclencheurs « Document ajouté au dossier », « Nouvelle version SharePoint », « Appeler via l'API », le sort des routines d'une personne qui quitte l'agence.
- Qui gagne entre l'instruction personnelle et la consigne d'un assistant ; ce que fait une modification d'assistant sur une conversation déjà commencée ; le délai de prise en compte d'un droit Microsoft retiré.

## Constats vus à l'écran (09/10, captures Routines et Sources et Assistants)
- Routines : une exécution d'essai de « trois idées de posts en cinq lignes » avec « Analyste marché » s'est arrêtée au plafond de 20 crédits (« Livré · plafond atteint »). La notification arrive dans la cloche en moins d'une minute : « livré, puis arrêté à son budget ».
- Routines : l'Agent « Analyste marché » est le seul proposé dans le formulaire de routine pour ce compte.
- Routines : la page liste aussi deux Veilles qui ne sont pas à Testeur2 (« Veille de test » marquée « En erreur » et « Recette fiabilité — IA publique — 09/09 » en pause).
- Sources : le menu d'une ligne en bas de page est coupé par le bord de l'écran (« Supprimer » inaccessible à la souris sans défilement) et le compteur « Total 2 sources » ne se met pas à jour après une suppression.
- Sources : une source ajoutée affiche son coût d'indexation en crédits sur sa ligne (0,0013 et 0,0025 crédits pour deux fichiers de quelques centaines d'octets).
- Assistants : un assistant partagé par un autre membre (« Probe WS », libellé de test) apparaît dans « De mon équipe » et dans la fenêtre « Assistants » du Chat. Le partage d'un assistant ne propose pas de lien public.
- Sources, bloc « Connaissances de l'Agence X » : « Vérification personnelle requise » tant que le membre n'a pas relié son compte Microsoft. Le dossier SharePoint « 7. PROCESS » affiche 115 documents prêts et « synchronisation en cours ».

## Musique et voix (défauts probables relevés dans le code, non vérifiés à l'écran)
- L'estimation de la Musique est un nombre fixe par modèle (« Crédits minimum ») alors que la facturation compte à la seconde : le nombre affiché peut être très inférieur au coût réel.
- Crédits insuffisants (musique, voix off) : message « Insufficient credits » brut, probablement en anglais, sans chiffres ni renvoi vers la Facturation. L'isolateur de voix affiche un message français détaillé.
- Fichier refusé par l'isolateur : message anglais brut (« This file type is not allowed. », « The uploaded file is too large. »), sans taille, durée ni coût annoncés avant. Les messages d'échec de la Musique tutoient.
- L'isolateur livre la voix nettoyée et l'original, alors que la carte de la Bibliothèque parle de voix « séparées du bruit de fond ».
- Vocabulaire : « Discours », « transcriptions » pour des voix ; « Voix off » n'est jamais grisée dans le menu (seul son bouton d'envoi devient un cadenas) ; fenêtre de clonage qui se ferme même en cas d'échec, limite de clonage sans traduction française.
- Pas de « Surprenez-moi » ni « Améliorer » dans la Musique, pas d'annulation ni de mention « vous pouvez quitter la page » pendant la composition. Faute dans « Not availabe in your plan ».

## PromptKit (défauts probables relevés dans le code, non vérifiés à l'écran)
- « Langue par défaut », « Ton de la voix » et « Gabarit de titre » d'un modèle sont enregistrés mais plus lus par l'assistant de questions, alors que l'écran promet qu'ils s'appliquent.
- Un champ optionnel laissé vide part tel quel dans la consigne envoyée à l'IA (`{ contexte | multiline | optional … }`).
- Un modèle « Inactif » n'apparaît pas dans la liste, même pour son propriétaire ; un échec de chargement de la liste est muet ; l'entrée de menu n'est ni grisée ni masquée si le forfait n'inclut pas PromptKit (le clic renvoie à l'accueil sans explication).
- Lecteur en lecture seule : « Commenter » reste actif, le commentaire ne part pas, sans message. Ouvrir l'éditeur sans identifiant crée un document vide (« Ressource sans titre » qui s'accumulent). L'import est tronqué à 200 000 caractères sans prévenir. Liste des versions limitée à 50 sans « Charger plus ».
- Libellés : « Francais » et « Espanol » sans accents, « asset », tutoiement, « Reinitialiser », « PromptKit libre » sans traduction, textes français qui restent en français en interface anglaise, couleur à trois chiffres mal convertie (`ABC` donne `#ABC000`), guide de prompting sans lien dans l'interface.

## Réglages et administration (défauts probables relevés dans le code, non vérifiés à l'écran)
- À confirmer : l'écran « Équipe » affiche une icône « Cliquez pour copier le lien d'invitation » sur les lignes « Invité » (le constat du 08/10 disait qu'aucun lien n'était copiable dans l'écran Équipe : à revérifier).
- La page Sécurité ne contient ni double authentification ni liste de sessions (e-mail, mot de passe, export de données, zone de danger seulement). L'écran n'affiche que « Propriétaire » et « Membre » alors que le code connaît aussi lecteur, éditeur, gestionnaire.
- « Journaux d'utilisation » promet « Ce qui a consommé vos crédits » mais n'affiche que date et montant (le détail par membre et par type est dans Consommation, réservée au propriétaire).
- Clés API : la page affiche la clé en clair alors que la fenêtre de création dit qu'elle ne sera plus visible. Le sélecteur d'espace affiche, sous chaque autre espace, le forfait de l'utilisateur et non celui de l'espace.
- Bandeau rouge « Achetez plus de crédits » affiché aussi à un membre qui n'a pas le droit d'acheter. Le champ « Nom complet » retire en silence chiffres et points. Les interrupteurs de la page Général envoient tout le formulaire (une instruction en cours de saisie est enregistrée aussi). `memories.js` appelle `__()` sans l'importer.
- Vocabulaire : « Souvenir », « mémoire » et « Nouvelle mémoire » se mélangent ; « Fonctionnalités », « Capacités » ; Canvas appelé « Toile » ; « Connexions » et « Connecteurs » se confondent ; « Supprimer l'utilisateur » contre « retirer ».
- Cahier Chat à recontrôler à l'écran : le geste 6.2 nomme la section « Mémoire » (l'écran dirait « Souvenir ») et l'étape 7.2 suppose que la langue s'applique dès la sélection (non garanti par le code).

## À préciser avec l'équipe produit (Musique et voix, PromptKit, Réglages)
- Droits d'utilisation des sons générés dans des films clients ; coût de l'« Éditeur de prompt » ; l'isolateur retire-t-il une musique de fond ?
- Quand préférer le Canvas à l'éditeur (deux historiques de versions) ; absence de « Dupliquer » ; rouvrir un commentaire résolu.
- Qui crée une clé API dans l'agence ; intérêt de l'affiliation en usage interne ; sens des statuts de versement ; sort des créations d'un membre retiré ; niveaux de rôle fins.

## Constats vus à l'écran (09/10, captures Réglages et PromptKit)
- Solde de l'espace le 09/10 : 800,75 crédits restants sur 3 000 (73,31 % utilisés), avec « Crédits d'utilisation : Unlimited » en réserve.
- Souvenirs : la page dit « Souvenirs » et « Souvenir », le bouton « Nouvelle mémoire », la fenêtre « Supprimer le souvenir », mais le message de succès dit « La mémoire a été supprimée avec succès » : vocabulaire mélangé confirmé.
- Menu du compte : « Compte, Facturation, Paramètres, Affiliés, Déconnexion » (pas de « Raccourcis »).
- PromptKit : un modèle fraîchement créé s'ouvre directement en questions (« Question 1 sur 5 ») sans retour à la liste. Le « Ton de la voix » numérote ses choix 1 à 5 puis « 12 Secret ». La langue s'affiche « French (Français) » avec des noms anglais.
- PromptKit : le modèle d'essai, une fois généré avec Gemini Flash, s'affiche dans le Chat comme une carte « Afficher plus », sans ouvrir le panneau Canvas à droite (le cahier suppose le Canvas ouvert).
- Éditeur : le menu du document propose « Copier », « Télécharger », « Monter le film », « Présenter au client », alors que le cahier PromptKit dit qu'il n'existe pas d'action « Dupliquer » : à vérifier si « Copier » duplique le document.
- Éditeur : le panneau « Activité » d'un document tout neuf affiche une seule version (« il y a 2 minutes · 2 blocs touchés ») : pas de comparaison visible sans plusieurs versions espacées.
- Équipe de l'espace : les noms de collègues réels (dont « Yann N'DOUFFOU ») sont visibles dans les captures de l'Aperçu.

## Musique et voix — captures du 09/10 (compte Testeur2, 1 musique de 15 s générée, 5,5 crédits)

- Composeur Musique : aucune estimation en crédits à côté de la flèche d'envoi, avec les quatre modèles essayés (Musique Standard, Musique HQ, Google Lyria 2 et 3). Le cahier (2.4) suppose une pile de pièces et un nombre : le testeur ne verra pas le prix avant d'envoyer. À confirmer avec l'équipe produit : voulu, ou estimation manquante sur le compte de test.
- Lecteur audio : après la génération (fichier `.wav` de 15 s valide, 2,6 Mo, servi en `application/octet-stream`), le lecteur reste sur un indicateur de chargement sans onde, ni dans la page de la musique ni dans la Bibliothèque. Observé dans Chrome pilotée à distance : à reproduire dans un navigateur ordinaire avant de conclure à un défaut. Les captures 3.3 et 4.2 montrent cet état.
- Bibliothèque › Musiques : le coût s'affiche brut, « 5.4999999945 crédits » (nombre non arrondi, point décimal à l'anglaise), et le modèle s'appelle « Music Generator » alors que le studio dit « CassetteAI Musique ».
- Génération : aucune alerte de fin ; l'adresse ne change qu'en ouvrant la ligne (`/app/composer/<id>`). Le lecteur de la page de résultat n'affiche ni durée ni onde.
- Isolateur de voix : grisé dans le menu pour ce compte, avec l'infobulle « Non inclus dans votre forfait » au survol de l'icône cadenas ; la page s'ouvre quand même, avec un cadenas à la place de la flèche d'envoi (capture 5.1 montrant cet état, 7.1 l'infobulle).
- Voix off : aucune entrée dans le menu et `/app/voiceover` renvoie au tableau de bord pour ce compte. La phase 6 du cahier ne peut pas être éprouvée avec Testeur2 (capture 6.1 non prise) ; à vérifier si le module est coupé sur la préversion ou réservé à un forfait.

## Agents et Bibliothèque — captures du 10/10 (compte Testeur2)

- Agents : la carte « Autoriser cette action ? » n'apparaît que pour les actions de l'administration (ici « Générer une image », 44 crédits estimés) et seulement en mode « Demander mon accord ». La création d'un fichier (`bienvenue.txt`) est pré-autorisée : aucune carte, 39 crédits dépensés sans demande. Le cahier doit le dire, sinon le testeur croit à un défaut. Le menu de la carte propose « Autoriser », « Toujours pour ce travail », « Modifier avant d'autoriser », « Refuser » ; « Refuser » demande encore de confirmer dans un champ « À faire à la place (facultatif) » (le premier clic sur le bouton n'a pas répondu, il a fallu le déclencher par son repère).
- Agents : après un refus, le travail continue (l'Agent explique ce qu'il pourrait faire) et ses crédits montent encore ; « Arrêter » affiche « Arrêt demandé » puis le Chat annonce « C'est fait : Studio vidéo a terminé ».
- Agents : le mode « Planifier d'abord » n'est pas au même endroit selon l'Agent. Sur Studio vidéo, il est le 4e cran du sélecteur (Demander mon accord, Décider pour moi, Accès complet, Planifier d'abord). Sur Analyste marché, seuls les deux premiers existent. Rapports (Claude) ne l'a pas non plus.
- Agents : le plan commence par 3 questions (canal, ton, éléments à inclure), pas par le plan. La carte « Plan — Prêt pour votre décision » n'a que « Approuver » et un menu « Approuver / Refuser » : pas de bouton « Ouvrir » comme le suppose le cahier. Un message « Le suivi en direct a été interrompu. Les résultats enregistrés sont récupérés. » apparaît au-dessus de la carte sans action de ma part.
- Bibliothèque › Conversations : « Total 8 conversations » ne change pas quand la recherche « café » réduit la liste à 3 lignes.
- Bibliothèque › Vidéos › Montages : avec un seul brouillon, la page affiche en dessous « Ensemble de résultats vide — Aucune vidéo ne correspond à votre recherche. Réinitialisez les filtres », alors qu'aucune recherche ni filtre n'est actif. Le brouillon porte « Jamais rendu · 2 plans » ; le nom reprend le titre complet de l'image (« Une-charmante-rue-pavée-au-coucher-du-soleil… ») avec des tirets.
- Éditeur de montage : le menu de gauche met « Chat » en surbrillance au lieu de Vidéo ou Bibliothèque.
- Bibliothèque 2.4 : la capture ne montre que la zone « Brouillons » (aucun film rendu : un rendu coûte des crédits et n'a pas été lancé). Le brouillon de test a été supprimé après la capture.

## Refonte des cahiers et captures du 11/10 (recette en 5.1.0, commit bb985291, compte Testeur2)

- Crédits : la Facturation affiche « 96,77 crédits restants » sur les 3 000 du mois (« 96.77% utilisés », point décimal) et « Unlimited » en anglais pour le solde de crédits d'utilisation. Avec un tel reste, les testeurs bloqueront vite sur les étapes payantes.
- Routines : la liste « Les vôtres » de Testeur2 montre deux veilles qu'il n'a pas créées, dont « Veille de test » « Actif » et « En erreur » (prochaine exécution le 11/10). Fermer le formulaire « Nouvelle routine » par « Annuler » produit 40 erreurs dans la console (routineForm à null) : le correctif du 09/10 (commit 4248c4f8c) n'est que sur la branche claude/e2e-base-failures, pas sur refonte/agent-plafond ni en recette. Le titre « Routines » est dans une autre police (serif) que les autres pages.
- Musique : le lecteur affiche bien l'onde et la durée (00:15) aujourd'hui ; le blocage du 09/10 n'est pas reproduit. Restent « 5.4999999945 crédits » et « Music Generator » dans la Bibliothèque, et aucune estimation de prix dans le composeur.
- Studio Image : GPT Image 2 démarre en qualité « Élevé » (160 crédits) ; « Modifier » remet 160 même après avoir choisi « Faible ». Une image demandée en « Carré » (816×816) s'affiche recadrée en paysage dans la page de résultat. Le panneau « Détails » affiche « Size », « Quality », « Low » en anglais. Trois modèles de l'onglet « Modèles » n'ont pas d'image d'aperçu (« Corriger la lumière », « Autocollants chibi », « Vue en coupe »). La phrase du mode privé n'apparaît que sur l'écran de départ, pas dans l'onglet « Créations » ouvert par défaut.
- Chat : le menu des modèles n'affiche que « Suralimenté » sous « Réflexion », sans niveaux, même pour Sonnet 5. Le Mode Vidéo du Chat repart sur Seedance 2.0 (4,99 k crédits) au lieu du modèle moins cher choisi dans le Studio. Les pastilles d'Agents disparaissent en mode privé. La ligne « Utilise : L'Agence X (production) » a disparu du menu « Agent ».
- Connecteurs : les descriptions des applications sont en anglais (« Gmail is Google's email service… »). Cliquer sur le nom d'une application ne fait rien (seul « + » agit). Le logo « LX » du connecteur de l'espace est blanc sur blanc. Sans compte d'application de test, les étapes de choix par action et de carte « Autoriser ce connecteur à s'exécuter ? » ne peuvent pas être montrées.
- Paramètres › Fonctionnalités : l'outil s'appelle « Toile » alors que le Chat dit « Canvas ».
- Éditeur de documents : le menu de gauche met « Bibliothèque » en surbrillance ; le panneau de conversation s'intitule « Editor - Document » (anglais) ; le titre par défaut est « Ressource sans titre ». Avec « Activité » et la conversation ouverts, la colonne du document se réduit à environ 200 px.
- PromptKit : le « Ton de la voix » numérote toujours « 1 à 4 puis 12 Secret ».
- Bibliothèque : le menu d'une image indique encore « Dans 1 montage — Une-charmante-rue… » alors que ce brouillon a été supprimé le 10/10. « Total 4 conversations » suit maintenant la recherche « café » (corrigé). Le partage d'une image n'a pas été basculé sur « Tout l'espace de travail » pour la capture (réglage laissé intact).
- Éditeur de montage : le rendu est gratuit et rapide (film de 11 s prêt en moins de 40 s, « Version 2 » au premier rendu). Le menu de gauche reste sur « Chat ».
- Captures non prises faute de crédits ou de compte : Chat 6.2 et 6.3 (compte d'application de test), Vidéo 5.2 (génération ≈ 479 crédits), Agents 1.4, 4.3, 5.1, 6.1 (travaux payants ; 2.3 et 2.6 reprises du 10/10, avant la 5.1), Routines 2.1, 3.6, 4.2–4.4 (exécution payante), Sources et Assistants 4.1, 5.3, 7.1 (sources, assistant et dossier d'essai à créer), Réglages 4.4 et 5.2 (compte propriétaire).
- Sources et Assistants (11/10, objets d'essai créés puis supprimés) : après « Téléverser », la liste des sources reste sur « Total 0 sources » et « Ensemble de résultats vide » jusqu'à un rechargement de la page. Dans un dossier, « Lier un objet » › type « Source » n'interroge que les liens (`/api/sources?type=link`) et affiche « Aucun objet trouvé pour ce type. » alors que trois fichiers existent dans Sources : ils sont sous le type « Fichier ». Le mot « source » couvre les deux partout ailleurs ; le cahier (7.1) est corrigé en conséquence. Le formulaire « Créer un assistant » perd les premières saisies si on tape avant la fin du chargement. Les noms de sources sont dérivés du nom de fichier (« charte-essai.txt » devient « Charte Essai »).
