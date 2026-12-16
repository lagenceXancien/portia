# Installation, exécution et déploiement

## 1. Matrice de prérequis

La CI de la version 4.1.1 utilise les versions de référence suivantes :

| Composant | Minimum déclaré | Référence CI / recommandation |
| --- | --- | --- |
| PHP | 8.2 | PHP 8.2 avec OPcache en production |
| Composer | compatible avec les dépendances | Composer 2.10.2 en CI |
| Node.js | dépend du lockfile et de Vite | Node 24.18 en CI |
| npm | fourni avec Node | toujours utiliser `npm ci` en CI/déploiement |
| Base | PDO MySQL ou SQLite | MySQL 8+ recommandé en production ; le code ne déclare pas de minimum serveur exact |
| Serveur web | Apache ou Nginx + PHP-FPM | document root sur `public/` |
| Planificateur | cron/systemd timer/équivalent | appel régulier de `cron.php` |

Ne pas se fier uniquement à la section `config.platform` de Composer : **`ext-sodium` doit réellement être installée et chargée**. Elle est indispensable au chiffrement des secrets.

### Extensions PHP

Requises par l'installateur et les dépendances :

- `bcmath`, `ctype`, `curl`, `dom`, `fileinfo`, `gd` ;
- `intl`, `json`, `libxml`, `mbstring`, `openssl` ;
- `pcre`, `phar`, `simplexml`, `sodium`, `tokenizer` ;
- `xml`, `xmlwriter`, `zip` ;
- `pdo_mysql` pour MySQL ou `pdo_sqlite` pour SQLite.

Extensions optionnelles selon l'infrastructure : `amqp`, `mongodb`, `uuid`. Pour la couverture ou le diagnostic local : `xdebug` ou `pcov`. Elles ne sont pas nécessaires au runtime standard.

Réglages recommandés pour les fonctions d'import et d'IA :

```ini
file_uploads=On
upload_max_filesize=128M
post_max_size=128M
memory_limit=512M
max_execution_time=120
```

Les limites exactes doivent être adaptées au trafic et rester cohérentes entre PHP, le reverse proxy et les politiques applicatives.

## 2. Services nécessaires

### Obligatoires

- PHP et ses extensions ;
- MySQL en production, ou SQLite pour un environnement local/test ;
- un serveur HTTP ;
- accès en écriture à `var/` et aux emplacements de fichiers ;
- un planificateur pour les tâches périodiques.

### Selon les fonctionnalités activées

- serveur SMTP ;
- comptes et clés de fournisseurs IA ;
- Stripe, PayPal ou Paystack ;
- fournisseurs OAuth ;
- reCAPTCHA, OneSignal, recherche web, CDN ou base vectorielle.

Redis, RabbitMQ ou MongoDB ne sont pas des prérequis du chemin standard observé. Ne les ajouter que si une extension ou une évolution explicitement documentée les utilise.

## 3. Installation locale depuis un clone

### 3.1 Cloner et activer les hooks

```bash
git clone <url-du-depot> avatawork
cd avatawork
git config core.hooksPath .githooks
```

Le hook versionné empêche les pushs directs sur `main`. Les changements passent par une branche et une Pull Request conformément à `docs/GIT_WORKFLOW.md`.

### 3.2 Installer les dépendances

```bash
composer install
npm ci
```

En production :

```bash
composer install --no-dev --prefer-dist --no-interaction --optimize-autoloader
npm ci
npm run build
```

Composer installe aussi les packages locaux définis dans `packages/` vers le répertoire d'extensions configuré. Une erreur `allow-plugins` ne doit pas être contournée globalement : les plugins autorisés sont déjà listés dans `composer.json`.

### 3.3 Vérifier la plateforme

```bash
composer check-platform-reqs
php -m
php -r "echo PHP_VERSION, PHP_EOL;"
node --version
npm --version
```

Vérifier explicitement `sodium`, le driver PDO choisi, `intl`, `gd`, `zip` et `fileinfo`.

### 3.4 Créer l'environnement

Sous Linux/macOS :

```bash
cp .env.example .env
```

