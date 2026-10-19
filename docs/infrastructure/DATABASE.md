# Base de données : connexion, compte, tests et migration de données

Référence de la connexion à la base de données (US-056 à US-059). Les
valeurs mesurées viennent de la recette Docker (MySQL 8.0.46, PHP 8.2.34 (exécuté sur 8.0 ; à rejouer sur 8.4)) et
d'une base MySQL vide montée pour la vérification, le 29/09/2026. Les
versions des composants sont dans le [README d'infrastructure](README.md).

## 1. MySQL en production, SQLite ailleurs

| Environnement | Pilote | Usage |
| --- | --- | --- |
| `prod` | `mysql` uniquement | production et recette Docker |
| `dev`, `test`, `install`, `demo` | `mysql` ou `sqlite` | développement, tests unitaires, installation fraîche |

Avec `ENVIRONMENT=prod`, l'application refuse de démarrer si `DB_DRIVER`
n'est pas `mysql` (`ProductionDatabaseGuard`, appelé dans
`bootstrap/container.php`). Le conteneur Docker exécute ce contrôle avant de
servir la moindre requête, que les migrations soient activées ou non, et
affiche la raison du refus dans son journal.

### Exception pour SQLite en production

Une exception doit être approuvée, datée et tracée. Elle se déclare par la
variable `PRODUCTION_SQLITE_EXCEPTION` :

```
PRODUCTION_SQLITE_EXCEPTION="reference=DEC-2026-014; approver=Nom (fonction); expires=2026-12-31"
```

- Les trois champs sont obligatoires ; la date est le dernier jour de
  validité, au format `AAAA-MM-JJ`.
- Après cette date, le démarrage est de nouveau refusé.
- L'exception est tracée une fois par jour : une ligne `security.WARNING`
  dans le journal d'erreurs PHP (donc dans le journal du conteneur au
  démarrage) et un fichier `var/log/production-sqlite-exception-AAAA-MM-JJ.log`.
- Une valeur mal formée est refusée comme une absence d'exception.

## 2. Paramètres de connexion

| Variable | Rôle | Valeur en recette Docker |
| --- | --- | --- |
| `DB_DRIVER` | `mysql` ou `sqlite` | `mysql` (forcé par Compose) |
| `DB_HOST`, `DB_PORT` | hôte et port TCP | `db`, `3306` (forcés par Compose) |
| `DB_UNIX_SOCKET` | socket Unix, exclusif avec hôte et port | non utilisé |
| `DB_NAME` | nom de la base | `avatawork` |
| `DB_USER` | compte applicatif, jamais `root` | `avatawork` |
| `DB_PASSWORD` | mot de passe du compte | secret, dans `.env` hors Git |
| `DB_CHARSET` | jeu de caractères de la connexion | `utf8mb4` |
| `SQLITE_PATH` | fichier SQLite, hors racine web | sans objet |

Doctrine DBAL construit la connexion avec le pilote `pdo_mysql`. Le DSN PDO
équivalent est :

```
mysql:host=<DB_HOST>;port=<DB_PORT>;dbname=<DB_NAME>;charset=utf8mb4
mysql:unix_socket=<DB_UNIX_SOCKET>;dbname=<DB_NAME>;charset=utf8mb4
```

La connexion est ouverte à la première requête, pas au démarrage : une base
injoignable se voit sur `/health/ready`, pas sur `/health/live`.

## 3. Compte applicatif

Le compte est dédié à l'application et limité à sa base. Le compte `root`
ne sert qu'à l'administration du serveur. La liste de privilèges ci-dessous
est la liste minimale prouvée : les 91 migrations et la suite d'intégration
passent avec elle, et l'exécution échoue si `TRIGGER` est retiré.

```sql
CREATE USER 'avatawork'@'%' IDENTIFIED BY '<mot de passe issu du gestionnaire de secrets>';
GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, DROP, INDEX, REFERENCES, TRIGGER
  ON `avatawork`.* TO 'avatawork'@'%';
```

