# Documentation technique Avatawork

Cette documentation décrit le dépôt Avatawork **4.1.1** tel qu'il a été audité le 18 juillet 2026. Elle vise un développeur qui découvre l'application, doit l'installer, comprendre ses limites de sécurité ou intervenir dans un domaine fonctionnel sans dépendre de connaissances implicites.

Le code reste la source de vérité. Les inventaires de routes, de modules et d'intégrations sont des instantanés de la version documentée ; ils doivent évoluer avec le produit.

## Pour exploiter le produit

Ouvrir d'abord le [runbook opérationnel](RUNBOOK.md) : installation, tests, déploiement, sauvegarde, diagnostic d'incident, redémarrage, rotation des secrets, supervision.

## Parcours de lecture recommandé

1. [Installation](developer/INSTALLATION.md) : prérequis, configuration locale, base de données, serveur web et production.
2. [Architecture](developer/ARCHITECTURE.md) : démarrage du processus, couches, modules métier, HTTP, front-end, extensions et tâches de fond.
3. [Données et persistance](developer/DATA-AND-PERSISTENCE.md) : agrégats, stockage relationnel, fichiers, migrations et cycle de persistance.
4. [Configuration et intégrations](developer/CONFIGURATION-AND-INTEGRATIONS.md) : variables d'environnement, clés API et fournisseurs externes.
5. [Sécurité](developer/SECURITY.md) : modèle de menace, contrôles techniques, chiffrement, authentification, uploads et responsabilités d'exploitation.
6. [Guide de développement](developer/DEVELOPMENT-GUIDE.md) : conventions, tests, qualité, CI, OpenAPI, extensions et méthode d'évolution.
7. [Contrôle d’accès unifié](developer/ACCESS-CONTROL.md) : rôles, héritage, liens, API et règles de sécurité.
8. [Runbook de migration des accès](developer/ACCESS-MIGRATION-RUNBOOK.md) : shadow, audit, enforcement et rollback.
9. [Environnement d'exécution](infrastructure/README.md) : versions exactes des composants, extensions PHP, réglages, topologie et durcissement du conteneur.
10. [Déploiement](infrastructure/DEPLOYMENT.md) : première installation, vérification, mise à jour, retour arrière, avec et sans Docker.
11. [Base de données](infrastructure/DATABASE.md) : connexion, compte applicatif, tests sur MySQL, migration de données depuis SQLite.
12. [Stockage objet](infrastructure/STORAGE.md) : stockage S3 des fichiers, contrôle d'accès, migration et retour arrière.
13. [Modules majeurs](developer/MODULES.md) : rôle, flux, dépendances, données et points de vigilance des onze modules.
14. [Fournisseurs externes](developer/EXTERNAL-SUPPLIERS.md) et [continuité par service](infrastructure/SERVICE_CONTINUITY.md).
15. [Sauvegardes](infrastructure/BACKUP.md), [plan de reprise](infrastructure/DISASTER_RECOVERY.md), [architecture cible](infrastructure/TARGET_ARCHITECTURE.md), [haute disponibilité](infrastructure/HIGH_AVAILABILITY.md).
16. [Couverture de code](developer/COVERAGE.md) et [licences open source](legal/OPEN_SOURCE.md).

## Références existantes conservées

- [Workflow Git](GIT_WORKFLOW.md)
- [Agents : écarts avec Claude Code, plan et avancement](plan-fiabilite-experience-agentique-2026-09-25.md) et [moteur Claude des Agents](claude-managed-agents.md)
- [Mettre le site à jour](DEPLOIEMENT.md)
- [Contrats de sortie des presets](PRESET_OUTPUT_TEMPLATES.md)
- [Backlog UX issu des tests bêta](UX_BETA_TEST_BACKLOG.md)
- [Backlog Microsoft Entra, Graph et SharePoint — Gates 1 à 6](microsoft-integration/backlog/00-INDEX.md)
- [Runbook Microsoft Graph hybride — Gate 2](microsoft-integration/runbooks/GATE-2-GRAPH-FOUNDATION.md)
- [État SharePoint sites, drives et bindings — Gate 3](microsoft-integration/status/GATE-3.md)
- [État imports RAG SharePoint — Gate 4](microsoft-integration/status/GATE-4.md)
- [État écritures et pilote — Gate 5](microsoft-integration/status/GATE-5.md)
- [État généralisation — Gate 6](microsoft-integration/status/GATE-6.md)
- [Guide administrateur Microsoft](microsoft-integration/ADMIN-GUIDE.md)
- [Modèle de menace Microsoft](microsoft-integration/THREAT-MODEL.md)
- [Matrice de preuves Microsoft externes](microsoft-integration/evidence/EXTERNAL-VALIDATION-MATRIX.md)
- [Traçabilité ticket par ticket des Gates Microsoft](microsoft-integration/TICKET-TRACEABILITY.md)
- [Architecture et ADR Pinecone RAG](pinecone-rag/ADR-001-PINECONE-ASSISTANT-ADAPTER.md)
- [Guide développeur Pinecone RAG et AX Brain](pinecone-rag/DEVELOPER-GUIDE.md)
- [Guide administrateur Pinecone RAG et AX Brain](pinecone-rag/ADMIN-GUIDE.md)
- [AX Brain — état au 02/10/2026](pinecone-rag/status/ETAT-2026-10-02.md)
- [Runbook d'incident Pinecone RAG](pinecone-rag/INCIDENT-RUNBOOK.md)
- [Rotation de clé Pinecone](pinecone-rag/KEY-ROTATION.md)
- [Déconnexion et suppression Pinecone](pinecone-rag/DISCONNECTION-AND-DELETION.md)
- [Sortie fournisseur et réindexation](pinecone-rag/EXIT-AND-REINDEX.md)
- [Baseline TEVV synthétique](pinecone-rag/TEVV-BASELINE.md)
- [Gate 1 — Runbook Entra SSO et révocation](microsoft-integration/runbooks/GATE-1-ENTRA-SSO.md)
- [Gate 1 — État et preuves](microsoft-integration/status/GATE-1.md)
- [OpenAPI utilisateur](openapi.json)
- [OpenAPI administration](admin-openapi.json)
- [Exemples](examples/)

## Cartographie rapide

| Besoin | Point d'entrée |
| --- | --- |
| Lancer une requête web | `public/index.php` |
| Comprendre le conteneur | `bootstrap/container.php` et `bootstrap/app.php` |
| Ajouter ou lire une route | `src/Presentation/RequestHandlers/` |
| Comprendre un domaine | `src/<Module>/Domain`, `Application`, `Infrastructure` |
| Comprendre l'interface | `resources/views/`, `resources/assets/`, `vite.config.js` |
| Faire évoluer le schéma | `migrations/mysql/` et `migrations/sqlite/` |
| Lancer une commande | `bin/console` |
| Comprendre les tâches planifiées | `cron.php` et `src/Cron/` |
| Vérifier l'API | `docs/openapi.json`, `docs/admin-openapi.json` |
| Comprendre les extensions | `packages/`, `extra/extensions/`, `src/Plugin/` |

## Principes structurants

- Le dépôt Git est la source de vérité ; `public_html/` est un miroir de déploiement.
- Le document root HTTP est `public/`, jamais la racine du dépôt.
- Les secrets réels n'entrent ni dans `.env.example`, ni dans Git, ni dans les journaux.
- La base MySQL est le chemin de production ; SQLite est prévu pour le développement, les tests et l'installation fraîche.
- Une requête HTTP n'est considérée persistée qu'après la finalisation de la réponse ; les commandes et le cron effectuent leur propre `flush` Doctrine.
- Les protections sensibles sont conçues pour échouer fermées en production quand une clé, une extension ou une configuration obligatoire manque.

## Périmètre de cet audit documentaire

L'analyse a couvert les points d'entrée, le bootstrap, le conteneur, les bootstrappers, les modules de `src/`, les vues et ressources front, les migrations, la configuration, les manifests Composer/npm, les scripts, les workflows GitHub, les contrats OpenAPI et les tests. Aucun fichier de code applicatif n'a été modifié pour produire ces documents.