Sous PowerShell :

```powershell
Copy-Item -LiteralPath .env.example -Destination .env
```

Pour une première installation locale :

```dotenv
ENVIRONMENT=install
DEBUG=false
CACHE=false
DB_DRIVER=sqlite
SQLITE_PATH=/chemin/absolu/vers/var/avatawork.sqlite
JWT_TOKEN=<secret-aleatoire-local-de-32-caracteres-ou-plus>
```

Pour MySQL :

```dotenv
DB_DRIVER=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_NAME=avatawork
DB_USER=avatawork
DB_CHARSET=utf8mb4
```

Ajouter `DB_PASSWORD` localement ou depuis le secret manager de l'environnement, sans placer sa valeur dans un fichier versionné. Ne recopier aucune valeur de production. Les trousseaux décrits plus bas doivent être générés séparément.

### 3.5 Préparer les répertoires

Le compte PHP/serveur web doit pouvoir écrire dans :

- `var/cache/` ;
- `var/log/` ;
- `var/private/` ;
- les répertoires de génération/upload configurés ;
- `public/` pendant la compilation ou le déploiement d'assets, pas nécessairement au runtime si les assets sont immuables.

Sur Linux, donner la propriété au compte de déploiement et au groupe du serveur web plutôt qu'utiliser `0777`. Les fichiers secrets et privés doivent rester inaccessibles aux autres utilisateurs.

## 4. Initialiser la base de données

### Option A : installateur web

Démarrer avec `ENVIRONMENT=install`, ouvrir `/install` et suivre les étapes :

1. contrôle PHP, extensions, tailles d'upload et droits ;
2. configuration de la base ;
3. écriture de l'environnement ;
4. création/migration du schéma ;
5. création du premier administrateur ;
6. import des presets ;
7. finalisation.

L'installateur final règle `ENVIRONMENT=prod`, `DEBUG=false` et `CACHE=true`. Il ne génère pas à lui seul toutes les clés de production. **Avant le premier bootstrap en production**, installer les trousseaux de sécurité, sinon le démarrage fail-closed est normal.

### Option B : CLI

Créer la base et l'utilisateur avec des privilèges limités à cette base, renseigner `.env`, puis :

```bash
php bin/console migrations:migrate --no-interaction
```

Les commandes disponibles peuvent être listées avec :

```bash
php bin/console list
```

L'interface d'installation reste le chemin le plus direct pour créer le premier administrateur. Si un provisioning automatisé est ajouté, il doit appeler les cas d'usage existants plutôt qu'insérer un utilisateur ou un hash à la main.

## 5. Génération des secrets de bootstrap

Générer trois familles de secrets **indépendantes** : JWT, audit HMAC et BYOK. Ne jamais réutiliser la même matière de clé.

Exemples avec PHP :

```bash
php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"
php -r "echo base64_encode(random_bytes(32)), PHP_EOL;"
php -r "echo base64_encode(random_bytes(32)), PHP_EOL;"
```

- la première valeur peut servir de `JWT_TOKEN` ;
- la deuxième entre dans `AUDIT_LOG_HMAC_KEYS` ;
- la troisième entre dans `BYOK_KEK_KEYRING`.

Exemple de structure — avec valeurs factices uniquement :

```dotenv
JWT_TOKEN=<au-moins-32-caracteres-aleatoires>
AUDIT_LOG_HMAC_KEYS='{"1":"<base64-de-32-octets-ou-plus>"}'
AUDIT_LOG_HMAC_CURRENT_VERSION=1
BYOK_KEK_KEYRING='{"1":"<base64-strict-de-32-octets>"}'
BYOK_KEK_CURRENT_VERSION=1
```

En développement uniquement, le fournisseur local peut initialiser un
trousseau isolé dans `var/security/byok-kek-keyring.json` lors de la première
sauvegarde d'un secret. Ce comportement est désactivé de force en production,
où le trousseau doit provenir du gestionnaire de secrets approuvé.

Conserver ces valeurs dans un secret manager. La perte du trousseau BYOK peut rendre les clés fournisseurs irrécupérables ; la perte d'une ancienne clé HMAC empêche de vérifier la partie historique de la chaîne d'audit.