- Restreindre `'%'` à l'adresse ou au réseau de l'application quand la
  topologie le permet.
- `TRIGGER` est nécessaire : la migration `Version44200` crée deux
  déclencheurs qui rendent `security_audit_log` non modifiable.
- Le serveur doit avoir `log_bin_trust_function_creators = 1` tant que la
  journalisation binaire est active (défaut de MySQL depuis 8.0, inchangé en 8.4). Sans ce réglage,
  la migration `Version44200` échoue avec l'erreur 1419. Compose le passe en
  argument du serveur ; sur un MySQL managé, le régler dans le groupe de
  paramètres.
- L'image officielle MySQL donne `ALL PRIVILEGES` sur la base au compte créé
  par `MYSQL_USER`. C'est le cas de la recette. En production, créer le
  compte avec la liste ci-dessus.

## 4. Mot de passe et secrets

- Le mot de passe n'apparaît ni dans l'image, ni dans les fichiers Compose,
  ni dans Git. Il arrive par la variable d'environnement `DB_PASSWORD`,
  fournie par le gestionnaire de secrets de la plateforme ou par un fichier
  `.env` local protégé (droits `600`).
- Compose refuse de démarrer si `DB_PASSWORD` ou `MYSQL_ROOT_PASSWORD` est
  absent.
- Rotation : changer le mot de passe dans MySQL
  (`ALTER USER 'avatawork'@'%' IDENTIFIED BY '...'`), mettre à jour le
  secret, redémarrer le conteneur applicatif, vérifier `/health/ready`.
- Les traces d'erreur n'affichent plus les arguments des fonctions
  (`zend.exception_ignore_args = On`) : un échec de connexion ne révèle pas
  le mot de passe.

## 5. Options PDO et session MySQL

Valeurs lues sur la connexion réelle de l'application.

| Réglage | Valeur | Origine |
| --- | --- | --- |
| Client | `mysqlnd 8.2.34`, TCP | image PHP |
| `PDO::ATTR_ERRMODE` | exceptions | Doctrine DBAL |
| `PDO::ATTR_EMULATE_PREPARES` | activé | défaut de `pdo_mysql` |
| `PDO::ATTR_PERSISTENT` | désactivé | défaut |
| `PDO::MYSQL_ATTR_USE_BUFFERED_QUERY` | activé | défaut |
| `PDO::MYSQL_ATTR_INIT_COMMAND` | `SET NAMES utf8mb4` | `DoctrineBootstrapper` |
| Isolation des transactions | `REPEATABLE-READ` | défaut InnoDB |
| `sql_mode` | strict, avec `ONLY_FULL_GROUP_BY` | défaut MySQL depuis 8.0, inchangé en 8.4 |
| Plateforme Doctrine | `MySQL80Platform` | détectée par DBAL 4 |

Les valeurs sont toujours liées comme paramètres. Avec les requêtes
préparées émulées, l'échappement est fait par le client à partir du jeu de
caractères de la connexion, d'où l'importance de `charset=utf8mb4`.

## 6. Jeu de caractères

- Connexion, serveur et résultats : `utf8mb4`.
- Les caractères sur quatre octets (emoji, idéogrammes rares) sont stockés
  et relus à l'identique : c'est un test de la suite d'intégration.
- Deux collations coexistent dans le schéma, `utf8mb4_unicode_ci` et
  `utf8mb4_0900_ai_ci` : voir la note de revue US-059.

## 7. Fuseau horaire

- PHP travaille en UTC (`date.timezone = UTC`).
- Toutes les dates sont calculées par PHP et stockées dans des colonnes
  `DATETIME`. Le schéma ne contient aucune colonne `TIMESTAMP` et le code
  n'appelle ni `NOW()` ni `CURRENT_TIMESTAMP`.
- Le fuseau de la session MySQL (`SYSTEM`, soit UTC dans le conteneur) n'a
  donc aucun effet sur les données. Garder le serveur en UTC reste
  recommandé pour la lecture des journaux et des sauvegardes.

