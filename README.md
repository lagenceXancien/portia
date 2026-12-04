# Avatawork

Avatawork est la base de code locale de reference du projet.

## Regles du projet

- Ce repo est la source de verite. La production ne doit jamais devenir la reference.
- Toute modification doit vivre dans Git avant toute intervention en production.
- Un deploiement en production ne se fait que sur demande explicite.
- `public_html/` est considere comme un miroir de deploiement, pas comme une source a modifier.

## Stack technique

- PHP 8.6
- Composer
- Node.js / npm
- Vite

## Prise en main locale

1. Installer les dependances PHP avec `composer install`.
2. Installer les dependances front avec `npm install`.
3. Copier `.env.example` vers `.env` et renseigner les secrets localement.
4. Pointer le serveur web local vers `public/` si tu lances l'application en local.

## Recette Docker (environnement de reference)

Cette procedure construit l'application complete (PHP-FPM, Nginx, MySQL 8,
cron) et sert a verifier chaque correction sur une machine neuve. Elle est
rejouable par un tiers sans autre outil que Docker.

Deux fichiers Compose :

| Fichier | Role | Commande |
| --- | --- | --- |
| `docker-compose.yml` | Base, prete pour la production : application + MySQL, aucun secret, aucun outil de dev. MySQL n'est jamais publie sur l'hote. | `docker compose -f docker-compose.yml up -d --build` |
| `docker-compose.override.yml` | Complement de developpement et de recette, charge automatiquement : ajoute phpMyAdmin (version epinglee) sur `127.0.0.1:8080` uniquement. | `docker compose up -d --build` |

En production, toujours passer `-f docker-compose.yml` pour ignorer l'override.
La procedure de production complete (identite de version `BUILD_SHA`, mise a
jour, retour arriere) est dans [docs/infrastructure/DEPLOYMENT.md](docs/infrastructure/DEPLOYMENT.md).

### Prerequis

- Docker Desktop 4.30 ou plus (Windows, macOS) ou Docker Engine 24 avec le
  plugin Compose v2 (Linux). Verifier avec `docker compose version`.
- Ports `8000` (application) et `8080` (phpMyAdmin, recette seulement) libres.
- Environ 4 Go d'espace disque pour les images et la base.
- Un acces reseau vers Docker Hub, Packagist et npm pendant la construction.

### Procedure

Une seule commande prepare et demarre la recette (C2-21) :

```
scripts/first-start.sh
```

Elle cree `.env` depuis `.env.example` s'il n'existe pas, genere une seule
fois les secrets (JWT, trousseaux d'audit et BYOK, mots de passe MySQL) et
les ajoute au `.env` sans jamais remplacer un secret existant, puis construit
l'image et demarre la pile. Elle s'arrete (code 2) tant que `ADMIN_EMAIL` et
`ADMIN_PASSWORD` sont vides dans `.env` : renseigner alors
`ADMIN_EMAIL`, `ADMIN_PASSWORD` (12 caracteres minimum en prod),
`ADMIN_FIRST_NAME`, `ADMIN_LAST_NAME`, et pour une recette de reference
`ENVIRONMENT=prod` (cookies `Secure`, garde-fous de production actifs), puis
relancer la commande. En production : `scripts/first-start.sh --production`
(fichier `docker-compose.yml` seul, sans phpMyAdmin).

La premiere construction prend 3 a 5 minutes. La commande attend que
`avatawork_app` soit `healthy` (les migrations s'executent au premier
demarrage) et affiche le journal de l'application si le demarrage echoue :
secret obligatoire manquant, trousseau vide ou migration en echec arretent le
conteneur avant qu'il ne serve quoi que ce soit. Ouvrir ensuite
http://localhost:8000 et se connecter avec `ADMIN_EMAIL` et `ADMIN_PASSWORD`.
phpMyAdmin est disponible sur http://127.0.0.1:8080 (identifiants `DB_USER` /
`DB_PASSWORD` du `.env`).

Sans PHP local, le script genere les secrets avec `docker run php:8.6-cli` ;
la procedure manuelle reste possible : `cp .env.example .env`, puis
`php scripts/generate-env-secrets.php >> .env`, puis
`docker compose up -d --build`.

Le job `docker-stack` de la CI rejoue ce demarrage sur une pile jetable a
chaque PR : premier demarrage, connexion de l'administrateur, migration en
echec qui arrete le conteneur, puis sauvegarde et restauration (artefact
`docker-stack-<sha>`).

### Verification et exploitation

- Log de demarrage complet : `docker compose logs app`
  (a archiver dans le dossier de preuve apres une recette).
- Sondes de sante : `GET /health/live` (le processus repond, utilise par le
  `HEALTHCHECK` de l'image), `GET /health/ready` (base, stockage et secrets
  disponibles : 200 ou 503, a utiliser par le load balancer),
  `GET /health` ou `/healthz` (resume JSON par composant pour la
  supervision). `GET /health/version` est public dans la version
  fusionnee : le script de deploiement le lit.
- Le compte administrateur est cree uniquement s'il n'existe pas. Un
  redemarrage (`docker compose restart app`) ne modifie jamais son mot de
  passe.
- Le cache applicatif (`var/cache`, volume persistant) est vide a chaque
  demarrage du conteneur : une nouvelle version n'est jamais servie avec la
  table des routes de la precedente.