## 6. Lancer l'application en développement

Vite fournit les assets avec HMR :

```bash
npm run dev
```

### Rechargement à chaud avec Docker

`docker-compose.dev.yml` est réservé au poste de développement : il n'est
jamais chargé automatiquement, la recette (`scripts/first-start.sh`) et la
production continuent donc d'utiliser l'image construite. Il :

- copie le code dans le conteneur `app` à chaque enregistrement
  (`docker compose watch`) au lieu de monter `C:\` : sous Docker Desktop
  pour Windows, un montage passe par 9p et une page prenait plusieurs
  minutes ;
- vide `var/cache` après chaque synchronisation : la première requête
  reconstruit routes, métadonnées Doctrine et listeners (~3 s), les
  suivantes sont rapides ;
- configure OPcache pour relire les fichiers PHP modifiés ;
- passe en `ENVIRONMENT=dev` (Twig recompile les templates modifiés) avec
  `CACHE=true` ;
- reprend `DEBUG` depuis `.env` (forcé à `false` par le fichier de base).
  `DEBUG=true` désactive le cache des routes, soit ~2 s par page, et une
  variable Twig non définie lève une erreur ;
- active `HMR=1` : les assets sont servis par Vite sur
  `http://127.0.0.1:5173` (modifiable via `ASSETS_SERVER`).

Les raccourcis sont dans le `Makefile` (`make help`) :

| Commande | Rôle |
| --- | --- |
| `make dev` | construit, démarre, puis synchronise les modifications (laisser tourner) |
| `make vite` | serveur Vite (HMR), dans un second terminal |
| `make dev-up` | construit et démarre la pile en arrière-plan |
| `make dev-watch` | synchronise les modifications vers le conteneur déjà démarré |
| `make dev-down` | arrête la pile (les volumes de données sont conservés) |
| `make dev-restart` | redémarre l'application (vide `var/cache`) |
| `make dev-rebuild` | reconstruit l'image : dépendances, `Dockerfile`, `docker/`, fichiers publics d'un thème |
| `make dev-logs` | sortie du conteneur (nginx, php-fpm) |
| `make dev-app-logs` | journaux de l'application, erreurs comprises |
| `make dev-shell` | shell dans le conteneur `app` |
| `make dev-ps` | état de la pile |
| `make assets` | `npm run build` sur l'hôte |

Sous Windows, `make` s'installe par exemple avec
`winget install GnuWin32.Make`. Sans `make` :

```bash
docker compose -f docker-compose.yml -f docker-compose.override.yml -f docker-compose.dev.yml up -d --build
docker compose -f docker-compose.yml -f docker-compose.override.yml -f docker-compose.dev.yml watch --no-up
```

Ce qui est pris en compte, et comment :

- les modifications ne sont copiées que pendant que `watch` tourne ;
  `initial_sync` rattrape celles faites entre-temps au redémarrage du watch ;
- un changement de `composer.json`, `composer.lock`, `package-lock.json`,
  `Dockerfile` ou `docker/` reconstruit l'image automatiquement ;
- les thèmes et plugins s'exécutent depuis la copie que Composer fait de
  `packages/*/*` dans `extra/extensions/*/*` : modifier les sources dans
  `packages/`, elles sont copiées directement sur cette copie. Leurs
  fichiers publics (`public/e/`) ne sont copiés qu'à la construction :
  `make dev-rebuild` ;
- `public/` n'est pas synchronisé : avec `DEV_HMR=0`, les bundles servis
  sont ceux de l'image, une modification front demande `make dev-rebuild`.

#### Journaux et erreurs

L'application n'écrit pas sur la sortie du conteneur : `make dev-logs`
n'affiche que nginx et php-fpm. Ses journaux sont dans `var/log/` du
conteneur (volume `avatawork_var`) : `app-AAAA-MM-JJ.log`, et les erreurs
uniquement dans `error-AAAA-MM-JJ.log`. `make dev-app-logs` affiche les
dernières lignes puis suit les nouvelles. Les fichiers suivis sont choisis
au lancement : relancer la commande après minuit, ou si aucun journal du
jour n'existait encore.

