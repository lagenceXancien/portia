# Captures à prendre pour le cahier « Réglages et administration »

Clés `shot` de `docs/recette/reglages.json` (10 captures). Adresse de départ : https://recette.avatawork.com/app (en local : https://avatawork.localhost/app, jamais http://localhost). Interface en français, fenêtre large (au moins 1 280 px) sauf mention contraire, thème clair, compte de testeur membre de « L'Agence X » sauf mention « propriétaire ». Cadrer sur la zone utile, sans la barre du navigateur. Aucun secret ne doit être visible : pas de clé API, pas de mot de passe, pas de valeur d'en-tête de connecteur, pas de coordonnées bancaires ou PayPal, pas de lien d'invitation complet. Aucune capture ne demande de saisir un mot de passe, une clé ou un moyen de paiement, ni de connecter un vrai compte tiers. Flouter les adresses e-mail réelles (les adresses de test de recette peuvent rester). Les noms de collègues réels sont floutés ou remplacés par ceux des comptes de test.

Colonne « Coût » : aucun = écran atteignable sans lancer de travail ni modifier un réglage ; faible = une action réversible à défaire juste après ; propriétaire = à prendre avec le compte propriétaire de l'espace de recette.

Colonne « Ancienne image » : la clé existait déjà dans `reglages.shots.json`. « réutilisable » = l'écran n'a pas changé depuis la capture du 09/10 ; « à refaire » = l'écran a changé depuis (passage du 08/10, renommage du 10/10, page Connecteurs du 11/10) ou la clé désigne maintenant un autre écran.

| Clé | Écran à capturer | Coût | Ancienne image |
| --- | --- | --- | --- |
| 1.1 | Menu du compte ouvert, en bas à gauche, avec « Raccourcis » | aucun | à refaire |
| 1.2 | Carte d'accueil des Paramètres avec « Connexion et partage » et « Connecteurs » | aucun | à refaire |
| 2.1 | Page Paramètres › Général, haut de page | aucun | réutilisable |
| 2.4 | Page Paramètres › Fonctionnalités avec la ligne « Connecteurs » | aucun | à refaire |
| 4.1 | Aperçu de l'espace vu par un membre, avec la carte « Connexions MCP » et l'équipe | aucun | réutilisable si la carte « Connexions MCP » y figure, sinon à refaire |
| 4.4 | Section Consommation de l'Aperçu | propriétaire | nouvelle (jamais prise) |
| 5.2 | Message de refus d'une invitation ouverte avec le mauvais compte | faible, puis supprimer l'invitation (propriétaire) | nouvelle (jamais prise) |
| 6.1 | Page Facturation vue par un membre | aucun | réutilisable |
| 7.1 | Page Connecteurs, onglet « Les vôtres », haut de page | aucun | nouvelle |
| 7.3 | Partie « Applications » de la page Connecteurs, avec les rayons et les logos | aucun | nouvelle |

## 1.1 Menu du compte

1. Se connecter avec le compte de testeur, ouvrir https://recette.avatawork.com/app.
2. Cliquer sur le nom du compte, en bas à gauche. Le menu doit montrer le bloc de l'espace (icône d'immeuble, « L'Agence X », forfait, deux flèches) puis « Compte », « Facturation », « Paramètres » (avec ses touches), « Raccourcis » (avec ses touches), « Affiliés » (si le programme est ouvert) et « Déconnexion ».
3. Ne rien sélectionner. Cadrer le menu ouvert et le bouton du compte en dessous.
4. Si « Raccourcis » est absent, capturer quand même et le signaler : la version en ligne n'est pas celle du cahier.

## 1.2 Carte d'accueil des Paramètres

1. Ouvrir https://recette.avatawork.com/app/settings.
2. Fenêtre à 1 280 px. Le menu de gauche liste les groupes « Compte » (Général, Compte, Sécurité, Fonctionnalités, Connexion et partage, Connecteurs, Raccourcis), « Espace de travail » et « Affiliation » si présent.
3. Cadrer le titre « Paramètres », le menu latéral et au moins les groupes « Compte » et « Espace de travail », avec les cartes « Connexion et partage » et « Connecteurs » lisibles.

## 2.1 Page Général