- L'application n'ecoute que sur `127.0.0.1` par defaut. Pour la joindre
  depuis une autre machine, definir `APP_BIND_ADDRESS=0.0.0.0` dans `.env`,
  et en production placer un reverse proxy TLS devant. Renseigner alors
  `TRUSTED_PROXY_IPS` avec l'adresse ou le reseau du proxy : c'est ce qui
  permet a l'application de reconnaitre HTTPS (en-tete HSTS, adresse IP
  reelle du client).
- Passer de la recette a la configuration de production sur la meme machine :
  `docker compose -f docker-compose.yml up -d --remove-orphans`
  (`--remove-orphans` retire phpMyAdmin).
- Arreter : `docker compose down`. Repartir de zero (base et fichiers
  supprimes) : `docker compose down -v`.
- Pour tester en HTTP simple depuis une autre machine que `localhost`,
  utiliser `ENVIRONMENT=dev` et `COOKIE_SECURE=false` ; ces valeurs sont
  ignorees en `prod`.

Le fichier `.env` contient des secrets : il reste local et n'est jamais
commite.

### Images Docker

Toutes les images de base (`Dockerfile` et fichiers Compose) sont epinglees
par tag precis et digest `sha256`, verifie par `npm run qa:supply-chain`.
Dependabot (ecosysteme `docker`) propose les mises a jour du `Dockerfile`.
Pour les images des fichiers Compose, ou pour une mise a jour manuelle,
recuperer le digest multi-architecture du nouveau tag :
`docker buildx imagetools inspect mysql:8.0.47` puis reporter
`mysql:8.0.47@sha256:...` dans le fichier concerne.

Dans le conteneur applicatif, aucun processus ne tourne en root : `supervisord`,
`nginx`, `php-fpm` et le cron s'executent sous `www-data`, et Nginx ecoute sur
le port interne 8080 (publie sur `127.0.0.1:8000`). L'image ne contient ni
`git` ni compilateur. Details : [docs/infrastructure/README.md](docs/infrastructure/README.md).

## Commandes utiles

- `composer analyse`
- `composer unit-test`
- `npm run dev`
- `npm run build`

## Workflow Git

- La branche par defaut est `main`.
- `main` doit rester stable et passer par Pull Request.
- Ce clone utilise un hook local versionne pour bloquer les pushs directs vers `main`.
- Les travaux se font dans des branches courtes: `feat/...`, `fix/...`, `chore/...`, `refactor/...`.
- Les conventions de contribution sont documentees dans [CONTRIBUTING.md](CONTRIBUTING.md).
- Le detail du workflow Git est documente dans [docs/GIT_WORKFLOW.md](docs/GIT_WORKFLOW.md).

## Documentation

- Documentation editeur: https://docs.avatawork.com
- Point d'entree de la documentation technique: [docs/README.md](docs/README.md)
- Architecture applicative: [docs/developer/ARCHITECTURE.md](docs/developer/ARCHITECTURE.md)
- Runbook operationnel, a ouvrir en premier: [docs/RUNBOOK.md](docs/RUNBOOK.md)
- Modules majeurs: [docs/developer/MODULES.md](docs/developer/MODULES.md)
- Installation et exploitation: [docs/developer/INSTALLATION.md](docs/developer/INSTALLATION.md)
- Environnement d'execution (versions, conteneur): [docs/infrastructure/README.md](docs/infrastructure/README.md)
- Deploiement, mise a jour et retour arriere: [docs/infrastructure/DEPLOYMENT.md](docs/infrastructure/DEPLOYMENT.md)
- Base de donnees: [docs/infrastructure/DATABASE.md](docs/infrastructure/DATABASE.md)
- Sauvegarde et restauration: [docs/infrastructure/BACKUP.md](docs/infrastructure/BACKUP.md)
- Architecture cible et haute disponibilite: [docs/infrastructure/TARGET_ARCHITECTURE.md](docs/infrastructure/TARGET_ARCHITECTURE.md), [docs/infrastructure/HIGH_AVAILABILITY.md](docs/infrastructure/HIGH_AVAILABILITY.md)
- Plan de reprise apres sinistre: [docs/infrastructure/DISASTER_RECOVERY.md](docs/infrastructure/DISASTER_RECOVERY.md)
- Stockage objet des fichiers: [docs/infrastructure/STORAGE.md](docs/infrastructure/STORAGE.md)
- Licences open source: [docs/legal/OPEN_SOURCE.md](docs/legal/OPEN_SOURCE.md), [inventaire](docs/legal/OPEN_SOURCE_INVENTORY.md)
- Fournisseurs externes et continuite: [docs/developer/EXTERNAL-SUPPLIERS.md](docs/developer/EXTERNAL-SUPPLIERS.md), [docs/infrastructure/SERVICE_CONTINUITY.md](docs/infrastructure/SERVICE_CONTINUITY.md)
- Workflow Git: [docs/GIT_WORKFLOW.md](docs/GIT_WORKFLOW.md)

## Production

- Toute action de production doit partir d'un code deja versionne et pousse sur Git.
- Les secrets de production ne doivent jamais etre commits.
- Les interventions de production se font uniquement quand elles sont demandees explicitement.

## Hooks Git

Le repo versionne un hook `pre-push` dans `.githooks/` pour empecher les pushs directs vers `main`.

Sur un nouveau clone:

1. executer `git config core.hooksPath .githooks`
2. verifier que les pushs se font depuis une branche de travail
