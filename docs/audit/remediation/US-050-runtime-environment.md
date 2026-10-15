# US-050 / US-051 / US-052 — Environnement d'exécution, conteneur durci, variables d'environnement

Date : 2026-09-29. Environnement : recette Docker (`docker compose up -d --build`,
`ENVIRONMENT=prod`), image reconstruite depuis le `Dockerfile` de la branche.
L'image « avant » est celle du commit précédent (`13d652c`), reconstruite le
même jour et analysée avec la même base Trivy.

## État constaté avant

- Pas de dossier `docs/infrastructure/` ; les versions n'étaient écrites que
  dans le `Dockerfile` et le workflow CI, avec un écart (Composer 2.10.3 dans
  l'image, 2.10.2 dans la CI).
- `docker/supervisord.conf` : `user=root`. `supervisord`, le processus maître
  de Nginx, le processus maître de php-fpm et le lanceur cron tournaient en
  root ; seuls les processus de travail étaient sous `www-data`. Nginx
  écoutait sur le port 80.
- L'image contenait `git` et toute la chaîne de compilation de l'image de
  base (gcc, g++, binutils, en-têtes C, perl).
- `.env.example` listait les variables sans dire lesquelles sont
  obligatoires, et cinq variables utilisées n'y figuraient pas (quatre lues
  par le code PHP, une par l'entrypoint Docker).

## Ce qui a été livré

### US-050 — Documentation de l'environnement

[docs/infrastructure/README.md](../../infrastructure/README.md) : matrice des
versions (PHP, Nginx, Composer, Node.js, MySQL, Supervisor, outils de scan),
extensions PHP et leur rôle, réglages `php.ini`, topologie du conteneur,
réseau, écarts connus. Composer est aligné sur 2.10.3 dans la CI et dans la
politique `scripts/supply-chain-policy.json` ; le job `dependency-audit`
échoue si les épinglages divergent.

### US-051 — Conteneurisation durcie

- Aucun processus root en fonctionnement : l'entrypoint prépare les volumes
  en root, exécute migrations et création de l'administrateur sous
  `www-data`, puis se remplace par `supervisord` sous `www-data` (`setpriv`).
  `supervisord` est le PID 1 et reçoit les signaux d'arrêt.
- Nginx écoute sur le port non privilégié 8080, avec sa propre configuration
  principale (`docker/nginx-main.conf`) : fichier pid et répertoires
  temporaires accessibles à `www-data`, `server_tokens off`.
- Tous les journaux partent sur la sortie du conteneur. L'entrypoint attribue
  les flux standard à `www-data`, comme le fait le moteur d'exécution pour
  une image qui déclare un utilisateur non root.
- `HEALTHCHECK` sur `http://localhost:8080/health/live` (US-061).
- Outils retirés de l'image : `git`, `libpq-dev` et toute la chaîne de
  compilation (35 paquets). `unzip` et Composer sont conservés : ils servent
  à l'exécution à l'installateur d'extensions de l'application
  (`src/Plugin/Infrastructure/Helpers/ComposerHelper.php`, dépôts de type
  archive). `curl` sert à la sonde de santé.
- Dockerfile multi-étapes revu : build Vite dans une étape Node séparée,
  aucune dépendance Node dans l'image finale ; `php.ini` et configuration
  Nginx relus (limites d'upload et délais cohérents entre les deux).

### US-052 — Variables d'environnement

- `.env.example` réécrit : chaque variable porte une description et une
  marque `[REQUIRED]` ou `[optional]` ; aucune valeur sensible ; valeurs
  actives inchangées par rapport à la version précédente (le fichier sert
  d'environnement par défaut à la CI et à l'installateur).
- Variables ajoutées, utilisées mais absentes du gabarit : `BUILD_SHA`,
  `DEMO_ACCOUNT_EMAIL`, `DEMO_ACCOUNT_PASSWORD`, `DEMO_SUPERADMIN_EMAIL`
  (code PHP) et `RUN_MIGRATIONS` (entrypoint Docker). Variable retirée car
  lue nulle part : `CHATBOT_ASSETS_SERVER`.
- Fournisseurs externes (lien US-131) : les clés API des fournisseurs
  (OpenAI, Stripe, etc.) ne sont pas des variables d'environnement ; elles
  sont saisies dans l'administration et stockées en base. Le gabarit le dit
  en tête de fichier, et le test de contrat prouve qu'aucune variable de
  fournisseur n'est lue par le code sans être documentée.
- Test de contrat `tests/Unit/Shared/EnvironmentVariableContractTest.php` :
  toute variable lue par le code (`env()`, `getenv()`, `$_ENV`,
  `EnvironmentBoolean::read()`) doit être documentée, toute variable
  documentée doit être marquée, les valeurs sensibles du gabarit doivent
  rester vides. Un oubli futur fait échouer la CI.

## Preuves (recette Docker, 29/09/2026)

### Utilisateur des processus

| Processus | Avant | Après |
| --- | --- | --- |
| `supervisord` (PID 1) | root | `www-data` (uid 33), capacités effectives `0000000000000000` |
| `nginx` maître | root | `www-data` |
| `nginx` travailleurs (16) | `www-data` | `www-data` |
| `php-fpm` maître | root | `www-data` |
| `php-fpm` travailleurs (2) | `www-data` | `www-data` |
| lanceur cron | root | `www-data` |

Relevé fait dans `/proc/*/status` du conteneur en fonctionnement.

### Contenu de l'image

| Mesure | Avant | Après |
| --- | --- | --- |
| Paquets Debian installés | 221 | 179 |
| `git`, `gcc`, `g++`, `make`, `ld`, `as` | présents | absents |
| Taille de l'image | 263,0 Mo | 243,3 Mo |
| Modules PHP chargés | 41 | 41 (liste identique) |

Test fonctionnel des extensions après retrait de la chaîne de compilation :
`gd`, `intl`, `sodium`, `zip`, `bcmath`, `mbstring`, `pdo_mysql`,
`pdo_sqlite`, `fileinfo`, `exif`, `opcache`, `curl` répondent correctement.

### Scan Trivy 0.74.0 de l'image (même base de vulnérabilités)

| Sévérité | Avant | Après | Avec correctif disponible (après) |
| --- | --- | --- | --- |
| CRITICAL | 17 | 7 | 0 |
| HIGH | 299 | 105 | 0 |
| MEDIUM | 1841 | 186 | 0 |
| LOW | 935 | 252 | 0 |
| Total (avec non classées) | 3474 | 555 | |

Le gate bloquant de la CI (CRITICAL et HIGH avec correctif disponible) reste
à zéro. Les avis restants sont des avis Debian sans paquet corrigé, visibles
dans le rapport JSON de la CI. Les dépendances Composer de l'image : 0.

### Fonctionnement

| Vérification | Résultat |
| --- | --- |
| `docker compose ps` | `avatawork_app` : `healthy`, `127.0.0.1:8000->8080/tcp` |
| `GET /health`, `/health/live`, `/health/ready` | 200 |
| `GET /` | 200 |
| `POST /api/auth/basic` (compte de recette) | 200 |
| Feuille de style et script de la page d'accueil | 200 |
| phpMyAdmin (recette) | 200 |
| En-tête `Server` | `nginx`, sans numéro de version |
| Journaux | accès Nginx, php-fpm, cron et supervisord visibles dans `docker compose logs app` |
| `docker compose stop app` | arrêt en 2 s, code de sortie 0, les trois programmes arrêtés proprement |

### Contrôles automatisés (PHP 8.2, environnement du job CI)

| Contrôle | Résultat |
| --- | --- |
| PHPUnit, suite complète | 1419 tests, 39018 assertions, OK |
| Contrats de sécurité et de marque | 307 tests, OK |
| Contrat des variables d'environnement | 3 tests, 9 assertions, OK |
| PHP_CodeSniffer sur le nouveau test | aucune erreur |
| Gate de dette statique | aucune régression |
| Vérificateur de chaîne d'approvisionnement | aucune erreur |
| Tests JavaScript (`npm run test:unit`) | 83 tests, OK |
| `composer qa:uploads`, `composer qa:sqlite`, routes OpenAPI | OK |

## Points d'attention

- **Port interne 8080.** Un déploiement qui publiait le port 80 du conteneur
  (Coolify, reverse proxy, autre fichier Compose) doit cibler 8080. Le
  `docker-compose.yml` du dépôt est déjà à jour.
- **Méthode des sondes.** Le routeur répond 500 à toute méthode non déclarée
  sur une route (`HEAD`, `OPTIONS`, etc.), y compris sur les endpoints de
  santé. Ce comportement est antérieur à cette story et indépendant du
  conteneur. Les sondes doivent utiliser `GET`. La correction (répondre 405,
  accepter `HEAD`) est à traiter dans une story applicative.
- **`USER` absent de l'image.** Le changement d'utilisateur est fait par
  l'entrypoint, qui a besoin de root pour donner les volumes à `www-data`
  (volumes créés par les anciennes images, montages de l'hôte). Un scanner
  qui ne regarde que la directive `USER` signalera l'image ; la preuve est le
  relevé des processus ci-dessus.
- **Environnement de production cible** : non arrêté (US-054, US-055).
