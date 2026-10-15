# Qualification complète avant livraison

Statut de tous les tests ci-dessous : **À EXÉCUTER**, sauf V00. Ce plan n'affirme pas une validation API, Linux ou production déjà obtenue.

## Protocole commun

Versionner commit, runtime/hash/schéma, modèle, tier, skills, outils, tarifs, infrastructure et jeux de données synthétiques. Utiliser une clé de qualification séparée sous plafond autorisé. Pas de données réelles de clients avant décision du responsable des données. Exécuter baseline Avatawork actuelle et nouvelle intégration sur les mêmes tâches ; répéter les cas stochastiques et rapporter distribution/échecs, pas seulement la meilleure réponse. Nombre de cas et seuils métier : à définir avant campagne avec Produit/QA.

| ID | Frontière et scénario | Preuve exigée / critère de fin |
|---|---|---|
| V00 | CLI et schémas hors ligne | **Exécuté** : version 0.153.4, schémas default/experimental, différences ; aucun appel modèle |
| V01 | Auth API, handshake, modèle admissible, erreur clé/quota | Captures filtrées des réponses et événements ; modèles interdits refusés ; aucune dépendance ChatGPT |
| V02 | Contrat fournisseur | Création/read/resume/fork/steer/interrupt sur runtime épinglé ; changements de noms/champs testés ; requêtes inconnues jamais auto-approuvées |
| V03 | Isolement et ACL | Deux tenants, deux utilisateurs du même tenant avec droits différents ; falsification IDs, liens fichiers, contexte, mémoire et tokens ; zéro accès interdit dans les cas définis |
| V04 | Matrice de crashes | Avant/après transaction/outbox/start RPC/réponse/effet externe/settlement ; aucun doublon autorisé ; ambiguïtés classées et rapprochement effectué |
| V05 | Déconnexion/reconnexion | Fermer navigateur, reconnecter autre appareil autorisé, curseur ancien ou dupliqué ; tâche continue, événements cohérents, snapshot récupérable |
| V06 | Questions et validations | Expiration, refus, double réponse, décideur retiré, cible modifiée, worker perdu ; action impossible sans preuve valide |
| V07 | Budget et comptabilité | Concurrence réelle MySQL, petit solde, tarif manquant, cache, raisonnement, compaction, dépassement estimé, usage manquant, annulation ; aucun dépassement du plafond client, coût fournisseur expliqué |
| V08 | Sandbox réelle | Sur Linux cible : lecture hors allocation, secrets via env/proc/fichiers, symlinks, réseau privé/métadonnées, processus persistants, disque plein ; aucun escape réussi dans les cas définis |
| V09 | MCP et connexions | Token expiré/révoqué/mauvaise audience, refresh, 401/403, outils non autorisés, injection de résultats ; identité conservée, scopes effectifs |
| V10 | Effets externes | Timeout après envoi, fournisseur sans idempotence, callback répété ; pas de retry aveugle, état inconnu et vérification de cible |
| V11 | Artefacts | Format invalide, HTML actif, traversée de chemin, taille excessive, liens externes ; quarantaine ; rendu visuel et ouverture DOCX/XLSX/PPTX ; téléchargement sous ACL |
| V12 | Qualité métier | Sources correctes, contraintes suivies, chiffres validés, demande de précision si manque, livrable utilisable ; grille humaine et cas de référence séparés du développement |
| V13 | Charge/endurance | Concurrence nominale et pic convenus, voisin bruyant, débit événements, attente approbation, fournisseur lent ; équité, files bornées et SLO approuvés respectés |
| V14 | Révocation/suppression | Utilisateur retiré en cours de tâche, suppression projet/connexion ; arrêt des futurs accès et purge conforme, reprise bloquée si contexte interdit |
| V15 | Restauration/rollback | Perte runner/stockage, restauration bundle compatible, rollback image et drainage ; RTO/RPO cibles mesurés, pas de rejeu des opérations |
| V16 | UX/accessibilité | Tâches depuis dossier, sources, centre de tâches, budget, variantes, aperçu, notifications, clavier, lecteur d'écran et mobile |
| V17 | Non-régression | Tests chat/assistants/crédits/mémoire/Watch/Access et exports existants ; migrations MySQL/SQLite ; build et analyse statique requis |

