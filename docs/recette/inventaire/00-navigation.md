# Inventaire transversal : navigation, accueil et fonctionnalités hors modules

Relevé fait le 12/10 dans le code de la branche refonte/agent-plafond (gabarits, scripts, contrôleurs, catalogue fr-FR). Les modules Chat, Studio Image, Studio Vidéo et montage, Musique et voix, PromptKit et éditeur de documents, Bibliothèque, Sources et Assistants, Connecteurs, Agents, Routines, Réglages et administration sont inventoriés ailleurs : ils ne sont cités ici que comme destinations.

Beaucoup d'entrées dépendent d'interrupteurs que l'admin règle (fonctions activées sur la plateforme) et du forfait de l'espace. Le code ne dit pas leur état sur la recette : quand c'est décisif, c'est marqué « (à vérifier à l'écran) ».

---

## Navigation et accueil
La charpente commune de Portia : menu de gauche, barre du haut, menus de compte, page d'accueil, cloche, raccourcis, pages publiques et pages de connexion. Pour tout utilisateur connecté (et pour le visiteur, côté public).
Accès : partout dans l'application (/app/…) ; pages publiques à la racine du site.

### Menu de gauche (ordinateur)
- **Logo** — Pourquoi : revenir à l'accueil d'un clic. Comment : en haut à gauche ; il mène au tableau de bord (/app), ou à l'accueil admin côté administration. Il n'y a pas d'entrée « Accueil » dans le menu : le logo la remplace. Le logo affiché est celui réglé par l'admin (version claire et version sombre).
- **Bouton « + » (« Nouveau »)** — Pourquoi : créer n'importe quoi depuis n'importe quelle page, sans chercher l'outil. Comment : carré « + » à droite du logo ; il ouvre un menu : « Document », « Image », « Vidéo », « Musique », « Voix off », « Réunion », « Dossier », « Routine ». La page en cours peut ajouter sa propre entrée en tête (par exemple « Nouvelle conversation » sur le Chat, « Nouveau programme » sur le Coach). Le dernier choix remonte en tête la fois suivante. Dans un document ouvert, choisir Image, Vidéo, etc. insère le Studio dans la page au lieu de quitter le document. Raccourci : N (« Créer sur cette page ») ; ⌘/Ctrl + ⇧ + O suit le lien de la page. Qui : une entrée n'apparaît que si l'outil est actif et dans le forfait.
- **Mode privé (fantôme)** — Pourquoi : travailler sans laisser de trace dans l'historique. Comment : carré à côté du « + » ; il se remplit quand le mode est actif ; raccourci ⌘/Ctrl + ⇧ + X. Absent dans les Réglages et sur les écrans qui ne le gèrent pas encore (Coach, Dossiers). Qui : seulement si l'admin l'a activé et si le forfait de l'espace l'inclut. Détail du comportement : module Chat.
- **Rubrique sans titre** — « Bibliothèque » (/app/library) et « Modèles » (/app/models).
- **Rubrique « Création »** (repliable) — « Sources » et « Assistants » (si le Chat et les assistants personnalisés sont activés), « Dossiers » (/app/work-folders), « Coach » (/app/coach), « Routines » (/app/routines). Qui : Coach disparaît si l'admin l'a coupé ou si le forfait l'exclut ; Routines disparaît si le forfait exclut la veille.
- **Rubrique « Applications »** (repliable) — dans cet ordre, chacune avec son icône en dégradé : « Chat », « PromptKit », « Image », « Vidéo », « Canva », « Réunions », « Voix off », « Isolateur de voix », « Classificateur », « Musique ». Qui : chaque entrée n'existe que si l'admin a activé l'outil (PromptKit exige aussi le Chat). Si le forfait de l'espace exclut Image, Vidéo, Canva, Réunions, Musique ou Isolateur de voix, l'entrée reste visible mais pâle et grisée ; au survol, un cadenas et l'infobulle « Non inclus dans votre forfait ».
- **Replier une rubrique** — Pourquoi : alléger le menu. Comment : clic sur le titre de la rubrique (chevron). L'état est retenu par le navigateur.
- **« Épinglés » et « Récents · <outil> »** — Pourquoi : retrouver ses derniers travaux de l'outil ouvert sans passer par la Bibliothèque. Comment : sous les rubriques, sur les pages d'outil (Chat, Image, Vidéo, Réunions, etc.). Chaque ligne a une pastille d'état (brouillon, en file, en cours qui tourne, « En attente de votre saisie » qui clignote, échec, non lu, lu). Double-clic pour renommer. Menu « ⋮ » : « Marquer comme lu / non lu », « Épingler / Désépingler », « Partager », « Renommer », « Ouvrir dans un nouvel onglet », « Supprimer » (avec confirmation). Flèche « Voir tout » vers la section de la Bibliothèque ; « Charger plus » en bas. Sur le Coach, la liste montre ses programmes avec un point plein quand une séance est prête.
- **Bouton du bas : « Mettre à niveau le forfait »** — Pourquoi : passer à un forfait payant. Comment : en bas du menu, vers /app/billing/plans. Qui : seulement le propriétaire de l'espace, et seulement si l'espace n'a pas d'abonnement ou un forfait gratuit. Côté admin, ce bouton devient « Voir l'application » (raccourci ⌘/Ctrl + ⇧ + U).
- **Menu du compte (bas du menu)** — Pourquoi : changer d'espace, aller aux réglages, se déconnecter. Comment : clic sur son nom (et son forfait ou son e-mail) en bas. Contenu : l'espace de travail courant (nom et forfait, lien vers sa page) avec le bouton « Changer d'espace de travail » ; « Passer à l'administration » (admins seulement, ⌘/Ctrl + ⇧ + U) ; « Compte » ; « Facturation » ; « Paramètres » (⌘/Ctrl + ⇧ + virgule, ouvre /app/settings/general) ; « Raccourcis » (⌘/Ctrl + /) ; « Affiliés » (si le programme d'affiliation est activé) ; « Déconnexion » ; en petit : « Docs API Admin » (admins), « Conditions d'utilisation », « Politique de confidentialité », « Politique de remboursement » (chacune seulement si l'admin a rempli le texte).
- **Changer d'espace de travail** — Pourquoi : passer d'un client ou d'une équipe à l'autre quand on appartient à plusieurs espaces. Comment : fenêtre « Vos espaces de travail » : liste, badge « Sélectionné », bouton « Changer » ; « Ajouter un nouvel espace de travail » ouvre « Nouvel espace de travail » (champ « Nom de l'espace de travail », bouton « Créer un espace de travail »). Qui : la création est bloquée au-delà du plafond d'espaces de l'utilisateur, avec l'infobulle « Vous avez atteint le nombre maximum d'espaces de travail ».
- **Poignée de repli du menu** — Pourquoi : gagner de la place. Comment : petite barre verticale au bord droit du menu (« Ouvrir / Fermer la barre latérale ») ou ⌘/Ctrl + ⇧ + S. L'état est retenu.

### Menu sur téléphone et tablette
- **Barre du haut mobile** — Comment : logo, mode privé, « + » rond (il pointe vers la création de la page en cours, ou la dernière utilisée), avatar (ouvre le menu du compte) et icône menu (ouvre le même menu de gauche en plein écran). Le menu du compte mobile reprend les entrées du menu de bureau, sans l'entrée « Raccourcis ».

### Barre du haut des pages d'outil
- **Titre de l'élément ouvert** — Pourquoi : renommer sans détour. Comment : clic sur le titre pour le transformer en champ ; Entrée valide, Échap annule. Sans titre : « Nouvelle conversation » ou « Ressource sans titre ».
- **Cloche « Notifications »** — Pourquoi : ne rien rater de ce qui demande un regard. Comment : icône cloche en haut à droite de chaque page d'outil ; un point signale du non-lu (vérifié chaque minute tant que la page est visible). La liste montre titre, détail et date relative ; un clic marque lu et ouvre l'élément (ou le bon fil de commentaire dans la même page) ; « Tout marquer comme lu » ; état vide « Rien de nouveau. ». Types prévus : mention (@), commentaire d'un client sur une présentation, Routine terminée ou arrêtée, alerte de veille, budget mensuel d'un client atteint à 80 % ou 100 %. Qui : tout utilisateur, pour ce qui le concerne.
- **« Partager »** — Pourquoi : donner accès à l'élément à un collègue, à l'espace ou par lien. Comment : icône partage ; ouvre le panneau de partage commun (« Qui a accès », membres invités, « Lien public », « Transférer la propriété », « Partager avec la communauté » selon l'élément). Un élément créé en mode privé n'a pas « Partager » mais « Enregistrer » (« Enregistrer · conserver après le mode privé »). Détail : module Bibliothèque.
- **Menu « … »** — Comment : « Détails » (⌘/Ctrl + ⇧ + D ouvre le panneau de droite), « Renommer », « Enregistrer » (élément privé), entrées propres à l'outil, « Marquer comme lu / non lu », « Ouvrir dans un nouvel onglet », « Supprimer » (confirmation « Supprimer l'élément »). Raccourcis à une lettre tant que le menu est ouvert : U lu/non lu, S partager, R renommer, D supprimer, O nouvel onglet.
- **Panneau de droite** — Pourquoi : voir les informations d'un élément sans quitter la page. Comment : s'ouvre par « Détails » ; largeur réglable par une poignée sur certains écrans ; l'état ouvert/fermé est retenu.

### Bandeaux d'alerte en haut de page
- **Compte fournisseur à recharger** — Pourquoi : prévenir avant qu'une génération échoue faute de solde chez un fournisseur d'IA. Comment : bandeau rouge « Compte fournisseur à recharger : … (vide / bas) », lien vers le suivi des soldes en administration. Qui : admins seulement, dans l'application comme dans l'admin.
- **E-mail non vérifié** — Comment : bandeau « Votre adresse e-mail n'est pas vérifiée. Cliquez ici pour vérifier votre adresse e-mail. » vers /app/account/verification. Qui : selon la règle de vérification réglée par l'admin (souple ou stricte). En mode strict, tout le menu de gauche est grisé avec un cadenas « Vérification de l'email requise ».
- **Crédits épuisés** — Comment : bandeau « Vous avez épuisé vos crédits. Achetez plus de crédits pour continuer à utiliser l'application. » vers la facturation (autre texte si la facturation est à la session).
- **Mode démo** — bandeau en anglais réservé à une installation de démonstration ; sans objet sur la recette.

### Tableau de bord (accueil)
Accès : /app, par le logo.
- **Accueil « Bonjour, <prénom> ! / Comment puis-je vous aider ? »** — Pourquoi : poser une question tout de suite. Comment : champ « Demandez n'importe quoi... » ; Entrée envoie la question dans une nouvelle conversation du Chat (/app/chat?q=…). ⌘/Ctrl + K place le curseur dans ce champ.
- **Raccourcis vers les outils** — Comment : sous le champ, boutons « Transcrire l'audio », « Isoler les sons », « Créer des vidéos », « Créer des images » (chacun seulement si l'outil est activé ; masqués sur téléphone). Puis « Faites défiler pour explorer ».
- **« Dossiers de travail »** — Pourquoi : reprendre un client ou un projet. Comment : les 6 dossiers les plus récemment créés en cartes (nom, résumé ou « Aucun contexte enregistré », type, statut s'il n'est pas actif) ; boutons « Voir tous » et « Nouveau dossier ». État vide : « Aucun dossier pour le moment ».
- **Carte abonnement** — Comment : « Votre espace de travail est actuellement abonné à <forfait>. », date de renouvellement ou d'annulation, bouton « Aperçu de la facturation ».
- **Carte crédits** — Comment : « Total des crédits restants » (ou « Crédits surutilisés » si négatif, avec l'infobulle sur la déduction au prochain paiement) ; bouton « Acheter des crédits d'utilisation » (si l'espace a un abonnement).
- **« Vos coachings »** — Comment : renvoi « Aller au Coach ». Qui : si le Coach est activé et dans le forfait.
- **« Utilisation du crédit »** — Pourquoi : voir sa consommation. Comment : graphique des 30 derniers jours ; menu « … » > « Journal d'utilisation ». Qui : masqué si la facturation est à la session.
- **« Applications »** — Comment : cartes de tous les outils de la rubrique Applications, avec leur description et leur étiquette (ex. « Réunions — Enregistrez, transcrivez et transformez vos réunions en notes, actions et synthèses. »).

### Recherche
- **Recherche (⌘/Ctrl + K)** — Pourquoi : aller vite au champ de recherche. Comment : il n'existe pas de recherche globale dans Portia. Le raccourci place le curseur dans le champ de recherche de la page en cours (Bibliothèque, Modèles, Dossiers…) ou, sur l'accueil, dans le champ « Demandez n'importe quoi... ».

### Aide et raccourcis clavier
- **« Raccourcis clavier »** — Pourquoi : découvrir les gestes rapides. Comment : menu du compte > « Raccourcis » ou ⌘/Ctrl + / ; fenêtre classée en « Général », « Navigation », « Menu de l'élément », « Compositeur », avec un lien « Gérer les raccourcis » vers Réglages > Raccourcis (où chacun peut désactiver un raccourci). Liste : Nouveau (⌘⇧O), Créer sur cette page (N), Rechercher (⌘K), Mode privé (⌘⇧X), Raccourcis clavier (⌘/), Basculer la barre latérale (⌘⇧S), Basculer le panneau de détails (⌘⇧D), Ouvrir les paramètres (⌘⇧,), Basculer entre admin et app (⌘⇧U), puis U/S/R/D/O dans un menu d'élément, Entrée, Maj + Entrée et Échap (non désactivables). Sur Windows, ⌘ = Ctrl.
- **Aide en ligne** — il n'y a ni centre d'aide, ni lien de support, ni visite guidée dans l'application. Seule la page de vérification d'e-mail donne une adresse de contact.

### Prise en main (onboarding)
- **Pas de parcours d'accueil général** — après inscription, l'utilisateur arrive sur le tableau de bord. Les seuls assistants pas à pas sont propres à un outil : création d'un programme du Coach (3 étapes), création d'un dossier « avec l'IA », assistant PromptKit, mise en place Microsoft 365 (module Sources).

### Pied de page
- **Mention de bas de page** — Comment : « Tous droits réservés. © 2026 <nom du site> | Version <n° de version> » en bas des pages.

### Côté administration (carte seulement)
- **Menu admin** — Comment : « Tableau de bord », « Analyses », « Retours sur les résultats », « Catégories » ; rubrique « IA » : « Modèles », « Assistants », « Agents », « Modèles de routine », « Connecteurs », « Voix » ; « Facturation » : « Forfaits », « Commandes », « Abonnements », « Coupons » ; « Affiliés » : « Comptes », « Versements » ; « Comptes » : « Utilisateurs », « Espaces de travail » ; « Plateforme » : « Plugins », « Thèmes », « Paramètres », « Statut », « Mise à jour ». Qui : admins seulement. Détail : module Réglages/admin.

### Réglages (carte seulement)
- **Menu des Réglages** — Comment : remplace le menu de gauche dans /app/settings, avec « ‹ Paramètres / Retour ». Groupe « Compte » : « Général », « Compte », « Sécurité », « Fonctionnalités », « Connexion et partage », « Connecteurs » (si des connecteurs existent), « Raccourcis », « Clés API » (si l'API est ouverte ; admins seulement quand seule l'API admin l'est). Groupe « Affiliation » (si activé) : « Aperçu », « Versements ». Groupe « Espace de travail » : « Aperçu », « Facturation », « Journaux d'utilisation » (masqué en facturation à la session). Le choix du thème clair/sombre et de la langue se fait dans « Général ». Détail : module Réglages/admin.

### Pages publiques (visiteur non connecté)
- **Page d'accueil publique** — Pourquoi : présenter le produit et faire entrer. Comment : à la racine du site (/ ou /fr-FR, /en-US) : en-tête (« Workflow », « Product », « Use cases », choix de langue, thème clair/sombre, « Sign in », « Create a workspace » ; une fois connecté « Ouvrir … », « Account », « Sign out »), bandeau d'accroche, déroulé du flux, système produit, collaboration, appel final. Qui : seulement si l'admin laisse la page d'accueil active ; sinon / renvoie vers /app (à vérifier à l'écran).
- **« Use cases »** (/use-cases) — trois profils : entrepreneurs, équipes marketing, studios et prestataires.
- **« Demande de démo »** (/demo-request) — page de contact qui propose un e-mail au support ; aucun formulaire. Elle n'est liée nulle part dans le menu public.
- **Politiques** (/policies/terms, /privacy, /refund) — textes saisis par l'admin, liés depuis le pied de page public, l'inscription et le menu du compte.
- **Lien de parrainage** (/r/<code>) — enregistre le parrain puis renvoie vers le site. Qui : si l'affiliation est activée.
- **Choix de langue (pages de connexion)** — icône globe : liste des langues activées par l'admin ; le choix est retenu un an.

### Connexion, inscription, mot de passe
- **« Se connecter »** (/login) — Comment : « Email », « Password », « Se souvenir de moi », « Forgot password? », bouton « Sign in » ; sous le formulaire « ou continuer avec » et les fournisseurs activés par l'admin, dont « Continuer avec Microsoft » ; badge « Last used » sur la méthode utilisée la dernière fois. Messages précis en cas d'échec Microsoft (annulation, refus, indisponibilité, compte existant à relier depuis ses réglages). Qui : la connexion par mot de passe et l'inscription peuvent être fermées par l'admin (décision « SSO seul » en attente selon l'atelier du 7-8/10).
- **« S'inscrire »** (/signup) — Comment : prénom, nom, e-mail, mot de passe, téléphone (si l'admin l'exige, avec la raison affichée), acceptation implicite des politiques renseignées, boutons des fournisseurs. Qui : si l'inscription est ouverte.
- **« Password recovery »** (/recovery) — envoi d'un lien de réinitialisation, puis page « Password reset » pour saisir le nouveau mot de passe.
- **Vérification de l'e-mail** (/app/account/verification) — « Renvoyer l'email » avec délai, « Changer l'email », conseils (spams, filtres d'entreprise) et adresse de secours.
- **Invitation à un espace** (/app/workspace/<id>/invitations/<id>) — ouvre la page de l'espace pour accepter l'invitation reçue par e-mail.
- **Déconnexion** — menu du compte > « Déconnexion ».

### Limites et points à savoir
- La recherche globale n'existe pas : ⌘/Ctrl + K ne fait que viser le champ de recherche de la page.
- Les outils exclus du forfait restent visibles mais grisés (Image, Vidéo, Canva, Réunions, Musique, Isolateur de voix) ; Coach et Routines, eux, disparaissent du menu. Chat, PromptKit, Voix off et Classificateur ne suivent que l'interrupteur admin dans le menu.
- Le « + » du menu ne propose pas Chat, PromptKit ni Canva ; « Document » dépend de l'interrupteur du Writer (PromptKit), pas d'un réglage propre aux documents.
- La rubrique « Dossiers de travail » de l'accueil montre les 6 derniers dossiers créés, pas les 6 derniers travaillés.
- Le choix du thème a quitté le menu de gauche (il est dans Réglages > Général) ; seules les pages publiques et de connexion gardent un bouton clair/sombre.

### Écarts relevés (bugs, textes en anglais, incohérences vus dans le code)
- Page publique en anglais dans le code et marque « Avatawork » dans les textes (« Open Avatawork », « Contact Avatawork support »…) ; la traduction française (extra/extensions/avatawork/default/locale/fr-FR/LC_MESSAGES/theme.po) garde « Avatawork » 23 fois et jamais « Portia ».
- Pages de connexion : textes encore en « Avatawork » (« An Avatawork account already exists… », « Check the Microsoft configuration in Avatawork »), et la page de vérification dit « The sender is Avatawork. » (resources/views/templates/auth/login.twig, templates/app/account/verification.twig).
- Libellés de menu « Image » et « Canva » : msgstr vide dans le catalogue fr-FR pour le contexte nav, l'anglais s'affiche (sans gêne pour « Image »).
- Groupe de raccourcis « Composer » traduit « Compositeur » : il désigne la zone de saisie, pas un compositeur de musique (locale/fr-FR/LC_MESSAGES/messages.po).
- « Open settings » sans contexte traduit « Parametres » sans accent (messages.po).
- Le menu du compte de l'en-tête « minimal » (page 404, blog, connexion quand on est connecté) pointe « Documents » vers app/documents, adresse qui n'existe pas (resources/views/sections/header.twig) ; il envoie aussi « Passer à l'administration » vers admin/presets.
- Entrée « Routines » ajoutée deux fois (veille et Agents) ; la seconde est ignorée par la garde de doublon, mais son libellé n'est pas passé par la traduction (src/AgentWork/Infrastructure/AgentWorkModuleBootstrapper.php).
- Dossier en double non suivi par git : extra/extensions/avatawork/avatawork/default (copie divergente du thème public).

---

## Canva (flux visuels image, vidéo et audio)
Un tableau où l'on relie des blocs (invite, image source, génération, mouvement, sortie…) pour produire en chaîne des images, des vidéos et des voix, et comparer les résultats. Pour les équipes créa qui industrialisent une production (ex. une photo produit animée en trois formats).
Accès : menu de gauche > Applications > « Canva », /app/visual-studio ; aussi depuis l'onglet « Canvas » d'un dossier projet.

### Projets (canvas)
- **Démarrer un nouveau projet** — Pourquoi : partir d'une page blanche ou d'un flux prêt. Comment : bouton « Nouveau » > fenêtre « Démarrer un nouveau projet » : « Canvas vierge » ou « Depuis un modèle » (« Utiliser le modèle »). État vide du tableau : « Créez votre premier flux », boutons « Choisir un modèle de flux » et « Ajouter le premier nœud ».
- **Changer de projet** — Comment : sélecteur « Canvas » avec recherche (« Rechercher un canva »), « Actualiser les projets ».
- **Enregistrement** — Comment : automatique dans l'espace de travail ; indicateur « Enregistrement… / Enregistré / Local / Modifié ailleurs ». En cas de conflit : message demandant de recharger avant de continuer.
- **Lier un dossier** — Pourquoi : faire profiter la génération du contexte d'un client ou d'un projet. Comment : « Lier un dossier » / « Contexte de travail » (recherche, « Sans dossier ») ; « Ouvrir le dossier lié ». Si le contexte est indisponible, la génération continue sans lui, avec un avertissement.
- **Menu « Plus d'options »** — « Dupliquer le projet », « Supprimer le canva » (bloqué tant qu'une génération tourne), « Créer / Copier le lien lecture seule », « Révoquer le lien », « Exporter le flux JSON », « Importer un flux JSON », « Réinitialiser le canvas ».
- **Lien en lecture seule** — Pourquoi : montrer un flux à quelqu'un sans compte. Comment : page publique « Shared canvas » ; révocable à tout moment.

### Palette et blocs
- **Palette** — Comment : onglets « Flux » (modèles) et « Épinglés » (blocs favoris, étoile pour épingler), recherche. Groupes : « Entrées » (Invite, Image source, Vidéo source, Masque, Image de référence), « Génération » (Génération d'image, Édition par instruction, Suppression de fond, Remplacement de fond, Amélioration 2× ou 4×, Génération vidéo, Génération audio « Texte en audio »), « Mouvement » (Direction de mouvement, Contrôle caméra, Frame de fin), « Modificateurs » (Style préréglé, Palette de couleurs, Personnage), « Organisation » (Cadre de groupe, Variantes groupées, Comparaison de modèles), « Sortie » (Sortie finale).
- **Modèles de flux** — Comment : modèles système « Flux image + vidéo », « Étude d'animation produit », « Image vers vidéo » ; modèles de l'espace ; filtres par catégorie (Hybride, Image vers vidéo, Produit, Campagne, Social, Personnalisé) et par source (Favoris, Système, Les miens, Publiés, Local) ; aperçu avant chargement (nombre de nœuds et liaisons). « Enregistrer le flux actuel comme modèle » (12 modèles personnels au plus), « Importer des modèles JSON », « Exporter les modèles enregistrés ».
- **Outils du tableau** — « Ajouter un nœud », « Sélectionner et déplacer », « Déplacer canvas et blocs », « Sélection de zone », « Ajuster le canvas », grille affichée ou masquée, zoom, « Organiser » (rangement automatique), « Centrer la sortie », « Grouper » (2 nœuds au moins, crée un cadre « Workflow »), annuler / rétablir.
- **Images et vidéos d'entrée** — Comment : « Importer » un fichier (il rejoint la Bibliothèque) ou choisir dans la Bibliothèque (recherche, pages de 6) ; « Remplacer », « Effacer ».
- **Réglages d'un bloc (inspecteur)** — Comment : titre, invite et invite négative, notes de style, mouvement caméra (Fixe, Panoramique, Inclinaison, Zoom, Travelling, Orbite, Grue ; direction ; intensité ; vitesse Lent/Moyen/Rapide), choix du modèle par bloc ou modèle global (« Revenir au modèle du canva »), paramètres du modèle (format, qualité, taille, durée, résolution, boucle, graine, LoRA, couleurs…), voix pour l'audio, nombre de variantes. Onglet de suivi : état « Ouvert / Approuvé / À retravailler », note du nœud et fil de commentaires.
- **Personnage** — Pourquoi : garder le même visage ou produit d'une image à l'autre. Comment : nom, description, intensité.

### Lancer et relire
- **Vérification avant lancement** — Comment : panneau « Prêt / À vérifier » : nombre de nœuds, liens, générateurs, crédits estimés, erreurs ; liste des « Bloquants » (invite manquante, image manquante, modèle hors forfait…), cliquables.
- **Coût** — Comment : estimation en crédits par bloc et pour tout le flux (« Est. »), coût réel après coup (« Réel ») ; « À confirmer » quand le prix n'est pas connu.
- **« Lancer » / « Annuler »** — Comment : exécute le flux par vagues ; barre « Progression du flux » (terminés, en cours, en erreur, en attente). Chaque bloc peut aussi être lancé seul (« Générer l'image », « Générer la vidéo », « Générer l'audio », « Améliorer », « Appliquer »).
- **Résultats** — Comment : aperçu, « Agrandir », « Télécharger », « Relancer », « Effacer », « Sélectionner comme sortie finale », avant/après ; variantes et comparaison : clic pour choisir le gagnant ; « Animer en vidéo » ; « Ouvrir dans le Studio Image / Vidéo » (nouvel onglet).
- **Journal et historique** — Comment : « Log » (copier, « Vider le journal », 25 entrées), historique des exécutions avec comparaison et promotion d'un ancien résultat.

Qui : si l'admin a activé Canva et si le forfait l'inclut ; chaque famille de blocs suit l'activation d'Image, de Vidéo, de Voix off et de Musique et les modèles du forfait (« Modèle non inclus dans votre forfait », bouton « Gérer l'accès »).

### Limites et points à savoir
- 12 modèles personnels au plus ; un modèle qui demande une fonction coupée est signalé (« This template uses a disabled Canva capability. »).
- Le Canva est un outil indépendant des Studios : un résultat s'ouvre dans le Studio en nouvel onglet, le canva reste ouvert.

### Écarts relevés
- Le nom « Canva » est celui d'un produit tiers connu ; le catalogue fr-FR ne le traduit pas (msgstr vide) et l'écran mélange « Canva », « canva » et « canvas ».
- Les textes de l'outil sont écrits en dur dans le script (deux langues seulement, fr et en), hors catalogue : resources/assets/js/app/visual-studio.jsx (VS_STRINGS). Plusieurs libellés restent en anglais (« Lip sync », « Choose an Avatawork voice », « The Canva log is empty. »), et « Credits minimum requis » est à moitié en anglais.
- « Choose an Avatawork voice » : marque interne visible.

---

## Réunions (transcription)
Enregistrer ou importer une réunion, obtenir une transcription par intervenant, puis en tirer un résumé, des actions, un compte rendu ou un e-mail de suivi. Pour toute l'agence (réunion client, interview, brief oral).
Accès : menu de gauche > Applications > « Réunions », /app/transcriber ; « + » > « Réunion » ; accueil > « Transcrire l'audio ».

### Capturer
- **« Micro »** — Pourquoi : enregistrer une réunion en présentiel. Comment : bouton en bas de page ; pause / reprise.
- **« Réunion en ligne »** — Pourquoi : capter le son d'une visio (Teams, Meet…). Comment : le navigateur demande quel onglet ou écran partager, avec le son. Indisponible si le navigateur ne le permet pas.
- **« Importer »** — Comment : glisser-déposer ou choisir un fichier flac, mp3, mp4, mpeg, mpga, m4a, ogg, wav ou webm. Taille : 190 Mo quand le serveur sait préparer l'audio, sinon 25 Mo.
- **Coût annoncé** — Comment : « About :credits credits » avant l'envoi, calculé à la minute ; lien « Change plan » si besoin.
- **Pendant l'enregistrement** — Comment : écran « Enregistrement en cours » : marqueurs « Décision », « Action », « Important » horodatés (supprimables), zone « Notes », « Légendes en direct » (sous-titres provisoires du navigateur, « Listening… »).
- **Reprise après coupure** — Pourquoi : ne pas perdre une réunion si l'onglet se ferme. Comment : l'enregistrement est sauvegardé par morceaux dans le navigateur ; au retour, bandeau « Un enregistrement interrompu de N min a été trouvé dans ce navigateur. » avec « Supprimer » ou « Récupérer ».

### Lire et exploiter
- **Lecture** — Comment : lecteur audio ; « Notes & marqueurs » cliquables (saut au moment) ; texte complet avec « Copier », ou « Voir les segments » : horodatage cliquable, phrase surlignée pendant la lecture, copie d'un segment au clic.
- **Nommer les intervenants** — Comment : un champ par voix détectée (« Intervenant A » → « Claire ») ; les noms servent dans les exports et les synthèses.
- **Menu « … »** — « Télécharger le fichier » (audio d'origine), exports .vtt « WebVTT », .srt « SRT », .txt « Texte » ; « Résumer », « Actions à faire », « Compte rendu », « Email de suivi » (générés par l'IA) ; « Ouvrir dans l'éditeur » ; « Lier à un dossier » (dossier + titre) ; « Résumer dans la mémoire » (résumé ajouté à la mémoire du dossier) ; plus les entrées communes (Détails, Renommer, Supprimer…).
- **Détails** — Comment : panneau « Analyses » : durée, langue, taille du fichier, nombre de mots, coût.
- **Partage** — Comment : bouton commun de partage.

Qui : si l'admin a activé les Réunions ; grisé si le forfait l'exclut. Les transcriptions vont dans Bibliothèque > Réunions.

### Limites et points à savoir
- Les légendes en direct dépendent du navigateur (Chrome, Edge) et ne remplacent pas la transcription finale.
- Lier ou résumer dans un dossier demande qu'au moins un dossier existe.

### Écarts relevés
- Titres incohérents : le menu dit « Réunions », la liste des Récents dit « Transcripteur », l'état vide dit « Accurately transcribe speech to text. » (resources/views/templates/app/transcriber.twig).
- La fenêtre « Résumer dans la mémoire » dit « Avatawork will turn the raw transcript… » (marque interne).
- « Live captions » traduit « Légendes en direct » : le terme usuel est « Sous-titres en direct ».
- Textes de la zone de capture non vérifiés au catalogue (« About :credits credits », « Record an online meeting »…) (à vérifier à l'écran).

---

## Dossiers (clients et projets)
L'espace où l'agence range chaque client et chaque projet : contexte, tâches, documents, mémoire, objets liés, consommation, veille, kit de marque et présentations clients. Le contexte du dossier nourrit l'IA (chat, Canva, Agent vidéo).
Accès : menu de gauche > Création > « Dossiers », /app/work-folders ; « + » > « Dossier » ; accueil > « Dossiers de travail ».

### Liste des dossiers
- **Vues** — Comment : onglets « À traiter », « Récents », « Clients », « Tous les projets », « Non classés », « Partagés avec moi », « Corbeille », « Tous », chacun avec une phrase d'explication ; barre de recherche et filtres de la Bibliothèque ; « Charger plus ».
- **Créer un dossier** — Comment : « Nouveau dossier » ; mode « Manuel » (type « Dossier client » ou « Dossier projet », nom, client parent ou « Non classé », date d'échéance, contexte) ou « Créer avec l'IA » (décrire le besoin, le métier, les contraintes ; l'IA propose une structure ; « Générer », « Régénérer », « Approuver le brouillon » ; rien n'est créé avant l'approbation finale).
- **Corbeille** — Comment : un dossier supprimé reste 30 jours (« Purge prévue le … ») ; « Restaurer » ou « Supprimer définitivement ».

### Dans un dossier
- **Onglets** — Client : « Projets » (avec un sous-dossier général pour les actions non classées), « Documents », « Objets liés », « Consommation », « Veille ». Projet : « Tâches », « Documents », « Canvas », « Mémoire », « Objets liés », « Consommation », « Veille ».
- **Tâches** — Pourquoi : suivre le travail d'un projet. Comment : filtres « Ouvertes », « Aujourd'hui », « À venir », « En attente », « Terminées » ; « Tâche » ouvre une saisie en langage courant (« Relancer Yves demain p1 » : date et priorité lues dans la phrase), description, échéance, rappel avec heure, priorité (normale, urgente, haute, basse), « Objet attaché » ; case pour terminer / rouvrir ; menu : « Modifier », « Ouvrir le document » (chaque tâche a sa page), « Lier un objet », monter / descendre, « Supprimer ».
- **Documents** — Comment : pages écrites dans le dossier ou liées à lui ; bouton « Document » ouvre l'éditeur dans le dossier.
- **Canvas** — Comment : les Canva rattachés au projet, « Actualiser », bouton « Canva ».
- **Mémoire** — Pourquoi : garder notes, décisions et productions IA comme contexte réutilisable. Comment : « Note », « Production IA » ; ouvrir, « Modifier », « Supprimer ».
- **Objets liés** — Comment : « Lier » un document, une conversation, une source, un assistant ou un fichier ; titre personnalisé ; section « Objets attachés aux tâches ».
- **Importer depuis le web** — Pourquoi : transformer le site d'un client en sources. Comment : adresse, filtre d'adresses (« blog, pricing, docs… »), nombre maximal de pages (10, 25, 50, 100), options sous-domaines, paramètres d'adresse ignorés, page de départ ; « Prévisualiser » puis « Importer la sélection », ou « Tout le site en arrière-plan » (on peut fermer la fenêtre) ; case « Surveiller ce site dans le temps » qui crée une veille. Si les crédits manquent, l'import se met en pause : « Reprendre après recharge » sans refaire les pages déjà traitées.
- **Consommation** — Comment : crédits consommés par le dossier.
- **Veille** — Comment : signaux, alertes et santé des veilles liées ; « Nouvelle veille ». Qui : si la veille est ouverte pour l'espace.
- **Profil client / contexte projet** — Comment : « Modifier le profil » / « Modifier le contexte » : nom, activité, site web, statut (actif, en archive), besoin principal, brief ou contexte stable. Panneau de droite : contacts client (nom, rôle, e-mail, téléphone, principal), sous-dossiers, tâches ouvertes, dossiers du même client.
- **Budget mensuel** — Pourquoi : surveiller ce qu'un client coûte. Comment : nombre de crédits par mois ; le propriétaire est prévenu à 80 % et 100 % par la cloche ; rien n'est bloqué.
- **Kit de marque** — Pourquoi : que l'Agent vidéo et l'IA respectent la charte. Comment : couleurs (nom + code hexadécimal), polices (une par ligne), signature, ton, mentions légales, « Instructions pour l'IA » (suivies dans chaque document du client, sauf consigne propre à la page), rôle de chaque fichier lié (logo, police, écran d'app, photo produit, photo).
- **Modèles entraînés** — Pourquoi : garder un produit ou un personnage identique dans toutes les images. Comment : choisir 5 à 40 photos du kit, nom du modèle, mot déclencheur, « Entraîner le modèle » ; coût estimé affiché en crédits ; états « Entraînement… », « Prêt », « Failed, credits refunded ».
- **Menu « … » du dossier** — « Travailler dans le chat », « Nouveau projet », « Note », « Production IA », « Lier un objet », « Importer depuis le web », « Présenter », « Modifier le contexte / le profil », plus Renommer, Partager, Supprimer (vers la corbeille).

Qui : tout utilisateur ; le partage suit les droits de l'espace (« Partagés avec moi »).

### Limites et points à savoir
- Le mode privé ne couvre pas les dossiers.
- Le budget mensuel n'arrête rien : il alerte seulement.

### Écarts relevés
- L'onglet s'appelle « Veille » et son bouton « Nouvelle veille », alors que le menu parle de « Routines ».
- « Note » (bouton) a un msgstr vide au catalogue ; « Canvas » (bouton) aussi : l'anglais s'affiche.
- « Memory » est traduit tantôt « Mémoire », tantôt « Souvenir » selon le contexte (messages.po).
- « Failed, credits refunded » : à vérifier au catalogue.

---

## Présentations clients
Mettre en page des livrables pour un client, lui envoyer un lien, recueillir ses commentaires et sa validation. Pour les chefs de projet et créatifs.
Accès : dans un dossier > menu « … » ou bouton « Présenter » ; page /app/presentations/<id> ; le client ouvre /p/<lien>.

### Préparer
- **Éditeur de présentation** — Comment : blocs (« / » pour insérer), « Ajouter un bloc », « Modèles » (partir d'un modèle), « Éléments du dossier » (insérer ce que le dossier contient : documents, images, vidéos, réunions, notes…), « Demander à l'IA » / « Generate » dans un bloc, annuler / rétablir, enregistrement automatique.
- **« Voir comme le client »** — Comment : aperçu exact de la page client, bandeau « Aperçu » et « Retour à l'édition » ; rien n'est publié.
- **Exporter** — Comment : menu « … » > HTML ou PDF.
- **Historique** — Comment : versions publiées, rechargeables dans l'éditeur.

### Partager et faire valider
- **« Partager la présentation »** — Comment : « Publier le lien », copier le « Lien public », « Désactiver le lien » ; options : « Protéger par mot de passe », « Expiration du lien », « Note de partage » affichée en haut ; « Envoyer » à un contact du client (nom, e-mail, choisi parmi les contacts du dossier ou saisi).
- **« Demander validation »** — Comment : envoie au contact une invitation personnelle à durée limitée ; statuts « Brouillon », « Publié », « Validation demandée », « Approuvé », « Modifications demandées ».
- **Côté client** — Comment : mot de passe si demandé ; « Laisser un retour » (nom, e-mail, commentaire) ; « Commenter » un bloc ; « Annoter » une image (jusqu'à 8 points avec une remarque chacun) ; « Approuver » ou « Demander des modifications » (avec l'invitation personnelle seulement). Captcha sur les envois.
- **Commentaires** — Comment : panneau « Commentaires » : par bloc ou global, « Résoudre », « Rouvrir », « Modifier », « Supprimer », « Retoucher au Studio » pour une image commentée ; chaque commentaire client arrive dans la cloche.

Qui : tout utilisateur ayant accès au dossier ; le client n'a pas besoin de compte.

### Écarts relevés
- Les boutons d'export s'affichent « HTML » et « PDF » sans verbe (« Exporter en… »).

---

## Coach
Des programmes d'entraînement courts et réguliers (anglais professionnel, gestion de projet, vente…) préparés par l'IA à partir du travail réel de la personne, corrigés à chaque réponse. Pour la montée en compétences de chacun.
Accès : menu de gauche > Création > « Coach », /app/coach ; accueil > « Aller au Coach ».

### Créer un programme
- **« Nouveau programme »** — Comment : 3 étapes. 1) le domaine : « Anglais professionnel », « Compétences métier », « Communication », « Gestion de projet », « Productivité », « Leadership », « Commercial », « Succès client », « Stratégie ». 2) le rythme : « Tous les jours », « Jours choisis » (lu à di), « Une fois par semaine », « À la demande » ; intensité « Léger · ~5 min », « Standard · ~15 min », « Intensif · ~30 min » ; heure. 3) le nom, puis « Créer mon programme ». La première séance se prépare aussitôt. Valeurs par défaut réglées par l'admin.

### Suivre un programme
- **Page du programme** — Comment : domaine, titre, message de continuité, sources utilisées (conversations, tâches, notes, projets, documents) ; « Séance du jour » avec « Commencer » ; si rien n'est prêt : « Rafraîchir », ajouter des sources, préparer la séance ; cartes de réflexes à revoir ; « Acquis » avec un score de maîtrise par notion.
- **Séance** — Comment : activités une par une avec barre de progression, son activable ; types d'exercice : texte libre, choix multiple, liste à cocher, cartes à associer, classement par glisser-déposer, matrice de décision, réponse orale, écouter-répéter, jeu de rôle conversationnel. Boutons « Valider », « Passer », « Retour au Coach ».
- **Correction** — Comment : verdict, « Ce qui tient », « À retravailler » (avec citation), « Ma version » et pourquoi elle est meilleure ; bouton de copie de la version corrigée. Si la correction tarde : réponse gardée, « Modifier ma réponse », « Réessayer la correction ».
- **Fin de séance** — Comment : « Séance terminée », notions acquises, avis « Trop facile / Bien dosé / Trop dur » (ajuste la suite).
- **Menu « … »** — « Modifier le programme » (nom, domaine, fréquence, intensité, heure, jours), « Couper / Activer les notifications », « Journal » (séances terminées), « Supprimer ».

Qui : si l'admin a activé le Coach et si le forfait l'inclut (sinon l'entrée disparaît et /app/coach renvoie à l'accueil).

### Limites et points à savoir
- Le mode privé ne couvre pas le Coach.
- Le badge « ~8 min » de la séance du jour est fixe, quelle que soit l'intensité choisie.

### Écarts relevés
- Badge « ~8 min » écrit en dur (resources/views/templates/app/coach.twig, ligne 125).
- Le bouton qui copie la version corrigée s'appelle « Resume » et est traduit « Reprendre » : le sens attendu est « Copier » ou « Réutiliser ».
- « Leadership » et « Standard · ~15 min » absents du catalogue fr-FR (affichés en anglais, sans gêne visible).

---

## Modèles (catalogue)
La liste de tous les modèles d'IA disponibles dans l'espace (texte, image, vidéo, voix…), avec leurs forces. Pour choisir le bon modèle avant de travailler.
Accès : menu de gauche > « Modèles », /app/models.

- **Recherche** — Comment : champ « Rechercher » (⌘/Ctrl + K y place le curseur).
- **Fiche modèle** — Comment : nom, description, pictogrammes « Peut analyser des images », « Suralimenté » (outils), « Raisonnement activé », « Expérimental », « Optimisé pour la vitesse » ; « Voir les détails du modèle » : intelligence, vitesse, fenêtre de contexte, sortie maximale, date des connaissances.
- **« Utiliser ce modèle »** — Comment : ouvre le Chat (texte) ou le Studio Image avec ce modèle déjà choisi.
- **Épingler** — Comment : « Épingler / Désépingler » fait remonter un modèle en tête (retenu par le navigateur).
- **Modèles hors forfait** — Comment : affichés pâles, avec « Mettre à niveau le forfait ».

Qui : tout utilisateur ; la liste dépend du forfait.

### Écarts relevés
- État vide copié du Classificateur : « There are no classification yet. » / « …classification matching your search. » (resources/views/templates/app/models.twig).
- Les modèles de transcription et d'intégration sont masqués de la liste.

---

## Classificateur (modération)
Vérifier si un texte contient des contenus à risque (harcèlement, haine, violence, sexualité, automutilation…). Pour relire un contenu avant publication.
Accès : menu de gauche > Applications > « Classificateur », /app/classifier.

- **« Nouvelle classification »** — Comment : coller un texte (« Type a prompt here... ») et lancer ; résultat « Content is considered safe… » ou liste des catégories signalées : Harcèlement (et menaces), Haine (et menaces), Automutilation (instructions, intention), Sexuel (mineurs), Violence (graphique) ; « Copier », « Supprimer » ; historique dans les Récents et la Bibliothèque.

Qui : seulement si l'admin l'a activé ; il ne figure pas dans la liste des sections de Bibliothèque attendue par le cahier de recette, il est donc probablement coupé sur la recette (à vérifier à l'écran).

### Écarts relevés
- Phrases de résultat en anglais à vérifier au catalogue (resources/views/templates/app/classifier.twig).

---

## Pages et fonctions présentes dans le code mais masquées ou désactivées
- **Bulle flottante de discussion (« brainstorm »)** — prévue pour toutes les pages, mais aucune page ne l'active : elle n'apparaît jamais (resources/views/layouts/main.twig, variable brainstorm_module jamais définie). La discussion parallèle du Chat dépend de la même variable et reste donc éteinte.
- **Bibliothèque de contenus du Writer** (/app/writer/library) — catalogue « Bibliothèque de contenus » avec familles de modèles et « Écriture libre » : page fonctionnelle mais liée nulle part.
- **Writer** (/app/writer/<id>) — n'est plus un outil : redirige vers l'assistant PromptKit, ou vers le Chat ou l'éditeur pour les anciens liens.
- **Explorer** (/app/explore) — redirige vers l'onglet Communauté du Studio Image (ou Vidéo).
- **Missions** (/app/missions) — redirige vers Routines, sauf pour lire un travail d'Agent ouvert depuis un e-mail ; /app/veille est un ancien nom de Routines.
- **Base de connaissances de l'espace** (/app/workspace/knowledge) — redirige vers Sources.
- **Entrée « Voix » du menu** — retirée (code commenté) ; la page /app/voiceover/voices existe toujours (module Musique et voix).
- **Rubrique « Engagement »** du menu — déclarée mais vide, donc jamais affichée.
- **Blog** (/blog, articles, archives, flux RSS, abonnement par e-mail avec confirmation et désinscription) et son administration (/admin/blog) — fonctionnels mais liés depuis aucun menu, ni public ni admin.
- **Aperçu de thème** (/preview?theme=…) — outil d'admin pour prévisualiser un thème public.
- **Deux blocs d'accueil morts** — un faux « Text Editor » de démonstration en anglais et un encart « PromptKit™ to → AI Studio » (resources/views/sections/dashboard/editor.twig et Promptkit-media.twig) : jamais inclus.
- **Interrupteur de thème dans le menu** — retiré ; le choix est dans Réglages > Général.
- **Documentation de l'API** (/app/api-docs) — n'existe que si l'API publique est activée ; sinon page introuvable.
- **Affiliation et versements** (/app/affiliates, /app/payouts, lien /r/<code>) — n'apparaissent que si l'admin active l'affiliation (à vérifier à l'écran).
- **Mode démo** — textes et bandeaux en anglais pour une installation de démonstration ; inactifs sur la recette.

---

Fichier : C:\Users\YVESSI~1\AppData\Local\Temp\claude\C--Users-YvesSIENI-Documents-Avatawork\41b19155-e527-4e94-94d6-8bb9e8eb5b8c\scratchpad\inventaire\00-navigation.md — 129 fonctionnalités listées.
