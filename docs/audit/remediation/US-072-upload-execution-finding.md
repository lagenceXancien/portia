# US-072 — Constat corrigé : exécution de code et contenu actif dans `public/uploads`

Date : 2026-09-29. Constat fait pendant l'analyse du stockage des fichiers.
Il ne figure pas dans l'audit du 01/09/2026. Environnement : recette Docker,
image du dépôt, Nginx 1.22.1.

## Gravité

Critique. Un utilisateur authentifié pouvait faire exécuter du code PHP par
le serveur, et faire servir du HTML ou du SVG actif depuis l'origine de
l'application.

## Constat

Deux défauts se combinaient.

| Défaut | Emplacement | Détail |
| --- | --- | --- |
| Nginx exécutait tout fichier `.php` sous la racine web | `docker/nginx.conf` | la règle `location ~ \.php$` s'appliquait aussi à `public/uploads` |
| Le téléversement d'un modèle de sortie se fiait au client | `CreateOutputTemplateRequestHandler` | extension prise du nom de fichier envoyé ; type vérifié sur le seul type annoncé par le client |

Les protections existantes ne couvraient que Apache :
`public/uploads/.htaccess` interdit le contenu actif, mais Nginx ne lit pas
ce fichier. L'image Docker utilise Nginx.

## Preuve avant correction

Fichiers déposés dans `public/uploads` du conteneur de recette, puis
demandés par HTTP :

| Fichier | Réponse | Contenu renvoyé |
| --- | --- | --- |
| `probe-exec.php` contenant `<?php echo "EXECUTE-" . (6*7);` | 200, `text/html` | `EXECUTE-42` : le code a été exécuté |
| `probe.html` contenant un script | 200, `text/html` | servi tel quel |
| `probe.svg` contenant un script | 200, `image/svg+xml` | servi tel quel |

Côté téléversement, la règle de validation `mimes:docx,xlsx,html,pptx`
déduit l'extension du type annoncé par le client
(`vendor/somnambulist/validation/src/Rules/Mimes.php`). Un fichier
`shell.php` annoncé comme document Word passait la validation et était
écrit sous `/uploads/…/<identifiant>.php`.

Limite de la preuve : la chaîne complète, du téléversement à l'exécution,
n'a pas été rejouée de bout en bout. La fonction est liée à un plan
d'abonnement que le compte de recette n'a pas. Les deux moitiés sont
prouvées séparément : l'exécution par un essai réel, le téléversement par
la lecture du code et par les tests unitaires ajoutés.

## Correction

| Mesure | Fichier |
| --- | --- |
| Seul le contrôleur frontal `/index.php` est exécuté ; tout autre `.php` répond 404 | `docker/nginx.conf` |
| Sous `/uploads/`, les extensions actives répondent 403, et aucune règle d'exécution ne s'applique | `docker/nginx.conf` |
| En-têtes `X-Content-Type-Options: nosniff` et `Cross-Origin-Resource-Policy: same-site` sous `/uploads/` | `docker/nginx.conf` |
| Le type d'un modèle de sortie est prouvé par son contenu : paquet Office avec sa partie principale, ou HTML sans balise PHP | `OutputTemplateUploadPolicy` |
| Exemple Nginx de la documentation aligné | `docs/developer/INSTALLATION.md` |

## Preuve après correction

| Demande | Réponse |
| --- | --- |
| `/uploads/probe-exec.php` | 403 |
| `/uploads/probe.PHP5` | 403 |
| `/uploads/sub/x.jpg.php` | 403 |
| `/uploads/probe.png/x.php` | 403 |
| `/probe-root.php`, fichier PHP déposé à la racine web | 404, non exécuté |
| `/uploads/probe.html`, `/uploads/probe.svg` | 403 |
| `/uploads/probe.png`, `/uploads/probe.txt` | 200, avec `nosniff` |
| `/`, `/health/live`, connexion, feuille de style | 200 |

Tests automatisés :

| Test | Contenu |
| --- | --- |
| `OutputTemplateUploadPolicyTest` | 18 cas : paquets Word, Excel, PowerPoint et HTML acceptés ; script PHP annoncé comme document Word, double extension, PHP dans du HTML, archive qui n'est pas un paquet Office, fichier trop gros refusés |
| `PublicUploadHardeningTest` | les règles Nginx du dépôt : un seul point d'exécution PHP, extensions actives refusées sous `/uploads/` |

## Ce qu'il reste à faire hors du dépôt

- **Installations existantes sous Nginx** : appliquer la même configuration.
  Le fichier du dépôt ne corrige que l'image Docker.
- **Recherche de compromission** : sur tout serveur déjà en service,
  chercher des fichiers actifs dans le répertoire des téléversements.

  ```bash
  find public/uploads -type f \( -iname '*.php*' -o -iname '*.phtml' -o -iname '*.phar' \
    -o -iname '*.html' -o -iname '*.htm' -o -iname '*.svg' -o -iname '*.js' \)
  ```

  Tout résultat doit être examiné, et traité comme un incident de sécurité
  s'il s'agit d'un fichier PHP.

## Autres constats, non corrigés ici

Relevés pendant la même analyse. Ils touchent des règles d'autorisation de
l'application et demandent une décision avant correction.

| Constat | Emplacement | Risque |
| --- | --- | --- |
| Le téléchargement `/app/download/{id}/{time}/{token}` ne vérifie ni le propriétaire ni l'espace de travail ; un horodatage futur n'expire jamais | `DownloadRequestHandler` | un utilisateur connecté qui obtient un lien lit le fichier d'un autre ; aucune page ne génère ce lien, la route semble inutilisée |
| L'actif d'une présentation publique est servi sans vérifier que le fichier appartient à l'auteur de la présentation | `ClientPresentationPublicAssetRequestHandler` | l'auteur d'une présentation peut publier un fichier d'un autre espace s'il en connaît l'identifiant |
| Le lien signé d'un actif de présentation n'expire pas et ignore le mot de passe du partage | `ClientPresentationPublicAccess` | un lien transmis reste valable tant que le partage est actif |
| Toute méthode HTTP non prévue sur une route répond 500 au lieu de 405 | routeur | sondes et clients qui utilisent `HEAD` |