## Qualification du moteur commun et du catalogue

- V18 — Une tâche combine deux compétences autorisées : sources, versions, coûts et identité restent traçables, aucun droit acquis par changement de méthode.
- V19 — Deux membres du même workspace avec droits différents, deux mandats d'un même client et deux workspaces : refus des lectures/actions/partages de résultats interdits, y compris caches et reprises.
- V20 — Dépendance requise absente : refus avant exécution facturable ; dépendance facultative absente : seul mode dégradé spécifié disponible, sans résultat simulé.
- V21 — Publication, activation, retrait et rollback : anciennes versions traçables, accès admin requis, version dangereuse impossible à réactiver par reprise ; configuration ne peut élargir les permissions.
- V22 — Changement de fournisseur de test via même contrat : données et erreurs normalisées, capacités absentes affichées. Une simulation valide le contrat, pas la compatibilité réelle du fournisseur, qui demande sa recette E2E.
- V23 — Chaîne brief → brouillon de devis → approbation → action : calcul déterministe, changement de montant invalidant la validation, pas de double effet après panne. À exécuter avant activation de Revenue, sans prétendre que cette extension existe dans le socle.
- V24 — Les cinq compétences transverses passent un corpus métier et les contrôles de formats ; une recette inaccessible à l'utilisateur ne peut être sélectionnée implicitement. Comparaison de qualité avec le poste actuel avant toute migration générale.

Ces scénarios complètent les tests existants ; ils ne sont pas exécutés par cette révision documentaire.

## Matrice de panne obligatoire V04 — frontières

Injecter un arrêt à chaque frontière : création tâche → commit outbox → démarrage Temporal → prise de lease → émission `thread/start` → réception ID → émission `turn/start` → résultat d'outil → action distante → événement usage → création artefact → règlement → notification.

Pour chaque point, consigner : effet connu/inconnu, récupération possible, commande redélivrable ou interdite, crédits réservés/acquis, état présenté au client, intervention requise. Si le système ne peut pas déterminer l'état, l'état `reconciling` est attendu ; un deuxième envoi n'est pas une réparation acceptable.

## Mesures et seuils

Invariants de sécurité/intégrité : aucun accès inter-tenant observé, aucune action hors autorisation, aucune duplication dans les scénarios de rejeu, aucun débit dépassant le plafond client. Ces invariants sont des critères de recette, pas une promesse de sécurité absolue.

Seuils variables à décider : latence p95/p99, délai d'annulation, concurrence, taille/temps de tâche, coût par livrable accepté, taux de réussite, RTO/RPO, rétention. Le dossier ne les invente pas. Les plafonds inconnus sont bloquants à la qualification de charge et à la release.

## Contrôles du dépôt

Exécuter les vérifications appropriées aux changements : `composer analyse`, `composer unit-test`, `npm run test:unit`, `npm run build`, E2E authentifiés pertinents, tests de réservations et `GenerationDurabilityTest`. Vérifier les scripts réellement disponibles au moment de la branche. Le service runner aura ses propres tests de contrat, dépendances verrouillées et contrôles supply-chain.

Les rapports historiques ne sont pas des résultats de cette release. Si une vérification échoue avant changement, conserver la baseline et traiter l'impact explicitement ; ne pas la présenter comme réussie.

## Acceptation

QA produit le rapport ; une revue indépendante challenge sécurité/coûts/reprise ; Produit, Plateforme, Finance et responsable des données acceptent les résultats relevant de leur périmètre. Les défauts bloquants ne sont pas convertis en backlog « après lancement ». Le déploiement progressif sert à contrôler l'impact opérationnel d'une release qualifiée ; il ne remplace pas ces tests.