1. Ouvrir https://recette.avatawork.com/app/settings/general.
2. Apparence réglée sur « Système » ou « Clair ».
3. Cadrer la carte du haut (nom, « Membre depuis », « Paramètres du compte ») et la section « Préférences » (apparence, langue, ligne « Fonctionnalités »).
4. Laisser l'instruction pour le chat vide. Flouter le nom si ce n'est pas un compte de test.

## 2.4 Page Fonctionnalités

1. Ouvrir https://recette.avatawork.com/app/settings/capabilities.
2. Cadrer toute la liste, y compris « Intelligence Documentaire » marquée « Automatique », la ligne « Connecteurs » et, s'il y en a, un bouton « Mettre à niveau ».
3. Tous les interrupteurs dans leur état d'origine (« Connecteurs » allumé). Ne rien modifier pour la capture.

## 4.1 Aperçu de l'espace de travail (membre)

1. Ouvrir https://recette.avatawork.com/app/workspace (ou menu du compte › bloc de l'espace).
2. Cadrer le titre « Espace de travail », la section « Général » (nom sans crayon, carte « Abonnement »), la carte « Connexions MCP » avec « Gérer les connexions », et la section « Équipe » avec « Total N membres » et les badges « Vous » et « Propriétaire ».
3. Attendre que les icônes soient chargées (les carrés vides disparaissent après quelques secondes).
4. Flouter les noms et adresses des collègues réels.

## 4.4 Consommation (propriétaire)

1. Avec le compte propriétaire, ouvrir https://recette.avatawork.com/app/workspace et défiler jusqu'à « Consommation ».
2. Laisser la période sur « Ce mois-ci ». Attendre que le total, « Par type » et « Par membre » soient affichés.
3. Cadrer le titre, le menu « Période », le bouton « Exporter en CSV », le total, les deux listes et, si présent, « Les plus coûteux ».
4. Flouter les noms des collègues réels. Ne pas cliquer sur « Exporter en CSV ».

## 5.2 Message de refus d'invitation

1. Avec le compte propriétaire, sur https://recette.avatawork.com/app/workspace, « Inviter un membre », saisir l'adresse de test fournie par l'équipe de recette, « Envoyer l'invitation ».
2. Cliquer sur l'icône de lien à côté du badge « Invité » pour copier le lien d'invitation.
3. Ouvrir ce lien avec le compte de testeur (connecté, autre adresse). L'Aperçu s'affiche avec en haut « Cette invitation a été envoyée à … Connectez-vous avec cette adresse pour rejoindre l'espace. »
4. Capturer dans les premières secondes, la page avec le message visible. Ne pas montrer le lien dans la barre d'adresse.
5. Supprimer ensuite l'invitation (propriétaire : « Actions » de la ligne « Invité » › « Supprimer l'invitation » › « Supprimer »).

## 6.1 Page Facturation (membre)

1. Ouvrir https://recette.avatawork.com/app/billing.
2. Cadrer le titre « Facturation », la carte du forfait avec « Crédits par mois » et la phrase « Le propriétaire de l'espace de travail peut changer le forfait », la carte « Crédits d'utilisation » et la section « Utilisation » avec sa barre.
3. Ne cliquer sur aucun bouton. Si « Dernières commandes » est visible, flouter les montants.

## 7.1 Page Connecteurs (onglet « Les vôtres »)

1. Ouvrir https://recette.avatawork.com/app/settings/connections (ou Paramètres › Connecteurs, puis l'onglet « Les vôtres »).
2. Attendre la fin du chargement (plus de lignes grisées).
3. Cadrer le titre « Connecteurs », le bouton « Ajouter un connecteur » s'il existe, les onglets « Les vôtres » et « Découvrir », la recherche et la ligne du serveur de L'Agence X avec son état.
4. Ne cliquer ni sur « Connecter » ni sur « Ajouter un connecteur ». Si l'adresse du serveur s'affiche sous son nom, la laisser (ce n'est pas un secret) sauf avis contraire de l'équipe de recette.

## 7.3 Partie « Applications »

1. Sur la même page, défiler jusqu'au titre « Applications ».
2. Aucune application ne doit être connectée pour la capture : « Vos connecteurs » affiche « Aucune app connectée pour l'instant. Connectez-en une ci-dessous. ».
3. Cadrer le titre « Applications » avec sa phrase, la recherche « Rechercher un outil », « Vos connecteurs » et au moins deux rayons avec leurs logos et un lien « Voir … et N autres ».
4. Attendre le chargement des logos. Ne cliquer sur aucun « + ».
