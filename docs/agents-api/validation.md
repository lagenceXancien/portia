# Validation de l’intégration Agents API

La validation locale finale est consignée dans [closure-status.md](archive/closure-status.md). Elle porte sur un même état du code et distingue systématiquement les fournisseurs simulés des services réels.

## Jalon obtenu

Le développement local est terminé : fonctions, interfaces, migrations, contrats et procédures locales sont présents et vérifiés. La production reste désactivée jusqu’à la recette réelle.

Les principales preuves locales sont :

- 2 802 tests PHP et 44 246 assertions ; 111 tests AgentWork et 424 assertions ;
- 607 tests JavaScript et compilation de production réussie ;
- 2 contrôles publics et 11 authentifiés sur SQLite, MySQL et stockage S3 isolé ;
- migrations SQLite/MySQL, courses financières et restauration MySQL + fichiers privés ;
- vrai serveur Temporal local et reprise du worker avec fournisseur simulé ;
- PHPStan niveau 5, OpenAPI et contrôle du diff réussis.

## Recette réelle requise avant ouverture

Conserver pour chaque scénario : identifiant de mission, version de configuration et composants, modèle, environnement, outils, horodatages, résultat attendu/observé, usage fournisseur, coût fournisseur, crédits facturés et incident éventuel.

1. Recherche sourcée avec retrait d’accès et citations.
2. Production documentaire avec fichiers, images, code et artefacts récupérés après expiration de l’environnement.
3. Écriture interne puis externe avec accord, changement de contenu, perte de réponse et rapprochement.
4. Sous-agents par MCP avec budget et accès communs.
5. Délégations et révocations Microsoft/Composio entre deux membres et deux entreprises.
6. Fichiers, vaults, webhooks et usages réels du compte OpenAI.
7. Effacement et nettoyage avec indisponibilité fournisseur.
8. Arrêt global et par espace, en conservant arrêt, rapprochement et nettoyage.
9. Sauvegarde/restauration sur le déploiement de recette.
10. Charge progressive selon des seuils définis avant la campagne.

Les 1 000 comptes sont une population cible. La concurrence sera mesurée. Aucune durée, aucun tarif et aucun seuil de production n’est inventé par le banc local.
