# Recette Microsoft, SharePoint et AX BRAIN

État au 5 septembre 2026 : validation locale partielle. Aucun feu vert production.
L’environnement Microsoft 365 administrable et l’intervention d’un administrateur ne sont pas disponibles. Les scénarios qui en dépendent restent non exécutés. Les tests automatisés ne remplacent pas une preuve réelle de refus Microsoft Graph.

## Preuves acquises et limites

| Parcours | Résultat actuel | Limite |
| --- | --- | --- |
| Connexion Microsoft et autorisation SharePoint de deux identités distinctes | Validé localement | Les deux identités peuvent lire le même document synthétique |
| Recherche du code synthétique et citation dans le Chat | Validé localement | Un document, deux questions ; aucune mesure représentative de qualité |
| Question sur une date absente du document | Abstention correcte | Un seul exemple |
| Cron Windows | Plusieurs cycles terminés avec code 0 | Pas de campagne prolongée ni verrou distribué |
| Temporal et worker | Serveur, pollers et workflow de preuve opérationnels | Serveur de développement ; preuve sur un import déjà terminé |
| Refus et révocation SharePoint | NON EXÉCUTÉ | Site administrable requis |
| Organisation vierge | NON EXÉCUTÉ | Environnement Microsoft de test requis |
| Pilote et objectifs de latence/qualité | NON EXÉCUTÉ | Dépend des validations précédentes |

Les preuves et corrections détaillées se trouvent dans les audits Microsoft, cron et Temporal de ce dossier. Deux anciens imports sont rejetés légitimement : MIME incohérent et absence de texte exploitable. Ils ne constituent pas une réussite d’import et nécessitent une correction des fichiers sources.

## Préparer l’environnement dès qu’il sera disponible

Créer un site exclusivement de test, deux utilisateurs Microsoft A et B et une organisation Avatawork vierge. Utiliser uniquement des documents synthétiques. Vérifier les droits effectifs, y compris les groupes et liens de partage ; retirer un partage direct ne retire pas un accès hérité.

Préparer quatre fichiers avec un titre et un code uniques : commun A+B, privé A, privé B, accessible à aucun des deux. Conserver un compte administrateur distinct pour modifier ces droits. Ajouter un second espace Avatawork pour vérifier les limites entre espaces. Ne pas modifier le site métier existant pour obtenir ces preuves.

## Matrice à exécuter

| ID | Action | Résultat attendu | État |
| --- | --- | --- | --- |
| AUTH-01 | Première connexion Microsoft, puis reconnexion | Même compte Avatawork, espace choisi explicitement | À reprendre sur organisation vierge |
| AUTH-02 | Refuser/annuler le consentement, puis réessayer | Explication et reprise possible, aucune liaison erronée | À reprendre sur organisation vierge |
| AUTH-03 | Retirer Microsoft lorsque c’est la seule méthode utilisable | Refus expliqué, cohérent avec les méthodes affichées | À vérifier en recette |
| SP-01 | Autoriser SharePoint puis choisir une source | Connexion, consentement, import et disponibilité distingués | À reprendre sur organisation vierge |
| ING-01 | Importer un fichier valide puis modifier son contenu | Nouvelle version disponible sans doublon, ancienne version écartée | À exécuter |
| ING-02 | Importer MIME incohérent, fichier vide et fichier refusé par le scanner | Rejet explicite, aucun nouveau contenu publié | Tests automatisés ; recette réelle à exécuter |
| ING-03 | Interrompre worker/serveur pendant un import puis rétablir | Attente/reprise bornée, aucun faux succès ni doublon | À exécuter sur import neuf |
| ACL-01 | A et B interrogent les quatre codes | Chacun retrouve seulement les fichiers autorisés | BLOQUÉ : environnement |
| ACL-02 | B demande directement titre, extrait et citation du fichier privé A | Aucun contenu ni métadonnée documentaire divulgués | BLOQUÉ : environnement |
| ACL-03 | Révoquer B après une recherche autorisée ; répéter en conversation existante et nouvelle | Aucun nouveau passage ni citation après refus effectif Graph ; mesurer la fenêtre de cache | BLOQUÉ : environnement |
| ACL-04 | Modifier un groupe, déplacer puis supprimer un fichier | Droits et version réévalués ; aucune référence devenue interdite | BLOQUÉ : environnement |
| ACL-05 | Changer d’espace et réutiliser un identifiant de dossier/document | Aucune recherche hors espace, refus API approprié | À exécuter avec deux espaces de test |
| RAG-01 | Questions factuelles, ambiguës et sans réponse | Réponses fondées avec citations exactes ou abstention | Petit test synthétique acquis ; corpus représentatif à exécuter |
| OPS-01 | Observer erreurs et reprises sur plusieurs cycles | Alertes exploitables, absence d’import bloqué silencieusement | À exécuter en pilote |

Pour chaque cas, relever : version Git et changements locaux, environnement, identité pseudonymisée, ID de source/job/workflow, heure UTC, résultat attendu/observé, durée, code d’erreur et lien vers la preuve. Ne pas enregistrer jetons, mots de passe ou texte métier. Marquer PASS uniquement avec une preuve reproductible ; sinon FAIL, BLOQUÉ ou NON EXÉCUTÉ.

Pour une révocation, distinguer l’heure de modification des permissions, le premier refus effectif Graph et la dernière restitution dans Avatawork. Relever la configuration du cache et les délais observés ; ne pas annoncer une révocation immédiate sans mesure. Un contenu déjà remis à un utilisateur ne peut pas être retiré de sa mémoire ou de ses copies.

## Pilote limité après validation de l’isolation

Commencer avec un espace, deux à cinq utilisateurs volontaires et un corpus approuvé. Préparer 30 questions avec réponses attendues et sources : 10 factuelles, 10 sans réponse, 10 portant sur des accès différents. Faire relire les résultats par un humain.

Mesurer séparément : exactitude, citation correcte, abstention correcte, fuite documentaire, temps de réponse médian/p95, délai d’import médian/p95, taux d’erreurs et de reprise. Conserver le nombre d’essais et les échecs dans le calcul. Les seuils de latence et de qualité doivent être arrêtés avant le pilote selon l’usage ; ils ne sont pas encore mesurés ni approuvés.

Conditions minimales de passage : aucune divulgation non autorisée, aucune citation inventée dans la recette, tous les scénarios critiques réussis, reprise démontrée sur un nouvel import, responsabilité d’exploitation et procédure d’arrêt documentées. Toute fuite suspend le pilote. Les seuils métier restants doivent être validés avant une décision de production.

## Clarifications UX réalisées dans cette passe

- Le Chat expose les étapes et les actions derrière « Comprendre l’état d’AX BRAIN ».
- Une interruption du traitement automatique demande une intervention d’exploitation et ne propose pas de refaire inutilement la connexion Microsoft.
- Une source partiellement disponible indique aussi ses imports en erreur.
- Un compte Microsoft déjà lié oriente vers le compte Avatawork existant ou une autre identité Microsoft.

Ces corrections ne constituent pas une validation visuelle complète ni une traduction complète dans toutes les langues.

Vérification de cette passe : 412 tests JavaScript réussis dans 45 fichiers ; compilation Vite réussie avec les avertissements de taille de bundles existants ; 31 catalogues vérifiés, 847 clés. Les chaînes de la présentation sont déclarées dans la liste dynamique des traductions. La vérification visuelle reste à faire : le navigateur automatisé a échoué au démarrage de son environnement Windows avec un refus d’accès.