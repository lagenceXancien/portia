# Monter un serveur

Pour installer Avatawork sur un serveur neuf (VPS de recette ou de production)
sans modifier le code. Les secrets et l'infrastructure vont dans le `.env` du
serveur ; tout le reste se règle dans l'admin. À chaque étape,
`php bin/check-server.php` dit ce qui manque encore.

## 1. Ce qu'il faut sur la machine

- PHP 8.2 ou plus, avec `pdo_mysql`, `intl`, `gd`, `bcmath`, `sodium`,
  `mbstring`, `curl`, `openssl`, `zip`, `fileinfo`.
- MariaDB ou MySQL, avec `max_allowed_packet = 64M` dans `[mysqld]` : un
  résultat de connecteur plus gros fige un travail d'Agent.
- Un serveur web en HTTPS dont la racine publique est `public/`.
- Temporal et RoadRunner (`rr`) pour les Agents et les veilles. Sans eux,
  l'application tourne, mais ni les Agents ni les veilles orchestrées.
- Composer, et Node 24 pour construire le front (`npm run build`), sur le
  serveur ou avant l'envoi.
- `ffmpeg` et `ffprobe` (dans le PATH, ou `FFMPEG_BINARY` dans le `.env`) pour
  les longues réunions : au-delà de 25 Mo, Réunions recompresse et découpe
  l'audio. Sans eux, un fichier de réunion reste limité à 25 Mo. Compter aussi
  900 s de délai pour PHP et le serveur web (`max_execution_time`,
  `fastcgi_read_timeout`) : la transcription se fait dans la requête.

## 2. Installer

1. Créer la base et son utilisateur.
2. Déposer le code, puis `composer install --no-dev --optimize-autoloader` et
   `npm ci && npm run build`.
3. Donner en écriture à l'utilisateur du serveur web : `var/`, `var/cache/`,
   `var/log/`, `public/uploads/`.
4. Ouvrir `/install` dans le navigateur. L'installeur écrit le `.env` : base,
   `JWT_TOKEN`, clés du journal d'audit (`AUDIT_LOG_HMAC_*`) et trousseau de
   chiffrement (`var/security/byok-kek-keyring.json` et
   `BYOK_KEK_CURRENT_VERSION`). Il ne remplace jamais une clé déjà présente.
5. Compléter le `.env` à partir de `.env.example`, qui documente chaque
   variable : `TEMPORAL_ADDRESS`, `TEMPORAL_NAMESPACE`, stockage privé,
   `AGENT_WORK_MCP_SECRET`, `AGENT_WORK_WEBHOOK_SECRET`,
   `AGENT_WORK_ANTHROPIC_WEBHOOK_SECRET` (32 caractères aléatoires chacun),
   et au besoin Microsoft et Pinecone.
6. Pour AX BRAIN (connaissances SharePoint), voir la section « AX BRAIN »
   plus bas.
7. `php bin/check-server.php` : tout doit être ✔, les ! sont des conseils.

## 3. Régler dans l'admin

- **Paramètres › Général** : domaine du site et HTTPS.
- **Intégrations** : clés OpenAI, Anthropic, fal et des autres fournisseurs.
  Les Agents utilisent les mêmes clés que le chat ; il n'y en a plus dans le
  `.env`.
- **Modèles** : les modèles proposés. Le registre est enregistré dans
  `var/registry/registry.json`.
- **Infrastructure des agents** : moteurs, modèles d'Agents, puis
  **Activation** : Agents activés, étape (Recette ou Production) et espaces
  autorisés. Plus aucun fichier à éditer sur le serveur.
