# Environnement d'exécution Avatawork

Référence des composants, versions et réglages de l'environnement d'exécution
(US-050). Les valeurs ci-dessous sont celles du `Dockerfile`, des fichiers
Compose et du workflow CI du dépôt ; elles sont épinglées par tag et digest
(US-019) et doivent évoluer ensemble. Pour l'installation pas à pas, voir
[developer/INSTALLATION.md](../developer/INSTALLATION.md) ; pour la recette
Docker, le [README](../../README.md).

## 1. Matrice des versions

| Composant | Image Docker de production | CI GitHub Actions | Minimum déclaré |
| --- | --- | --- | --- |
| PHP | `php:8.2.34-fpm-bookworm` (tag avec version de patch, épinglé par digest, suivi par Dependabot) | 8.2 (setup-php) | `^8.2` (composer.json) |
| Nginx | 1.22.1 (Debian bookworm) | — | Apache ou Nginx + PHP-FPM |
| Composer | 2.10.3 (image `composer:2.10.3`) | 2.10.3 | Composer 2 |
| Node.js (build des assets uniquement) | 24.18.0 (`node:24.18.0-alpine`) | 24.18.0 | dépend du lockfile Vite |
| npm | fourni avec Node 24 | `npm ci` | — |
| MySQL | 8.4.10 (`mysql:8.4.10`, épinglé par digest) | 8.4.10, même image (job `mysql-migrations`) ; tests unitaires sur SQLite en mémoire | MySQL 8.4 en production ; SQLite pour dev, tests et installation fraîche |
| Supervisor | 4.2.5 (Debian) | — | tout superviseur de processus |
| RoadRunner (serveur d'événements uniquement) | 2025.1.15, binaire repris de `ghcr.io/roadrunner-server/roadrunner:2025.1.15`, épinglé par digest | — | celle que `roadrunner-php/centrifugo` 2.4 sait servir |
| Centrifugo (serveur d'événements uniquement) | 6.10.4 (`centrifugo/centrifugo:v6.10.4`, épinglé par digest), profil Compose `realtime` | — | Centrifugo 6 |
| phpMyAdmin (recette uniquement) | 5.2.3 | — | — |
| Stockage S3 (recette et CI uniquement) | SeaweedFS 4.48, profil Compose `s3` | 4.48, même image ; absent de la CI fusionnée (reporté après l'ouverture du 28/10) | tout fournisseur compatible S3 en production |
| Trivy (scan CVE) | 0.74.0 | 0.74.0 | — |
| Semgrep (SAST) | 1.172.0 | 1.172.0 | — |
| Gitleaks (secrets) | 8.30.1 | 8.30.1 | — |

La version de PHP est la seule qui compte pour le code : Node n'intervient
qu'à la construction des assets, jamais à l'exécution. Une montée de version
se fait dans le `Dockerfile`, `.github/workflows/ci.yml`,
`scripts/supply-chain-policy.json` et ce document en même temps ; le job CI
`dependency-audit` échoue si les épinglages divergent de la politique.

## 2. Extensions PHP

Installées dans l'image (`install-php-extensions`) et exigées par
`composer.json` ou par l'installateur :

| Extension | Rôle |
| --- | --- |
| `pdo_mysql` | base de données de production |
| `pdo_sqlite` | base de développement, tests, installation fraîche |
| `gd` | images (avatars, aperçus) |
| `intl` | internationalisation, formats, `symfony/intl` |
| `bcmath` | calculs de crédits et de facturation |
| `zip` | archives Office (docx, xlsx, pptx), extensions, mises à jour |
| `opcache` | cache d'opcodes (obligatoire en production) |
| `sodium` | chiffrement BYOK (XChaCha20-Poly1305) et effacement mémoire |
| `mbstring` | chaînes multi-octets |
| `exif` | métadonnées d'images téléversées |

Extensions incluses dans l'image officielle et utilisées : `ctype`, `curl`,
`dom`, `fileinfo`, `json`, `libxml`, `openssl`, `pcre`, `phar`, `simplexml`,
`tokenizer`, `xml`, `xmlwriter`. Le job CI installe la même liste utile aux
tests (`bcmath, dom, gd, intl, mbstring, pdo_sqlite, sodium, xml, zip`).

## 3. Réglages PHP (`docker/php.ini`)

| Directive | Valeur | Pourquoi |
| --- | --- | --- |
| `memory_limit` | 512M | génération de documents, imports, embeddings |
| `upload_max_filesize` / `post_max_size` | 100M | cohérent avec `client_max_body_size 100M` de Nginx |
| `max_execution_time` / `max_input_time` | 300 | appels IA longs ; cohérent avec `fastcgi_read_timeout 300` |
| `date.timezone` | UTC | l'application force UTC |
| `opcache.enable` / `opcache.enable_cli` | 1 | production et commandes console |
| `opcache.validate_timestamps` | 0 | le code ne change pas dans une image ; toute mise à jour est un nouveau conteneur |
| `opcache.memory_consumption` | 128 Mo | environ 2 100 fichiers PHP applicatifs |
| `expose_php` | Off | pas de version de PHP dans l'en-tête `X-Powered-By` |
| `zend.exception_ignore_args` | On | les traces d'erreur n'affichent pas les arguments, donc pas de début de secret |

## 4. Topologie d'un conteneur

```
client ──► :8000 (hôte) ──► nginx :8080 (www-data) ──FastCGI──► php-fpm :9000 (www-data)
                                                          │
                     cron-runner (www-data, cron.php toutes les 60 s)
                     realtime (www-data, RoadRunner : endormi tant que REALTIME_ENABLED est éteint)
                     supervisord (www-data, PID 1)
```

Le serveur d'événements (Centrifugo, RoadRunner) est décrit dans
[REALTIME.md](REALTIME.md).

- **Aucun processus root en fonctionnement** (US-051) : `supervisord`,
  `nginx`, `php-fpm` et le lanceur cron tournent sous `www-data` (uid 33),
  sans aucune capacité Linux. Seul l'entrypoint s'exécute en root, le temps
  de préparer les volumes ; il lance les migrations et la création de
  l'administrateur sous `www-data`, puis se remplace par `supervisord` sous
  `www-data` (`setpriv`). L'image ne déclare pas de `USER` pour cette raison :
  le changement d'utilisateur est fait par l'entrypoint.
- **Journaux** : tout part sur la sortie standard du conteneur
  (`docker compose logs app`) : accès et erreurs Nginx, php-fpm, cron,
  supervisord. L'entrypoint attribue les flux standard à `www-data` pour que
  ces processus puissent les rouvrir.
- **Ports** : Nginx écoute sur 8080 (non privilégié) ; Compose le publie sur
  `127.0.0.1:8000` par défaut. MySQL n'est jamais publié. Tout déploiement
  qui ciblait le port 80 du conteneur doit cibler 8080.
- **Volumes** : `avatawork_var` (`var/` : cache, logs, fichiers privés,
  embeddings), `avatawork_uploads` (`public/uploads`), `mysql_data`.
- **Démarrage** : purge de `var/cache`, permissions, refus si un trousseau
  manque, contrôle de la configuration (l'application est démarrée une fois
  à blanc : `DEBUG`, `CACHE`, secret JWT, trousseaux, pilote de base de
  données), migrations bloquantes, administrateur initial, puis supervisor.
- **Arrêt** : `SIGTERM` est reçu par `supervisord` (PID 1), qui arrête
  proprement les quatre programmes ; code de sortie 0.
- **Web** : seul `/index.php` est exécuté par PHP ; tout autre fichier
  `.php` répond 404. Sous `/uploads/`, le contenu actif (PHP, HTML, SVG,
  JavaScript) répond 403.
- **Sondes** : `HEALTHCHECK` sur `/health/live` ; load balancer sur
  `/health/ready` ; résumé `/health` (voir INSTALLATION.md §15). Les sondes
  doivent utiliser la méthode `GET`.
- **Image** : Debian bookworm, sans `git`, sans compilateur ni en-têtes C
  (la chaîne de compilation de l'image de base est retirée après la
  construction des extensions). Restent `unzip` et Composer, utilisés à
  l'exécution par l'installateur d'extensions de l'administration, et `curl`
  pour la sonde de santé. Cet installateur écrit dans le système de fichiers
  de l'instance qui l'exécute : il n'est utilisable qu'en instance unique,
  et la cible à plusieurs instances intègre les extensions à l'image au
  moment de la construction
  ([TARGET_ARCHITECTURE.md](TARGET_ARCHITECTURE.md), paragraphe 5).

## 5. Réseau et sécurité d'exécution

- Terminaison TLS et HSTS : le reverse proxy termine TLS ; l'application
  envoie HSTS dès qu'elle reconnaît HTTPS, ce qui exige `TRUSTED_PROXY_IPS`
  (voir [developer/SECURITY.md](../developer/SECURITY.md) §10).
- Secrets : uniquement par variables d'environnement (`.env` hors Git ou
  gestionnaire de secrets), jamais dans l'image ni dans les fichiers Compose.
  Chaque variable est documentée dans `.env.example` (US-052).
- Mise à jour d'une image de base : `docker buildx imagetools inspect <image:tag>`
  puis report du digest dans le `Dockerfile` ou le fichier Compose ;
  Dependabot propose ces mises à jour pour le `Dockerfile`.

## 6. Écarts connus et suites

- La production cible n'est pas encore arrêtée : l'hébergeur proposé est
  Scaleway (US-070 ; proposition — décision attendue, approbateur à désigner), l'outil d'infrastructure as code attend la décision préparée
  dans [US-054-iac-decision.md](../audit/remediation/US-054-iac-decision.md),
  la description de la production (US-055) suit cette décision.
- Stockage des fichiers : disque local ou bucket S3 privé, voir
  [STORAGE.md](STORAGE.md) ; le bucket S3 est reporté après l'ouverture du 28/10 dans la version
  fusionnée (stockage local seulement). Le fournisseur de production reste à choisir
  (US-070) et la politique de rétention à décider (US-073).
- Base de données : connexion, compte, tests MySQL et migration de données
  sont décrits dans [DATABASE.md](DATABASE.md). La revue du schéma et ses
  recommandations sont dans la note US-059 du dossier de preuve.
- Déploiement, mise à jour et retour arrière : voir
  [DEPLOYMENT.md](DEPLOYMENT.md). Le commit déployé est inscrit dans l'image
  par l'argument de construction `BUILD_SHA`.
- Sauvegarde et restauration : scripts, planification, alertes et procédure
  en cas de sinistre dans [BACKUP.md](BACKUP.md). Les objectifs RPO et RTO
  et la durée de rétention restent à décider (US-086).
- Transfert du nom de domaine à l'acquéreur : [DOMAIN_TRANSFER.md](DOMAIN_TRANSFER.md).
- Architecture cible et prérequis pour plusieurs instances :
  [TARGET_ARCHITECTURE.md](TARGET_ARCHITECTURE.md). Comportement en cas de
  panne : [HIGH_AVAILABILITY.md](HIGH_AVAILABILITY.md). Plan de reprise, en
  version de travail : [DISASTER_RECOVERY.md](DISASTER_RECOVERY.md).