La « Référence » affichée sur la page d'erreur est l'identifiant de
corrélation de la requête ; la ligne correspondante se retrouve avec :

```bash
make dev-shell
grep <référence> var/log/*.log
```

#### Sans Docker

Avec PHP lancé directement sur l'hôte, ces valeurs se règlent dans `.env` :

```dotenv
ENVIRONMENT=dev
DEBUG=true
CACHE=false
HMR=1
ASSETS_SERVER=http://127.0.0.1:5173
```

Dans Docker, `ENVIRONMENT`, `CACHE` et `HMR` (via `DEV_HMR`) sont imposés
par `docker-compose.dev.yml` ; seul `DEBUG` est repris de `.env`.

`DEBUG=true` est réservé à une machine locale isolée. Il est interdit par les gardes de production.

Le serveur PHP doit appliquer le front controller. Un `php -S` brut ne reproduit pas automatiquement toutes les règles d'Apache ; utiliser un routeur local adapté ou un vhost. Exemple conceptuel : servir `public/` et envoyer les chemins inexistants vers `public/index.php`.

Pour tester le rendu compilé :

```bash
npm run build
```

puis désactiver HMR et vérifier que le manifest Vite est résolu.

## 7. Configuration du serveur web

### Apache

Pointer le `DocumentRoot` vers `/chemin/avatawork/public`. Autoriser les règles `.htaccess` nécessaires à la réécriture. Le fichier versionné transmet l'en-tête Authorization, route les chemins inexistants vers le front controller et ajoute plusieurs en-têtes de sécurité/cache.

Exemple minimal :

```apache
<VirtualHost *:443>
    ServerName app.example.com
    DocumentRoot /srv/avatawork/public

    <Directory /srv/avatawork/public>
        AllowOverride All
        Require all granted
    </Directory>

    # TLS, HSTS et journaux sont configurés au niveau infrastructure.
</VirtualHost>
```

### Nginx + PHP-FPM

Exemple à adapter à la version/socket PHP :

```nginx
server {
    listen 443 ssl http2;
    server_name app.example.com;
    root /srv/avatawork/public;
    index index.php;

    location / {
        try_files $uri $uri/ /index.php?$query_string;
    }

    gzip on;
    gzip_vary on;
    gzip_types text/plain text/css application/javascript application/json application/xml image/svg+xml;

    # Activer aussi `brotli on` et `brotli_static on` lorsque le module Brotli
    # est installé sur l'infrastructure.
    location ~* \.[a-f0-9]{8,}\.(?:css|js|mjs|woff2?|svg|png|webp|avif)$ {
        expires 1y;
        add_header Cache-Control "public, max-age=31536000, immutable";
        try_files $uri =404;
    }

    # Seul le contrôleur frontal est exécuté.
    location = /index.php {
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
        fastcgi_param HTTP_AUTHORIZATION $http_authorization;
        fastcgi_pass unix:/run/php/php8.2-fpm.sock;
    }

    location ~ \.php$ { return 404; }

    # Les téléversements sont des données : ni code, ni contenu actif.
    location ^~ /uploads/ {
        location ~* \.(php[0-9]*|phps|phtml|phar|cgi|pl|py|sh|shtml|html?|xhtml|svgz?|xml|js|mjs|cjs)$ {
            return 403;
        }
        add_header X-Content-Type-Options "nosniff" always;
        add_header Cross-Origin-Resource-Policy "same-site" always;
        try_files $uri /index.php?$query_string;
    }

    location ~ /\. { deny all; }
}
```

La règle `location ~ \.php$` habituelle exécute tout fichier PHP présent sous la racine web, y compris dans `public/uploads`. Ne pas l'utiliser. La configuration de référence est `docker/nginx.conf` ; sous Apache, `public/uploads/.htaccess` joue le même rôle.

Ne jamais exposer la racine du dépôt : elle contient `.env`, dépendances, migrations, sources et données privées.

### Reverse proxy