- **Agents**, fiche de chaque Agent : remplir **Quand le proposer** et
  **Quand ne pas le proposer**. Le chat les lit pour décider s'il fait le
  travail lui-même ou à quel Agent il le confie. Au minimum, sur
  **Studio vidéo**, « Quand ne pas le proposer » : « Un document écrit
  (rapport, note, livre blanc, étude), même quand il parle de vidéo. » Sans
  cette ligne, un livre blanc sur la vidéo part vers l'Agent vidéo. Après un
  changement, remesurer avec `php bin/evaluate-delegation.php` sur Gemini
  Flash Lite (voir l'en-tête du script).
- **Pinecone**, **Microsoft**, **Politiques** : clé API Pinecone (chiffrée,
  jamais réaffichée), score de pertinence et modèles autorisés à lire les
  documents internes, identifiants des trois applications Microsoft, limites
  des imports SharePoint, version de la politique de conservation. Un champ
  vide garde la valeur du `.env`, affichée en gris.

## 4. Faire tourner les tâches de fond

- Cron chaque minute : `php cron.php` (ou `scripts/cron-shared-hosting.sh`
  avec l'antivirus privé).
- Workers : les unités de `deploy/agent-work/` (Agents) et `ops/systemd/`
  (veilles, SharePoint). Elles lisent le `.env` de l'application, donc
  RoadRunner et PHP voient les mêmes valeurs Temporal. Adapter le chemin
  `/var/www/avatawork` et celui de `rr`. Un fichier `/etc/avatawork/*.env`
  reste possible pour surcharger un worker.
- Après une mise à jour du code : `systemctl restart avatawork-missions.service
  avatawork-missions-events.service` sur un VPS (la configuration des Agents
  n'ouvre pas de port RPC), ou `rr reset` sur une configuration qui en a un, sinon
  les workers gardent l'ancien code.

## 5. Reprendre les données d'un autre serveur

Copier ensemble, sinon les secrets deviennent illisibles :

- la base de données ;
- `var/security/byok-kek-keyring.json` et la même `BYOK_KEK_CURRENT_VERSION`
  (ou `BYOK_KEK_KEYRING`) : ils chiffrent les clés saisies dans l'admin ;
- `AUDIT_LOG_HMAC_KEYS` et `AUDIT_LOG_HMAC_CURRENT_VERSION` : ils signent le
  journal d'audit ;
- `var/registry/registry.json` (ou `config/registry/registry.json` sur un
  serveur plus ancien), `var/private/` et `public/uploads/` ;
- si Microsoft est utilisé : le dossier `var/microsoft/` (trousseaux des
  certificats des trois applications et `token-master-keyring.json`, la clé
  qui chiffre les jetons Microsoft) et les variables `MICROSOFT_*` du `.env`
  (`*_CERTIFICATE_KEYRING_FILE`, `*_CERTIFICATE_CURRENT_VERSION`,
  `MICROSOFT_TOKEN_MASTER_KEYRING_FILE`, `MICROSOFT_TOKEN_MASTER_KEY_VERSION`).
  Ces variables contiennent des chemins complets : les corriger si le
  dossier de l'application change. Sans ce trousseau, les jetons Microsoft
  enregistrés deviennent illisibles ; sans les certificats, il faut en créer
  de nouveaux et les recharger dans Entra.

Puis `php bin/check-server.php`, et régler le domaine du nouveau serveur
dans l'admin.

**Migrations** : jamais de retour arrière en production. `Version45900` est
irréversible, et le retour arrière de `Version44900` échoue à mi-chemin. En cas de
problème après une mise à jour, restaurer la sauvegarde de la base.

## AX BRAIN (connaissances SharePoint)

À faire en plus quand `PINECONE_GLOBAL_ENABLED=true` :

1. **Plan Pinecone** : le choisir selon le volume de recherches. Chaque
   recherche consomme environ 15 000 tokens de contexte avec les réglages par
   défaut ; le plan Starter (500 000 par mois) a été épuisé le 02/10/2026 en
   une quarantaine de recherches. Réglages : `PINECONE_CONTEXT_TOP_K`
   (défaut 12) et `PINECONE_CONTEXT_SNIPPET_SIZE` (défaut 2048, de 512 à
   8192). Détails : `docs/pinecone-rag/ADMIN-GUIDE.md`.
2. **Certificats Microsoft** :

   ```shell
   php bin/console app:microsoft:certificates
   ```

   crée dans `var/microsoft/` les certificats des trois applications et la
   clé des jetons, et met à jour le `.env`. Les certificats publics s'affichent
   à la fin et se téléchargent aussi dans Admin › Paramètres › Microsoft.
   Rotation sans coupure : `--rotate`, charger les nouveaux certificats dans
   Entra, puis `--activate=<version>` (voir
   `docs/microsoft-integration/ADMIN-GUIDE.md`).
3. **Antivirus** : `MICROSOFT_IMPORT_SCANNER_COMMAND`. Sur un VPS,
   `scripts/provision-vps.sh` installe ClamAV (le démon `clamd`, la mise à
   jour des signatures `freshclam`) et le script
   `/usr/local/bin/avatawork-scan` : mettre
   `MICROSOFT_IMPORT_SCANNER_COMMAND=/usr/local/bin/avatawork-scan`.
4. **Modèles autorisés** : `INTERNAL_KNOWLEDGE_MODELS` (séparés par des
   virgules) ou Admin › Paramètres › Pinecone. Vide hors développement,
   AX BRAIN n'est jamais proposé.
5. `php bin/check-server.php` : la section **AX BRAIN** vérifie les points 3
   et 4 ; l'écran Admin › Paramètres › Pinecone vérifie aussi le cron et le
   plugin, Admin › Paramètres › Microsoft les certificats (alerte à moins de
   30 jours de l'expiration).

## VPS Ubuntu 24.04 (Nginx, PHP-FPM, Temporal sur la machine)

Choix du 27/09 : Ubuntu 24.04, Nginx + PHP-FPM 8.3, Temporal en serveur
unique avec sa base SQLite. `scripts/provision-vps.sh` prépare la machine
d'un coup et peut être relancé sans risque.

1. **Préparer le VPS** (en root) :

   ```bash
   DOMAIN=recette.avatawork.com DEPLOY_PUBKEY="ssh-ed25519 AAAA… deploiement" CERTBOT_EMAIL=yves@lagencex.com bash scripts/provision-vps.sh
   ```

   Il installe Nginx, PHP 8.3 et ses extensions, MariaDB (64 Mo par
   écriture), Temporal, RoadRunner, le cron, ClamAV pour les imports
   SharePoint (`clamd`, `freshclam` et `/usr/local/bin/avatawork-scan`), le
   pare-feu et l'utilisateur `avatawork`, crée la base (accès dans `/root/avatawork-db.env`) et affiche
   les variables GitHub à renseigner. Le domaine doit déjà pointer vers le
   VPS pour obtenir le certificat HTTPS.

2. **Reprendre les données du serveur actuel** (voir la section 5) :
   - sur l'ancien serveur : `mysqldump` de la base, et une archive de
     `var/security/`, `var/microsoft/` (si Microsoft est utilisé), du registre
     des modèles, de `var/private/`, `public/uploads/` et
     `public_html/uploads/`, plus son `.env` ;
   - sur le VPS : importer la base, extraire l'archive dans
     `/var/www/avatawork`, `chown -R avatawork:avatawork` ;
   - écrire `/var/www/avatawork/.env` à partir de l'ancien : garder
     `JWT_TOKEN`, `AUDIT_LOG_HMAC_*`, `BYOK_*` et `MICROSOFT_*` à l'identique
     (chemins des trousseaux corrigés si besoin), ajouter
     `MICROSOFT_IMPORT_SCANNER_COMMAND=/usr/local/bin/avatawork-scan`, remplacer
     `DB_*` par `/root/avatawork-db.env`, mettre
     `PUBLIC_DIR=public_html` (le site est servi depuis ce dossier ; sans elle, les fichiers partent dans `public/uploads`), `TEMPORAL_ADDRESS=127.0.0.1:7233` et `TEMPORAL_NAMESPACE=avatawork`,
     `ENVIRONMENT=prod`, `DEBUG=false`, `CACHE=true`.

3. **Déployer** : renseigner les variables du dépôt affichées à l'étape 1,
   puis lancer le workflow « Mettre le site à jour ». Le premier passage
   installe le code et joue les migrations.

4. **Finir** : `sudo -u avatawork php /var/www/avatawork/bin/check-server.php`,
   puis `bash scripts/provision-vps.sh --units` pour les services des Agents,
   puis régler le domaine dans l'admin (section 3).

5. **Serveur d'événements** (facultatif, éteint par défaut) :
   `REALTIME_API_KEY` dans le `.env`, puis
   `bash scripts/provision-vps.sh --realtime`, puis les deux adresses et, en
   dernier, `REALTIME_ENABLED=true`. Voir
   [infrastructure/REALTIME.md](infrastructure/REALTIME.md).

Relevé du premier montage réel (recette.avatawork.com, Ubuntu 26.04, 29/09) :

- Ubuntu 26.04 n'a que PHP 8.5 : le script prend PHP 8.3 chez packages.sury.org,
  avec les extensions `grpc` et `protobuf` que le client Temporal exige.
- Une base reprise d'un poste de développement n'a pas `BYOK_KEK_CURRENT_VERSION`
  dans son `.env` (le mode développement la déduit) : l'ajouter, avec la version
  du trousseau copié (`1` le plus souvent), sinon la console s'arrête.
- Dans le JSON des Agents (`AGENT_WORK_PROFILE`), `dispatcher_max_staleness_seconds`
  (ex. 180) : sans ce seuil, `/health/ready` reste en 503.
- Un déploiement à la main passe le commit en entier (40 caractères) dans
  `DEPLOY_SHA`, sinon le contrôle de version final échoue.

Temporal fait tourner les passages des Agents (file `avatawork-missions-v1`).
Les imports SharePoint n'y passent que pour les espaces de la liste pilote
(`SHAREPOINT_TEMPORAL_PILOT_WORKSPACE_IDS`) ; sinon ils tournent par le cron.

## 6. Déployer depuis GitHub

Les workflows visent un serveur par les variables du dépôt (Settings ›
Secrets and variables › Actions › Variables). Vides, elles gardent
l'hébergement Hostinger actuel.

| Variable | Rôle |
|---|---|
| `DEPLOY_HOST`, `DEPLOY_PORT`, `DEPLOY_USER` | Connexion SSH |
| `DEPLOY_KNOWN_HOSTS` | Empreinte du serveur, une ligne `known_hosts` |
| `DEPLOY_ROOT`, `DEPLOY_RELEASES`, `DEPLOY_BACKUPS`, `DEPLOY_SITE` | Production |
| `PREVIEW_ROOT`, `PREVIEW_RELEASES`, `PREVIEW_BACKUPS`, `PREVIEW_SITE` | Préversion |

La clé SSH reste le secret `HOSTINGER_SSH_KEY` (voir `docs/DEPLOIEMENT.md`).
La préversion garde son propre `.env` ; il n'est reconstruit depuis la
production qu'avec une copie des données.
