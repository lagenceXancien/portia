# US-056 / US-057 / US-058 — MySQL en production, connexion documentée, tests MySQL en CI

Date : 2026-09-29. Environnements : recette Docker (`ENVIRONMENT=prod`,
MySQL 8.0.46) et une base MySQL 8.0.46 vide, même image et même digest,
montée pour rejouer le job CI. PHP 8.2.34. (exécuté sur 8.0 ; à rejouer sur 8.4)
La CI fusionnée et `docker-compose.yml` utilisent MySQL 8.4.10.

## État constaté avant

- Aucun garde applicatif : avec `ENVIRONMENT=prod` et `DB_DRIVER=sqlite`,
  l'application démarrait. Seul `docker-compose.yml` forçait `mysql`.
- Aucune documentation de la connexion à la base.
- La CI ne testait que SQLite en mémoire. Les 91 migrations MySQL et le SQL
  écrit à la main n'étaient exécutés sur MySQL nulle part avant la
  production.

## US-056 — Garde de production

Livré : `src/Shared/Infrastructure/Config/ProductionDatabaseGuard.php`,
appelé dans `bootstrap/container.php` ; contrôle de configuration au
démarrage du conteneur (`docker/entrypoint.sh`) ; variable
`PRODUCTION_SQLITE_EXCEPTION` documentée dans `.env.example`.

| Scénario (conteneur réel, `ENVIRONMENT=prod`) | Résultat |
| --- | --- |
| Recette : `DB_DRIVER=mysql`, compte `avatawork` | démarrage, `healthy`, `/health/ready` 200, connexion 200 |
| `DB_DRIVER=sqlite`, sans exception, migrations activées | refus, code de sortie 1, message `DB_DRIVER must be "mysql"` |
| `DB_DRIVER=sqlite`, sans exception, `RUN_MIGRATIONS=false` | refus, code de sortie 1, même message |
| `DB_DRIVER` vide | refus, code de sortie 1 |
| `DB_DRIVER=sqlite`, exception expirée le 2026-09-01 | refus : `the SQLite exception RECETTE-056 expired on 2026-09-01` |
| `DB_DRIVER=sqlite`, exception valide jusqu'au 2026-12-31 | démarrage, `/health/live` 200, trace ci-dessous |

Trace de l'exception valide, dans le journal du conteneur et dans
`var/log/production-sqlite-exception-2026-09-29.log` :

```
[2026-09-29T11:02:07+00:00] security.WARNING: SQLite is used in production under exception RECETTE-056, approved by Levi (recette), valid until 2026-12-31.
```

Tests automatisés : `tests/Unit/Shared/ProductionDatabaseGuardTest.php`,
21 tests. MySQL accepté ; SQLite, pilote vide et pilote inconnu refusés ;
environnements hors production non bloqués ; exception valide, expirée,
valable jusqu'à son dernier jour inclus ; sept formes d'exception mal
formées refusées ; trace écrite une seule fois par jour.

## US-057 — Documentation de la connexion

Livré : [docs/infrastructure/DATABASE.md](../../infrastructure/DATABASE.md).
Chaque point de la fiche y est traité à partir de valeurs mesurées.

| Point de la fiche | Constat |
| --- | --- |
| DSN | `pdo_mysql`, hôte et port ou socket Unix, `charset=utf8mb4` |
| Utilisateur non root | recette : `avatawork@%`, `USAGE` global, droits sur sa seule base |
| Privilèges | liste minimale prouvée : dix privilèges sur la base, dont `TRIGGER` |
| Mot de passe | variable `DB_PASSWORD`, gestionnaire de secrets ou `.env` hors Git ; procédure de rotation |
| Options PDO | exceptions, requêtes préparées émulées, non persistant, `SET NAMES utf8mb4` |
| Jeu de caractères | `utf8mb4` de bout en bout, vérifié avec des caractères sur quatre octets |
| Fuseau horaire | PHP en UTC, colonnes `DATETIME`, aucun `TIMESTAMP` ni `NOW()` ; session MySQL sans effet sur les données |

Écart signalé dans le document : la connexion à MySQL n'est pas chiffrée et
l'application n'offre pas d'option TLS. Acceptable sur le réseau interne de
Compose ; à décider pour la production cible (US-054, US-055).

