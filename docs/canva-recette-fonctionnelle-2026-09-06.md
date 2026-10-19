# Recette fonctionnelle Canva — 6 septembre 2026

## État de livraison

Branche vérifiée : **refonte/styles**. Les corrections et tests ci-dessous sont livrés. **La recette de bout en bout n’est pas déclarée complète** : la reprise sur HTTPS a validé les aperçus et une vidéo Kling à 5 s, mais le navigateur piloté n’a pas appliqué la largeur mobile de 390 px. Le flux global n’a pas été relancé intégralement après correction : le nœud vidéo seul a été repris pour réutiliser l’image existante.

Projet conservé : **Recette Canva 2026-09-06**, `01a07408-ebf6-71d1-999f-08b2aabb5e1e`.
Adresse : `https://avatawork.localhost/app/visual-studio?project=01a07408-ebf6-71d1-999f-08b2aabb5e1e`.
Données synthétiques uniquement : sphère bleue sur fond blanc et rotation lente, sans dossier ni contexte privé.

Aucune dépendance, passerelle directe Studio → Canva, modification de projection publique serveur, fusion ou publication du dépôt.

## Corrections livrées

| Commit | Correction et raison |
| --- | --- |
| `6f5bfcbb` | Conservation du projet actif et de son adresse après rechargement, acquis de la recette précédente. |
| `83b3c73d` | Audit des modèles compatible CRLF Windows, acquis. |
| `bed94233` | Dates des projets et indication du menu d’enregistrement, acquis. |
| `688f295a` | Huit confirmations natives remplacées par une modale ADN commune ; décisions attendues et actions protégées contre les changements de contexte. |
| `a99b59e1` | Compteurs publics singuliers/pluriels FR/EN. Synchronisation de la version après partage/révocation pour éviter un faux conflit 409 lors du partage suivant. |
| `94dcc073` | Tests de parcours et correctifs : attente de la dernière sauvegarde sérialisée avant navigation ; ancienne exécution annulée incapable de réinitialiser les nœuds du lancement suivant ; annulation d’un modèle conservant sa prévisualisation et le focus. |
| `bf52001f` | Validation vidéo limitée aux entrées du parcours actif ; les médias requis seulement pour l’édition ne bloquent plus la création. |
| `46ad40eb` | Choix du parcours réellement supporté par le modèle ; coût d’un modèle à durée fixe insensible à une ancienne durée incompatible. |
| `502a0dbe` | Dates des images et vidéos de bibliothèque interprétées comme timestamps API, au lieu de dates de janvier 1970. |
| `7117dd80` | Focus rendu au sélecteur de projet quand la ligne qui déclenchait une navigation a déjà disparu après un échec de sauvegarde. |

| `b3abc3bd` | Durées Kling O1 Standard en création limitées à 5/10 s ; anciennes valeurs incompatibles bloquées avant appel ; paramètres conservés dans le calcul du coût global. |

## Lot A — confirmations

La modale utilise les primitives ADN, une promesse unique, un seul dialogue concurrent et un arrière-plan `inert`. Annuler reçoit le focus initial ; Tab reste dans la fenêtre ; Échap et fond annulent ; fermeture et changement de projet résolvent négativement la demande. Focus restitué au déclencheur ou au menu source. Les clés anglaises et françaises sont présentes.

Les callbacks relisent le contexte et les cibles après attente. Les suppressions multiples sont séquentielles et reconstruisent nœuds/liens depuis l’état courant. Aucun `window.confirm` ne reste dans les deux entrées Canva principale et publique.

| Action | Vérification réalisée |
| --- | --- |
| Quitter après échec de sauvegarde | Tests : refus de navigation sans décision, annulation conserve le projet, choix explicite permet de quitter. Chrome à deux onglets : annulation conserve le titre local périmé ; confirmation permet le retour au projet principal ; Échap restitue le focus au sélecteur de projet. |
| Mettre un projet à la corbeille | Chrome : annulation conserve la copie ; confirmation retire la copie et revient au projet principal avec la bonne URL. |
| Révoquer un lien | Chrome : annulation puis confirmation ; preuves HTTP anonymes ci-dessous. Échec serveur simulé. |
| Réinitialiser le canva | Chrome : clic sur le fond annule sans perdre l’image ; confirmation sur une copie remplace le flux par défaut. |
| Appliquer un modèle | Chrome et tests : annulation conserve le flux et sa prévisualisation ; confirmation charge les nœuds, liens et réglages. |
| Supprimer un modèle personnel | Chrome : création d’un modèle temporaire, annulation le conserve, confirmation le retire. |
| Réinitialiser un nœud | Chrome : dialogue sur le résultat image, Tab aller/retour, Échap, focus rendu, résultat conservé. |
| Supprimer la dernière sortie | Chrome : avertissement explicite et annulation conservant la sortie. Tests de suppression multiple, décision attendue et interruption au changement de projet. |