## 8. Chiffrement du transport

L'application ne configure pas TLS vers MySQL (aucune option
`PDO::MYSQL_ATTR_SSL_*`). La connexion de la recette n'est pas chiffrée, ce
qui est acceptable sur le réseau interne de Compose, où MySQL n'est jamais
publié. Si la base de production est sur une autre machine ou un service
managé, la connexion doit passer par un réseau privé ; l'ajout d'options TLS
configurables est une évolution à décider avec l'architecture cible
(US-054, US-055).

## 9. Tests sur MySQL

Le job CI `mysql-integration` (`mysql-migrations` dans la CI fusionnée,
MySQL 8.4.10) démarre la même image MySQL que Compose
(vérifié par `npm run qa:supply-chain`), crée le compte avec les privilèges
du paragraphe 3, exécute toutes les migrations depuis une base vide, vérifie
qu'aucune migration n'est en attente, puis lance la suite
`tests/Integration/MySql`.

En local, avec une base MySQL vide et les variables `DB_*` renseignées :

```bash
php bin/console migrations:migrate --no-interaction
php vendor/bin/phpunit --configuration phpunit.mysql.xml
```

Chaque test s'exécute dans une transaction annulée à la fin : la base reste
vide. La suite unitaire habituelle (`composer unit-test`) reste sur SQLite
en mémoire et n'inclut pas ces tests.

Le test `SchemaMappingDriftTest` compare le mapping Doctrine au schéma
migré. Les différences connues sont dans
`tests/Integration/MySql/schema-drift-baseline.sql`. Une entité modifiée
sans migration fait échouer ce test.

## 10. Migrer des données de SQLite vers MySQL

À utiliser seulement si une installation SQLite contient des données à
conserver. Le script ne modifie jamais le fichier SQLite, qu'il ouvre en
lecture seule.

1. **Geler les écritures.** Arrêter l'application et le cron.
2. **Sauvegarder la source.** Copier le fichier SQLite et noter son
   empreinte : `sha256sum avatawork.sqlite`.
3. **Préparer MySQL.** Créer la base vide et le compte (paragraphe 3),
   régler `log_bin_trust_function_creators = 1`.
4. **Construire le schéma.** Avec `DB_DRIVER=mysql` et les variables `DB_*`
   de la cible : `php bin/console migrations:migrate --no-interaction`.
5. **Simuler.** Le plan liste les tables à copier et ce qui bloque :

   ```bash
   php scripts/migrate-sqlite-to-mysql.php --sqlite=/chemin/avatawork.sqlite
   ```

6. **Copier.** Une seule transaction ; en cas d'erreur, rien n'est conservé :

   ```bash
   php scripts/migrate-sqlite-to-mysql.php --sqlite=/chemin/avatawork.sqlite --execute
   ```

   Le script vérifie que chaque table a le même nombre de lignes des deux
   côtés et qu'aucune ligne ne référence un parent absent. Code de sortie 0
   si tout est conforme.
7. **Basculer.** Démarrer l'application sur MySQL, vérifier
   `/health/ready`, une connexion utilisateur et quelques contenus.
8. **Conserver la source** jusqu'à la validation fonctionnelle.

Retour arrière : remettre `DB_DRIVER=sqlite` et `SQLITE_PATH`, le fichier
source n'ayant pas changé.

Le script refuse de copier dans trois cas, pour ne rien perdre :

| Cas | Message |
| --- | --- |
| Une table SQLite contenant des lignes n'existe pas dans MySQL | `the table does not exist in MySQL` |
| Une colonne SQLite contenant des valeurs n'existe pas dans MySQL | `columns missing in MySQL hold values` |
| La table MySQL contient déjà des lignes | `the MySQL table is not empty` |

Deux tables ont un traitement particulier : `migration` est ignorée, car
elle est remplie par les migrations MySQL ; `security_audit_head`, amorcée
des deux côtés, est remplacée par le contenu de la source pour que la chaîne
d'audit reste vérifiable.
