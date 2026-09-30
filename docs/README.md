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
7. [Environnement d'exécution](infrastructure/README.md) : versions exactes des composants, extensions PHP, réglages, topologie et durcissement du conteneur.
8. [Déploiement](infrastructure/DEPLOYMENT.md) : première installation, vérification, mise à jour, retour arrière, avec et sans Docker.
9. [Base de données](infrastructure/DATABASE.md) : connexion, compte applicatif, tests sur MySQL, migration de données depuis SQLite.
10. [Stockage objet](infrastructure/STORAGE.md) : stockage S3 des fichiers, contrôle d'accès, migration et retour arrière.
11. [Modules majeurs](developer/MODULES.md) : rôle, flux, dépendances, données et points de vigilance des onze modules.
12. [Fournisseurs externes](developer/EXTERNAL-SUPPLIERS.md) et [continuité par service](infrastructure/SERVICE_CONTINUITY.md).
13. [Sauvegardes](infrastructure/BACKUP.md), [plan de reprise](infrastructure/DISASTER_RECOVERY.md), [architecture cible](infrastructure/TARGET_ARCHITECTURE.md), [haute disponibilité](infrastructure/HIGH_AVAILABILITY.md).
14. [Couverture de code](developer/COVERAGE.md) et [licences open source](legal/OPEN_SOURCE.md).

## Références existantes conservées

- [Workflow Git](GIT_WORKFLOW.md)
- [Contrats de sortie des presets](PRESET_OUTPUT_TEMPLATES.md)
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