Le constat de la fiche, « le `.env` livré utilise `DB_USER=root` », ne
s'applique plus : `.env.example` laisse `DB_USER` vide avec la consigne
« never root », et Compose utilise `avatawork` par défaut.

## US-058 — Migrations et tests sur MySQL en CI

Livré :

- Job CI `mysql-integration` dans `.github/workflows/ci.yml`, avec le
  service `mysql:8.0.46` épinglé par digest. Dans la CI fusionnée : job
  `mysql-migrations`, service `mysql:8.4.10` épinglé par digest.
- `npm run qa:supply-chain` échoue si l'image MySQL de la CI diffère de
  celle de `docker-compose.yml` (`validateWorkflowServiceImages`, testé).
- `phpunit.mysql.xml` et la suite `tests/Integration/MySql` : 32 tests.
- `phpunit.xml` exclut `tests/Integration` : la suite unitaire reste sur
  SQLite en mémoire.

### Rejeu local du job, sur une base vide

| Étape | Résultat |
| --- | --- |
| Serveur | MySQL 8.0.46 (exécuté sur 8.0 ; à rejouer sur 8.4), journalisation binaire active, `utf8mb4` |
| Compte | `avatawork_ci`, dix privilèges sur sa base |
| Migrations depuis une base vide | 91 migrations, 467 requêtes SQL, 33 s, code de sortie 0 |
| `migrations:up-to-date` | `Up-to-date! No migrations to execute.` |
| Schéma obtenu | 78 tables, 894 colonnes, 154 clés étrangères, 2 déclencheurs |
| Suite d'intégration | 32 tests, 113 assertions, OK |
| Second passage sur la même base | 32 tests OK, aucune ligne laissée en base |

### Contenu de la suite

| Classe | Tests | Ce qui est vérifié sur MySQL |
| --- | --- | --- |
| `SchemaMigrationTest` | 7 | migrations toutes enregistrées, aucune en attente, InnoDB, `utf8mb4`, clé primaire partout, colonnes de clé étrangère indexées, journal d'audit non modifiable |
| `SchemaMappingDriftTest` | 2 | mapping Doctrine cohérent ; écart avec le schéma identique à la référence |
| `EntityPersistenceTest` | 6 | écriture et relecture d'entités, identifiants sur 16 octets, caractères sur quatre octets, unicité de l'e-mail, annulation de transaction, clé étrangère |
| `RawSqlServicesTest` | 10 | limiteur de débit, transactions OAuth, chaîne d'audit, libération de crédits avec `GREATEST`, requêtes d'activité des dossiers, `LIMIT` lié, présence |
| `SqliteDataMigrationTest` | 7 | copie SQLite vers MySQL et ses refus (US-059) |

### Contrôles négatifs

| Contrôle | Résultat attendu et obtenu |
| --- | --- |
| Serveur sans `log_bin_trust_function_creators` | la migration `Version44200` échoue, erreur 1419 |
| Compte sans le privilège `TRIGGER` | la migration `Version44200` échoue, erreur 1142 |
| Référence d'écart de schéma modifiée | `SchemaMappingDriftTest` échoue |
| Image MySQL de la CI différente de Compose | le vérificateur de chaîne d'approvisionnement échoue (test Vitest) |

## Compléments à US-051

Deux réglages de durcissement ajoutés à `docker/php.ini` pendant ces
vérifications :

- `expose_php = Off` : l'en-tête `X-Powered-By: PHP/8.2.34` n'est plus
  envoyé.
- `zend.exception_ignore_args = On` : avant ce réglage, un garde de
  démarrage en échec affichait dans sa trace les quinze premiers caractères
  du secret JWT et du trousseau d'audit qu'il recevait en argument.

## Contrôles automatisés

| Contrôle | Résultat |
| --- | --- |
| PHPUnit, suite unitaire (PHP 8.2) | 1440 tests, 39071 assertions, OK |
| PHPUnit, suite MySQL | 32 tests, 113 assertions, OK |
| Gate de dette statique (PHPStan, PHPCS, PHPMD) | aucune nouvelle dette |
| Semgrep, règles bloquantes de la CI | 0 résultat, nouveaux fichiers inclus |
| Tests JavaScript | 84 tests, OK |
| Vérificateur de chaîne d'approvisionnement | aucune erreur |