Définir `TRUSTED_PROXY_IPS` avec les IP/CIDR exacts des proxies autorisés. Une valeur vide signifie qu'aucun `Forwarded`/`X-Forwarded-For` n'est fiable. Ne pas utiliser une plage large par commodité : l'adresse client intervient dans la sécurité, les logs et le rate limiting.

## 8. Assets de production

Le répertoire `public/` contient le document root mais les bundles générés sont reconstruisibles et partiellement ignorés par Git. Chaque build doit exécuter :

```bash
npm ci
npm run test:unit
npm run build
php bin/console app:cache:warm --clear
```

Déployer le manifest et tous les fichiers hashés du même build de manière atomique. Un manifest et des chunks de versions différentes provoquent des erreurs intermittentes.

`PUBLIC_DIR=public_html` existe pour certains miroirs de déploiement. `public_html/` n'est pas une source à modifier : il doit être produit depuis le commit déployé.

## 9. Cron et maintenance

Exécuter `cron.php` régulièrement, par exemple chaque minute :

```cron
* * * * * cd /srv/avatawork && /usr/bin/php cron.php >> /var/log/avatawork-cron.log 2>&1
```

Ou via un timer système utilisant le même utilisateur, le même répertoire courant et les mêmes secrets que le web.

Surveiller :

- code de sortie et durée ;
- date du dernier run enregistrée ;
- jobs IA bloqués ;
- renouvellements d'abonnement ;
- réservations de crédits ;
- files temporaires Luma lorsque cette capacité est activée ;
- croissance des caches, logs et données privées.

Une capacité protégée par heartbeat, comme les assets distants Luma, ne doit être activée qu'après preuve que le sweep en mode exécution fonctionne de façon planifiée.

## 10. Validation locale avant livraison

Chemin proportionné complet :

```bash
composer check-platform-reqs
composer analyse
npm run test:unit
npm run qa:static-debt
npm run qa:supply-chain
npm run build
php bin/sync-openapi-routes.php --check
```

Vérifications complémentaires selon le changement :

```bash
composer qa:sqlite
composer qa:uploads
npm run qa:falai
npm run qa:visual-studio:models
npm run test:e2e
```

## 11. Déploiement recommandé

La procédure pas à pas, rejouée et journalisée, est dans [docs/infrastructure/DEPLOYMENT.md](../infrastructure/DEPLOYMENT.md). Les principes ci-dessous restent la référence.

1. Déployer un commit identifié, jamais un répertoire de production modifié à la main.
2. Sauvegarder base, stockage privé et clés nécessaires à la restauration.
3. Installer les dépendances avec `composer install --no-dev --prefer-dist --no-interaction --optimize-autoloader` et `npm ci`.
4. Construire les assets avec `npm run build`.
5. Installer `.env` depuis le secret manager, sans le copier depuis Git.
6. Vérifier droits, document root, proxy et PHP.
7. Mettre l'application en maintenance si la migration n'est pas rétrocompatible.
8. Lancer `php bin/console migrations:migrate --no-interaction`.
9. Exécuter `php bin/console app:cache:warm --clear` et refuser la release si la commande échoue.
10. Contrôler que OPcache est actif pour PHP-FPM (`opcache.enable=1`) ; le statut CLI seul n'est pas une preuve suffisante.
11. Remplacer la release et son manifest de façon atomique, puis basculer le trafic ; conserver la précédente.
12. Vérifier cron, page d'accueil, login, route authentifiée, API et intégrations critiques.
13. Observer erreurs, temps de réponse, webhooks, jobs et `var/log/performance*.log` avant de clore la fenêtre.

## 12. Rollback

Le rollback de code seul est sûr uniquement si le schéma est compatible avec l'ancienne version. Avant une migration destructive :

- prévoir expand/migrate/contract sur plusieurs releases ;
- conserver la release précédente et son manifest ;
- documenter la restauration de base ;
- éviter d'annuler un webhook de paiement déjà reconnu ;
- tester que les anciennes versions de clés restent disponibles.

En cas d'échec après migration incompatible, restaurer le snapshot cohérent base + fichiers, et non un seul composant.

