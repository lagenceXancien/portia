# Captures à prendre pour le cahier « Réglages et administration »

Clés `shot` de `docs/recette/reglages.json` (9 captures). Adresse de départ : https://recette.avatawork.com/app (en local : https://avatawork.localhost/app, jamais http://localhost). Interface en français, fenêtre large (au moins 1 280 px) sauf mention contraire, thème clair, compte membre de « l'Agence X » sauf mention « propriétaire ». Cadrer sur la zone utile, sans la barre du navigateur. Aucun secret ne doit être visible : pas de clé API, pas de mot de passe, pas de coordonnées bancaires ou PayPal, pas de lien d'invitation complet. Flouter les adresses e-mail réelles (les adresses de test de recette peuvent rester). Les noms de collègues réels sont floutés ou remplacés par ceux des comptes de test.

Colonne « Coût » : aucun = écran atteignable sans lancer de travail ni modifier un réglage ; faible = une action réversible à défaire juste après ; propriétaire = à prendre avec le compte propriétaire de l'espace de recette.

| Clé | Écran à capturer | Coût |
| --- | --- | --- |
| 1.1 | Menu du compte ouvert, en bas à gauche | aucun |
| 1.2 | Carte d'accueil des Paramètres avec ses cartes et le menu latéral | aucun |
| 2.1 | Page Paramètres › Général, haut de page | aucun |
| 2.3 | Page Souvenirs avec la jauge et un souvenir de test | faible, puis supprimer |
| 2.4 | Page Paramètres › Fonctionnalités avec la liste des outils | aucun |
| 4.1 | Aperçu de l'espace de travail vu par un membre, section Équipe | aucun |
| 4.4 | Section Consommation de l'Aperçu vue par le propriétaire | propriétaire |
| 5.2 | Message d'erreur d'une invitation ouverte avec le mauvais compte | faible, puis supprimer l'invitation (propriétaire) |
| 6.1 | Page Facturation vue par un membre | aucun |

## 1.1 Menu du compte

1. Se connecter avec un compte membre, ouvrir n'importe quelle page de l'application, par exemple https://recette.avatawork.com/app.
2. Cliquer sur le nom du compte, en bas à gauche, pour ouvrir le menu. Il doit montrer le bloc de l'espace de travail (icône d'immeuble, nom, forfait, deux flèches) puis « Compte », « Facturation », « Paramètres », « Raccourcis », « Affiliés » (si le programme est ouvert) et « Déconnexion ».
3. Ne rien sélectionner. Cadrer le menu ouvert et le bouton du compte en dessous.
4. Flouter l'adresse e-mail si elle est affichée à la place du forfait.

## 1.2 Carte d'accueil des Paramètres

1. Ouvrir https://recette.avatawork.com/app/settings (ou cliquer sur le fil d'Ariane « Paramètres » depuis une page de réglages).
2. Fenêtre à 1 280 px. Le menu de gauche liste « Compte », « Espace de travail » et « Affiliation » si présent, et les cartes occupent la zone centrale en deux colonnes.
3. Cadrer le titre « Paramètres », le menu latéral et au moins les groupes « Compte » et « Espace de travail ».
4. Si « Connecteurs » ou « Clés API » sont absents, capturer quand même et le noter.

## 2.1 Page Général

1. Ouvrir https://recette.avatawork.com/app/settings/general.
2. Interface en français, apparence réglée sur « Système » ou « Clair ».
3. Cadrer la carte d'identité du haut (nom, « Membre depuis », « Paramètres du compte ») et la section « Préférences » avec les trois pastilles d'apparence, la langue et la ligne « Fonctionnalités ».
4. Laisser l'instruction pour le chat vide. Flouter le nom si ce n'est pas un compte de test.

## 2.3 Page Souvenirs

1. Créer un souvenir de test : Paramètres › Général › section « Souvenir » › « Gérer » (adresse /app/settings/memories) › « Nouvelle mémoire », saisir « Mon client préféré est TEST recette. », « Enregistrer ».
2. Option : ouvrir son menu « Actions » › « Garder dans le contexte » pour que le badge « Toujours dans le contexte » apparaisse.
3. Cadrer le titre « Souvenirs », le bouton « Nouvelle mémoire », la jauge « Mémoire remplie à … % » avec son compteur et la ligne du souvenir.
4. Supprimer le souvenir de test ensuite (menu « Actions » › « Supprimer » › confirmer).

## 2.4 Page Fonctionnalités

1. Ouvrir https://recette.avatawork.com/app/settings/capabilities (ou Paramètres › Fonctionnalités).
2. Cadrer la section « Outils » avec sa phrase d'explication et toute la liste, y compris la ligne « Intelligence Documentaire » marquée « Automatique » et, s'il y en a, un bouton « Mettre à niveau ».
3. Tous les interrupteurs dans leur état d'origine. Ne rien modifier pour la capture.

## 4.1 Aperçu de l'espace de travail (membre)

1. Avec un compte membre, ouvrir https://recette.avatawork.com/app/workspace (ou menu du compte › bloc de l'espace).
2. Cadrer le titre « Espace de travail », la section « Général » (nom de l'espace sans crayon, carte « Abonnement » avec « Aperçu de la facturation ») et la section « Équipe » avec « Total N membres », le badge « Vous » et le badge « Propriétaire ».
3. Attendre que les icônes soient chargées (les carrés vides disparaissent après quelques secondes).
4. Flouter les adresses e-mail des collègues réels.

## 4.4 Consommation (propriétaire)

1. Avec le compte propriétaire, ouvrir https://recette.avatawork.com/app/workspace et défiler jusqu'à la section « Consommation ».
2. Laisser la période sur « Ce mois-ci ». Attendre que le total, « Par type » et « Par membre » soient affichés (pas d'états grisés).
3. Cadrer le titre « Consommation », le menu « Période », le bouton « Exporter en CSV », le total, les deux listes et, si présent, « Les plus coûteux ».
4. Flouter les noms des collègues réels. Ne pas cliquer sur « Exporter en CSV ».

## 5.2 Message de refus d'invitation

1. Avec le compte propriétaire, ouvrir https://recette.avatawork.com/app/workspace, bouton « Inviter un membre », saisir l'adresse de test fournie par l'équipe de recette, « Envoyer l'invitation ».
2. Survoler l'icône de lien à côté du badge « Invité » et cliquer dessus pour copier le lien d'invitation.
3. Rester connecté avec le compte propriétaire, ouvrir ce lien dans la barre d'adresse. L'Aperçu s'affiche avec un message d'erreur en haut : « Cette invitation a été envoyée à … Connectez-vous avec cette adresse pour rejoindre l'espace. »
4. Capturer dans les premières secondes, la page entière avec le message visible. Ne pas montrer le lien dans la barre d'adresse (le recadrer).
5. Supprimer ensuite l'invitation (menu « Actions » de la ligne « Invité » › « Supprimer l'invitation » › « Supprimer »).

## 6.1 Page Facturation (membre)

1. Avec un compte membre, ouvrir https://recette.avatawork.com/app/billing (menu du compte › « Facturation »).
2. Cadrer le titre « Facturation », la carte du forfait avec « Crédits par mois », la carte « Crédits d'utilisation » et la section « Utilisation » avec sa barre.
3. Aucun bouton d'achat ou de changement ne doit apparaître pour un membre. Ne cliquer sur aucun bouton.
4. Si la section « Dernières commandes » est visible, flouter les montants.
