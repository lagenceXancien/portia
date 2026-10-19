# Agents API — traçabilité de clôture locale

État au 13 septembre 2026. Cette matrice relie le périmètre approuvé à l’implémentation et aux preuves locales finales. « Fermé localement » signifie que le code et un contrôle local existent ; cela ne qualifie pas le service fournisseur réel.

## Lots de clôture

| ID | Résultat local | Ancrages principaux | Preuve |
|---|---|---|---|
| F1 | Fermé localement | `MissionBilling`, `MissionFinancialReconciliation`, `MissionCreditCorrections` | Courses de règlement SQLite/MySQL, rejeux et relecture des soldes. |
| F2 | Fermé localement | `MissionMandates`, `MissionService`, tentatives | Trois mandats successifs, engagements d’origine, réponse perdue et refus atomique du portefeuille. |
| F3 | Fermé localement | banc MySQL authentifié | Mission, outil, notification, règlement, reprise, correction après effacement et restauration. |
| P1 | Fermé localement | `MissionStore::indexDependencies`, `AgentsPrivacyErasureAdapter` | Propriétaires, contributeurs, délégants et acteurs contenus dans les objets enfants sont indexés puis effacés transversalement. |
| P2 | Fermé localement | `MissionRetentionPolicies`, administration | Versions, conflits, héritage, adoption justifiée, durées inconnues et reprise. |
| P3 | Fermé localement | `MissionDocumentCleanup` | Références concurrentes, octets restants, provenance incertaine bloquée et reprise. |
| P4 | Fermé localement | `MissionPrivacyReviews` | Avis propriétaire, décision plateforme, remplacement, modification de version, conservation privée et suppression reprenable. |
| U1 | Fermé localement | `MissionExcerpts`, `MissionInputs`, `MissionTools`, `MissionKnowledge` | L’original est inaccessible aux entrées, outils, recherche, dossier, MCP et sous-agents après confirmation d’extraits. |
| U2 | Fermé localement | API et interface d’extraits | Plusieurs parties, aperçu, retrait, empreintes et une seule mission. |
| U3 | Fermé localement | `MissionUploads`, préparation privée | Transaction serveur, empreinte des octets, rapprochement au rechargement et références opaques côté navigateur. |
| U4 | Fermé localement | `MissionInputs`, inspection opérateur | Progression, candidats, ambiguïté bloquante et rapprochement justifié. |
| U5 | Fermé localement | `MissionRunner`, historique | Résultats accessibles des sous-agents rattachés à la tentative, pagination et déduplication. |
| U6 | Fermé localement | vue Missions et banc authentifié | Conversation, clavier/focus, mobile, révocation de vue, reprise et administration avec isolation SaaS. |
| A1 | Fermé localement | `MissionConfigurations`, `RuntimeProfile` | Profil et composants exacts épinglés à la version publiée ; anciennes données non qualifiées refusées. |
| A2 | Fermé localement | `RuntimeComponents` | Brouillon, publication, retrait et références immuables pour environnement, skill, plugin et dépendance. |
| A3 | Fermé localement | `MicrosoftDelegations`, `ConnectionGrants` | Identité utilisée, bénéficiaires, actions, périmètre, expiration, révocation et tenant. |
| A4 | Fermé localement | `MissionVault`, `MissionVaultOperations` | Candidats de vault/credential, preuve opérateur, association idempotente et ambiguïté bloquée. |
| A5 | Fermé localement | cycle vault durable | Rotation à réponse perdue, même jeton, tentative remplacée, révocation et suppression. |
| E1 | Fermé localement | `MissionSourceEvents`, `MissionTriggers` | Événement versionné, déduplication, source durable, anti-boucle, événement bloqué reprenable et règles de changement d’heure. |
| E2 | Fermé localement | `MissionNotifications` | État `sending`, issue inconnue visible, renvoi seulement après décision et demande obsolète annulée. |
| E3 | Fermé localement | `MissionObservability` | Mesures sans contenu, seuils configurables, incident ouvert/résolu et lien opérateur. |
| E4 | Fermé localement | `MissionBackupBundle`, banc MySQL | Dump transactionnel, manifeste, empreintes et restauration conjointe avec fichiers privés. |
| E5 | Fermé localement | Flysystem S3 existant, banc MinIO | Écriture, lecture, téléchargement authentifié, suppression et restauration. |
| E6 | Fermé localement | workflow Temporal et banc local | Serveur réel, worker RoadRunner, doublon de workflow refusé, redémarrage et reprise. |

## Contrats transversaux

| Contrat | État local |
|---|---|
| Isolation par espace, identité serveur et droits avant rejeu | Vérifié par unités, routes authentifiées et deux entreprises. |
| Idempotence des mutations et rapprochement avant répétition | Vérifié pour missions, outils, règlements, restitutions, fichiers, notifications et vaults. |
| Plafond client cumulé toutes tentatives | Vérifié avec règlements partiels et mandats successifs. |
| Exécution indépendante du navigateur | Vérifiée par fermeture/réouverture et par redémarrage du worker Temporal. |
| États exécution, finance et nettoyage distincts | Persistés, exposés dans les API et l’administration. |
| Partage de livrable distinct du suivi et des connexions | Vérifié ; les changements de version invalident l’accord. |
| Sandbox sans clé générale ni accès base | Configuration et jeton de passerelle limités à la mission. |
| Arrêt global/espace conservant arrêt, rapprochement et nettoyage | Implémenté dans `RuntimeProfile`, les commandes et l’administration. |
| Conservation plateforme → offre → espace | Vérifiée ; contradictions refusées et durées absentes conservées comme inconnues. |
| API/migrations additives | OpenAPI synchronisé ; installations et reprises SQLite/MySQL vérifiées. |

## Capacités fournisseur préparées

Les adaptateurs et contrôles locaux couvrent : définitions et sessions durables, consignes successives, texte, images, sorties structurées, recherche web, fonctions, outils différés, MCP, code, Files API, artefacts, environnements hébergés, skills, plugins, dépendances, sous-agents, vaults, événements/webhooks et consommations.

Chaque profil publié conserve l’empreinte exacte du modèle, de l’environnement, des outils et composants exécutables. Une preuve simulée ne débloque jamais un profil réel. Les contraintes officielles sont rappelées dans [README.md](README.md).

La recette doit encore vérifier l’existence et le comportement réels de chaque capacité sur le compte OpenAI. Une capacité absente ou incompatible restera désactivée avec un motif visible.

## Preuves de campagne

- PHP : 2 802 tests, 44 246 assertions, 2 ignorés.
- AgentWork : 111 tests, 424 assertions.
- JavaScript : 78 fichiers, 607 tests.
- Navigateur : 2 contrôles publics et 11 authentifiés sur SQLite, MySQL et S3 isolé.
- MySQL : migrations, concurrence et restauration de 60 enregistrements AgentWork avec fichier privé.
- Temporal : reprise réelle du workflow après arrêt du worker.
- PHPStan niveau 5, compilation, OpenAPI, SQLite neuf et contrôle du diff : réussite.

Les commandes et limites sont détaillées dans [closure-status.md](archive/closure-status.md). La production demeure bloquée jusqu’aux preuves fournisseur, aux durées commerciales et aux quatre mesures d’exploitation.
