## Agents
Les Agents sont des collaborateurs IA spécialisés, réglés par l'administration, à qui un membre de l'espace confie depuis le Chat un vrai travail en plusieurs étapes (texte, image, vidéo, son, recherche) sous budget et sous accord.
Accès : Chat (/app/chat) — pastilles de l'accueil, menu « + » › « Agent », mention « @ ». Administration : /admin/agents (admin seulement).

> Statut de cette section : rédigée depuis le cahier docs/recette/agents.json, puis revérifiée dans le code le 12/10 (éditeur /admin/agents, ressources, infrastructure, outils de l'Agent, compétences, collaborateurs). Ce qui reste incertain est marqué « (à vérifier à l'écran) ».

### Repérer et choisir un Agent
- **Pastilles de l'accueil** — Pourquoi : voir d'un coup d'œil qui peut aider. Comment : sous « Discuter avec l'IA » d'une conversation neuve ; info-bulle « Nom · rôle » ; un clic choisit l'Agent pour le prochain message. 8 pastilles au plus, les autres dans le menu « + ». Qui : Agents ouverts à l'espace par l'administration.
- **Texte d'invite animé** — Pourquoi : rappeler qu'on peut appeler un Agent. Comment : le champ de saisie écrit tour à tour « @Nom » et le début de sa description.
- **Menu « + » › « Agent »** — Pourquoi : choisir soi-même le collaborateur. Comment : ligne « Agent » avec sous-titre « Automatique · Demander mon accord » ; liste « Automatique » (« Le chat fait appel à un Agent quand il faut agir. ») puis chaque Agent et sa description ; ligne « Utilise : » listant vos connecteurs utilisables par cet Agent.
- **Puce de l'Agent choisi** — Pourquoi : savoir qui travaillera. Comment : à côté du « + », avec le sélecteur de mode ; croix « Revenir à l'automatique » (remet aussi le mode par défaut). Le choix vaut pour un seul message.
- **Mention « @ »** — Pourquoi : choisir sans lâcher le clavier. Comment : « @ » + lettres ; 6 Agents au plus proposés ; Entrée prend le premier ; la mention s'efface du texte. Une adresse e-mail ne déclenche pas la liste.
- **Mode « Automatique »** — Pourquoi : laisser le Chat juger si la demande mérite un Agent. Comment : aucune puce posée ; l'administration indique pour chaque Agent quand le proposer.
- **Absence d'Agents en mode privé** — Pourquoi : rien n'est conservé en mode privé. Comment : bouton fantôme « Mode privé » ; pastilles, ligne « Agent », « Contexte de travail » et « Mode Studio » disparaissent. Qui : selon forfait (bouton absent sinon).

### Confier un travail et le suivre
- **Passation** — Pourquoi : savoir à qui le Chat confie la tâche. Comment : phrase « Je confie votre demande à… » ; « Ma consigne pour… » se déplie pour lire le texte transmis.
- **Badge « … s'en occupe » et ligne de l'Agent** — Pourquoi : voir qui travaille et depuis quand. Comment : nom, rôle, heure ; à droite durée, nombre de créations et crédits engagés en direct.
- **Ligne d'action en direct** — Pourquoi : suivre au lieu d'attendre. Comment : ligne animée, chronomètre, bouton « Arrêter » ; « Travail en cours » se déplie (étapes du type « Chercher « … » sur le Web », « Lire la page … ») ; à la fin « N étapes traitées » et « Terminé ».
- **Phrase de clôture** — Comment : « C'est fait : … a terminé, et ce qu'il vous a préparé est juste au-dessus. »
- **Travail sur le serveur** — Pourquoi : fermer l'onglet sans perdre le travail. Comment : on retrouve l'état dans « Récents » (« Chargement du suivi… ») ; « Le suivi en direct a été interrompu. Les résultats enregistrés sont récupérés. » en cas de coupure.
- **Travaux simultanés et file d'attente** — Pourquoi : lancer plusieurs travaux. Comment : au-delà des places fixées par l'administration, « … attend son tour » (« après « … » ») avec « Ouvrir » vers la conversation qui bloque. Places : 3 travaux simultanés par espace sans réglage, aucune limite sur la plateforme ; l'administration les change dans « Infrastructure des agents » › « Travaux en parallèle ». L'attente d'une réponse, d'un accord ou d'un budget ne compte pas dans la durée maximale d'un travail (15 minutes sans réglage).