## Lot B — partage public

Le lien de recette préexistant a été contrôlé puis révoqué. Lecture publique, vue Flux, recherche, état sans correspondance et invite intégrale ont été vérifiés. La projection obtenue contient uniquement les champs permis, sans contexte privé ni métadonnées fournisseur interdites. Le serveur de projection n’a pas été modifié.

| Étape | HTML anonyme | JSON anonyme |
| --- | ---: | ---: |
| Lien initial actif, puis annulation de révocation | 200 | 200 |
| Révocation confirmée du lien initial | 404 | 404 |
| Nouveau lien créé | 200 | 200 |
| Ancien lien après création du nouveau | 404 | 404 |
| Nouveau lien révoqué en fin de recette | 404 | 404 |
| Recontrôle final indépendant des deux liens | 404 chacun | 404 chacun |

Préfixes des jetons contrôlés : `0b1dedb3` et `ac889a6b`. Contrôles effectués par de nouvelles requêtes `Invoke-WebRequest` sans cookies de session, avec et sans `?format=json`. La copie du lien a été lue dans le presse-papiers. Le test de révocation HTTP 500 exige une erreur et aucune annonce de réussite ni mutation des métadonnées.

## Lot C — tests sans consommation

**65 tests Canva/heavy-features réussis**, plus **64 tests generation-references**, soit **129 tests dans 12 fichiers**, aucun ignoré. Ils testent les helpers et les callbacks métier réels extraits du JSX avec des API et fournisseurs simulés. Ils ne constituent pas une suite E2E authentifiée complète et aucun mode de simulation n’a été ajouté à la production.

Couverture : adresse du projet ; sauvegardes sérialisées et dernier instantané attendu ; refus 409 sans écrasement ; retour tardif d’un ancien projet ; échec de sauvegarde et départ explicite ; modèle annulé/appliqué avec réglages ; contexte, droits, exécution ou cible changés pendant une confirmation ; suppressions séquentielles et dernière sortie ; entrées manquantes sans appel ; cycles bloqués ; vagues avec branches parallèles et dépendances ; erreur d’un nœud ; réponse tardive et annulation ; sondage limité à 120 tentatives ; identifiants et routes Studio Image/Vidéo ; partage ; coût et routage des modèles.

Les erreurs, annulations et conflits ont d’abord été exercés sans appels fournisseur. Les tests ne sont pas marqués réussis par contournement d’authentification. Le conflit 409 est couvert en tests client et PHP. Deux onglets authentifiés ont aussi été manipulés : le second sauvegarde un titre, le premier périmé affiche « Modifié ailleurs ». Une lecture indépendante du dépôt confirme le titre du second et les quatre nœuds, sans écrasement. Le rechargement retrouve cette version sauvegardée. La trace réseau brute du 409 n’a pas été capturée ; le statut applicatif et le contrôle de persistance sont les preuves manuelles.

Chrome bureau : création vierge/renommage/rechargement acquis de la première recette ; remplacement par modèle, huit dialogues selon le tableau, duplication avec nouvel identifiant, changement de projet sans perte du contenu, recherche bibliothèque et retour d’une image neuve vérifiés. Copie temporaire `01a07637-3829-72a2-bf7e-dd579aad3500` mise à la corbeille après vérification. Modèle temporaire supprimé. Nouveau projet créé depuis le modèle Image vers vidéo : `01a07642-02ad-73a2-bf44-548a02d0b416`, quatre nœuds et trois liens, adresse mise à jour. Ce projet a servi au conflit à deux onglets puis a été mis à la corbeille ; son onglet périmé a été fermé.

**390 px non validé** : le contrôle de viewport a annoncé 390 × 844, mais `innerWidth` et `clientWidth` mesurés restaient à 1536 ; la capture ne prouve pas un rendu mobile. Les essais ont été remis au viewport normal. Ne pas compter ce scénario comme réussi.

## Lot D — essai réel et conservation

Un seul lancement global du flux Invite → Image → Vidéo → Sortie a été effectué, avec un nœud supplémentaire de direction de mouvement. Progression réelle observée : vague 1/2 (image en cours, vidéo en attente), image terminée puis lancement vidéo ; arrêt après erreur vidéo. Les branches parallèles sont couvertes en simulation.