## 13. Diagnostic d'installation

| Symptôme | Vérification |
| --- | --- |
| Le bootstrap prod refuse de démarrer | `DEBUG=false`, `CACHE=true`, JWT, trousseaux HMAC/BYOK et `ext-sodium`. |
| Assets introuvables | `npm run build`, manifest présent, HMR/ASSETS_SERVER désactivés en prod. |
| 404 sur toutes les routes | Document root et règle `try_files`/rewrite. |
| Auth Bearer absente sous Apache/Nginx | Transmission de l'en-tête `Authorization`. |
| Erreur de base | Driver PDO, variables DB, droits, charset et migrations. |
| Upload refusé | Limites proxy/PHP, MIME/signature, extension et politique applicative. |
| Jobs jamais terminés | Cron, permissions, gates sécurité et credentials fournisseur. |
| Déchiffrement impossible | Version de clé absente, JSON/base64 incorrect, mauvais provider KEK. |
| Adresse client incorrecte | `TRUSTED_PROXY_IPS` et chaîne de proxies. |

## 14. Installation Windows locale

Le projet est exécutable sur Windows pour le développement, mais la production est plus simple sur un environnement PHP-FPM/Linux. Sur Windows :

- activer les extensions dans le bon `php.ini` (`php --ini`) ;
- utiliser des chemins absolus pour `SQLITE_PATH` ;
- vérifier que le compte exécutant PHP peut écrire sous `var`;
- lancer `npm.cmd`/`composer` depuis PowerShell ;
- ne pas confondre le PHP CLI avec celui utilisé par IIS/Apache ;
- utiliser le Planificateur de tâches pour `cron.php` si nécessaire.

Le contrôle final doit être refait dans un environnement proche de la production, notamment pour permissions POSIX, casse des chemins, proxy, TLS et extensions PHP.

## 15. Sondes de santé, load balancer et supervision

L'application expose quatre routes de santé, servies par PHP derrière le
serveur web, sans authentification sauf la dernière :

| Route | Rôle | Codes | Consommateur attendu |
| --- | --- | --- | --- |
| `GET /health/live` | le processus répond (aucune dépendance externe) | 200 | orchestrateur ou superviseur de processus : `HEALTHCHECK` de l'image Docker, sonde *liveness* Kubernetes ; un échec répété justifie un redémarrage |
| `GET /health/ready` | base de données joignable, répertoires `var/cache`, `var/private/*` et `public/uploads` accessibles en écriture, secrets obligatoires configurés (JWT, trousseaux d'audit et BYOK), balayeur Luma récent si les actifs distants sont activés | 200 prêt, 503 avec `Retry-After: 10` sinon | load balancer ou reverse proxy : une instance en 503 sort du pool sans être redémarrée |
| `GET /health` (alias `/healthz`) | résumé : `live` plus chaque composant de readiness, une valeur booléenne par composant | 200 `healthy`, 503 `degraded` | supervision (Uptime Kuma, Zabbix, Grafana, etc.) et diagnostic humain |
| `GET /health/version` | produit, version et SHA de build | 200 pour tout appel dans la version fusionnée (le script de déploiement le lit) | information publique ; ne renvoie ni configuration ni secret |

Exemple de réponse de `/health` :

```json
{"status":"healthy","checks":{"live":true,"database":true,"configuration":true,"private_uploads":true,"private_embeddings":true,"cache":true,"public_uploads":true}}
```

Règles d'usage :

- ne jamais brancher le load balancer sur `/health/live` : un processus vivant
  dont la base est injoignable recevrait du trafic ;
- ne jamais brancher un redémarrage automatique sur `/health/ready` : une base
  indisponible ferait redémarrer toutes les instances en boucle ;
- toutes les réponses portent `Cache-Control: no-store` ; aucune ne contient
  de version, de chemin, d'hôte ni de message d'erreur brut ;
- avec Docker Compose, `docker compose ps` affiche l'état `healthy` calculé
  par le `HEALTHCHECK` (`/health/live`, toutes les 30 s, 30 s de délai au
  démarrage, 3 échecs tolérés).