### Modes, accords, questions et plan
- **Sélecteur de mode (molette)** — Pourquoi : régler ce que l'Agent fait sans demander. Comment : molette verticale à droite de la puce (souris, glisser, flèches clavier, chevrons) ; info-bulle par cran : « Demander mon accord » (« Il vous demande avant chaque modification. »), « Décider pour moi » (relecture automatique, rend la main après trois refus), « Accès complet » (n'interrompt jamais, pas même pour une question), « Planifier d'abord » (« Il prépare un plan et ne modifie rien. », icône liste cochée). Le mode est figé à l'envoi ; le cran reste choisi pour le message suivant. Qui : crans et cran de départ fixés par Agent (« Modes d'exécution permis », « Mode par défaut »).
- **Carte « Lancer » et budget maximum** — Pourquoi : fixer un plafond avant de démarrer. Comment : sous « Ma consigne pour… » : mode, lien « Budget : N crédits » (champ « Budget maximum », « L'Agent s'arrête à ce montant. Seul ce qu'il utilise est débité. », « Disponible : N crédits »), estimation « ≈ N crédits », boutons « Lancer » / « Annuler » ; expire après une heure (« proposition expirée »). Qui : Agents réglés sur « Demander un budget avant de travailler », en « Demander mon accord ». Sinon on peut écrire le plafond dans la demande (« budget maximum 20 crédits »).
- **Carte « Autoriser cette action ? »** — Pourquoi : garde-fou avant une action payante ou un connecteur. Comment : nom de l'action, réglages lisibles (modèle, format, description, titre), « Coût estimé : environ N crédits », ligne d'état « … attend votre autorisation » (fil « En pause ») ; bouton « Autoriser » et flèche : « Toujours pour ce travail », « Modifier avant d'autoriser », « Refuser » ; « Voir le détail » montre la requête brute. Écrire une réponse ou déposer un livrable est pré-autorisé (pas de carte). Seule la personne qui a lancé le travail voit les boutons.
- **Refuser avec alternative** — Comment : champ « À faire à la place (facultatif) », 500 caractères ; « Action refusée. » ; l'Agent ne retente pas la même action.
- **Modifier avant d'autoriser** — Comment : champs éditables, « Calcul du coût… » puis coût recalculé, « Autoriser avec mes modifications ». Absent pour les actions de connecteur.
- **Toujours pour ce travail** — Comment : « Action autorisée. Elle ne vous sera plus demandée pour cette demande. » Vaut pour ce seul travail.
- **Carte de questions** — Pourquoi : éviter un livrable à refaire. Comment : jusqu'à 3 questions dans une carte (« … attend vos réponses ») ; réponses proposées (rien de coché d'avance), « Autre chose... », « Passer la question » (« Pas de préférence : décidez vous-même. »), « Suivant », « Question précédente », « Continuer », « Réponse transmise. » ; croix « Fermer et répondre avec vos propres mots » ; réponses gardées dans la ligne « Questions ». Jamais en « Accès complet ».
- **Encadré « Le plan »** — Pourquoi : connaître étapes et coût avant une production chère. Comment : étapes et « Total estimé » au-dessus des questions.
- **Plan d'abord (carte « Plan — Prêt pour votre décision »)** — Comment : en « Planifier d'abord », l'Agent questionne puis rédige un plan sans rien modifier ; « Approuver » envoie « Plan approuvé : exécute-le comme prévu. » et relance le même Agent dans son cran par défaut ; flèche › « Refuser » (« Une autre idée ? Écrivez-la ici ») ; « Ouvrir » si le plan est aussi déposé en fichier. Approuvable seulement si c'est le dernier message. En plan, seuls les outils de lecture sont proposés.

### Budget et crédits
- **Coût en direct et final** — Pourquoi : savoir ce que coûte un type de travail. Comment : à droite de la ligne de l'Agent ; à comparer avec « Facturation ». Ordre de grandeur relevé : 40 à 100 crédits par travail (texte de 400 mots : 55 crédits ; image Seedream 4.5 : 44 crédits).
- **Budget atteint** — Pourquoi : empêcher un dépassement. Comment : bande « … a atteint son budget : X crédits engagés sur N. » ; champ « Crédits » + « Ajouter » si un budget avait été signé, sinon « Continuer » (« Continuer lui accorde une nouvelle tranche », tranche pouvant valoir plusieurs centaines de crédits) ; après fermeture de la bande : « Le budget fixé pour ce travail est atteint. Il ne reprend que si vous l'augmentez. »
- **Crédits de l'espace épuisés** — Comment : avant lancement « Les crédits de votre espace sont épuisés. Ajoutez des crédits pour lancer ce travail. » ; pendant : bande « … est en pause. » ; bouton « Ajouter des crédits » vers « Facturation » (rechargement souvent réservé au propriétaire).

### Arrêt, reprise, messages pendant le travail
- **Arrêter** — Comment : bouton « Arrêter » (aussi pendant une attente d'accord ou de réponse) ; fenêtre « Arrêter ce travail ? » avec « Continuer le travail » / « Arrêter » ; « Arrêt demandé. » ; ce qui est livré reste. Qui : la personne qui a lancé le travail.
- **Reprendre / Reprendre avec une précision** — Pourquoi : ne pas repayer le début. Comment : liens sous un travail arrêté ; bande « Reprise du travail : ajoutez une précision pour l'Agent, puis envoyez. », « Reprise préparée. », « Annuler ». Absents sur un travail réussi, une exécution de routine, ou pour un autre membre.
- **Destination du prochain message** — Pourquoi : écrire sans attendre. Comment : bouton « Votre prochain message » : « Après le travail » (file, champ « Envoyer après le travail »), « Préciser à l'Agent » (« Préciser le travail en cours »), « Chat ».
- **File d'attente** — Comment : « File d'attente (N) », au survol : crayon « Modifier », corbeille « Supprimer », flèche « Envoyer maintenant », pause « Suspendre l'envoi de la file » / lecture, poignée pour réordonner. Gardée dans ce navigateur seulement.

### Panneau Travail, livrables, matière
- **Panneau « Travail »** — Pourquoi : salle de contrôle du travail. Comment : s'ouvre seul (écran ≥ 1 024 px, interrupteur « Suivre les agents » allumé, mémorisé dans le navigateur) ou via les pastilles en haut de la conversation ; onglets « Suivi » (direct, « Revenir au direct »), « Tâches » (« En cours »/« Terminé », « N tâches »), « Livrables », « Sources » (dossier de travail avec « Changer »/« Ouvrir le dossier », bloc « Connaissances » et « Voir les connaissances »), « Routines ».
- **Carte de livrable** — Comment : icône, nom, type, version ; clic = ouverture à droite (Canvas pour un texte, aperçu pour un média) ; menu « … » (« Plus d'actions ») : « Télécharger », « Ouvrir dans le Canvas », « Studio Image » / « Studio Vidéo », « Partager dans l'espace », parfois « Modifier dans la Toile ».
- **Versions** — Comment : une correction en langage courant crée « Version 2 » ; « Version précédente » dans l'onglet « Livrables ».
- **Partager dans l'espace** — Comment : « Les membres de votre espace pourront ouvrir ce document. », case obligatoire « J'ai vérifié ce document et j'autorise son partage. », « Partager », « Livrable partagé avec votre espace. ». Qui : la personne qui a lancé le travail.
- **Joindre depuis la Bibliothèque** — Comment : « + » › « Joindre depuis la Bibliothèque », fenêtre « Votre Bibliothèque » (onglets Images, Vidéos, Musiques, Voix ; « N maximum » ; vide : « Rien de ce type dans votre Bibliothèque pour le moment. ») ; vignette « … pour l'Agent ». Vidéos et sons : Agent seulement.
- **Contexte de travail (dossier)** — Comment : « + » › « Contexte de travail » (« Aucun dossier ») ; puce du dossier avec croix ; livrable rangé avec le dossier.
- **Travail depuis une page** — Pourquoi : faire poser un film, une image, un son ou un texte directement dans la page. Comment : depuis le chat d'une page de l'éditeur, le travail confié porte la page ; l'Agent reçoit d'office deux actions gratuites et sans carte d'accord, « Lire la page » puis « Écrire dans la page » (bloc par bloc, sans remplacer ce qui est écrit ni les consignes de la page). Si la page a disparu, l'Agent le dit sans rien écrire ailleurs.

### Ce que l'Agent sait faire (ses actions)
Chaque Agent n'a que les actions que l'administration a publiées pour son modèle puis cochées dans sa fiche ; la personne ne les choisit pas.
- **Toujours présentes** — « Déposer un livrable » (rapport, synthèse, tableau en md, txt, html, csv ou json, 1 Mo au plus, ou une image, vidéo, voix, musique du travail ; gratuit, sans carte d'accord) ; « Poser une question » (seulement en « Demander mon accord » et « Décider pour moi », jamais en routine ni en « Accès complet » ; 3 questions au plus, 2 à 6 réponses chacune ; un plan de 12 étapes au plus avec coût par étape ; toute question qui demande un mot de passe, un jeton, une clé ou une carte bancaire est refusée d'office).
- **Lire des documents** — « Analyse de fichiers » : lit les documents ou pièces de base joints à la demande (60 000 caractères au plus par lecture) ; tarif par document fixé par l'administration. Un lien web joint n'est pas lu par cette action. Offerte seulement si la demande porte un document.
- **Dossier de travail** — recherche dans le dossier et dans ses documents avec citations (présentes dans le modèle de configuration du serveur, pas dans le formulaire de l'administration : à vérifier à l'écran) ; « Renseigner le dossier de travail » (phases, tâches, échéances… dans un dossier client seulement, toujours sous accord) ; « Produire un livrable depuis un modèle » (remplit un modèle de document d'un preset joint). Masquées sans dossier ou sans preset joint.
- **Studio image, vidéo, voix, musique** — un seul interrupteur côté administration (« Générer des images, des vidéos, des voix et des musiques ») ouvre tout le lot : « Voir les modèles d'image et de vidéo », « Générer une image », « Générer une vidéo », « Générer une voix off », « Générer une musique », et pour la vidéo « Retenir le palier de production » (Brouillon 720p, Pro 1080p, Agence 1080p ou 4K par agrandissement), « Chiffrer un découpage », « Préparer le montage », « Monter le film sur le serveur », « Relire le montage », « Visionner le montage », « Dessiner une carte » (carton titre), « Garder un fichier du montage » (Agents Claude). Modèles du forfait de l'espace ; chaque génération est prise sur le budget du travail au tarif de son modèle, jamais en plus.
- **Relire le travail** — gratuit ; fait partie du lot Studio. L'Agent y relit ce que le travail a déjà produit (prises, montages, livrables, choix de la personne, palier, budget restant) quand il reprend un travail ou s'y perd : rien de terminé n'est refait.
- **SharePoint** — lister un dossier et y déposer un fichier existent dans le moteur ; publiables seulement par la définition technique du modèle (à vérifier à l'écran).
- **Web et bac à sable** — recherche web et outils du moteur (fichiers, commandes) cochés dans « Outils du moteur » ; un « Environnement » choisi dans la fiche sert de lieu sécurisé pour les fichiers et le code.

### Compétences et collaborateurs
- **Compétences** — Pourquoi : donner à un Agent une méthode, une charte, des modèles de documents. Comment : la personne ne choisit rien ; l'Agent charge la compétence quand le travail l'exige. Côté administration, une compétence est publiée pour tous les Agents et tous les espaces, puis cochée Agent par Agent. Agents Claude : il faut garder les outils du moteur cochés, sinon l'enregistrement est refusé (« Un Agent Claude lit ses compétences avec les outils du moteur… »).
- **Collaborateurs (délégation)** — Pourquoi : qu'un Agent confie une partie du travail à un spécialiste. Comment : réservés aux Agents Claude ; trois sortes : « Spécialiste » (ses consignes, son modèle, ses compétences), « Conseiller » (répond au coordinateur quand il hésite, modèle plus fort, facturé au coût réel), « Copie du coordinateur ». Chez OpenAI, l'Agent travaille avec des copies de lui-même. Dans le Chat, la part déléguée apparaît comme une étape au nom du collaborateur (à défaut « Assistant délégué ») dans « Travail en cours » ; la fiche d'un travail montre une section « Équipe ».

### Connecteurs et web
- **Ligne « Utilise : »** — Comment : sous l'Agent dans le menu et sous la ligne de l'Agent dans son bloc ; liste vos propres connecteurs utilisables. Qui : Agents réglés « Accepte les connexions MCP » ; un connecteur de l'espace peut être réservé à certains Agents (champ « Agents » : « Tous les Agents » ou liste).
- **Carte de connecteur pour un Agent** — Comment : « Autoriser cette action ? » + « Connecteur · outil » ; seulement « Autoriser » / « Refuser ». Agents Claude : la carte s'affiche ; Agents OpenAI : un outil « Nécessite une approbation » n'est proposé qu'en « Accès complet ». « Ne jamais autoriser » bloque partout.
- **Réglage par outil (page Connecteurs)** — Comment : Paramètres › « Connecteurs » › « Autorisations des outils » : « Toujours autoriser », « Nécessite une approbation », « Ne jamais autoriser » ; bouton « Vérifier le serveur pour de nouveaux outils ou des outils modifiés » (un outil modifié repasse sur approbation). Vaut pour Chat et Agents.
- **Applications dans le Chat** — Comment : carte « Autoriser ce connecteur à s'exécuter ? » avec « Ce qu'il enverra », « Refuser » / « Toujours autoriser » / « Autoriser une fois ». Les Agents lancés du Chat n'utilisent pas les Applications ; les Routines s'en servent en lecture seule.
- **Web des Agents** — Comment : tout le web, ou seulement les « Sites autorisés » fixés par l'administration (Agents Claude) ; sources citées dans la réponse.

### Routines depuis le Chat
- **Carte de proposition de routine** — Comment : « Refais ce texte chaque lundi à 9 h » → carte « à activer » : Agent, travail, « Agent · Chaque semaine · à partir du … jusqu'au … » (90 jours par défaut), « Budget par exécution » (« Chaque exécution s'arrête à ce montant. Seul ce qu'elle utilise est débité. »), « Activer », « Annuler », « Personnaliser dans Routines » ; ensuite « Budget par exécution : N crédits · Gérer dans Routines » ; « Indisponible » + raison (Agent non automatisable, budget au-dessus du maximum). Proposition valable 7 jours.

### Administration : la liste des Agents (/admin/agents)
Qui : administrateurs seulement (menu Administration › IA › « Agents »).
- **Liste** — Comment : « Configurez les agents qui exécutent des tâches avec des outils et des compétences. » ; colonnes « Agent », « Moteur et modèle » (OpenAI ou Claude + modèle), « Créé », « Statut » ; interrupteur Actif / Inactif sur chaque ligne ; filtres « Moteur » (OpenAI, Claude) et « Statut » ; tri par défaut, date, nom ; vide : « Aucun agent » ; aucun résultat : « Aucun agent ne correspond à ces filtres. ».
- **Boutons d'en-tête** — « Ressources » (compétences, collaborateurs, environnements) et « Créer un agent ».
- **Supprimer** — menu « … » › « Supprimer » ; fenêtre « Supprimer … ? » : « L'Agent disparaît du chat et des routines. Ses routines sont supprimées et ne pourront plus partir. Cette action est définitive. » ; case facultative « Effacer aussi l'historique de ses travaux… Les livrables déjà rangés dans la Bibliothèque restent. ».

### Administration : la fiche d'un Agent (/admin/agents/new, /admin/agents/{id})
- **Statut** — interrupteur Actif / Inactif en haut à droite (actif par défaut). On ne peut pas l'enregistrer actif si le moteur ou le modèle n'est plus disponible.
- **« Reprendre un agent existant »** (création seulement) — identifiant de l'agent dans la console Claude ou OpenAI ; reprend nom, consignes et modèle.
- **Détails** — avatar (JPEG, PNG ou WebP, réduit à 512 px) ; « Nom de l'agent » (120 caractères) ; « Rôle » (40, affiché à côté du nom dans le chat) ; « Quand le proposer » (500) ; « Quand ne pas le proposer » (500) ; « Description » (500, visible dans le chat) ; « Moteur » (OpenAI ou Claude, grisé s'il n'est pas connecté) ; « Modèle » (parmi les modèles préparés dans « Infrastructure des agents » ; « Ce modèle n'est plus disponible… ») ; « Instructions » (32 000, obligatoires).
- **Agents Claude seulement** — « Grille d'évaluation finale » (20 000 caractères) et « Passages au plus » (1 à 20, 3 par défaut) : l'Agent vérifie son résultat et reprend tant que la grille n'est pas remplie ; « Sites autorisés » (un site par ligne ; vide = tout le web, commandes vérifiées par Anthropic).
- **Capacités › Actions** — cartes à interrupteur, compteur « N sur M » ; chaque carte dit « Lecture seule. », « Modifie des données. » ou « Modifie des données, toujours soumis à accord. ». Sans choix enregistré, l'Agent a toutes les actions du modèle.
- **Capacités › Connecteurs** — les outils de la personne (Gmail, Agenda, Slack…) permis à cet Agent dans ses routines ; vide : « Aucun outil n'est ouvert. Ouvrez-en dans Réglages › Composio. ».
- **Capacités › Connexions MCP** — interrupteur « Accepte les connexions MCP » (désactivé par défaut).
- **Capacités › Outils du moteur, Compétences, Collaborateurs** — cartes à interrupteur avec compteur ; une compétence a « Passer à la nouvelle version » quand une version plus récente existe ; un élément devenu incompatible apparaît en alerte avec « Retirer ». Collaborateurs proposés seulement aux Agents Claude.
- **Capacités › Environnement** — liste « Choisissez un environnement ».
- **Utilisation › Modes d'exécution permis** — « Demander mon accord », « Décider pour moi », « Accès complet », « Planifier » (tous permis par défaut) ; « Mode par défaut » parmi les permis (« Demander mon accord » par défaut).
- **Utilisation › « Demander un budget avant de travailler »** — désactivé par défaut : l'Agent part aussitôt, plafonné au montant écrit dans la demande, sinon son budget grandit dans la limite du solde ; il demande toujours avant de toucher aux documents, connecteurs ou crédits.
- **Utilisation › « Routines · Automatisable »** — désactivé par défaut ; puis « Budget maximum par exécution » (vide = « Sans limite ») et « Autoriser « chaque heure » ».
- **Utilisation › Espaces de travail** — « Partout » ou « Certains espaces » (recherche par nom d'espace, nom ou e-mail du propriétaire ; au moins un espace).
- **Enregistrer** — « Créer l'agent » / « Enregistrer les modifications », grisé sans nom, modèle et instructions ; le moteur vérifie compétences et collaborateurs à l'enregistrement (« Le moteur a refusé ces compétences ou ces collaborateurs : … »).
- **Banc d'essai** (fiche enregistrée) — « Consigne d'essai » (20 000), mode « Ponctuel » (comme dans le chat), « Long » (budget qui s'étend avec le solde) ou « Automatisé » (une exécution de routine, sans question ni accord, bornée) ; estimation, plafond et solde affichés ; « Lancer l'essai » ouvre une conversation à part, payée par l'espace de l'administrateur ; « Essais précédents » avec crédits, fichiers et issue.
- **Effort de réflexion** — ne se règle pas dans la fiche mais par modèle (ci-dessous).

### Administration : ressources des Agents (/admin/agents/resources)
- **Liste** — filtres « Type » (Compétences, Collaborateurs, Environnements) et « Statut » ; colonnes nom, « Agents » qui l'utilisent (alerte si certains sont sur une ancienne version), moteurs, interrupteur « Proposée aux Agents » ; menu « Ouvrir », « Ne plus proposer » / « Proposer aux Agents », « Supprimer » (« Plus aucun Agent ne pourra l'utiliser… »). Pages filtrées : /admin/agents/skills, /admin/agents/collaborators, /admin/agents/environments.
- **Compétence** — « Nouvelle compétence » : déposer un ZIP (20 Mo au plus, un dossier qui contient SKILL.md) ; nom et description lus dans SKILL.md ; « Publier la compétence » la publie chez Claude et chez OpenAI pour tous les Agents et tous les espaces. Bouton « Compétences documents de Claude » (Word, Excel, PowerPoint, PDF). Fiche : Agents qui l'emploient, « Publiée chez », « Publier une nouvelle version » (les Agents gardent l'ancienne tant qu'on ne les passe pas à la nouvelle).
- **Collaborateur** — nom (160), moteur Claude seulement, description ; « Rôle » : Spécialiste (modèle, instructions, « Compétences de ce spécialiste »), Conseiller (modèle), Copie du coordinateur.
- **Environnement** — nom, moteur, type d'environnement, « Image du worker » pour un environnement auto-hébergé Claude.

### Administration : infrastructure (Réglages › « Infrastructure des agents », /admin/settings/agents)
- **Activation** — « Agents activés » (désactivés : aucun espace ne lance d'Agent et les Routines disparaissent du menu) ; « Étape » (« Non défini », « Recette », « Production » ; la production ne s'ouvre qu'une fois sa qualification enregistrée sur le serveur) ; liste des espaces autorisés, avec pause « Arrêter » / « Reprendre » par espace ; sans espace : « personne ne peut lancer d'Agent ».
- **Moteurs** — état de la connexion OpenAI et Claude (« Clé absente », « Accès à vérifier », « Modèle indisponible », « Connecté ») ; « Vérifier à nouveau », « Ajouter un modèle ».
- **Travaux en parallèle** — « Par espace de travail » (3 sans réglage), « Sur toute la plateforme » (sans limite), « Durée maximale d'un travail (min) ».
- **Modèles disponibles** — fiche d'un modèle : modèle du compte, « Nom affiché », « Environnement d'exécution », capacités (« Analyse de fichiers », « Recherche web », « Générer des images, des vidéos, des voix et des musiques », écriture dans le dossier, livrable depuis un modèle), « Consignes communes », « Effort de réflexion » (« Valeur du fournisseur », « Faible », « Moyen », « Élevé »), « Longueur des réponses » (OpenAI) ou « Vitesse » et « Région d'inférence » (Claude), tarifs en crédits (texte, cache, recherche, environnement, conversion du dollar…), « Vérifier la configuration » puis « Rendre disponible ».
- **« Suivi des missions »** (/admin/settings/missions) — « Consultez les exécutions et intervenez seulement lorsqu'une vérification est nécessaire. » (contenu détaillé non inventorié).

- **Agent désactivé en cours de route** — Comment : « Cet agent n'est plus actif. Choisissez un autre agent ou demandez sa réactivation. »

### Limites et points à savoir
- Les crédits sont ceux de l'espace, partagés.
- Le mode est figé à l'envoi ; le choix d'Agent vaut un message, le cran reste.
- « Continuer » au budget atteint peut accorder une tranche de plusieurs centaines de crédits.
- La file d'attente est locale au navigateur.
- Agents OpenAI : pas de carte d'accord pour les connecteurs.

### Écarts relevés (bugs, textes en anglais, incohérences vus dans le code)
- Confirmé dans le catalogue : libellés « Chat · envoi à vérifier » et « Agent · envoi à vérifier » dans la file ; « Modifier dans la Toile » à côté de « Canvas », et la clé source de ce libellé est elle-même en français (msgid « Modifier dans la Toile », locale/fr-FR/LC_MESSAGES/messages.po:41144), contre la règle « source en anglais ».
- Relevés par le cahier, non vérifiables dans le code (données de la recette, à vérifier à l'écran) : carte de routine nommant un autre Agent que celui du travail et budget proposé de 605 crédits pour un travail à 55 ; « Utilise : L'Agence X (production) » hérité ; description d'Agent contenant « (essai t20) ».
- Nom « Avatawork » visible par l'administrateur : « Ce que l'agent pourra faire dans Avatawork… », « Ce texte aide Avatawork à proposer cet agent… » (resources/views/templates/admin/agent.twig:47 et 82), « Nom affiché dans Avatawork », texte de « Vérification » (resources/views/snippets/agents/admin-engine.twig:19, 114).
- Cartes d'actions de la fiche : la description affichée est la consigne destinée au modèle (ex. « Agent Claude seulement : range dans la Bibliothèque… take_id… »), longue et technique (src/Presentation/RequestHandlers/Admin/Api/AgentDefinitionsRequestHandler.php:168, resources/assets/js/admin/mission-forms.js). Les libellés sont figés dans la langue de l'administrateur au moment de la publication du modèle.
- Le mode plan s'appelle « Planifier » dans la fiche admin (resources/assets/js/app/agent-modes.js:29) et « Planifier d'abord » dans le Chat.
- Les pages /admin/agents/skills, /collaborators, /environments n'ont aucun lien dans le menu ni sur la liste des Agents (seul « Ressources » mène à la liste mêlée) ; pourtant la fiche renvoie à « Agents › Compétences » (resources/views/templates/admin/agent-resource.twig:185).
- Libellé « Image du worker » à moitié anglais ; « Étape » pour le stade Recette/Production.
- Effort de réflexion : le formulaire n'offre que Faible / Moyen / Élevé, alors que le serveur accepte aussi « xhigh » et « max » pour Claude (src/AgentWork/Infrastructure/Anthropic/Profile.php:97).
- L'étape affichée dans le fil du Chat dit « Propose un automatisme » (resources/assets/js/app/tool-labels.js:24) alors que le produit dit « Routine ».

## Routines
Les Routines font refaire un travail par un Agent, seul, à un rythme choisi (ou sur événement), avec un budget par exécution ; la même page héberge les Veilles.
Accès : menu de gauche › « Création » › « Routines » (/app/routines ; /app/veille et /app/missions sans identifiant y redirigent). Qui : espaces où la Veille est ouverte (option de la plateforme + forfait, fermée par défaut) ou où les Agents sont activés ; pour une routine d'Agent, au moins un Agent automatisable.

### La page Routines
- **Onglets « Les vôtres » / « Modèles »** — Pourquoi : voir ce qui tourne et partir de modèles préparés. Comment : colonnes « Routine » (Agent · rythme en sous-titre), « État », « Prochaine exécution » ; sur téléphone seuls nom et sous-titre. Vide : « Aucune routine pour l'instant. » puis les modèles. Vos routines d'Agent ne sont visibles que par vous ; des Veilles partagées peuvent apparaître.
- **Recherche (loupe)** — Comment : par nom, consigne ou nom d'Agent ; Échap efface.
- **Filtre « État » (entonnoir)** — Comment : « Tous », « Actives », « À surveiller », « En retard », « En pause », « Dégradées », « En erreur », « Archivées » ; point rouge si actif ; « Aucune routine ne correspond à cette recherche. » + « Réinitialiser les filtres ». « En retard », « Dégradées », « Archivées » ne concernent que les Veilles. Recherche déclenchée après 300 ms de frappe.
- **Tri « Trier par »** — Comment : « Le plus récent », « Nom ». Masqués sur « Modèles ».
- **« Nouvelle routine »** — Comment : menu « Veille » (« Surveiller un sujet ou des sites, avec des signaux vérifiés ») et « Routine d'Agent » (« Des instructions qu'un Agent exécute à l'heure dite ») selon les droits de l'espace.
- **Modèles** — Comment : cartes nom, description, rythme (« En semaine à 09:00 ») ; un clic préremplit le formulaire ; carte « Surveiller un sujet » (« Tous les jours à 08:00 ») ouvre une Veille. Qui : modèles préparés par l'administration.
- **Bandeau mode privé** — Comment : « Le mode privé ne s'applique pas ici : ce que vous créez sur cet écran est conservé. »

### Créer ou modifier une routine d'Agent
- **Nom** — 120 caractères au plus ; repris dans la liste, les notifications et le titre des conversations d'exécution.
- **Instructions** — 20 000 caractères au plus ; l'Agent ne pourra poser aucune question.
- **Dossier** — facultatif ; contexte client, nécessaire aux déclencheurs de dossier.
- **Agent** — seuls les Agents automatisables ; sinon « Aucun Agent n'est automatisable. Votre administrateur peut en ouvrir un dans sa fiche. »
- **Déclencheur › Planification** — Comment : phrase de résumé (par défaut « En semaine à 09:00 ») ; « Rythme » : « Chaque jour », « En semaine », « Chaque semaine » (+ « Jour »), « Une seule fois » (+ « Date »), « Aucune planification », « Chaque heure » si l'administration l'a permis ; « Heure » (09:00 par défaut, fuseau du navigateur). Pas de rythme mensuel ni d'expression libre. Erreur : « Choisissez une heure, et pour « une seule fois » une date à venir. »
- **Autres déclencheurs** — Comment : « Ajouter un autre déclencheur » : « Document ajouté au dossier », « Nouvelle version SharePoint » (grisés : « Choisissez d'abord un dossier. »), « Appeler via l'API » (« Le jeton sera généré lors de l'enregistrement. », jeton montré une fois avec un exemple d'appel ; un appel par minute au plus) ; croix pour retirer.
- **Onglet « Connecteurs »** (ouvert par défaut) — Comment : « Les outils que l'Agent peut utiliser pendant chaque exécution, avec vos connexions. » ; champ « Ajouter un outil… » (outils permis à l'Agent et connectés) ; « Pas encore connectés : » + « Connecter un outil » (page Connecteurs, nouvel onglet) ; « à connecter » pour un connecteur venu d'un modèle ; vide : « Cet Agent n'a aucun connecteur. Votre administrateur peut lui en permettre dans sa fiche. » ; cadre d'avertissement orangé. En exécution, les applications sont en lecture seule ; les connecteurs de la page Connecteurs sont emportés et « Nécessite une approbation » n'y attend personne.
- **Onglet « Comportement » › « Budget maximum par exécution »** — Comment : vide = « Automatique » = trois fois l'estimation ; « Maximum fixé par votre administrateur pour cet Agent : … crédits » ; refus « Ce budget dépasse le maximum que votre administrateur a fixé pour cet Agent. » ; cadre « Les dernières exécutions ont coûté jusqu'à … crédits pour un budget de … » dès 80 % avec « Porter à … crédits » (remplit le champ seulement).
- **Onglet « Notifications »** — Comment : interrupteur « Me notifier lorsque cette routine se termine » (activé par défaut) ; case « Seulement s'il y a quelque chose à signaler ».
- **Créer / Enregistrer / Annuler** — Comment : « Créer » grisé sans nom, instructions, Agent et déclencheur ; « Routine créée. » / « Routine enregistrée. » ; autorisation d'un an (lendemain du passage pour « Une seule fois ») ; modifier recrée l'accord ; une routine en pause reste en pause ; fil d'Ariane « Routines / Nouvelle routine ».
- **Personnaliser depuis le Chat** — Comment : « Personnaliser dans Routines » ouvre le formulaire prérempli ; « Créer » active la proposition.

### Gérer une routine (menu « Options »)
- **Modifier** (ou clic sur la ligne), **Lancer une fois maintenant** (éclair ; « Exécution lancée. Le résultat vous sera envoyé. » ; compte dans le quota quotidien), **Pause** / **Réactiver**, **Prolonger d'un an** (si autorisation expirée), **Supprimer** (fenêtre « Supprimer la routine » : « Elle ne se lancera plus et l'accord donné pour elle est retiré. Les résultats déjà rendus restent dans leur conversation. », « Routine supprimée. »). Pas de « Dupliquer ».
- **Pause** — prochaine exécution « – » ; ne compte plus dans la limite ; à la reprise, pas de rattrapage. Depuis le panneau Travail : « Mettre en pause » / « Reprendre », « Gérer les routines ».
- **États** — « Actif », « En pause », « Terminée », « À vérifier » (phrase rouge, ex. « L'autorisation de budget doit être renouvelée. »), « Reprise à confirmer » (« Réactiver » lance alors une exécution immédiate).

### Exécutions et résultats
- **Section « Exécutions »** — Comment : 20 plus récentes ; date, résumé écrit par l'Agent, crédits débités, pastille « Livré », « Terminé, sans fichier », « Non fait », « Livré · plafond atteint », « Arrêté au plafond », « Échoué », « Arrêté », « En cours » ; flèche vers la conversation ; vide : « Aucune exécution pour l'instant. « Lancer maintenant » en démarre une tout de suite. » ; pas de rafraîchissement automatique.
- **Conversation d'exécution** — Comment : titre « Nom · jj/mm hh:mm », premier message « Routine · Nom », bloc de l'Agent et livrable, lien « Voir la routine », possibilité de poursuivre (payant). Au plafond : un dernier tour pour rédiger, phrase renvoyant à « Routines, onglet Comportement ».

### Notifications
- **Cloche** — « Votre routine « … » : livré. » (ou terminé sans fichier, arrêté à son budget, échoué) ; clic vers l'exécution ; « Tout marquer comme lu ». Arrêts : « Votre routine « … » ne s'exécute plus : … », au plus une fois par jour et par cause.
- **E-mail** — objet commençant par le nom de la routine, résumé, lien « Ouvrir l'exécution », dans la langue du compte.

### Routine qui écrit une page
- **Routine de page** — Pourquoi : tenir une page de l'éditeur à jour automatiquement (ex. suivi de campagne). Comment : depuis le chat d'une page (contexte de page activé), demander une répétition ; la routine garde la page et chaque exécution y écrit sous le nom de la routine. Dans la barre de la page, icône horloge « Routines de cette page » : nom, « Prochaine exécution … » ou « En pause », boutons « Lancer maintenant » (« La Routine tourne : la page se met à jour quand elle écrit. » ; erreur « Impossible de lancer la Routine. »), « Pause » / « Reprendre », « Modifier » (vers /app/routines). Les blocs écrits portent « Écrit par la Routine « … » » et la version « Routine · autorisée par … ». Le formulaire Routines ne montre pas la page mais la conserve à l'enregistrement. Qui : payée par la personne qui l'a signée, même dans un dossier partagé.

### La Veille (même page)
- **Créer une Veille** — Comment : « Nouvelle routine » › « Veille » ou modèle « Surveiller un sujet » ; assistant en 3 étapes : dossier et nom ; mode « URL connues », « Sujet » ou hybride ; fréquence (toutes les 12 h, chaque jour, chaque semaine), heure de synthèse, alerte immédiate, synthèse quotidienne. Qui : espaces où la Veille est ouverte au forfait.
- **Fiche d'une Veille** — « Lancer maintenant » ; vues Chronologie / Exécutions / À vérifier ; signaux avec fiabilité, nouveauté, source officielle et preuves ; gestes « Acquitter », « Utile », « Faux positif » ; synthèses ; chat de suivi.
- **Réglages d'une Veille** — fréquence d'une heure à une semaine, niveau de filtrage, seuil de fiabilité (85 à 100 %) et de nouveauté (70 à 100 %). Libellés exacts non relevés (à vérifier à l'écran).

### Administration des Routines
- **Modèles de routine** (Administration › IA › « Modèles de routine », /admin/routine-templates) — nom, description, instructions, Agent, icône, rythme, heure, connecteurs attendus, « Seulement s'il y a quelque chose à signaler » ; Nouveau / Modifier / Retirer.
- **Dans la fiche de l'Agent** — « Routines · Automatisable », budget maximum par exécution, « Autoriser « chaque heure » », banc d'essai en mode « Automatisé ».
- **Forfaits** (/admin/plans) — routines actives et exécutions par 24 h. Aucune vue admin des routines des utilisateurs.

### Limites et points à savoir
- Limites du forfait par espace : routines actives (10 par défaut) et exécutions par 24 h (50 par défaut) ; plafond d'une exécution abaissé automatiquement à 1,5 fois la plus chère des 5 dernières ; pas de nouvel essai automatique après un échec ; chaque exécution relit les documents livrés la fois précédente ; refus « Votre forfait ne permet pas plus de routines actives. Mettez-en une en pause ou changez de forfait. » ; quota quotidien atteint : rendez-vous sauté + cloche et e-mail.
- Connecteur débranché : rendez-vous sautés sans débit, un seul avertissement, reprise d'elle-même.
- Proposition du Chat : 90 jours par défaut, valable 7 jours ; formulaire : un an, sans champ de fin.
- Le budget ne monte jamais seul.

### Écarts relevés (bugs, textes en anglais, incohérences vus dans le code)
- Jour sans « s » dans le résumé (« Tous les lundi à 09:00 »).
- Notifications : interrupteur coupé, même un échec n'est pas signalé alors que l'écran promet le contraire (src/AgentWork/Application/MissionTriggers.php:316-321, resources/views/templates/app/veille.twig:452) — confirmé dans le code.
- Avertissement connecteurs « y compris leurs actions d'écriture » alors qu'en routine seules les lectures sont données (MissionService.php:112).
- « Personnaliser dans Routines » perd la page liée, la conversation, le dossier et la date de fin (src/AgentWork/Application/AgentSchedules.php:134-151, resources/assets/js/app/veille.js:541-555) ; d'une carte annulée, il ouvre la liste sans message.
- Menu Routines masqué si la Veille est fermée au forfait, même avec les Agents activés (navigation.twig:84/116) ; « Nouveau › Routine » y ouvre l'assistant de Veille ; « ?new » ouvre l'assistant de Veille sans vérifier qu'elle est ouverte.
- Anciens déclencheurs « événement » : « Modifier » ouvre le formulaire mais l'enregistrement échoue.
- Modifier une routine bloquée ou terminée la réactive sans contrôler la limite du forfait (AgentSchedules.php:176).
- « Lancer une fois maintenant » fonctionne sur une routine en pause.
- Modèles admin « Chaque semaine » sans choix du jour (toujours le lundi).
- « Chaque heure » proposé par un modèle ou une proposition du Chat même si l'Agent ne l'autorise pas, puis échec à l'enregistrement.
- E-mails de routine sans la mise en page habituelle (objet répété dans le corps).
- « ne s'exécute plus » dit aussi pour la limite du jour ou un connecteur manquant, qui ne sautent qu'une exécution.
- Vocabulaire : « Lancer maintenant » / « Lancer une fois maintenant » / « Exécuter maintenant » ; « Pause » / « Mettre en pause » ; « Actif », « Arrêté » au masculin pour une routine.
- Aucun lien direct vers une routine d'Agent : « Modifier » de l'éditeur (resources/views/snippets/head/editor.twig:78) et les e-mails mènent à la liste.
- Fréquences de Veille différentes entre la création et les réglages.
- Consignes cachées envoyées à l'Agent en français seulement ; détection « Non fait » / « rien à signaler » en français.
- Échec de lancement lié à un connecteur : message général sans cause (d'après le cahier, à vérifier à l'écran).