L’image Ideogram 4 a réussi. Ressource `01a07626-212f-7313-ba49-4ecd92d3bf2a`, JPEG 1024 × 576, conservée après sauvegarde et rechargement. L’ouverture depuis l’inspecteur dirige vers `/app/imagine/01a07626-212f-7313-ba49-4ecd92d3bf2a` ; le Studio affiche le même identifiant, le modèle et l’invite. Le retour par Image source → Bibliothèque reprend cet identifiant et reste conservé au rechargement, sans appel de génération.

Kling O1 Standard à 3 s a échoué avec une erreur de durée. Après diagnostic et nouvelle réservation préalable, Lucy-14B a été lancé sur le seul nœud vidéo, en réutilisant l’image ; il a échoué avec `Internal Server Error`. Les deux erreurs sont persistées côté serveur, états 4. À la demande de l’utilisateur, un troisième essai vidéo a été effectué sur HTTPS avec Kling O1 Standard à 5 s, après réservation de 462 crédits. Il a réussi à 10:47:33 UTC : vidéo `01a07653-425c-739f-8765-5ac1a99adcb2`, MP4 1280 × 720, durée média 5,041667 s. Lecture réelle dans Canva, absence d’erreur média, persistance après rechargement et ouverture dans Studio Vidéo vérifiées. Le retour par Vidéo source → Bibliothèque reprend le même identifiant sans génération ; le nœud est nommé « Vidéo source — retour bibliothèque ». Les réglages n’offrent désormais que 5 s et 10 s pour cette création Kling ; une ancienne durée incompatible est bloquée avant requête. L’estimation globale affichée après rechargement est 470,25 (image 8,25 + vidéo 462).

**Total engagé : 1 187,45 / 6 000 crédits**, dont **462 confirmés** et **725,45 conservés en réserve** pour les trois premiers essais. Disponible : **4 812,55 crédits**. Le zéro enregistré sur les premières ressources ne permet pas de libérer leurs réserves. Détail, paramètres, horaires et identifiants : [journal de crédits](canva-recette-credits-2026-09-06.md).

### Reprise sur l’origine HTTPS correcte

Les premiers contrôles utilisaient `http://localhost`, tandis que les médias exposaient `https://avatawork.localhost/uploads/...`. Le diagnostic précédent de configuration globale défaillante était trop affirmatif. Sur l’origine HTTPS demandée par l’utilisateur, Chrome affiche les images et la vidéo correctement, sans modification de la configuration globale ni des URL stockées. Ce constat ne permet pas d’attribuer l’erreur interne Lucy au domaine local.

Les deux anciens liens de partage ont aussi été recontrôlés en HTTPS : quatre nouvelles requêtes anonymes, HTML et JSON, retournent 404. Curl utilise la résolution locale explicite et `--ssl-revoke-best-effort` pour le certificat local (sans désactiver la validation de chaîne, sans cookies).

## Validation technique finale

- Esbuild du JSX principal vers `var/tmp/canva-confirm-build` : réussi.
- Trois suites imposées puis ensemble Canva/heavy-features et generation-references : 129 tests réussis, aucun ignoré.
- `npm run build` : réussi ; cache limité à `var/cache/@*` purgé après vérification des chemins absolus Windows.
- `php vendor/bin/phpunit tests/Unit/VisualStudio` : 14 tests, 61 assertions, réussis.
- `php vendor/bin/phpunit tests/Unit/Ai/VideoFrameOrderTest.php` : 5 tests, 14 assertions, réussis.
- `npm run qa:visual-studio:models` : 108 modèles validés.
- Avertissements Vite existants : pseudo-éléments `::highlight` et chunks volumineux.
- Contrôles visuels bureau avant les commits de code. Nouvelle requête anonyme finale : quatre réponses 404.

## Conditions restantes pour prononcer la recette complète

1. Rejouer les parcours structurants à une largeur réellement mesurée de 390 px, notamment focus, boutons, Échap et défilement. Le contrôle de taille a été sans effet et le pilotage a ensuite perdu son attachement au navigateur ; aucun succès mobile n’est compté.
2. La progression réelle a été observée sur le lancement global initial jusqu’au refus de durée, puis la réussite sur le nœud vidéo corrigé. Un lancement global intégralement réussi n’a pas été redémontré après correction, pour éviter une régénération inutile ; les vagues et dépendances sont couvertes par les tests simulés.

L’erreur interne de Lucy reste inexpliquée ; elle n’empêche plus le parcours vidéo validé avec Kling à 5 s. Aucun nouvel essai Lucy ni appel automatique n’a été effectué.

Les liens de test sont révoqués, le projet principal et les résultats disponibles sont conservés pour revue. Ces limites empêchent une déclaration de recette complète malgré les corrections et tests livrés.
