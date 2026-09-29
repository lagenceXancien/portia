# Procédure de déploiement

De zéro à une application saine (US-053). Deux chemins mènent au même
résultat : avec Docker, qui est le chemin de référence, et sans Docker. Les
deux ont été rejoués le 29/09/2026 depuis un répertoire neuf ; le journal
est dans le dossier de preuve
([US-053-deployment-log.txt](../audit/remediation/US-053-deployment-log.txt)).

Documents liés : [environnement d'exécution](README.md),
[base de données](DATABASE.md),
[installation pour le développement](../developer/INSTALLATION.md).

## 1. Principes

- On déploie un commit identifié, jamais un répertoire modifié à la main.
- Les secrets viennent du gestionnaire de secrets ou d'un fichier `.env`
  local protégé. Ils ne sont ni dans Git, ni dans l'image.
- Chaque étape a un critère de réussite. On ne passe pas à la suivante tant
  qu'il n'est pas atteint.
- Avant toute mise à jour, on sauvegarde la base et les fichiers.

## 2. Les étapes et où elles se passent

| Étape | Avec Docker | Sans Docker | Critère de réussite |
| --- | --- | --- | --- |
| 1. Récupérer le code | `git clone`, `git checkout <commit>` | identique | `git rev-parse HEAD` donne le commit voulu |
| 2. Configurer | `.env` et secrets | `.env`, secrets et variables `DB_*` | aucune variable `[REQUIRED]` vide |
| 3. Dépendances PHP | dans l'image | `composer install --no-dev` | code de sortie 0 |
| 4. Build du frontend | dans l'image | `npm ci`, `npm run build` | `public/.vite/manifest.json` présent |
| 5. Base de données | conteneur MySQL créé par Compose | base vide et compte dédié | connexion du compte applicatif |
| 6. Migrations | au démarrage du conteneur | `php bin/console migrations:migrate` | `Successfully migrated` ou `Already at the latest version` |
| 7. Démarrage | `docker compose up -d` | PHP-FPM et Nginx | processus actifs |
| 8. Vérification | sondes `/health` | identique | `/health/ready` répond 200 |

## 3. Déploiement avec Docker

### 3.1 Prérequis

- Docker Engine 24 ou plus avec le plugin Compose v2, ou Docker Desktop
  4.30 ou plus. Vérifier : `docker compose version`.
- Port `8000` libre sur la machine, 4 Go d'espace disque.
- Accès réseau à Docker Hub, Packagist et npm pendant la construction.
- Un reverse proxy TLS devant l'application pour une exposition publique.

### 3.2 Première installation

```bash
# 1. Récupérer le code
git clone git@github.com:lagenceX/portia.git && cd portia
git checkout <commit ou tag à déployer>

# 2. Configurer
cp .env.example .env
php scripts/generate-env-secrets.php >> .env
#    sans PHP local :
#    docker run --rm -v "${PWD}:/app" php:8.2-cli php /app/scripts/generate-env-secrets.php >> .env
chmod 600 .env
```

Éditer `.env` et renseigner :

| Variable | Valeur |
| --- | --- |
| `ENVIRONMENT` | `prod` |
| `ADMIN_EMAIL`, `ADMIN_PASSWORD` | premier administrateur, 12 caractères minimum |
| `ADMIN_FIRST_NAME`, `ADMIN_LAST_NAME` | nom du premier administrateur |
| `TRUSTED_PROXY_IPS` | adresse ou réseau du reverse proxy, s'il y en a un |

Le script de secrets fournit `JWT_TOKEN`, les deux trousseaux et les mots
de passe MySQL, ajoutés en fin de fichier. Quand une variable est définie
deux fois, la dernière valeur l'emporte. Conserver ces valeurs dans le
gestionnaire de secrets : les perdre rend les données chiffrées illisibles.

```bash
# 3 à 7. Construire et démarrer (dépendances, build, base, migrations, démarrage)
BUILD_SHA="$(git rev-parse HEAD)" docker compose -f docker-compose.yml up -d --build
```

`-f docker-compose.yml` est obligatoire en production : il écarte le fichier
de recette, qui ajoute phpMyAdmin. `BUILD_SHA` inscrit le commit dans
l'image.

### 3.3 Vérification

```bash
docker compose -f docker-compose.yml ps          # avatawork_app et avatawork_db : healthy
curl -s http://127.0.0.1:8000/health/live        # {"status":"alive"}
curl -s http://127.0.0.1:8000/health/ready       # {"status":"ready", ...} tous les composants à true
docker compose -f docker-compose.yml logs app    # journal de démarrage, à archiver
```

Puis, dans un navigateur : se connecter avec le compte administrateur et
ouvrir `/health/version`, qui doit afficher le commit déployé.

Les sondes s'interrogent avec la méthode `GET`.

### 3.4 Durées observées

| Phase | Durée |
| --- | --- |
| Construction de l'image, couches en cache | 32 s |
| Construction de l'image, à froid | 3 à 5 min |
| Démarrage jusqu'à l'état sain, base vide, 91 migrations | 74 s |
| Démarrage jusqu'à l'état sain, base déjà migrée | 13 à 16 s |

## 4. Mise à jour

```bash
# 1. Sauvegarder la base (et les volumes de fichiers selon la politique de sauvegarde)
docker compose -f docker-compose.yml exec -T db sh -c \
  'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" mysqldump --user=root --single-transaction --routines --triggers --no-tablespaces "$MYSQL_DATABASE"' \
  > "sauvegarde-$(date +%F-%H%M).sql"

# 2. Passer au nouveau commit
git fetch && git checkout <nouveau commit ou tag>

# 3. Reconstruire et redémarrer
BUILD_SHA="$(git rev-parse HEAD)" docker compose -f docker-compose.yml up -d --build

# 4. Vérifier, comme au paragraphe 3.3
```

Seul le conteneur applicatif est recréé. La base et les volumes ne sont pas
touchés. Les nouvelles migrations s'exécutent au démarrage ; le compte
administrateur existant n'est jamais modifié. Le cache applicatif est vidé à
chaque démarrage.

## 5. Retour arrière

```bash
git checkout <commit précédent>
BUILD_SHA="$(git rev-parse HEAD)" docker compose -f docker-compose.yml up -d --build
```

Le retour arrière du code seul n'est sûr que si la version précédente
fonctionne avec le schéma actuel : les migrations ne sont pas annulées
automatiquement. Si la mise à jour contenait une migration incompatible,
restaurer ensemble la sauvegarde de la base et les fichiers, puis redéployer
le commit précédent. Voir aussi
[INSTALLATION.md](../developer/INSTALLATION.md), paragraphe 12.

## 6. Déploiement sans Docker

Prérequis : PHP 8.2 avec les extensions du
[README d'infrastructure](README.md), Composer 2.10, Node.js 24, MySQL 8.0,
Nginx ou Apache avec PHP-FPM.

```bash
# 1. Récupérer le code
git clone git@github.com:lagenceX/portia.git && cd portia
git checkout <commit ou tag à déployer>

# 3. Dépendances PHP
composer install --no-dev --prefer-dist --no-interaction --optimize-autoloader

# 4. Build du frontend
npm ci
npm run build

# 2. Configurer
cp .env.example .env
php scripts/generate-env-secrets.php >> .env
chmod 600 .env
```

Éditer `.env` : `ENVIRONMENT=prod`, `DEBUG=false`, `CACHE=true`,
`DB_DRIVER=mysql`, `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`,
`BUILD_SHA=<commit>`, et les variables `ADMIN_*`. Le script de secrets
ajoute ses valeurs en fin de fichier ; quand une variable est définie deux
fois, la dernière valeur l'emporte.

```bash
# 5. Base de données : base vide et compte dédié, voir DATABASE.md paragraphe 3

# 6. Migrations, puis premier administrateur
php bin/console migrations:migrate --no-interaction
php scripts/create_admin.php

# 7. Démarrage : PHP-FPM et le serveur web, racine sur public/
#    configuration dans INSTALLATION.md paragraphe 7, tâche planifiée paragraphe 9

# 8. Vérification
curl -s http://127.0.0.1/health/ready
```

Les répertoires `var/` et `public/uploads` doivent appartenir à
l'utilisateur de PHP-FPM.

## 7. Refus de démarrage

L'application préfère ne pas démarrer plutôt que démarrer mal configurée.
Le message apparaît dans `docker compose logs app`.

| Message | Cause | Correction |
| --- | --- | --- |
| `required variable DB_PASSWORD is missing a value` | secret absent de `.env` | relancer le script de secrets ou renseigner la variable |
| `AUDIT_LOG_HMAC_KEYS and BYOK_KEK_KEYRING must be configured` | trousseau vide | relancer le script de secrets |
| `DEBUG must be disabled`, `CACHE must be enabled` | réglage interdit en production | corriger `.env` |
| `JWT_TOKEN must contain at least 32 characters` | secret trop court | relancer le script de secrets |
| `DB_DRIVER must be "mysql"` | SQLite en production | voir [DATABASE.md](DATABASE.md), paragraphe 1 |
| `STORAGE_DRIVER=s3 requires …` | configuration S3 incomplète | voir [STORAGE.md](STORAGE.md), paragraphe 2 |
| `S3_ENDPOINT must use https` | adresse du stockage en clair en production | utiliser une adresse `https` |
| erreur 1419 ou 1142 pendant les migrations | réglage ou privilège MySQL manquant | voir [DATABASE.md](DATABASE.md), paragraphe 3 |
| `avatawork_app` reste `unhealthy` | l'application ne répond pas sur `/health/live` | lire `docker compose logs app` |

## 8. Après le déploiement

- Placer un reverse proxy TLS devant l'application et renseigner
  `TRUSTED_PROXY_IPS`.
- Brancher la supervision sur `/health` et le load balancer sur
  `/health/ready`.
- Mettre en place les sauvegardes régulières de la base et des volumes.

L'architecture de production cible n'est pas encore arrêtée (US-054,
US-055) : ces trois points y seront précisés.
