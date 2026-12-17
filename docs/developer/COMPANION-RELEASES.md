# Sortir une version de l'app Portia pour Windows

L'app Portia (`tools/companion`, Tauri v2) laisse le Chat travailler sur l'ordinateur d'une personne. Portia la sert
lui-même : la personne la télécharge depuis « Mes ordinateurs », puis l'app se met à jour seule.

## Comment ça marche

- **Téléchargement.** `GET /api/companion/download/windows` sert l'installateur le plus récent. Avec `?version=0.5.1`,
  il sert cette version précise.
- **Mise à jour.**
  - L'app demande `GET /api/companion/updates/windows/x86_64/<sa version>` 30 s après son démarrage, puis toutes les 6 h.
  - Portia répond `204` (rien) quand l'app est à jour.
  - Sinon il répond `{version, url, signature}`.
- **Vérification.**
  - L'app télécharge l'installateur et vérifie sa signature avec la clé publique qu'elle contient (`plugins.updater.pubkey` dans `tauri.conf.json`).
  - La signature doit aussi porter la version annoncée (`requireSignedVersion`).
  - Une version signée avec une autre clé, ou annoncée sous un autre numéro, est refusée (tests Rust dans `src-tauri/src/update.rs`).
- **Installation.**
  - Elle a lieu seulement entre deux actions : la boucle des actions tient un verrou pendant qu'elle demande et exécute une action, et l'installation attend ce verrou.
  - Une action qui attend un accord garde le verrou, au plus 2 min (le temps qu'elle attend la décision) : la mise à jour passe juste après.
  - L'installateur NSIS tourne en mode `passive` : une barre de progression s'affiche, sans un clic à faire.
- **Le PC reste relié.** L'identifiant de l'app (`com.avatawork.portia.companion`) et le nom du coffre du jeton (`store.rs`) ne changent jamais. Les changer obligerait chaque PC à être relié à nouveau.
- **Où sont les fichiers.**
  - Portia lit les fichiers dans le stockage privé, hors de la racine web : `var/private/companion/windows/`.
  - La version offerte est la plus récente qui a **les deux** fichiers : `Portia_<version>_x64-setup.exe` et `Portia_<version>_x64-setup.exe.sig`.
  - Le dossier fait partie de l'état du serveur : le déploiement ne le touche pas et la sauvegarde le copie (`scripts/backup-vps.sh`).
- **« Mes ordinateurs ».**
  - La page affiche la version de chaque PC, avec « À jour » ou « Mise à jour en attente ».
  - Elle montre le bouton « Télécharger Portia pour Windows » dès qu'un installateur est déposé.

## Deux versions de l'app : recette et production

L'adresse de Portia est fixée à la construction (`store::DEFAULT_SERVER`) :

| Version    | Construction                                                  |
|------------|---------------------------------------------------------------|
| Recette    | `npm run build` (adresse par défaut : `https://recette.avatawork.com`) |
| Production | `PORTIA_SERVER_URL=https://<adresse de production> npm run build` |

Le champ « Adresse de Portia » de l'app la change encore, pour les essais. Chaque serveur ne sert que l'installateur
construit pour lui : ne dépose pas la version recette sur la production.

## La clé de signature

- **Aujourd'hui, c'est une clé de test.** Elle a été créée le 15/12/2026 sur le poste du développeur, hors du dépôt. Sa clé publique est celle de `tauri.conf.json`.
- **Avant la première version donnée à de vraies personnes,** celui ou celle qui signe les sorties :
  1. crée la vraie paire : `npx tauri signer generate -w <chemin hors du dépôt>/portia-updater.key`, avec un mot de passe ;
  2. range la clé privée et son mot de passe dans le coffre de l'équipe ;
  3. remplace `plugins.updater.pubkey` par le contenu du `.pub` ;
  4. sort une version.
- **Ensuite, la clé ne change plus.** Une app ne fait confiance qu'à la clé avec laquelle elle a été construite. Pour en changer, il faut une version signée avec l'ancienne clé qui contient déjà la nouvelle clé publique.
- **Clé perdue = plus de mise à jour automatique.** Chaque PC devrait alors réinstaller l'app à la main.
- **Jamais dans le dépôt :** aucune clé privée, aucun mot de passe, aucun installateur. Rien non plus dans `public/`.

## Marche à suivre d'une sortie

1. **Changer la version aux quatre endroits.** Les trois premiers doivent porter le même numéro, sinon l'app annonce une version et en contient une autre :
   - `tools/companion/package.json`
   - `tools/companion/src-tauri/Cargo.toml`
   - `tools/companion/src-tauri/tauri.conf.json`
   - `tools/companion/dev/e2e.mjs` (le test du `hello`)

   `Cargo.lock` suit tout seul à la construction suivante.
2. **Tester :**
   ```bash
   cd tools/companion
   npm test
   ```
   Puis `node dev/e2e.mjs`, avec l'app de débogage lancée sur le faux serveur (`npm run mock`).
3. **Construire et signer** (PowerShell) :
   ```powershell
   cd tools/companion
   $env:TAURI_SIGNING_PRIVATE_KEY = "<chemin de la clé privée>"
   $env:TAURI_SIGNING_PRIVATE_KEY_PASSWORD = "<mot de passe>"   # vide pour la clé de test
   # Production seulement : $env:PORTIA_SERVER_URL = "https://<adresse de production>"
   npm run build
   ```
   La construction donne deux fichiers dans `src-tauri/target/release/bundle/nsis/` :
   - `Portia_<version>_x64-setup.exe`
   - `Portia_<version>_x64-setup.exe.sig`
4. **Déposer les deux fichiers sur le serveur.**
   - Mets-les dans `var/private/companion/windows/`, lisibles par l'utilisateur de PHP.
   - Dépose d'abord le `.sig`, puis l'`.exe` : la version n'est offerte qu'une fois les deux fichiers présents.
   - Garde la version précédente quelques jours : une app qui a reçu la réponse avant le dépôt la télécharge encore.
5. **Vérifier :**
   ```bash
   curl -sI https://<serveur>/api/companion/download/windows                   # 200, le bon nom de fichier
   curl -si https://<serveur>/api/companion/updates/windows/x86_64/0.0.1       # 200, la nouvelle version
   curl -si https://<serveur>/api/companion/updates/windows/x86_64/<nouvelle>  # 204
   ```
   Dans les 6 h, ou au prochain démarrage du PC, chaque app se met à jour seule. « Mes ordinateurs » passe alors à « À jour ».

**Retirer une version ratée :**
- Supprime ses deux fichiers : la précédente redevient l'offre.
- Les apps déjà mises à jour ne redescendent pas. Corrige avec une version plus haute.
